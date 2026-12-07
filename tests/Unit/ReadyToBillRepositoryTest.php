<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ReadyToBillRepository;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use PHPUnit\Framework\TestCase;

final class ReadyToBillRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    private function lastQuery(): array
    {
        return \ClaimRevStubState::$queries[array_key_last(\ClaimRevStubState::$queries)];
    }

    public function testMarkUpsertsAndResetsStateAttemptsAndReason(): void
    {
        ReadyToBillRepository::mark(3, 9, 1, str_repeat('a', 64));
        $q = $this->lastQuery();
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $q['sql']);
        self::assertStringContainsString("state = 'waiting'", $q['sql']);
        self::assertStringContainsString('attempts = 0', $q['sql']);
        self::assertStringContainsString('state_reason = NULL', $q['sql']);
        self::assertSame([3, 9, 1, str_repeat('a', 64)], $q['binds']);
    }

    public function testClearDeletes(): void
    {
        ReadyToBillRepository::clear(3, 9);
        self::assertStringStartsWith('DELETE FROM mod_claimrev_ready_to_bill', $this->lastQuery()['sql']);
    }

    public function testRecordErrorIncrementsAttempts(): void
    {
        ReadyToBillRepository::recordError(3, 9, 'boom');
        $q = $this->lastQuery();
        self::assertStringContainsString('attempts = attempts + 1', $q['sql']);
        self::assertSame([ReadyToBillState::ERROR, 'boom', 3, 9], $q['binds']);
    }

    public function testRecordSentWritesTheLevelColumn(): void
    {
        ReadyToBillRepository::recordSent(3, 9, 2, 'batch.txt');
        $q = $this->lastQuery();
        self::assertStringContainsString('sent_level_2_at = NOW()', $q['sql']);
        self::assertSame([ReadyToBillState::SENT, 'batch.txt', 3, 9], $q['binds']);
    }

    public function testRecordSentRejectsAnUnknownLevel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReadyToBillRepository::recordSent(3, 9, 4, 'batch.txt');
    }

    public function testSelectDuePicksRetryableAndSentRows(): void
    {
        ReadyToBillRepository::selectDue();
        $q = $this->lastQuery();
        self::assertStringContainsString("state IN ('waiting', 'error')", $q['sql']);
        self::assertStringContainsString('attempts < ?', $q['sql']);
        self::assertStringContainsString("state = 'sent'", $q['sql']);
        self::assertSame([ReadyToBillState::MAX_ATTEMPTS], $q['binds']);
    }

    public function testMarkRejectedOnlyTouchesSentOrForwardedRows(): void
    {
        ReadyToBillRepository::markRejected(3, 9, 'Payer rejected: invalid member id');
        $q = $this->lastQuery();
        self::assertStringContainsString("state IN ('sent', 'forwarded')", $q['sql']);
        self::assertSame([ReadyToBillState::REJECTED, 'Payer rejected: invalid member id', 3, 9], $q['binds']);
    }
}
