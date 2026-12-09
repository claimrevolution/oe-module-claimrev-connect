<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutomationDashboardService;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\PaymentAdvicePostingService;
use PHPUnit\Framework\TestCase;

final class AutomationDashboardServiceTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    /** @return array{sql: string, binds: array<int|string, mixed>} */
    private static function queryContaining(string $needle): array
    {
        foreach (\ClaimRevStubState::$queries as $q) {
            if (str_contains($q['sql'], $needle)) {
                return $q;
            }
        }
        self::fail('No query contained: ' . $needle);
    }

    public function testAutoPostPostedCountMatchesThePrefixAnywhereInTheStoredReference(): void
    {
        // Core's SLEOB::arPostSession stores the reference as 'ePay - ' .
        // $check_number, and PaymentAdvicePostingService passes
        // REFERENCE_PREFIX . paymentAdviceId as the check number -- so a
        // plain `LIKE 'ClaimRev-%'` (anchored at the start) never matches.
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTOMATION_USER] = '9';
        \ClaimRevStubState::$queryResults = [
            ['id' => 9, 'username' => 'claimrev-auto', 'authorized' => 1, 'group_name' => 'Clinicians'], // AutomationUser::resolve
            ['today' => 2, 'week' => 5], // ar_session posted count
            [], // held, grouped by reason
            0,  // deniedHeld
            null, // cursor
        ];
        $result = AutomationDashboardService::autoPost(new GlobalConfig(\ClaimRevStubState::$globals));

        $q = self::queryContaining('FROM ar_session');
        self::assertStringContainsString('reference LIKE ?', $q['sql']);
        self::assertSame(['%' . PaymentAdvicePostingService::REFERENCE_PREFIX . '%', 9], $q['binds']);
        self::assertSame(2, $result['postedToday']);
        self::assertSame(5, $result['postedWeek']);
    }

    public function testAutoPostSkipsThePostedCountQueryWithNoAutomationUser(): void
    {
        $result = AutomationDashboardService::autoPost(new GlobalConfig(\ClaimRevStubState::$globals));
        foreach (\ClaimRevStubState::$queries as $q) {
            self::assertStringNotContainsString('FROM ar_session', $q['sql']);
        }
        self::assertSame(0, $result['postedToday']);
        self::assertSame(0, $result['postedWeek']);
        self::assertFalse($result['userSet']);
    }

    public function testAutoBillNotFlaggedQueryIsDrivenFromFormEncounterWithA365DayFloor(): void
    {
        \ClaimRevStubState::$queryResults = [[], false]; // states, sent
        AutomationDashboardService::autoBill();
        $q = self::queryContaining('FROM form_encounter fe');
        self::assertStringContainsString('fe.date >= DATE_SUB(NOW(), INTERVAL 365 DAY)', $q['sql']);
        self::assertStringContainsString('fe.date < DATE_SUB(NOW(), INTERVAL ? DAY)', $q['sql']);
        self::assertStringContainsString('EXISTS (SELECT 1 FROM billing b INNER JOIN code_types ct ON ct.ct_key = b.code_type', $q['sql']);
        self::assertStringContainsString('NOT EXISTS (SELECT 1 FROM mod_claimrev_ready_to_bill r', $q['sql']);
        self::assertSame([3], $q['binds']);
    }

    public function testAutoBillSentByLevelOnlyCountsSentStateRows(): void
    {
        \ClaimRevStubState::$queryResults = [[], false];
        AutomationDashboardService::autoBill();
        $q = self::queryContaining('sent_level_1_at');
        self::assertStringContainsString("WHERE state = 'sent'", $q['sql']);
    }

    public function testStateLabelsExcludesSent(): void
    {
        $labels = AutomationDashboardService::stateLabels();
        self::assertArrayNotHasKey('sent', $labels);
        self::assertSame(
            ['waiting', 'held_changed', 'skipped', 'error', 'generating', 'forwarded', 'rejected'],
            array_keys($labels)
        );
    }

    public function testReasonLabelFallsBackToTheRawCodeForAnUnknownReason(): void
    {
        self::assertSame('something_new', AutomationDashboardService::reasonLabel('something_new'));
    }

    public function testChangedWaitingRowsReturnsOnlyFlagsWhoseLinesChanged(): void
    {
        \ClaimRevStubState::$queryResults = [[
            ['pid' => 1, 'encounter' => 5, 'state' => 'waiting', 'fingerprint' => 'same'],
            ['pid' => 1, 'encounter' => 6, 'state' => 'waiting', 'fingerprint' => 'old'],
        ]];
        $rows = AutomationDashboardService::changedWaitingRows(
            fn (int $pid, int $enc): string => $enc === 5 ? 'same' : 'new'
        );
        self::assertSame([6], array_map(fn ($r) => $r['encounter'], $rows));
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('WHERE state = ?', $q['sql']);
        self::assertSame(['waiting'], $q['binds']);
    }

    public function testChangedWaitingRowsIsEmptyWithNoWaitingFlags(): void
    {
        self::assertSame([], AutomationDashboardService::changedWaitingRows(fn (int $p, int $e): string => 'x'));
    }

    public function testAutoBillSentCountsOnlyTheLast30Days(): void
    {
        \ClaimRevStubState::$queryResults = [[], false];
        AutomationDashboardService::autoBill();
        $q = self::queryContaining('sent_level_1_at');
        self::assertStringContainsString('sent_level_1_at >= DATE_SUB(NOW(), INTERVAL ? DAY)', $q['sql']);
        self::assertSame([30, 30, 30], $q['binds']);
    }

    public function testSentDateRangeDefaultsToTheLast30Days(): void
    {
        self::assertSame(['from' => '2026-11-09', 'to' => '2026-12-09'], AutomationDashboardService::sentDateRange('', '', '2026-12-09'));
    }

    public function testSentDateRangeKeepsValidDatesAndSwapsReversedOnes(): void
    {
        self::assertSame(['from' => '2026-03-01', 'to' => '2026-03-31'], AutomationDashboardService::sentDateRange('2026-03-01', '2026-03-31', '2026-12-09'));
        self::assertSame(['from' => '2026-03-01', 'to' => '2026-03-31'], AutomationDashboardService::sentDateRange('2026-03-31', '2026-03-01', '2026-12-09'));
    }

    public function testSentDateRangeRejectsJunk(): void
    {
        self::assertSame(['from' => '2026-11-09', 'to' => '2026-12-09'], AutomationDashboardService::sentDateRange("2026-02-30", "x' OR 1=1", '2026-12-09'));
    }

    public function testSentInRangeFiltersByLatestSendAndCountsTheTotal(): void
    {
        \ClaimRevStubState::$queryResults = [[['pid' => 1, 'encounter' => 5, 'latest_sent_at' => '2026-12-01 10:00:00']], 7];
        $result = AutomationDashboardService::sentInRange('2026-11-09', '2026-12-09');
        self::assertCount(1, $result['rows']);
        self::assertSame(7, $result['total']);
        $list = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('GREATEST(COALESCE(r.sent_level_1_at', $list['sql']);
        self::assertStringContainsString('ORDER BY latest_sent_at DESC LIMIT 500', $list['sql']);
        self::assertSame(['sent', '2026-11-09 00:00:00', '2026-12-09 23:59:59'], $list['binds']);
        self::assertSame($list['binds'], \ClaimRevStubState::$queries[1]['binds']);
    }
}
