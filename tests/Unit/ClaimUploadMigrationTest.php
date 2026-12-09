<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use ClaimRevStubState;
use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use OpenEMR\Modules\ClaimRevConnector\ClaimUpload;
use OpenEMR\Modules\ClaimRevConnector\ClaimUploadMigration;
use PHPUnit\Framework\TestCase;

final class ClaimUploadMigrationTest extends TestCase
{
    private const MOCK = '/interface/modules/custom_modules/oe-module-claimrev-connect/src/SFTP_Mock_Service.php';

    protected function setUp(): void
    {
        ClaimRevStubState::reset();
    }

    /** @return list<string> */
    private static function sqlLog(): array
    {
        return array_column(ClaimRevStubState::$queries, 'sql');
    }

    private static function indexOf(string $needle): int
    {
        foreach (self::sqlLog() as $i => $sql) {
            if (str_contains($sql, $needle)) {
                return $i;
            }
        }
        return -1;
    }

    /**
     * Answers the repoint's reads: whether X12_SFTP is on the mock, the
     * partner id, and the partner's SFTP fields.
     *
     * @param array<string, string> $partner
     */
    private static function repointFacts(bool $onMock, int $partnerId, array $partner): void
    {
        ClaimRevStubState::$responder = static function (string $sql, array $binds) use ($onMock, $partnerId, $partner): mixed {
            if (str_starts_with($sql, 'SELECT require_once FROM background_services')) {
                return $onMock ? self::MOCK : null;
            }
            if (str_starts_with($sql, 'SELECT id FROM x12_partners')) {
                return $partnerId;
            }
            if (str_starts_with($sql, 'SELECT x12_sftp_host, x12_sftp_login FROM x12_partners')) {
                return $partner;
            }
            return ClaimRevStubState::PASS;
        };
    }

    /** @return array<int|string, mixed>|null Binds of the automation-state write for $name. */
    private static function stateWrite(string $name): ?array
    {
        foreach (ClaimRevStubState::$queries as $q) {
            if (str_starts_with($q['sql'], 'INSERT INTO mod_claimrev_automation_state') && $q['binds'][0] === $name) {
                return $q['binds'];
            }
        }
        return null;
    }

    // --- repoint -------------------------------------------------------------

    public function testRepointsWhenThePartnerHasNoSftpCredentialsAfterParkingCoreWaitingRows(): void
    {
        self::repointFacts(true, 4, ['x12_sftp_host' => '', 'x12_sftp_login' => ' ']);

        ClaimUploadMigration::repointCoreSftpService();

        $park = self::indexOf('UPDATE x12_remote_tracker SET status = ?');
        $repoint = self::indexOf('UPDATE background_services SET require_once = ?');
        self::assertGreaterThan(-1, $park);
        self::assertGreaterThan($park, $repoint, "core's waiting rows are parked before core's service is restored");
        self::assertSame(
            [ClaimUpload::STATUS_IN_PROGRESS, 4, ClaimUpload::STATUS_WAITING],
            ClaimRevStubState::$queries[$park]['binds']
        );
        $q = ClaimRevStubState::$queries[$repoint];
        self::assertSame('UPDATE background_services SET require_once = ? WHERE name = ? AND require_once LIKE ?', $q['sql']);
        self::assertSame(
            ['/library/billing_sftp_service.php', 'X12_SFTP', '%/oe-module-claimrev-connect/src/SFTP_Mock_Service.php'],
            $q['binds']
        );
        self::assertSame([AutomationState::UPLOADS_REPOINT_BLOCKED, ''], self::stateWrite(AutomationState::UPLOADS_REPOINT_BLOCKED));
    }

    public function testPartnerSftpCredentialsLeaveTheMockInPlaceAndRecordWhy(): void
    {
        self::repointFacts(true, 4, ['x12_sftp_host' => 'sftp.claimrev.com', 'x12_sftp_login' => '']);

        ClaimUploadMigration::repointCoreSftpService();

        self::assertSame(-1, self::indexOf('UPDATE background_services'));
        self::assertSame(-1, self::indexOf('UPDATE x12_remote_tracker'));
        self::assertSame('warning', ClaimRevStubState::$logs[0]['level']);
        self::assertSame(
            [AutomationState::UPLOADS_REPOINT_BLOCKED, ClaimUploadMigration::REPOINT_BLOCKED_CREDENTIALS],
            self::stateWrite(AutomationState::UPLOADS_REPOINT_BLOCKED)
        );
    }

    public function testALoginAloneAlsoBlocksTheRepoint(): void
    {
        self::repointFacts(true, 4, ['x12_sftp_host' => '', 'x12_sftp_login' => 'claimrev']);
        ClaimUploadMigration::repointCoreSftpService();
        self::assertSame(-1, self::indexOf('UPDATE background_services'));
    }

    public function testAMissingPartnerLeavesTheMockInPlace(): void
    {
        self::repointFacts(true, 0, []);

        ClaimUploadMigration::repointCoreSftpService();

        self::assertSame(-1, self::indexOf('UPDATE background_services'));
        self::assertSame(
            [AutomationState::UPLOADS_REPOINT_BLOCKED, ClaimUploadMigration::REPOINT_BLOCKED_NO_PARTNER],
            self::stateWrite(AutomationState::UPLOADS_REPOINT_BLOCKED)
        );
    }

    public function testNothingHappensWhenCoreIsNotOnTheMock(): void
    {
        self::repointFacts(false, 4, []);
        ClaimUploadMigration::repointCoreSftpService();
        self::assertCount(1, ClaimRevStubState::$queries);
    }

    public function testRestoreRepointsUnconditionallyForModuleRemoval(): void
    {
        ClaimUploadMigration::restoreCoreSftpService();
        self::assertCount(1, ClaimRevStubState::$queries);
        self::assertSame(
            'UPDATE background_services SET require_once = ? WHERE name = ? AND require_once LIKE ?',
            ClaimRevStubState::$queries[0]['sql']
        );
    }

    // --- columns ---------------------------------------------------------------

    public function testEnsureColumnsAddsOnlyTheMissingOnes(): void
    {
        ClaimRevStubState::$queryResults = [[['column_name' => 'id'], ['column_name' => 'CLAIM_TOKEN']]];

        ClaimUploadMigration::ensureColumns();

        self::assertStringContainsString('information_schema.columns', ClaimRevStubState::$queries[0]['sql']);
        self::assertSame(['mod_claimrev_uploads'], ClaimRevStubState::$queries[0]['binds']);
        $alters = array_values(array_filter(self::sqlLog(), static fn (string $s): bool => str_starts_with($s, 'ALTER TABLE')));
        self::assertSame([
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `uploaded_bytes` BIGINT DEFAULT NULL',
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `uploaded_sha256` CHAR(64) DEFAULT NULL',
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `uploaded_mtime` INT(11) DEFAULT NULL',
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `attempt_bytes` BIGINT DEFAULT NULL',
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `attempt_sha256` CHAR(64) DEFAULT NULL',
        ], $alters);
    }

    public function testEnsureColumnsSwallowsADuplicateColumnRaceAndRechecksBeforeTheNextColumn(): void
    {
        // Two workers both see every column missing and both ALTER; this
        // worker loses the race for claim_token (MySQL error 1060) after the
        // other worker has already added it and uploaded_bytes too.
        ClaimRevStubState::$queryResults = [
            [['column_name' => 'id']],
            new \RuntimeException("Failed to execute statement. Error: 1060: Duplicate column name 'claim_token'"),
            [['column_name' => 'claim_token'], ['column_name' => 'uploaded_bytes']],
            true,
            true,
            true,
            true,
        ];

        ClaimUploadMigration::ensureColumns();

        $alters = array_values(array_filter(self::sqlLog(), static fn (string $s): bool => str_starts_with($s, 'ALTER TABLE')));
        self::assertSame([
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `claim_token` VARCHAR(32) DEFAULT NULL',
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `uploaded_sha256` CHAR(64) DEFAULT NULL',
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `uploaded_mtime` INT(11) DEFAULT NULL',
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `attempt_bytes` BIGINT DEFAULT NULL',
            'ALTER TABLE `mod_claimrev_uploads` ADD COLUMN `attempt_sha256` CHAR(64) DEFAULT NULL',
        ], $alters, 'uploaded_bytes is not retried after the recheck shows the other worker already added it');
    }

    public function testEnsureColumnsRethrowsAGenuineAlterFailure(): void
    {
        ClaimRevStubState::$queryResults = [
            [['column_name' => 'id']],
            new \RuntimeException('Lock wait timeout exceeded'),
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Lock wait timeout exceeded');
        ClaimUploadMigration::ensureColumns();
    }

    public function testPrepareAddsColumnsToAnExistingTable(): void
    {
        ClaimRevStubState::$queryResults = [[], true, true, true, true, true, true, '2026-12-09 10:00:00'];
        self::assertTrue(ClaimUploadMigration::prepare());
        self::assertGreaterThan(-1, self::indexOf('ADD COLUMN `claim_token`'));
    }

    // --- seed --------------------------------------------------------------------

    public function testSeedIsSkippedOnceDone(): void
    {
        ClaimRevStubState::$queryResults = ['2026-12-09 10:00:00'];
        self::assertTrue(ClaimUploadMigration::seedIfNeeded());
        self::assertCount(1, ClaimRevStubState::$queries);
        self::assertSame([AutomationState::UPLOADS_SEEDED], ClaimRevStubState::$queries[0]['binds']);
    }

    public function testSeedWaitsForTheClaimRevPartner(): void
    {
        ClaimRevStubState::$queryResults = [null, 0];
        self::assertFalse(ClaimUploadMigration::seedIfNeeded());
        self::assertSame(-1, self::indexOf('INSERT'), 'nothing is seeded and the flag is not set');
    }

    public function testSeedCopiesTrackerRowsThenParksUntrackedFilesThenSetsTheFlag(): void
    {
        ClaimRevStubState::$queryResults = [null, 4];
        self::assertTrue(ClaimUploadMigration::seedIfNeeded());

        $tracker = self::indexOf('FROM x12_remote_tracker t');
        $claims = self::indexOf('FROM claims c');
        $flag = self::indexOf('INSERT INTO mod_claimrev_automation_state');
        self::assertGreaterThan(-1, $tracker);
        self::assertGreaterThan($tracker, $claims, 'tracker rows win over the untracked-file rows');
        self::assertGreaterThan($claims, $flag, 'the flag is set last');

        $trackerQ = ClaimRevStubState::$queries[$tracker];
        self::assertStringStartsWith('INSERT IGNORE INTO mod_claimrev_uploads', $trackerQ['sql']);
        self::assertStringContainsString('t.x12_partner_id = ?', $trackerQ['sql']);
        self::assertStringContainsString("ORDER BY CASE WHEN t.status = 'success' THEN 0 ELSE 1 END, t.id DESC", $trackerQ['sql']);
        self::assertSame(4, $trackerQ['binds'][array_key_last($trackerQ['binds'])]);
        self::assertContains(ClaimUpload::STATUS_SUCCESS, $trackerQ['binds']);
        self::assertContains(ClaimUpload::MAX_ATTEMPTS, $trackerQ['binds']);

        $claimsQ = ClaimRevStubState::$queries[$claims];
        self::assertStringStartsWith('INSERT IGNORE INTO mod_claimrev_uploads', $claimsQ['sql']);
        self::assertStringContainsString('c.process_time >= (NOW() - INTERVAL 30 DAY)', $claimsQ['sql']);
        self::assertSame(ClaimUpload::STATUS_UPLOAD_ERROR, $claimsQ['binds'][0]);
        self::assertSame(ClaimUpload::MAX_ATTEMPTS, $claimsQ['binds'][2]);
        self::assertSame(4, $claimsQ['binds'][array_key_last($claimsQ['binds'])]);

        self::assertSame(AutomationState::UPLOADS_SEEDED, ClaimRevStubState::$queries[$flag]['binds'][0]);
    }

    public function testSeedSendsOnlyUnsentTrackerRowsFromTheLastSevenDaysWaitingIncluded(): void
    {
        ClaimRevStubState::$queryResults = [null, 4];
        ClaimUploadMigration::seedIfNeeded();
        $q = ClaimRevStubState::$queries[self::indexOf('FROM x12_remote_tracker t')];

        // The 7-day bound alone decides resend: an old waiting row is parked too.
        self::assertStringContainsString(
            "CASE WHEN t.status = 'success' THEN ? WHEN (t.created_at >= (NOW() - INTERVAL 7 DAY)) THEN ? ELSE ? END",
            $q['sql']
        );
        self::assertStringContainsString("WHEN t.status IN ('waiting', 'in-progress') THEN ?", $q['sql']);
        self::assertSame(
            [ClaimUpload::STATUS_SUCCESS, ClaimUpload::STATUS_WAITING, ClaimUpload::STATUS_UPLOAD_ERROR],
            array_slice($q['binds'], 0, 3)
        );
        self::assertSame('Queued before the 2.3.0 upgrade and older than 7 days — retry if it was never sent', $q['binds'][3]);
    }

    public function testSeedWorksWithoutCoreTrackerTable(): void
    {
        ClaimRevStubState::$missingTables = ['x12_remote_tracker'];
        ClaimRevStubState::$queryResults = [null, 4];
        self::assertTrue(ClaimUploadMigration::seedIfNeeded());
        self::assertSame(-1, self::indexOf('FROM x12_remote_tracker t'));
        self::assertGreaterThan(-1, self::indexOf('FROM claims c'));
    }

    public function testRunAddsColumnsThenRepointsThenSeeds(): void
    {
        self::repointFacts(false, 4, []);
        ClaimRevStubState::$queryResults = [[], true, true, true, true, true, true, '2026-12-09 10:00:00'];
        ClaimUploadMigration::run();
        $columns = self::indexOf('information_schema.columns');
        $repoint = self::indexOf('SELECT require_once FROM background_services');
        $seed = self::indexOf('FROM mod_claimrev_automation_state');
        self::assertSame(0, $columns);
        self::assertGreaterThan($columns, $repoint);
        self::assertGreaterThan($repoint, $seed);
    }
}
