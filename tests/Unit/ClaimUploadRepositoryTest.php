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

    public function testDiscoverQueuesBilledClaimRevBatchFilesInTheWindow(): void
    {
        ClaimUploadRepository::discover(4, '2026-12-01 08:00:00');
        $q = ClaimRevStubState::$queries[0];
        self::assertStringStartsWith('INSERT IGNORE INTO mod_claimrev_uploads', $q['sql']);
        self::assertStringContainsString('SELECT DISTINCT c.process_file', $q['sql']);
        self::assertStringContainsString('FROM claims c', $q['sql']);
        self::assertStringContainsString('c.x12_partner_id = ?', $q['sql']);
        self::assertStringContainsString('c.status = 2', $q['sql']);
        self::assertStringContainsString("c.process_file <> ''", $q['sql']);
        self::assertStringContainsString(
            'c.process_time >= LEAST(NOW() - INTERVAL 90 DAY, COALESCE(CAST(? AS DATETIME), NOW()) - INTERVAL 1 DAY)',
            $q['sql']
        );
        self::assertStringContainsString("CASE WHEN c.process_time < (NOW() - INTERVAL 7 DAY) THEN ? ELSE ? END", $q['sql']);
        self::assertStringContainsString('NOT EXISTS (SELECT 1 FROM mod_claimrev_uploads u WHERE u.x12_filename = c.process_file)', $q['sql']);
        self::assertSame(
            [
                ClaimUpload::STATUS_UPLOAD_ERROR,
                ClaimUpload::STATUS_WAITING,
                ClaimUpload::MESSAGE_FOUND_LATE,
                ClaimUpload::MAX_ATTEMPTS,
                4,
                '2026-12-01 08:00:00',
            ],
            $q['binds']
        );
    }

    public function testTheSeedStillUsesAPlainThirtyDayWindow(): void
    {
        self::assertStringContainsString('c.process_time >= (NOW() - INTERVAL 30 DAY)', ClaimUploadRepository::CLAIM_FILES_WHERE);
        self::assertStringContainsString('c.status = 2', ClaimUploadRepository::CLAIM_FILES_WHERE);
    }

    public function testDiscoverThenMarksCoreWaitingTrackerRowsForQueuedFilesInProgress(): void
    {
        ClaimUploadRepository::discover(4, null);
        $q = ClaimRevStubState::$queries[1];
        self::assertStringStartsWith('UPDATE x12_remote_tracker t SET t.status = ?', $q['sql']);
        self::assertStringContainsString('t.x12_partner_id = ? AND t.status = ?', $q['sql']);
        self::assertStringContainsString('u.x12_filename = t.x12_filename AND u.status = ?', $q['sql']);
        self::assertSame(
            [ClaimUpload::STATUS_IN_PROGRESS, 4, ClaimUpload::STATUS_WAITING, ClaimUpload::STATUS_WAITING],
            $q['binds']
        );
    }

    public function testMarkingCoreTrackerRowsNeverFailsDiscovery(): void
    {
        ClaimRevStubState::$queryResults = [true, new \RuntimeException('no tracker table')];
        ClaimUploadRepository::discover(4, null);
        self::assertSame('warning', ClaimRevStubState::$logs[0]['level']);
    }

    public function testDiscoverDoesNothingWithoutAPartner(): void
    {
        ClaimUploadRepository::discover(0, null);
        self::assertSame([], ClaimRevStubState::$queries);
    }

    public function testRequeueRetryableBacksOffUploadErrorsAndAlwaysRequeuesLoginErrors(): void
    {
        ClaimUploadRepository::requeueRetryable();
        $q = self::lastQuery();
        self::assertStringContainsString('SET status = ?', $q['sql']);
        self::assertStringContainsString('WHERE attempts < ? AND (status = ? OR (status = ?', $q['sql']);
        self::assertStringContainsString(
            'TIMESTAMPDIFF(MINUTE, updated_at, NOW()) >= ? * POW(2, GREATEST(attempts, 1) - 1)',
            $q['sql']
        );
        self::assertSame(
            [ClaimUpload::STATUS_WAITING, 5, ClaimUpload::STATUS_LOGIN_ERROR, ClaimUpload::STATUS_UPLOAD_ERROR, 5],
            $q['binds']
        );
    }

    public function testResetInterruptedSendsStuckRowsBackUnlessOutOfAttempts(): void
    {
        ClaimUploadRepository::resetInterrupted();
        $q = self::lastQuery();
        self::assertStringContainsString('SET status = CASE WHEN attempts >= ? THEN ? ELSE ? END', $q['sql']);
        self::assertStringContainsString('WHERE status = ? AND updated_at < (NOW() - INTERVAL 15 MINUTE)', $q['sql']);
        self::assertSame(
            [
                5,
                ClaimUpload::STATUS_UPLOAD_ERROR,
                ClaimUpload::STATUS_WAITING,
                'Previous upload attempt was interrupted',
                ClaimUpload::STATUS_IN_PROGRESS,
            ],
            $q['binds']
        );
    }

    public function testResetInterruptedMirrorsTheOutOfAttemptsTransitionToCoreTracker(): void
    {
        ClaimRevStubState::$queryResults = [
            [['x12_filename' => 'stuck.txt']], // SELECT of out-of-attempts stuck rows
            true, // the bulk UPDATE
            true, // mirrorToCoreTracker's UPDATE
        ];

        ClaimUploadRepository::resetInterrupted(4);

        $select = ClaimRevStubState::$queries[0];
        self::assertStringStartsWith('SELECT x12_filename FROM mod_claimrev_uploads WHERE status = ?', $select['sql']);
        self::assertStringContainsString('AND attempts >= ?', $select['sql']);
        self::assertSame([ClaimUpload::STATUS_IN_PROGRESS, ClaimUpload::MAX_ATTEMPTS], $select['binds']);

        $mirror = ClaimRevStubState::$queries[array_key_last(ClaimRevStubState::$queries)];
        self::assertStringStartsWith('UPDATE x12_remote_tracker SET status = ?, messages = ?', $mirror['sql']);
        self::assertSame(
            [ClaimUpload::STATUS_UPLOAD_ERROR, ClaimUpload::MESSAGE_INTERRUPTED, 'stuck.txt', 4],
            $mirror['binds']
        );
    }

    public function testResetInterruptedSkipsTheSelectWithoutAPartner(): void
    {
        ClaimUploadRepository::resetInterrupted();
        self::assertCount(1, ClaimRevStubState::$queries, 'no SELECT and no mirror attempted without a partner');
    }

    public function testFetchWaitingReadsOldestFirstAtMostTwentyFiveWithAgeFromTheDatabaseClock(): void
    {
        ClaimRevStubState::$queryResults = [[['id' => 1, 'x12_filename' => 'a.txt', 'attempts' => 0, 'age_minutes' => 3]]];
        $rows = ClaimUploadRepository::fetchWaiting();
        self::assertSame('a.txt', $rows[0]['x12_filename']);
        $q = self::lastQuery();
        self::assertStringContainsString('attempt_sha256, attempt_bytes', $q['sql']);
        self::assertStringContainsString('TIMESTAMPDIFF(MINUTE, first_seen_at, NOW()) AS age_minutes', $q['sql']);
        self::assertStringEndsWith('ORDER BY first_seen_at, id LIMIT 25', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_WAITING], $q['binds']);
    }

    public function testClaimTakesOnlyAWaitingRowAndCountsAnAttempt(): void
    {
        ClaimRevStubState::$queryResults = [true, ['status' => ClaimUpload::STATUS_IN_PROGRESS, 'claim_token' => 'tok']];
        self::assertTrue(ClaimUploadRepository::claim(9, 'tok', 120, str_repeat('a', 64)));
        $update = ClaimRevStubState::$queries[0];
        self::assertStringContainsString('attempts = attempts + 1', $update['sql']);
        self::assertStringContainsString('attempt_bytes = ?, attempt_sha256 = ?', $update['sql']);
        self::assertStringEndsWith('WHERE id = ? AND status = ?', $update['sql']);
        self::assertSame(
            [ClaimUpload::STATUS_IN_PROGRESS, 'tok', 120, str_repeat('a', 64), 9, ClaimUpload::STATUS_WAITING],
            $update['binds']
        );
        self::assertSame('SELECT status, claim_token FROM mod_claimrev_uploads WHERE id = ?', ClaimRevStubState::$queries[1]['sql']);
        self::assertSame([9], ClaimRevStubState::$queries[1]['binds']);
    }

    public function testClaimFailsWhenAnotherRunHoldsTheRowOrItIsGone(): void
    {
        ClaimRevStubState::$queryResults = [
            true, ['status' => ClaimUpload::STATUS_IN_PROGRESS, 'claim_token' => 'other'],
            true, ['status' => ClaimUpload::STATUS_SUCCESS, 'claim_token' => 'tok'],
            true, false,
        ];
        self::assertFalse(ClaimUploadRepository::claim(9, 'tok', 1, 'x'), 'another run holds it');
        self::assertFalse(ClaimUploadRepository::claim(9, 'tok', 1, 'x'), 'no longer in progress');
        self::assertFalse(ClaimUploadRepository::claim(9, 'tok', 1, 'x'), 'row is gone');
    }

    public function testMarkSuccessStampsUploadedAtSizeHashAndMtime(): void
    {
        ClaimUploadRepository::markSuccess(9, 120, str_repeat('a', 64), 1765296000);
        $q = self::lastQuery();
        self::assertStringContainsString('uploaded_at = NOW()', $q['sql']);
        self::assertStringContainsString('uploaded_mtime = ?', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_SUCCESS, 120, str_repeat('a', 64), 1765296000, 9], $q['binds']);
    }

    public function testMarkSuccessAcceptsANullMtime(): void
    {
        ClaimUploadRepository::markSuccess(9, 120, str_repeat('a', 64), null);
        $q = self::lastQuery();
        self::assertSame([ClaimUpload::STATUS_SUCCESS, 120, str_repeat('a', 64), null, 9], $q['binds']);
    }

    public function testFetchRecentlyUploadedReadsHashedSuccessesFromTheChangedCheckWindow(): void
    {
        ClaimUploadRepository::fetchRecentlyUploaded();
        $q = self::lastQuery();
        self::assertStringContainsString('uploaded_sha256 IS NOT NULL', $q['sql']);
        self::assertStringContainsString('uploaded_mtime', $q['sql']);
        self::assertStringContainsString('uploaded_at >= (NOW() - INTERVAL 2 HOUR)', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_SUCCESS], $q['binds']);
    }

    public function testMarkChangedAfterUploadOnlyMovesASuccess(): void
    {
        ClaimUploadRepository::markChangedAfterUpload(9, 'changed');
        $q = self::lastQuery();
        self::assertStringEndsWith('WHERE id = ? AND status = ?', $q['sql']);
        self::assertSame([ClaimUpload::STATUS_CHANGED_AFTER_UPLOAD, 'changed', 9, ClaimUpload::STATUS_SUCCESS], $q['binds']);
    }

    public function testResetForRetryClearsAttemptsOnlyFromAnErrorStatus(): void
    {
        ClaimUploadRepository::resetForRetry(12);
        $q = self::lastQuery();
        self::assertStringContainsString('attempts = 0', $q['sql']);
        self::assertStringEndsWith('WHERE id = ? AND status IN (?, ?, ?, ?)', $q['sql']);
        self::assertSame([
            ClaimUpload::STATUS_WAITING,
            12,
            ClaimUpload::STATUS_UPLOAD_ERROR,
            ClaimUpload::STATUS_LOGIN_ERROR,
            ClaimUpload::STATUS_CLAIM_FILE_ERROR,
            ClaimUpload::STATUS_CHANGED_AFTER_UPLOAD,
        ], $q['binds']);
    }

    public function testFindReturnsNullForAMissingRow(): void
    {
        ClaimRevStubState::$queryResults = [false];
        self::assertNull(ClaimUploadRepository::find(3));
        self::assertSame([3], self::lastQuery()['binds']);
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
