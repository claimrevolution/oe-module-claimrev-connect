<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use OpenEMR\Modules\ClaimRevConnector\ClaimUploadMigration;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\SetupChecklist;
use OpenEMR\Modules\ClaimRevConnector\SetupChecklistFacts;
use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyStore;
use PHPUnit\Framework\TestCase;

final class SetupChecklistFactsTest extends TestCase
{
    private const FACT_KEYS = [
        'environment', 'activeHasKey', 'keyEnvironments', 'hasClientCredentials', 'connectionTest', 'networkCheck',
        'partnerExists', 'partnerSftp', 'payers', 'repointBlocked', 'autoSend', 'autoBill', 'autoPost',
        'services', 'sendLastRun', 'cronLine', 'runUrlEnabled', 'runUrlLastCall',
        'missingTables', 'missingColumns', 'staleColumns', 'automationUserId', 'automationUser',
        'uploadErrors', 'uploadsWaitingStuck',
    ];

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        ZitadelKeyStore::resetMemo();
    }

    protected function tearDown(): void
    {
        ZitadelKeyStore::resetMemo();
    }

    /** @param array<string, mixed> $globals */
    private static function config(array $globals = []): GlobalConfig
    {
        \ClaimRevStubState::$globals = $globals + \ClaimRevStubState::$globals;
        return new GlobalConfig(\ClaimRevStubState::$globals);
    }

    /**
     * Answers each gather() query by what it is. $throwOn lists SQL
     * fragments whose query throws, to prove the other facts survive.
     *
     * @param list<string> $throwOn
     */
    private static function respond(array $throwOn = []): void
    {
        \ClaimRevStubState::$responder = static function (string $sql, array $binds) use ($throwOn): mixed {
            foreach ($throwOn as $fragment) {
                if (str_contains($sql, $fragment)) {
                    throw new \RuntimeException("boom: $fragment");
                }
            }
            if (str_contains($sql, 'mod_claimrev_automation_state')) {
                return match ($binds[0] ?? null) {
                    AutomationState::ZITADEL_KEYS_MIGRATED => 'P',
                    AutomationState::UPLOADS_REPOINT_BLOCKED => 'blocked: has SFTP host',
                    AutomationState::SETUP_LAST_CONNECTION_TEST => '{"ok":true,"environment":"P","at":"2026-12-09 10:00:00","message":""}',
                    AutomationState::SETUP_LAST_NETWORK_CHECK => '{"scope":"P","at":"2026-12-09 11:00:00","results":[{"host":"api.claimrev.com","port":443,"purpose":"api","environments":["P"],"url":"https://api.claimrev.com/","status":"blocked","ips":["20.1.1.1"],"httpStatus":null,"errno":7,"error":"Connection refused"}],"proxy":[]}',
                    default => null,
                };
            }
            if (str_contains($sql, 'SELECT zitadel_key_id FROM `mod_claimrev_auth_keys`')) {
                return $binds[0] === 'P' ? 'kid-p' : null;
            }
            if (str_contains($sql, 'SELECT environment, zitadel_key_id')) {
                return [
                    ['environment' => 'P', 'zitadel_key_id' => 'kid-p', 'zitadel_user_id' => 'u', 'zitadel_key_expires' => '', 'updated_at' => ''],
                    ['environment' => 'S', 'zitadel_key_id' => 'kid-s', 'zitadel_user_id' => 'u', 'zitadel_key_expires' => '', 'updated_at' => ''],
                ];
            }
            if (str_contains($sql, 'SELECT id FROM x12_partners')) {
                return 4;
            }
            if (str_contains($sql, 'x12_sftp_host, x12_sftp_login')) {
                return ['x12_sftp_host' => 'sftp.example.com', 'x12_sftp_login' => ''];
            }
            if (str_contains($sql, 'FROM insurance_companies')) {
                return ['total' => '5', 'routed' => '2'];
            }
            if (str_contains($sql, 'AS last_start')) {
                return ['last_start' => '2026-12-10 09:58:00', 'minutes_ago' => '2'];
            }
            if (str_contains($sql, 'FROM background_services')) {
                return [
                    ['name' => 'ClaimRev_Send', 'active' => '1'],
                    ['name' => 'ClaimRev_Receive', 'active' => '0'],
                    ['name' => 'X12_SFTP', 'active' => '1'],
                ];
            }
            if (str_contains($sql, 'COLUMN_TYPE')) {
                return 'text';
            }
            if (str_contains($sql, 'information_schema.columns')) {
                return [['column_name' => 'claim_token'], ['column_name' => 'UPLOADED_BYTES']];
            }
            if (str_contains($sql, 'FROM users u')) {
                return ['id' => 7, 'username' => 'claimrev-auto', 'authorized' => 0, 'group_name' => 'Default'];
            }
            if (str_contains($sql, 'GROUP BY status')) {
                return [['status' => 'upload-error', 'n' => '2']];
            }
            if (str_contains($sql, 'COALESCE(updated_at, first_seen_at)')) {
                return '3';
            }
            return \ClaimRevStubState::PASS;
        };
    }

    public function testGathersEveryFact(): void
    {
        self::respond();
        \ClaimRevStubState::$missingTables = ['mod_claimrev_eligibility_npi'];
        $facts = SetupChecklistFacts::gather(self::config([
            GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'P',
            GlobalConfig::CONFIG_X12_PARTNER_NAME => 'ClaimRev',
            GlobalConfig::CONFIG_OPTION_CLIENTID => 'id',
            GlobalConfig::CONFIG_OPTION_CLIENTSECRET => 'secret',
            GlobalConfig::CONFIG_AUTO_SEND_CLAIM_FILES => '1',
            GlobalConfig::CONFIG_ENABLE_AUTO_BILL => '1',
            GlobalConfig::CONFIG_AUTOMATION_USER => '7',
        ]));

        self::assertSame(self::FACT_KEYS, array_keys($facts));
        self::assertSame(['at' => '2026-12-10 09:58:00', 'minutesAgo' => 2, 'never' => false], $facts['sendLastRun']);
        self::assertStringContainsString('* * * * * php ', $facts['cronLine']);
        self::assertFalse($facts['runUrlEnabled']);
        self::assertSame('P', $facts['environment']);
        self::assertTrue($facts['activeHasKey']);
        self::assertSame(['P', 'S'], $facts['keyEnvironments']);
        self::assertTrue($facts['hasClientCredentials']);
        self::assertSame(['ok' => true, 'environment' => 'P', 'at' => '2026-12-09 10:00:00', 'message' => '', 'network' => ''], $facts['connectionTest']);
        self::assertSame('P', $facts['networkCheck']['scope']);
        self::assertSame('blocked', $facts['networkCheck']['results'][0]['status']);
        self::assertTrue($facts['partnerExists']);
        self::assertSame(['host' => 'sftp.example.com', 'login' => ''], $facts['partnerSftp']);
        self::assertSame(['routed' => 2, 'total' => 5], $facts['payers']);
        self::assertSame('blocked: has SFTP host', $facts['repointBlocked']);
        self::assertTrue($facts['autoSend']);
        self::assertTrue($facts['autoBill']);
        self::assertFalse($facts['autoPost']);
        self::assertSame(['ClaimRev_Send' => true, 'ClaimRev_Receive' => false, 'X12_SFTP' => true], $facts['services']);
        self::assertSame(['mod_claimrev_eligibility_npi'], $facts['missingTables']);
        self::assertSame(
            array_values(array_diff(array_keys(ClaimUploadMigration::ADDED_COLUMNS), ['claim_token', 'uploaded_bytes'])),
            $facts['missingColumns']
        );
        self::assertSame(7, $facts['automationUserId']);
        self::assertSame('claimrev-auto', $facts['automationUser']);
        self::assertSame(['upload-error' => 2], $facts['uploadErrors']);
        self::assertSame(3, $facts['uploadsWaitingStuck']);
    }

    public function testPartnerQueriesAreBoundToThePartnerId(): void
    {
        self::respond();
        SetupChecklistFacts::gather(self::config());
        $binds = [];
        foreach (\ClaimRevStubState::$queries as $q) {
            if (str_contains($q['sql'], 'x12_sftp_host') || str_contains($q['sql'], 'insurance_companies')) {
                $binds[] = $q['binds'];
            }
        }
        self::assertSame([[4], [4]], $binds);
        $lookups = array_values(array_filter(
            \ClaimRevStubState::$queries,
            static fn (array $q): bool => str_contains($q['sql'], 'FROM x12_partners WHERE name')
        ));
        self::assertCount(1, $lookups, 'the partner is looked up once, by one rule');
        self::assertSame(['ClaimRev'], $lookups[0]['binds'], 'empty X12 Partner Name falls back to ClaimRev');
    }

    public function testUploadStatusQueryAsksForEveryProblemStatus(): void
    {
        self::respond();
        SetupChecklistFacts::gather(self::config());
        $found = array_values(array_filter(\ClaimRevStubState::$queries, static fn (array $q): bool => str_contains($q['sql'], 'GROUP BY status')));
        self::assertCount(1, $found);
        self::assertSame(SetupChecklist::UPLOAD_PROBLEM_STATUSES, $found[0]['binds']);
    }

    public function testOneFailingQueryOnlyLosesItsOwnFact(): void
    {
        self::respond(['FROM insurance_companies', 'GROUP BY status']);
        $facts = SetupChecklistFacts::gather(self::config());

        self::assertArrayNotHasKey('payers', $facts);
        self::assertArrayNotHasKey('uploadErrors', $facts);
        self::assertSame(
            array_values(array_diff(self::FACT_KEYS, ['payers', 'uploadErrors'])),
            array_keys($facts)
        );
        $warnings = array_values(array_filter(\ClaimRevStubState::$logs, static fn (array $l): bool => $l['level'] === 'warning'));
        self::assertCount(2, $warnings);
        self::assertStringContainsString('payers', $warnings[0]['message']);
        self::assertStringContainsString('uploadErrors', $warnings[1]['message']);

        $items = SetupChecklist::evaluate($facts, SetupChecklist::links(''));
        $byKey = array_column($items, 'status', 'key');
        self::assertSame(SetupChecklist::UNKNOWN, $byKey['payers']);
        self::assertSame(SetupChecklist::UNKNOWN, $byKey['uploads']);
        self::assertSame(SetupChecklist::FAIL, $byKey['partnerSftp'], 'other checks still evaluate (repoint blocked)');
    }

    public function testPartnerIdFailureLosesOnlyThePartnerDependentFacts(): void
    {
        self::respond(['SELECT id FROM x12_partners']);
        $facts = SetupChecklistFacts::gather(self::config());
        self::assertArrayNotHasKey('partnerExists', $facts, 'one partner lookup: no second opinion');
        self::assertArrayNotHasKey('partnerSftp', $facts);
        self::assertArrayNotHasKey('payers', $facts);
        self::assertArrayHasKey('repointBlocked', $facts);
    }

    public function testAVarcharStateColumnIsStale(): void
    {
        self::respond();
        $inner = \ClaimRevStubState::$responder;
        \ClaimRevStubState::$responder = static fn (string $sql, array $binds): mixed => str_contains($sql, 'COLUMN_TYPE')
            ? 'varchar(255)'
            : $inner($sql, $binds);
        $facts = SetupChecklistFacts::gather(self::config());
        self::assertSame(['mod_claimrev_automation_state.value (varchar(255), needs TEXT)'], $facts['staleColumns']);
    }

    public function testAMissingStateTableHasNoStaleColumns(): void
    {
        self::respond();
        \ClaimRevStubState::$missingTables = ['mod_claimrev_automation_state'];
        $facts = SetupChecklistFacts::gather(self::config());
        self::assertSame([], $facts['staleColumns'], 'missingTables reports it');
    }

    public function testNoPartnerMeansNoSftpRowAndNothingRouted(): void
    {
        self::respond();
        $inner = \ClaimRevStubState::$responder;
        \ClaimRevStubState::$responder = static function (string $sql, array $binds) use ($inner): mixed {
            if (str_contains($sql, 'SELECT id FROM x12_partners')) {
                return null;
            }
            return $inner($sql, $binds);
        };
        $facts = SetupChecklistFacts::gather(self::config());
        self::assertFalse($facts['partnerExists']);
        self::assertNull($facts['partnerSftp']);
        self::assertSame(['routed' => 0, 'total' => 5], $facts['payers']);
        foreach (\ClaimRevStubState::$queries as $q) {
            self::assertStringNotContainsString('x12_sftp_host', $q['sql']);
        }
    }

    public function testMissingUploadsTableReportsNoMissingColumnsAndAsksNothingOfIt(): void
    {
        self::respond();
        \ClaimRevStubState::$missingTables = ['mod_claimrev_uploads'];
        $facts = SetupChecklistFacts::gather(self::config());
        self::assertContains('mod_claimrev_uploads', $facts['missingTables']);
        self::assertSame([], $facts['missingColumns']);
        foreach (\ClaimRevStubState::$queries as $q) {
            if (str_contains($q['sql'], 'information_schema')) {
                self::assertNotContains('mod_claimrev_uploads', $q['binds']);
            }
        }
    }

    public function testUnreadableTableSqlLosesOnlyMissingTables(): void
    {
        self::respond();
        $facts = SetupChecklistFacts::gather(self::config(), __DIR__ . '/does-not-exist.sql');
        self::assertArrayNotHasKey('missingTables', $facts);
        self::assertArrayHasKey('missingColumns', $facts);
    }

    public function testAutomationUserIsNullWhenNotResolvable(): void
    {
        $facts = SetupChecklistFacts::gather(self::config([GlobalConfig::CONFIG_AUTOMATION_USER => '9']));
        self::assertSame(9, $facts['automationUserId']);
        self::assertNull($facts['automationUser']);
    }

    public function testSiteIdComesFromTheSiteDirectory(): void
    {
        self::assertSame('default', SetupChecklistFacts::siteId('/var/www/openemr/sites/default'));
        self::assertSame('clinic2', SetupChecklistFacts::siteId('/var/www/openemr/sites/clinic2/'));
        self::assertSame('clinic2', SetupChecklistFacts::siteId('C:\xampp\openemr\sites\clinic2'));
        self::assertSame('default', SetupChecklistFacts::siteId(''));
    }

    public function testGatherNeverWrites(): void
    {
        self::respond();
        SetupChecklistFacts::gather(self::config());
        foreach (\ClaimRevStubState::$queries as $q) {
            self::assertDoesNotMatchRegularExpression('/^\s*(INSERT|UPDATE|DELETE|ALTER|CREATE)\b/i', $q['sql'], $q['sql']);
        }
    }
}
