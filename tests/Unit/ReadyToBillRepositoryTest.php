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
        self::assertStringContainsString("attempts = IF(state = 'generating', attempts, 0)", $q['sql']);
        self::assertStringContainsString("state_reason = IF(state = 'generating', state_reason, NULL)", $q['sql']);
        self::assertStringContainsString("state = IF(state = 'generating', state, 'waiting')", $q['sql']);
        self::assertSame([3, 9, 1, str_repeat('a', 64)], $q['binds']);
    }

    public function testMarkNeverOverwritesAGeneratingRow(): void
    {
        // Every assigned column keeps its value when the current row is
        // generating. state is assigned last in the same statement so the
        // other columns' guards still see the pre-update state (MySQL
        // evaluates ON DUPLICATE KEY UPDATE assignments left to right, and
        // later ones see earlier ones' new values).
        ReadyToBillRepository::mark(3, 9, 1, str_repeat('a', 64));
        $sql = $this->lastQuery()['sql'];
        foreach (['marked_by', 'marked_at', 'fingerprint', 'state_reason', 'attempts', 'updated_at'] as $col) {
            self::assertStringContainsString("$col = IF(state = 'generating', $col,", $sql, $col);
        }
        self::assertStringEndsWith("state = IF(state = 'generating', state, 'waiting')", $sql);
    }

    public function testClearDeletes(): void
    {
        \ClaimRevStubState::$queryResults = ['waiting'];
        ReadyToBillRepository::clear(3, 9);
        $q = $this->lastQuery();
        self::assertStringStartsWith('DELETE FROM mod_claimrev_ready_to_bill', $q['sql']);
        self::assertSame([3, 9], $q['binds']);
    }

    public function testClearNeverDeletesAGeneratingRow(): void
    {
        \ClaimRevStubState::$queryResults = ['waiting'];
        ReadyToBillRepository::clear(3, 9);
        self::assertStringContainsString("AND state <> 'generating'", $this->lastQuery()['sql']);
    }

    public function testClearReturnsTrueWhenARowWasDeleted(): void
    {
        \ClaimRevStubState::$queryResults = ['waiting'];
        self::assertTrue(ReadyToBillRepository::clear(3, 9));
        self::assertStringStartsWith('DELETE FROM mod_claimrev_ready_to_bill', $this->lastQuery()['sql']);
    }

    public function testClearReturnsFalseWhenNoRowMatched(): void
    {
        self::assertFalse(ReadyToBillRepository::clear(3, 9));
        self::assertCount(1, \ClaimRevStubState::$queries);
    }

    public function testClearRefusesAGeneratingRowWithoutDeleting(): void
    {
        \ClaimRevStubState::$queryResults = [ReadyToBillState::GENERATING];
        self::assertFalse(ReadyToBillRepository::clear(3, 9));
        self::assertCount(1, \ClaimRevStubState::$queries);
    }

    public function testRecordErrorIncrementsAttempts(): void
    {
        ReadyToBillRepository::recordError(3, 9, 'boom');
        $q = $this->lastQuery();
        self::assertStringContainsString('attempts = attempts + 1', $q['sql']);
        self::assertSame([ReadyToBillState::ERROR, 'boom', 3, 9], $q['binds']);
    }

    public function testRecordUnrecoverableStopsRetriesAtMaxAttempts(): void
    {
        ReadyToBillRepository::recordUnrecoverable(3, 9, 'no file');
        $q = $this->lastQuery();
        self::assertStringContainsString('attempts = ?', $q['sql']);
        self::assertSame([ReadyToBillState::ERROR, 'no file', ReadyToBillState::MAX_ATTEMPTS, 3, 9], $q['binds']);
    }

    public function testRecordSentWritesTheLevelColumn(): void
    {
        ReadyToBillRepository::recordSent(3, 9, 2, 'batch.txt');
        $q = $this->lastQuery();
        self::assertStringContainsString('sent_level_2_at = NOW()', $q['sql']);
        self::assertSame([ReadyToBillState::SENT, 'batch.txt', 3, 9], $q['binds']);
    }

    public function testRecordSentResetsAttempts(): void
    {
        ReadyToBillRepository::recordSent(3, 9, 1, 'batch.txt');
        $q = $this->lastQuery();
        self::assertStringContainsString('attempts = 0', $q['sql']);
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
        self::assertStringContainsString("r.state IN ('waiting', 'error')", $q['sql']);
        self::assertStringContainsString('r.attempts < ?', $q['sql']);
        self::assertStringContainsString("r.state = 'sent'", $q['sql']);
        self::assertSame([ReadyToBillState::MAX_ATTEMPTS], $q['binds']);
    }

    public function testSelectDueOnlyRescansSentRowsWithUnbilledBillableLines(): void
    {
        ReadyToBillRepository::selectDue();
        $sql = $this->lastQuery()['sql'];
        self::assertStringContainsString('EXISTS (SELECT 1 FROM billing b', $sql);
        self::assertStringContainsString('INNER JOIN code_types ct ON ct.ct_key = b.code_type', $sql);
        self::assertStringContainsString('b.pid = r.pid AND b.encounter = r.encounter', $sql);
        self::assertStringContainsString('b.activity = 1 AND b.billed = 0', $sql);
        self::assertStringContainsString('ct.ct_claim = 1 AND ct.ct_active = 1', $sql);
    }

    public function testMarkRejectedOnlyTouchesSentOrForwardedRows(): void
    {
        ReadyToBillRepository::markRejected(3, 9, 'Payer rejected: invalid member id');
        $q = $this->lastQuery();
        self::assertStringContainsString("state IN ('sent', 'forwarded')", $q['sql']);
        self::assertSame([ReadyToBillState::REJECTED, 'Payer rejected: invalid member id', 3, 9], $q['binds']);
    }

    public function testFindMapsAMissingRowToNull(): void
    {
        self::assertNull(ReadyToBillRepository::find(3, 9));
    }

    public function testFindReturnsTheRowWhenPresent(): void
    {
        \ClaimRevStubState::$queryResults = [['pid' => 3, 'encounter' => 9, 'state' => ReadyToBillState::WAITING]];
        $row = ReadyToBillRepository::find(3, 9);
        self::assertSame(ReadyToBillState::WAITING, $row['state'] ?? null);
        $q = $this->lastQuery();
        self::assertSame([3, 9], $q['binds']);
    }

    public function testSetStateWritesStateAndReason(): void
    {
        ReadyToBillRepository::setState(3, 9, ReadyToBillState::SKIPPED, 'no insurance');
        $q = $this->lastQuery();
        self::assertStringContainsString('SET state = ?, state_reason = ?', $q['sql']);
        self::assertSame([ReadyToBillState::SKIPPED, 'no insurance', 3, 9], $q['binds']);
    }

    public function testMarkForwardedSetsForwardedStateWithNoReason(): void
    {
        ReadyToBillRepository::markForwarded(3, 9);
        $q = $this->lastQuery();
        self::assertSame([ReadyToBillState::FORWARDED, 3, 9], $q['binds']);
    }

    public function testMarkForwardedNeverOverwritesAGeneratingRow(): void
    {
        ReadyToBillRepository::markForwarded(3, 9);
        self::assertStringContainsString("AND state <> 'generating'", $this->lastQuery()['sql']);
    }

    public function testMarkGeneratingUpdatesTheWholeBatchInOneStatement(): void
    {
        ReadyToBillRepository::markGenerating([['pid' => 3, 'encounter' => 9], ['pid' => 4, 'encounter' => 10]]);
        self::assertCount(1, \ClaimRevStubState::$queries);
        $q = $this->lastQuery();
        self::assertStringContainsString('WHERE (pid, encounter) IN ((?, ?), (?, ?))', $q['sql']);
        self::assertSame([ReadyToBillState::GENERATING, ReadyToBillState::GENERATING_REASON, 3, 9, 4, 10], $q['binds']);
    }

    public function testMarkGeneratingOnlyClaimsRowsAnotherRequestHasNotChanged(): void
    {
        // A Clear (DELETE) or a state change can land between selectDue()
        // and here; only rows still in a state the run selected are claimed.
        ReadyToBillRepository::markGenerating([['pid' => 3, 'encounter' => 9]]);
        self::assertStringEndsWith("AND state IN ('waiting', 'error', 'sent')", $this->lastQuery()['sql']);
    }

    public function testFilterGeneratingKeepsOnlyTheClaimsNowGenerating(): void
    {
        \ClaimRevStubState::$queryResults = [[['pid' => '4', 'encounter' => '10']]];
        $kept = ReadyToBillRepository::filterGenerating([
            ['pid' => 3, 'encounter' => 9, 'level' => 1],
            ['pid' => 4, 'encounter' => 10, 'level' => 2],
        ]);
        self::assertSame([['pid' => 4, 'encounter' => 10, 'level' => 2]], $kept);
        $q = $this->lastQuery();
        self::assertStringStartsWith('SELECT pid, encounter FROM mod_claimrev_ready_to_bill', $q['sql']);
        self::assertStringContainsString('WHERE state = ? AND (pid, encounter) IN ((?, ?), (?, ?))', $q['sql']);
        self::assertSame([ReadyToBillState::GENERATING, 3, 9, 4, 10], $q['binds']);
    }

    public function testFilterGeneratingWithNoClaimsRunsNoQuery(): void
    {
        self::assertSame([], ReadyToBillRepository::filterGenerating([]));
        self::assertSame([], \ClaimRevStubState::$queries);
    }

    public function testMarkGeneratingWithNoClaimsRunsNoQuery(): void
    {
        ReadyToBillRepository::markGenerating([]);
        self::assertSame([], \ClaimRevStubState::$queries);
    }

    public function testSelectDueNeverPicksUpGeneratingRows(): void
    {
        ReadyToBillRepository::selectDue();
        self::assertStringNotContainsString('generating', $this->lastQuery()['sql']);
    }

    public function testReapGeneratingReleasesInterruptedRowsAsNonRetryableErrors(): void
    {
        ReadyToBillRepository::reapGenerating();
        self::assertCount(1, \ClaimRevStubState::$queries);
        $q = $this->lastQuery();
        self::assertStringStartsWith('UPDATE mod_claimrev_ready_to_bill SET state = ?, attempts = ?, state_reason = ?', $q['sql']);
        self::assertStringContainsString('updated_at = NOW()', $q['sql']);
        self::assertStringEndsWith('WHERE state = ?', $q['sql']);
        self::assertSame(
            [
                ReadyToBillState::ERROR,
                ReadyToBillState::MAX_ATTEMPTS,
                ReadyToBillState::INTERRUPTED_REASON,
                ReadyToBillState::GENERATING,
            ],
            $q['binds']
        );
    }

    public function testInterruptedReasonTellsTheUserToCheckBeforeReFlagging(): void
    {
        self::assertStringContainsString('Billing Manager', ReadyToBillState::INTERRUPTED_REASON);
        self::assertStringContainsString('mark the encounter ready again', ReadyToBillState::INTERRUPTED_REASON);
    }
}
