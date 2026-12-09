<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use ClaimRevStubState;
use OpenEMR\Modules\ClaimRevConnector\ClaimUpload;
use OpenEMR\Modules\ClaimRevConnector\ClaimUploadRepository;
use PHPUnit\Framework\TestCase;

final class ClaimUploadRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        ClaimRevStubState::reset();
    }

    /** @return array{sql: string, binds: array<int|string, mixed>} */
    private static function lastQuery(): array
    {
        $q = ClaimRevStubState::$queries[array_key_last(ClaimRevStubState::$queries)];
        return ['sql' => $q['sql'], 'binds' => $q['binds']];
    }

    public function testDiscoverQueuesBilledClaimRevBatchFilesFromTheLastThirtyDays(): void
    {
        ClaimUploadRepository::discover(4);
        $q = self::lastQuery();
        self::assertStringStartsWith('INSERT IGNORE INTO mod_claimrev_uploads', $q['sql']);
        self::assertStringContainsString('SELECT DISTINCT c.process_file', $q['sql']);
        self::assertStringContainsString('FROM claims c', $q['sql']);
        self::assertStringContainsString('c.x12_partner_id = ?', $q['sql']);
        self::assertStringContainsString('c.status = 2', $q['sql']);
        self::assertStringContainsString("c.process_file <> ''", $q['sql']);
        self::assertStringContainsString('c.process_time >= (NOW() - INTERVAL 30 DAY)', $q['sql']);
        self::assertStringContainsString('NOT EXISTS (SELECT 1 FROM mod_claimrev_uploads u WHERE u.x12_filename = c.process_file)', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_WAITING, 4], $q['binds']);
    }

    public function testDiscoverDoesNothingWithoutAPartner(): void
    {
        ClaimUploadRepository::discover(0);
        self::assertSame([], ClaimRevStubState::$queries);
    }

    public function testRequeueRetryableResetsUploadAndLoginErrorsUnderFiveAttempts(): void
    {
        ClaimUploadRepository::requeueRetryable();
        $q = self::lastQuery();
        self::assertStringContainsString('SET status = ?', $q['sql']);
        self::assertStringContainsString('WHERE status IN (?, ?) AND attempts < ?', $q['sql']);
        self::assertSame(
            [ClaimUpload::STATUS_WAITING, ClaimUpload::STATUS_UPLOAD_ERROR, ClaimUpload::STATUS_LOGIN_ERROR, 5],
            $q['binds']
        );
    }

    public function testFetchWaitingReadsOldestFirstWithAgeFromTheDatabaseClock(): void
    {
        ClaimRevStubState::$queryResults = [[['id' => 1, 'x12_filename' => 'a.txt', 'attempts' => 0, 'age_minutes' => 3]]];
        $rows = ClaimUploadRepository::fetchWaiting();
        self::assertSame('a.txt', $rows[0]['x12_filename']);
        $q = self::lastQuery();
        self::assertStringContainsString('TIMESTAMPDIFF(MINUTE, first_seen_at, NOW()) AS age_minutes', $q['sql']);
        self::assertStringContainsString('ORDER BY first_seen_at, id', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_WAITING], $q['binds']);
    }

    public function testMarkInProgressCountsAnAttempt(): void
    {
        ClaimUploadRepository::markInProgress(9);
        $q = self::lastQuery();
        self::assertStringContainsString('attempts = attempts + 1', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_IN_PROGRESS, 9], $q['binds']);
    }

    public function testMarkSuccessStampsUploadedAt(): void
    {
        ClaimUploadRepository::markSuccess(9);
        $q = self::lastQuery();
        self::assertStringContainsString('uploaded_at = NOW()', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_SUCCESS, 9], $q['binds']);
    }

    public function testResetForRetryClearsAttempts(): void
    {
        ClaimUploadRepository::resetForRetry(12);
        $q = self::lastQuery();
        self::assertStringContainsString('attempts = 0', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_WAITING, 12], $q['binds']);
    }

    public function testMirrorUpdatesCoreTrackerRowsForTheFileAndPartner(): void
    {
        ClaimUploadRepository::mirrorToCoreTracker('a.txt', 4, ClaimUpload::STATUS_SUCCESS, null);
        $q = self::lastQuery();
        self::assertStringStartsWith('UPDATE x12_remote_tracker SET status = ?, messages = ?', $q['sql']);
        self::assertStringContainsString('WHERE x12_filename = ? AND x12_partner_id = ?', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_SUCCESS, null, 'a.txt', 4], $q['binds']);
    }

    public function testMirrorFailureIsLoggedAndNeverThrown(): void
    {
        ClaimRevStubState::$queryResults = [new \RuntimeException('no table')];
        ClaimUploadRepository::mirrorToCoreTracker('a.txt', 4, ClaimUpload::STATUS_SUCCESS, null);
        self::assertSame('warning', ClaimRevStubState::$logs[0]['level']);
    }

    public function testMirrorSkipsWithoutAPartner(): void
    {
        ClaimUploadRepository::mirrorToCoreTracker('a.txt', 0, ClaimUpload::STATUS_SUCCESS, null);
        self::assertSame([], ClaimRevStubState::$queries);
    }

    public function testSearchListsUploadsFirstSeenInTheRange(): void
    {
        ClaimUploadRepository::search('2026-12-01 00:00:00', '2026-12-09 23:59:59');
        $q = self::lastQuery();
        self::assertStringContainsString('FROM mod_claimrev_uploads WHERE first_seen_at BETWEEN ? AND ?', $q['sql']);
        self::assertSame(['2026-12-01 00:00:00', '2026-12-09 23:59:59'], $q['binds']);
    }
}
