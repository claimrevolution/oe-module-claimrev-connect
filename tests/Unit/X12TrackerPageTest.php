<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use ClaimRevStubState;
use OpenEMR\Modules\ClaimRevConnector\ClaimUpload;
use OpenEMR\Modules\ClaimRevConnector\X12TrackerPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class X12TrackerPageTest extends TestCase
{
    protected function setUp(): void
    {
        ClaimRevStubState::reset();
    }

    private static function resetIssued(): bool
    {
        foreach (ClaimRevStubState::$queries as $q) {
            if (str_contains($q['sql'], 'attempts = 0')) {
                return true;
            }
        }
        return false;
    }

    /** @return iterable<string, array{0: string}> */
    public static function retryableStatuses(): iterable
    {
        yield 'upload-error' => [ClaimUpload::STATUS_UPLOAD_ERROR];
        yield 'login-error' => [ClaimUpload::STATUS_LOGIN_ERROR];
        yield 'claim-file-error' => [ClaimUpload::STATUS_CLAIM_FILE_ERROR];
        yield 'changed-after-upload' => [ClaimUpload::STATUS_CHANGED_AFTER_UPLOAD];
    }

    #[DataProvider('retryableStatuses')]
    public function testAnErrorRowIsResetToWaiting(string $status): void
    {
        ClaimRevStubState::$queryResults = [['id' => 7, 'status' => $status]];
        self::assertSame(['success' => true], X12TrackerPage::retry(7));
        self::assertTrue(self::resetIssued());
        self::assertTrue(X12TrackerPage::canRetry($status));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function refusedStatuses(): iterable
    {
        yield 'success' => [ClaimUpload::STATUS_SUCCESS, 'already sent'];
        yield 'in-progress' => [ClaimUpload::STATUS_IN_PROGRESS, 'in progress'];
        yield 'waiting' => [ClaimUpload::STATUS_WAITING, 'already waiting'];
    }

    #[DataProvider('refusedStatuses')]
    public function testASentOrQueuedRowIsNotReset(string $status, string $says): void
    {
        ClaimRevStubState::$queryResults = [['id' => 7, 'status' => $status]];
        $result = X12TrackerPage::retry(7);
        self::assertFalse($result['success']);
        self::assertStringContainsString($says, $result['message'] ?? '');
        self::assertFalse(self::resetIssued());
        self::assertFalse(X12TrackerPage::canRetry($status));
    }

    public function testAMissingRowIsReported(): void
    {
        ClaimRevStubState::$queryResults = [false];
        self::assertSame(['success' => false, 'message' => 'This upload was not found.'], X12TrackerPage::retry(7));
        self::assertFalse(self::resetIssued());
    }
}
