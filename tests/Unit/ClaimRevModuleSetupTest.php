<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutoBillFacts;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevModuleSetup;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use PHPUnit\Framework\TestCase;

final class ClaimRevModuleSetupTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testActivateServicesTurnsOnOnlyClaimRevServices(): void
    {
        ClaimRevModuleSetup::activateServices(['ClaimRev_Send', 'X12_SFTP', 'ClaimRev_Auto_Post', 'ClaimRev_Send']);
        self::assertCount(1, \ClaimRevStubState::$queries);
        $q = \ClaimRevStubState::$queries[0];
        self::assertSame("UPDATE background_services SET active = 1 WHERE name IN (?, ?)", $q['sql']);
        self::assertSame(['ClaimRev_Send', 'ClaimRev_Auto_Post'], $q['binds']);
    }

    public function testActivateServicesWithNothingToDoRunsNoQuery(): void
    {
        ClaimRevModuleSetup::activateServices(['X12_SFTP', 'Other']);
        self::assertSame([], \ClaimRevStubState::$queries);
    }

    public function testPartnerNameFallsBackToClaimRevWhenTheGlobalIsEmpty(): void
    {
        self::assertSame('ClaimRev', ClaimRevModuleSetup::partnerName());
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_X12_PARTNER_NAME] = '';
        self::assertSame('ClaimRev', ClaimRevModuleSetup::partnerName());
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_X12_PARTNER_NAME] = 'ClaimRev West';
        self::assertSame('ClaimRev West', ClaimRevModuleSetup::partnerName());
    }

    public function testDoesPartnerExistsAndClaimRevPartnerIdAskTheSameQuestion(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_X12_PARTNER_NAME] = '';
        \ClaimRevStubState::$queryResults = [4, 4];

        self::assertTrue(ClaimRevModuleSetup::doesPartnerExists());
        self::assertSame(4, AutoBillFacts::claimRevPartnerId());

        self::assertCount(2, \ClaimRevStubState::$queries);
        self::assertSame(\ClaimRevStubState::$queries[0]['sql'], \ClaimRevStubState::$queries[1]['sql']);
        self::assertSame(['ClaimRev'], \ClaimRevStubState::$queries[0]['binds']);
        self::assertSame(['ClaimRev'], \ClaimRevStubState::$queries[1]['binds']);
    }

    public function testNoPartnerRowMeansThePartnerDoesNotExist(): void
    {
        self::assertFalse(ClaimRevModuleSetup::doesPartnerExists());
        self::assertSame(0, ClaimRevModuleSetup::partnerId());
    }

    public function testSetDefaultsWithoutCoresRegistryUpsertsEveryServiceKeepingItsActiveFlag(): void
    {
        // The stubs have no BackgroundServiceRegistry, as on OpenEMR 7.0.2 and 8.0.0.
        ClaimRevModuleSetup::createBackGroundServices();

        $names = array_column(ClaimRevModuleSetup::backgroundServiceDefinitions(), 'name');
        self::assertSame(
            ['ClaimRev_Send', 'ClaimRev_Receive', 'ClaimRev_Elig_Send_Receive', 'ClaimRev_Notifications',
                'ClaimRev_Watchdog', 'ClaimRev_Elig_Sweep', 'ClaimRev_Auto_Bill', 'ClaimRev_Auto_Post'],
            $names
        );
        self::assertCount(count($names), \ClaimRevStubState::$queries);
        foreach (\ClaimRevStubState::$queries as $i => $q) {
            $sql = (string) preg_replace('/\s+/', ' ', $q['sql']);
            self::assertStringStartsWith(
                'INSERT INTO `background_services` (`name`, `title`, `function`, `require_once`, `execute_interval`, `sort_order`, `active`) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE',
                trim($sql)
            );
            [, $update] = explode('ON DUPLICATE KEY UPDATE', $sql);
            self::assertStringContainsString('`title` = VALUES(`title`)', $update);
            self::assertStringContainsString('`function` = VALUES(`function`)', $update);
            self::assertStringContainsString('`require_once` = VALUES(`require_once`)', $update);
            self::assertStringContainsString('`execute_interval` = VALUES(`execute_interval`)', $update);
            self::assertStringNotContainsString('`active`', $update, "an admin's on/off toggle is kept");
            self::assertSame($names[$i], $q['binds'][0]);
            self::assertCount(7, $q['binds']);
            self::assertSame(1, $q['binds'][6]);
        }
        $send = \ClaimRevStubState::$queries[0]['binds'];
        self::assertSame(
            ['ClaimRev_Send', 'Send Claims To ClaimRev', 'start_X12_Claimrev_send_files',
                '/interface/modules/custom_modules/oe-module-claimrev-connect/src/Billing_Claimrev_Service.php', 1, 100, 1],
            $send
        );
        $watchdog = \ClaimRevStubState::$queries[4]['binds'];
        self::assertSame(['ClaimRev_Watchdog', 20, 50], [$watchdog[0], $watchdog[4], $watchdog[5]]);
        // Same values as table.sql's row, so Set Defaults restores it too.
        self::assertSame(
            ['ClaimRev_Elig_Sweep', 'ClaimRev Eligibility Sweep', 'start_eligibility_sweep',
                '/interface/modules/custom_modules/oe-module-claimrev-connect/src/Eligibility_Sweep_Service.php', 1440, 100, 1],
            \ClaimRevStubState::$queries[5]['binds']
        );
    }

    public function testEveryServiceTableSqlCreatesIsDefined(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/table.sql');
        preg_match_all("/^\('(ClaimRev_\w+)', '([^']*)', \d, \d, '[^']*', (\d+), '(\w+)', '([^']+)', (\d+)\)/m", $sql, $rows, PREG_SET_ORDER);
        self::assertNotEmpty($rows);
        $defs = [];
        foreach (ClaimRevModuleSetup::backgroundServiceDefinitions() as $def) {
            $defs[$def['name']] = [$def['title'], $def['executeInterval'], $def['function'], $def['requireOnce'], $def['sortOrder']];
        }
        foreach ($rows as [, $name, $title, $interval, $function, $requireOnce, $sortOrder]) {
            self::assertArrayHasKey($name, $defs, "$name is in table.sql but Set Defaults would not restore it");
            self::assertSame([$title, (int) $interval, $function, $requireOnce, (int) $sortOrder], $defs[$name], $name);
        }
    }

    public function testThePartnerLookupIsDeterministicWhenNamesRepeat(): void
    {
        // x12_partners.name is not unique; always pick the same (lowest id) row.
        ClaimRevModuleSetup::partnerId();
        self::assertStringContainsString('ORDER BY id LIMIT 1', \ClaimRevStubState::$queries[0]['sql']);
    }

    /**
     * @param array<string, string|null> $types "table.column" => COLUMN_TYPE (null: no such column)
     * @return list<string> the column-type ALTERs (CHANGE / MODIFY) runMigrations() ran
     */
    private static function migrateWithColumnTypes(array $types): array
    {
        \ClaimRevStubState::$responder = static function (string $sql, array $binds) use ($types): mixed {
            if (str_contains($sql, 'COLUMN_TYPE')) {
                return $types[$binds[0] . '.' . $binds[1]] ?? null;
            }
            // #IfNotRow lookups: every service row exists, so no INSERTs.
            return str_contains($sql, 'SELECT 1 AS x') ? 1 : \ClaimRevStubState::PASS;
        };
        ClaimRevModuleSetup::runMigrations();
        return array_values(array_filter(
            array_column(\ClaimRevStubState::$queries, 'sql'),
            static fn (string $sql): bool => str_starts_with(ltrim($sql), 'ALTER TABLE') && preg_match('/ (CHANGE|MODIFY) /', $sql) === 1
        ));
    }

    public function testColumnTypeDirectiveRunsOnlyWhenTheColumnHasAnotherType(): void
    {
        $alters = self::migrateWithColumnTypes([
            'mod_claimrev_eligibility.response_json' => 'longtext',
            'mod_claimrev_eligibility.eligibility_json' => 'longtext',
            'mod_claimrev_eligibility.individual_json' => 'longtext',
            'mod_claimrev_eligibility.raw271' => 'longtext',
            'mod_claimrev_automation_state.value' => 'varchar(255)',
        ]);
        self::assertSame(['ALTER TABLE `mod_claimrev_automation_state` MODIFY `value` TEXT NOT NULL'], $alters);
    }

    public function testColumnTypeDirectiveSkipsAColumnOrTableThatDoesNotExist(): void
    {
        // A missing table or column can't be altered (CHANGE/MODIFY would fail the upgrade);
        // a table created by this run already has the right type from its CREATE TABLE.
        \ClaimRevStubState::$missingTables = ['mod_claimrev_automation_state'];
        $alters = self::migrateWithColumnTypes([]);
        self::assertSame([], $alters);
        $creates = array_filter(
            array_column(\ClaimRevStubState::$queries, 'sql'),
            static fn (string $sql): bool => str_contains($sql, 'CREATE TABLE `mod_claimrev_automation_state`')
        );
        self::assertCount(1, $creates, 'first install: the CREATE TABLE makes value TEXT');
        self::assertStringContainsString('`value` TEXT NOT NULL', (string) reset($creates));
    }

    public function testSetDefaultsFallbackPropagatesADatabaseError(): void
    {
        \ClaimRevStubState::$queryResults = [new \RuntimeException('Table background_services is read-only')];
        $this->expectException(\RuntimeException::class);
        ClaimRevModuleSetup::createBackGroundServices();
    }
}
