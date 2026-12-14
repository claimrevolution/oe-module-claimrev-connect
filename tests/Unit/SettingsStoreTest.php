<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\SettingsStore;
use PHPUnit\Framework\TestCase;

final class SettingsStoreTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testCurrentUsesTheSavedValueElseTheDefault(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTO_BILL_INTERVAL] = '5';
        $current = SettingsStore::current();
        self::assertSame('5', $current[GlobalConfig::CONFIG_AUTO_BILL_INTERVAL]);
        self::assertSame('Paid,PartiallyPaid,PatientResponsibility,Capitation', $current[GlobalConfig::CONFIG_AUTO_POST_CLASSIFICATIONS]);
        self::assertSame('1', $current[GlobalConfig::CONFIG_ENABLE_MENU]);
    }

    /** A number saved empty already means its default, so the field shows that instead of failing on save. */
    public function testAnEmptySavedNumberShowsItsDefault(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_ENABLE_RESULTS_ELIGIBILITY] = '';
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_SERVICE_TYPE_CODES] = '';
        $current = SettingsStore::current();
        self::assertSame('30', $current[GlobalConfig::CONFIG_ENABLE_RESULTS_ELIGIBILITY]);
        self::assertSame('', $current[GlobalConfig::CONFIG_SERVICE_TYPE_CODES]);
    }

    public function testSaveWritesOnlyChangedValuesAndAuditsEach(): void
    {
        $audited = [];
        $changed = SettingsStore::save(
            [GlobalConfig::CONFIG_AUTO_BILL_INTERVAL => '15', GlobalConfig::CONFIG_ENABLE_AUTO_BILL => '1'],
            [GlobalConfig::CONFIG_AUTO_BILL_INTERVAL => '60', GlobalConfig::CONFIG_ENABLE_AUTO_BILL => '1'],
            static function (string $key, string $old, string $new) use (&$audited): void {
                $audited[] = [$key, $old, $new];
            }
        );

        self::assertSame([GlobalConfig::CONFIG_AUTO_BILL_INTERVAL], $changed);
        self::assertSame([[GlobalConfig::CONFIG_AUTO_BILL_INTERVAL, '60', '15']], $audited);
        $writes = array_values(array_filter(\ClaimRevStubState::$queries, static fn (array $q): bool => str_starts_with($q['sql'], 'INSERT INTO globals')));
        self::assertCount(1, $writes);
        self::assertSame([GlobalConfig::CONFIG_AUTO_BILL_INTERVAL, '15'], $writes[0]['binds']);
        self::assertSame('15', \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTO_BILL_INTERVAL]);
    }

    public function testAnAuditFailureNeverStopsTheSave(): void
    {
        $changed = SettingsStore::save(
            [GlobalConfig::CONFIG_ENABLE_WATCHDOG => ''],
            [GlobalConfig::CONFIG_ENABLE_WATCHDOG => '1'],
            static fn (): never => throw new \RuntimeException('log table locked')
        );
        self::assertSame([GlobalConfig::CONFIG_ENABLE_WATCHDOG], $changed);
        self::assertSame('', \ClaimRevStubState::$globals[GlobalConfig::CONFIG_ENABLE_WATCHDOG]);
    }
}
