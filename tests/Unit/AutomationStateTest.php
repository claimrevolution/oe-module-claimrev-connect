<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use PHPUnit\Framework\TestCase;

final class AutomationStateTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testGetReturnsNullWhenThereIsNoRow(): void
    {
        self::assertNull(AutomationState::get('auto_post_cursor'));
    }

    public function testGetReturnsTheStoredValue(): void
    {
        \ClaimRevStubState::$queryResults = ['2026-12-01'];
        self::assertSame('2026-12-01', AutomationState::get('auto_post_cursor'));
    }

    public function testSetUpserts(): void
    {
        AutomationState::set('auto_post_cursor', '2026-12-02');
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $q['sql']);
        self::assertSame(['auto_post_cursor', '2026-12-02'], $q['binds']);
    }

    /** Answers the value column's COLUMN_TYPE lookup with $type; every other query falls through. */
    private static function valueColumn(?string $type): void
    {
        \ClaimRevStubState::$responder = static fn (string $sql, array $binds): mixed => str_contains($sql, 'COLUMN_TYPE')
            ? $type
            : \ClaimRevStubState::PASS;
    }

    /** @return list<string> */
    private static function sqlRun(): array
    {
        return array_column(\ClaimRevStubState::$queries, 'sql');
    }

    public function testALongValueIntoAVarcharColumnAsksForRunUpgradeInsteadOfBeingCutOff(): void
    {
        // Before Run Upgrade the column is VARCHAR(255): a non-strict MySQL would silently truncate the JSON.
        self::valueColumn('varchar(255)');
        try {
            AutomationState::set(AutomationState::SETUP_LAST_NETWORK_CHECK, str_repeat('x', 256));
            self::fail('expected the write to be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Run Upgrade', $e->getMessage());
        }
        foreach (self::sqlRun() as $sql) {
            self::assertStringNotContainsString('INSERT', $sql);
        }
    }

    public function testALongValueIntoATextColumnIsWritten(): void
    {
        self::valueColumn('text');
        AutomationState::set(AutomationState::SETUP_LAST_NETWORK_CHECK, str_repeat('x', 300));
        self::assertStringContainsString('INSERT INTO mod_claimrev_automation_state', (string) end(\ClaimRevStubState::$queries)['sql']);
    }

    public function testAShortValueNeverLooksAtTheColumn(): void
    {
        self::valueColumn('varchar(255)');
        AutomationState::set('auto_post_cursor', str_repeat('x', 255));
        self::assertCount(1, \ClaimRevStubState::$queries);
    }

    public function testTheColumnIsLookedUpOncePerRequest(): void
    {
        self::valueColumn('text');
        AutomationState::set('a', str_repeat('x', 300));
        AutomationState::set('b', str_repeat('x', 300));
        $lookups = array_filter(self::sqlRun(), static fn (string $sql): bool => str_contains($sql, 'COLUMN_TYPE'));
        self::assertCount(1, $lookups);
    }

    public function testAnUnknownColumnTypeLetsTheWriteSpeakForItself(): void
    {
        // No row (no table yet) or a failed lookup: the INSERT reports the real problem.
        self::valueColumn(null);
        AutomationState::set('a', str_repeat('x', 300));
        self::assertStringContainsString('INSERT', (string) end(\ClaimRevStubState::$queries)['sql']);

        \ClaimRevStubState::reset();
        \ClaimRevStubState::$responder = static fn (string $sql): mixed => str_contains($sql, 'COLUMN_TYPE')
            ? throw new \RuntimeException('information_schema is not readable')
            : \ClaimRevStubState::PASS;
        AutomationState::set('a', str_repeat('x', 300));
        self::assertStringContainsString('INSERT', (string) end(\ClaimRevStubState::$queries)['sql']);
    }

    public function testTheConnectionTestAndNetworkCheckSavesThrowSoTheirHandlersSayRunUpgrade(): void
    {
        // setup.php turns a failed save into "The result could not be saved ... Click Run Upgrade".
        self::valueColumn('varchar(255)');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Run Upgrade');
        \OpenEMR\Modules\ClaimRevConnector\SetupConnectionCheck::save([
            'ok' => false, 'environment' => 'P', 'at' => '2026-12-09 10:00:00',
            'message' => str_repeat('Sign-in failed. ', 20), 'network' => '',
        ]);
    }

    public function testIsDueWhenNeverRun(): void
    {
        self::assertTrue(AutomationState::isDue('auto_bill_last_run', 60, strtotime('2026-12-07 10:00:00')));
    }

    public function testIsDueRespectsTheInterval(): void
    {
        \ClaimRevStubState::$queryResults = ['2026-12-07 09:30:00', '2026-12-07 09:00:00'];
        $now = strtotime('2026-12-07 10:00:00');
        self::assertFalse(AutomationState::isDue('auto_bill_last_run', 60, $now));
        self::assertTrue(AutomationState::isDue('auto_bill_last_run', 60, $now));
    }

    public function testUnparseableTimestampCountsAsDue(): void
    {
        \ClaimRevStubState::$queryResults = ['garbage'];
        self::assertTrue(AutomationState::isDue('auto_bill_last_run', 60, time()));
    }
}
