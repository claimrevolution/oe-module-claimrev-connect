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
