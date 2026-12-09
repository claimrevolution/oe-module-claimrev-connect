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

    public function testRepointsCoreSftpServiceOnlyWhenItPointsAtTheModuleMock(): void
    {
        ClaimUploadMigration::repointCoreSftpService();
        $q = ClaimRevStubState::$queries[0];
        self::assertSame('UPDATE background_services SET require_once = ? WHERE name = ? AND require_once LIKE ?', $q['sql']);
        self::assertSame(
            ['/library/billing_sftp_service.php', 'X12_SFTP', '%/oe-module-claimrev-connect/src/SFTP_Mock_Service.php'],
            $q['binds']
        );
    }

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
        self::assertStringContainsString('INTERVAL 7 DAY', $trackerQ['sql']);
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

    public function testSeedWorksWithoutCoreTrackerTable(): void
    {
        ClaimRevStubState::$missingTables = ['x12_remote_tracker'];
        ClaimRevStubState::$queryResults = [null, 4];
        self::assertTrue(ClaimUploadMigration::seedIfNeeded());
        self::assertSame(-1, self::indexOf('FROM x12_remote_tracker t'));
        self::assertGreaterThan(-1, self::indexOf('FROM claims c'));
    }

    public function testRunRepointsThenSeeds(): void
    {
        ClaimRevStubState::$queryResults = [true, '2026-12-09 10:00:00'];
        ClaimUploadMigration::run();
        self::assertSame(0, self::indexOf('UPDATE background_services'));
        self::assertGreaterThan(0, self::indexOf('FROM mod_claimrev_automation_state'));
    }
}
