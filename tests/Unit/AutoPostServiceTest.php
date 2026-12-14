<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\AutoPostService;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\MockApiFactory;
use PHPUnit\Framework\TestCase;

final class AutoPostServiceTest extends TestCase
{
    /** @var list<list<string>> ids per batchPost call */
    private array $posted = [];

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    private static function advice(string $id, string $classification = 'Paid'): array
    {
        return ['paymentAdviceId' => $id, 'eraClassification' => $classification,
            'paymentInfo' => ['claimStatusCode' => '1', 'patientControlNumber' => '1-5', 'isWorked' => false]];
    }

    /** @param list<array<string, mixed>> $results */
    private static function page(array $results, int $total): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['results' => $results, 'totalRecords' => $total], JSON_THROW_ON_ERROR));
    }

    /** @param list<Response> $responses */
    private function service(array $responses, int $maxPages = 5, string $today = '2026-12-07'): array
    {
        $factory = new MockApiFactory($responses);
        $service = new AutoPostService(
            $factory->api,
            fn (array $advice): array => ['alreadyPosted' => false, 'requiresApproval' => false, 'approvalReason' => '', 'canPost' => true, 'errors' => []],
            function (array $list): array {
                $this->posted[] = array_map(fn ($a) => $a['paymentAdviceId'], $list);
                return ['results' => array_map(fn ($a) => ['paymentAdviceId' => $a['paymentAdviceId'], 'success' => true, 'message' => 'Posted 1 service line(s)', 'skipped' => false], $list)];
            },
            ['paid'],
            $maxPages,
            $today
        );
        return [$service, $factory];
    }

    public function testReadsAWholeDayBeforePostingThenPostsPageByPage(): void
    {
        $page1 = array_map(fn ($i) => self::advice("a$i"), range(1, 50));
        [$service, $factory] = $this->service([
            self::page($page1, 51),
            self::page([self::advice('a51')], 51),
            self::page([], 0), // recheck has nothing; this response is unused if forRecheck is empty
        ], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame(2, $factory->requestCount());
        self::assertCount(2, $this->posted);
        self::assertCount(50, $this->posted[0]);
        self::assertSame(['a51'], $this->posted[1]);
        self::assertSame(51, $summary['posted']);
        self::assertSame('2026-12-01', $summary['cursor']);
        self::assertSame('2026-12-01', $factory->requestBody(0)['receivedDateStart']);
        self::assertSame('2026-12-01', $factory->requestBody(0)['receivedDateEnd']);
        self::assertFalse($factory->requestBody(0)['isWorked']);
        self::assertSame(1, $factory->requestBody(1)['pagingSearch']['pageIndex']);
    }

    public function testACatchUpReadsTheWholeSpanInOneSearchAndStopsTheCursorAtYesterday(): void
    {
        [$service, $factory] = $this->service([self::page([self::advice('d1'), self::advice('d3')], 2)], 5, '2026-12-03');
        $summary = $service->process('2026-12-01');
        // Today (12-03) is read, but the cursor stops at yesterday (12-02) so
        // the next run re-reads both: UTC/local day boundary, 23:59:59 end of day.
        self::assertSame(1, $factory->requestCount());
        self::assertSame('2026-12-01', $factory->requestBody(0)['receivedDateStart']);
        self::assertSame('2026-12-03', $factory->requestBody(0)['receivedDateEnd']);
        self::assertSame('2026-12-02', $summary['cursor']);
        self::assertSame([['d1', 'd3']], $this->posted);
    }

    /** First run with the default 30-day lookback: no empty day costs a page, so today's ERAs post on this run. */
    public function testThirtyEmptyDaysThenERAsTodayPostInOneRun(): void
    {
        $today = array_map(fn ($i) => self::advice("t$i"), range(1, 6));
        [$service, $factory] = $this->service([self::page($today, 6)], 5, '2026-12-07');
        $summary = $service->process('2026-11-07');
        self::assertSame(1, $factory->requestCount());
        self::assertSame(6, $summary['posted']);
        self::assertSame('2026-12-06', $summary['cursor']);
    }

    public function testASpanTooBigForTheBudgetFallsBackToDaysWithoutPostingThePartRead(): void
    {
        $full = array_map(fn ($i) => self::advice("p$i"), range(1, 50));
        [$service, $factory] = $this->service([
            self::page($full, 300), // more than 5 pages of 50: give up on the span
            self::page([self::advice('d1')], 1),
            self::page([], 0),
            self::page([], 0),
            self::page([], 0),
        ], 5, '2026-12-07');
        $summary = $service->process('2026-12-01');
        self::assertSame(5, $factory->requestCount());
        self::assertSame('2026-12-01', $factory->requestBody(1)['receivedDateStart']);
        self::assertSame('2026-12-01', $factory->requestBody(1)['receivedDateEnd']);
        self::assertSame([['d1']], $this->posted);
        self::assertSame('2026-12-05', $summary['cursor']);
    }

    public function testAFetchErrorOnTheSpanKeepsTheCursor(): void
    {
        [$service, $factory] = $this->service([new Response(500)], 5, '2026-12-07');
        $summary = $service->process('2026-12-01');
        self::assertSame(1, $factory->requestCount());
        self::assertSame('2026-12-01', $summary['cursor']);
        self::assertStringContainsString('500', $summary['fetchError']);
        self::assertSame([], $this->posted);
    }

    public function testACursorOnYesterdayReadsYesterdayAndTodayAndStays(): void
    {
        [$service, $factory] = $this->service([
            self::page([self::advice('y1')], 1),
            self::page([self::advice('t1')], 1),
        ], 5, '2026-12-07');
        $summary = $service->process('2026-12-06');
        self::assertSame(2, $factory->requestCount());
        self::assertSame('2026-12-06', $factory->requestBody(0)['receivedDateStart']);
        self::assertSame('2026-12-07', $factory->requestBody(1)['receivedDateStart']);
        self::assertSame('2026-12-06', $summary['cursor']);
    }

    public function testAShortPageWithFewerUniqueAdvicesThanTheTotalLeavesTheDayIncomplete(): void
    {
        // Advices from one 835 tie on the server's sort, so pages can overlap:
        // page 2 repeats a1 and the day comes up one short of totalRecords.
        $page1 = array_map(fn ($i) => self::advice("a$i"), range(1, 50));
        $page2 = array_map(fn ($i) => self::advice("a$i"), range(50, 59));
        [$service, $factory] = $this->service([self::page($page1, 61), self::page($page2, 61)], 5, '2026-12-02');
        $summary = $service->process('2026-12-01');
        self::assertSame(2, $factory->requestCount());
        self::assertSame('2026-12-01', $summary['cursor']);
        self::assertSame(59, $summary['posted']);
    }

    public function testAShortPageThatReachesTheTotalCompletesTheDay(): void
    {
        $page1 = array_map(fn ($i) => self::advice("a$i"), range(1, 50));
        $page2 = array_map(fn ($i) => self::advice("a$i"), range(51, 61));
        [$service] = $this->service([self::page($page1, 61), self::page($page2, 61), self::page([], 0), self::page([], 0)], 5, '2026-12-03');
        $summary = $service->process('2026-12-01');
        self::assertSame('2026-12-02', $summary['cursor']);
        self::assertSame(61, $summary['posted']);
    }

    public function testBudgetRunningOutMidDayKeepsTheCursor(): void
    {
        $full = array_map(fn ($i) => self::advice("a$i"), range(1, 50));
        [$service] = $this->service([self::page($full, 120)], 1, '2026-12-02');
        $summary = $service->process('2026-12-01');
        self::assertSame('2026-12-01', $summary['cursor']);
    }

    public function testHeldAdvicesAreRecordedNotPosted(): void
    {
        [$service] = $this->service([self::page([self::advice('ok'), self::advice('den', 'Denied')], 2)], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame([['ok']], $this->posted);
        self::assertSame(1, $summary['held']);
        $holds = array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_contains($q['sql'], 'INSERT INTO mod_claimrev_era_exceptions')));
        self::assertSame('den', $holds[0]['binds'][0]);
        self::assertSame('classification_not_auto', $holds[0]['binds'][3]);
        self::assertCount(1, $summary['newHolds']);
    }

    public function testPostFailureBecomesAPostError(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('bad')], 1)]);
        $service = new AutoPostService(
            $factory->api,
            fn (array $a): array => ['alreadyPosted' => false, 'requiresApproval' => false, 'approvalReason' => '', 'canPost' => true, 'errors' => []],
            fn (array $list): array => ['results' => [['paymentAdviceId' => 'bad', 'success' => false, 'message' => 'Cannot post: no lines', 'skipped' => false]]],
            ['paid'],
            5,
            '2026-12-01'
        );
        $summary = $service->process('2026-12-01');
        self::assertSame(1, $summary['errors']);
        $err = array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_contains($q['sql'], 'attempts = attempts + 1')));
        self::assertCount(1, $err);
    }

    public function testSuccessfulAndAlreadyPostedClearTheExceptionRow(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('p1'), self::advice('p2')], 2)]);
        $service = new AutoPostService(
            $factory->api,
            fn (array $a): array => ['alreadyPosted' => false, 'requiresApproval' => false, 'approvalReason' => '', 'canPost' => true, 'errors' => []],
            fn (array $list): array => ['results' => [
                ['paymentAdviceId' => 'p1', 'success' => true, 'message' => 'Posted', 'skipped' => false],
                ['paymentAdviceId' => 'p2', 'success' => false, 'message' => 'Already posted: duplicate detected', 'skipped' => true],
            ]],
            ['paid'],
            5,
            '2026-12-01'
        );
        $service->process('2026-12-01');
        $clears = array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_starts_with($q['sql'], 'DELETE FROM mod_claimrev_era_exceptions')));
        self::assertSame([['p1'], ['p2']], array_column($clears, 'binds'));
    }

    private const OK_PREVIEW = ['alreadyPosted' => false, 'requiresApproval' => false, 'approvalReason' => '', 'canPost' => true, 'errors' => []];

    /** @return list<array<string, mixed>> */
    private static function queriesLike(string $needle): array
    {
        return array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_contains($q['sql'], $needle)));
    }

    /** @param list<array<string, mixed>> $list */
    private static function allPosted(array $list): array
    {
        return ['results' => array_map(fn ($a) => ['paymentAdviceId' => $a['paymentAdviceId'], 'success' => true, 'message' => 'Posted', 'skipped' => false], $list)];
    }

    public function testAPreviewThatThrowsIsHeldAsUnmatchedAndTheRunContinues(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('boom'), self::advice('ok')], 2)]);
        $posted = [];
        $service = new AutoPostService(
            $factory->api,
            function (array $a): array {
                if ($a['paymentAdviceId'] === 'boom') {
                    throw new \RuntimeException('DB went away');
                }
                return self::OK_PREVIEW;
            },
            function (array $list) use (&$posted): array {
                $posted[] = array_column($list, 'paymentAdviceId');
                return self::allPosted($list);
            },
            ['paid'],
            5,
            '2026-12-01'
        );
        $summary = $service->process('2026-12-01');
        self::assertSame([['ok']], $posted);
        self::assertSame([1, 1], [$summary['posted'], $summary['held']]);
        $hold = self::queriesLike('INSERT INTO mod_claimrev_era_exceptions')[0];
        self::assertSame(['boom', 'unmatched'], [$hold['binds'][0], $hold['binds'][3]]);
        self::assertStringContainsString('DB went away', $hold['binds'][4]);
    }

    public function testAPreviewThatThrowsStillGetsTheEarlierChecks(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('u', 'Unknown')], 1)]);
        $service = new AutoPostService($factory->api, fn (array $a): array => throw new \RuntimeException('x'), fn (array $l): array => self::allPosted($l), ['paid'], 5, '2026-12-01');
        $service->process('2026-12-01');
        self::assertSame('unclassified', self::queriesLike('INSERT INTO mod_claimrev_era_exceptions')[0]['binds'][3]);
    }

    public function testAnAdviceMissingFromTheBatchResultsIsAPostError(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('p1'), self::advice('lost')], 2)]);
        $service = new AutoPostService(
            $factory->api,
            fn (array $a): array => self::OK_PREVIEW,
            fn (array $list): array => ['results' => [['paymentAdviceId' => 'p1', 'success' => true, 'message' => 'Posted']]],
            ['paid'],
            5,
            '2026-12-01'
        );
        $summary = $service->process('2026-12-01');
        self::assertSame([1, 1], [$summary['posted'], $summary['errors']]);
        $err = self::queriesLike('attempts = attempts + 1');
        self::assertCount(1, $err);
        self::assertSame('lost', $err[0]['binds'][0]);
        self::assertCount(1, $summary['newHolds']);
    }

    public function testABatchPostThatThrowsRecordsAPostErrorForEachAdvice(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('a'), self::advice('b')], 2)]);
        $service = new AutoPostService($factory->api, fn (array $a): array => self::OK_PREVIEW, fn (array $l): array => throw new \RuntimeException('lock wait timeout'), ['paid'], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame(2, $summary['errors']);
        self::assertSame(['a', 'b'], array_map(fn ($q) => $q['binds'][0], self::queriesLike('attempts = attempts + 1')));
    }

    public function testAnAlreadyPostedAdviceClearsItsRowWithoutGoingToBatchPost(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('done'), self::advice('ok')], 2)]);
        $posted = [];
        $service = new AutoPostService(
            $factory->api,
            fn (array $a): array => $a['paymentAdviceId'] === 'done' ? ['alreadyPosted' => true, 'canPost' => false, 'errors' => ['dup']] + self::OK_PREVIEW : self::OK_PREVIEW,
            function (array $list) use (&$posted): array {
                $posted[] = array_column($list, 'paymentAdviceId');
                return self::allPosted($list);
            },
            ['paid'],
            5,
            '2026-12-01'
        );
        $summary = $service->process('2026-12-01');
        self::assertSame([['ok']], $posted);
        self::assertSame([1, 0, 0], [$summary['posted'], $summary['held'], $summary['errors']]);
        $clears = array_column(self::queriesLike('DELETE FROM mod_claimrev_era_exceptions'), 'binds');
        self::assertSame([['done'], ['ok']], $clears);
    }

    public function testABatchPostSkipIsHeldAsUnsupportedStatusNotAPostError(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('odd')], 1)]);
        $service = new AutoPostService(
            $factory->api,
            fn (array $a): array => self::OK_PREVIEW,
            fn (array $list): array => ['results' => [['paymentAdviceId' => 'odd', 'success' => false, 'message' => 'Skipped: claim status 23 is not a processed claim', 'skipped' => true]]],
            ['paid'],
            5,
            '2026-12-01'
        );
        $summary = $service->process('2026-12-01');
        self::assertSame([0, 1], [$summary['errors'], $summary['held']]);
        self::assertSame([], self::queriesLike('attempts = attempts + 1'));
        $hold = self::queriesLike('INSERT INTO mod_claimrev_era_exceptions')[0];
        self::assertSame(['odd', 'unsupported_status'], [$hold['binds'][0], $hold['binds'][3]]);
        self::assertStringStartsWith('Skipped', $hold['binds'][4]);
    }

    public function testTestModeIsPassedToBatchPostAsSkipMarkWorked(): void
    {
        foreach ([true, false] as $testMode) {
            \ClaimRevStubState::reset();
            $factory = new MockApiFactory([self::page([self::advice('a')], 1)]);
            $flags = [];
            $service = new AutoPostService(
                $factory->api,
                fn (array $a): array => self::OK_PREVIEW,
                function (array $list, bool $skipMarkWorked) use (&$flags): array {
                    $flags[] = $skipMarkWorked;
                    return self::allPosted($list);
                },
                ['paid'],
                5,
                '2026-12-01',
                $testMode
            );
            $service->process('2026-12-01');
            self::assertSame([$testMode], $flags);
        }
    }

    public function testTestModeSettingIsReadLikeThePostEndpoint(): void
    {
        foreach ([[null, false], ['', false], ['0', false], [false, false], ['1', true], [1, true], [true, true]] as [$value, $expected]) {
            self::assertSame($expected, \OpenEMR\Modules\ClaimRevConnector\GlobalConfig::isTestModeValue($value), var_export($value, true));
        }
    }

    public function testExhaustedPostErrorsAreNotPostedAgain(): void
    {
        // exhaustedPostErrors() is the first query for the page.
        \ClaimRevStubState::$queryResults = [[['payment_advice_id' => 'stuck']]];
        [$service] = $this->service([self::page([self::advice('stuck'), self::advice('ok')], 2)], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame([['ok']], $this->posted);
        // Already counted when it was held; not again on every run that sees it.
        self::assertSame(0, $summary['held']);
        self::assertSame([], self::queriesLike('INSERT INTO mod_claimrev_era_exceptions'));
    }

    public function testHoldsRecordedBeforeAnUnexpectedFailureAreStillReported(): void
    {
        // exhaustedPostErrors, exists(d1), recordHold(d1), exists(d2), then
        // recordHold(d2) fails with something that is not a ClaimRev error.
        \ClaimRevStubState::$queryResults = [[], null, true, null, new \RuntimeException('deadlock')];
        [$service] = $this->service([self::page([self::advice('d1', 'Denied'), self::advice('d2', 'Denied')], 2)], 5, '2026-12-01');
        try {
            $service->process('2026-12-01');
            self::fail('expected the failure to propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('deadlock', $e->getMessage());
        }
        self::assertCount(1, $service->newHolds());
        self::assertStringStartsWith('ERA d1: classification_not_auto', $service->newHolds()[0]);
    }

    public function testRecheckSkipsAnAdviceAlreadySortedThisRun(): void
    {
        // exhaustedPostErrors, exists, recordHold, then forRecheck.
        \ClaimRevStubState::$queryResults = [[], null, true, [['payment_advice_id' => 'den']]];
        [$service, $factory] = $this->service([self::page([self::advice('den', 'Denied')], 1)], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame(1, $factory->requestCount());
        self::assertSame(1, $summary['held']);
        self::assertCount(1, self::queriesLike('INSERT INTO mod_claimrev_era_exceptions'));
    }

    public function testRecheckPostsClearedAdvicesClearsWorkedOnesAndLeavesMissingOnes(): void
    {
        $worked = self::advice('worked');
        $worked['paymentInfo']['isWorked'] = true;
        \ClaimRevStubState::$queryResults = [[['payment_advice_id' => 'old'], ['payment_advice_id' => 'gone'], ['payment_advice_id' => 'worked']]];
        [$service, $factory] = $this->service([
            self::page([], 0),
            self::page([self::advice('old')], 1),
            self::page([], 0),
            self::page([$worked], 1),
        ], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame(4, $factory->requestCount());
        self::assertSame('old', $factory->requestBody(1)['paymentAdviceId']);
        // Held advices can be older than ClaimRev's default ~90-day window.
        self::assertSame('2000-01-01', $factory->requestBody(1)['receivedDateStart']);
        self::assertSame([['old']], $this->posted);
        self::assertSame(1, $summary['posted']);
        // A missing advice is not proof it was worked: its row stays (touched
        // so it rotates to the back of the recheck queue); only isWorked clears.
        $clears = array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_starts_with($q['sql'], 'DELETE FROM mod_claimrev_era_exceptions')));
        self::assertSame([['old'], ['worked']], array_column($clears, 'binds'));
        $touches = self::queriesLike('UPDATE mod_claimrev_era_exceptions SET last_seen_at');
        self::assertSame([['gone']], array_column($touches, 'binds'));
    }

    public function testRecheckStopsAfterRepeatedFetchFailures(): void
    {
        \ClaimRevStubState::$queryResults = [[['payment_advice_id' => 'h1'], ['payment_advice_id' => 'h2'], ['payment_advice_id' => 'h3'], ['payment_advice_id' => 'h4']]];
        [$service, $factory] = $this->service([self::page([], 0), new Response(500), new Response(500), new Response(500), new Response(500)], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame(4, $factory->requestCount());
        self::assertSame('', $summary['fetchError']);
    }

    public function testAFetchErrorEndsTheRunKeepingTheFailingDay(): void
    {
        // The span is too big, so days are read one at a time; days fully read before the error are done.
        $full = array_map(fn ($i) => self::advice("p$i"), range(1, 50));
        [$service, $factory] = $this->service([self::page($full, 300), self::page([self::advice('d1')], 1), new Response(500)], 5, '2026-12-05');
        $summary = $service->process('2026-12-01');
        self::assertSame('2026-12-02', $summary['cursor']);
        self::assertStringContainsString('500', $summary['fetchError']);
        self::assertSame([['d1']], $this->posted);
        self::assertSame(3, $factory->requestCount());
        self::assertSame([], self::queriesLike('ORDER BY last_seen_at'), 'no recheck after a fetch error');
    }

    public function testACursorAfterTodayIsPulledBackToToday(): void
    {
        [$service, $factory] = $this->service([self::page([], 0)], 5, '2026-12-07');
        $summary = $service->process('2027-01-15');
        self::assertSame('2026-12-07', $summary['cursor']);
        self::assertSame('2026-12-07', $factory->requestBody(0)['receivedDateStart']);
    }

    public function testABudgetOfZeroStillReadsOnePage(): void
    {
        [$service, $factory] = $this->service([self::page([self::advice('a')], 1)], 0, '2026-12-01');
        $service->process('2026-12-01');
        self::assertSame(1, $factory->requestCount());
        self::assertSame([['a']], $this->posted);
    }

    public function testAPageOfAlreadyReadAdvicesStopsTheDayWithoutCompletingIt(): void
    {
        $full = array_map(fn ($i) => self::advice("a$i"), range(1, 50));
        [$service, $factory] = $this->service([self::page($full, 120), self::page($full, 120)], 5, '2026-12-02');
        $summary = $service->process('2026-12-01');
        self::assertSame(2, $factory->requestCount());
        self::assertSame('2026-12-01', $summary['cursor']);
        self::assertCount(1, $this->posted);
        self::assertSame(50, $summary['posted']);
    }

    public function testAFullPageWithoutATotalIsNotTakenAsTheWholeDay(): void
    {
        $full = array_map(fn ($i) => self::advice("a$i"), range(1, 50));
        [$service, $factory] = $this->service([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['results' => $full], JSON_THROW_ON_ERROR)),
            self::page([], 0),
        ], 5, '2026-12-01');
        $service->process('2026-12-01');
        self::assertSame(2, $factory->requestCount());
    }

    public function testStartCursor(): void
    {
        $now = strtotime('2026-12-07 10:00:00');
        self::assertSame('2026-11-07', AutoPostService::startCursor(null, 30, $now));
        self::assertSame('2026-11-07', AutoPostService::startCursor('garbage', 30, $now));
        self::assertSame('2026-11-07', AutoPostService::startCursor('2026-02-30', 30, $now));
        self::assertSame('2026-12-01', AutoPostService::startCursor('2026-12-01', 30, $now));
        self::assertSame('2026-12-07', AutoPostService::startCursor('2027-03-01', 30, $now));
    }

    public function testRunSwallowsAFailureBeforeTheLockAndReleasesNothing(): void
    {
        \ClaimRevStubState::$globals[\OpenEMR\Modules\ClaimRevConnector\GlobalConfig::CONFIG_ENABLE_AUTO_POST] = '1';
        \ClaimRevStubState::$queryResults = [new \RuntimeException('db down')]; // isDue
        AutoPostService::run();
        foreach (\ClaimRevStubState::$queries as $q) {
            self::assertStringNotContainsString('RELEASE_LOCK', $q['sql']);
        }
        $errors = array_values(array_filter(\ClaimRevStubState::$logs, fn ($l) => $l['level'] === 'error'));
        self::assertCount(1, $errors);
        self::assertSame('ClaimRev auto-post run failed', $errors[0]['message']);
    }

    public function testRunNeverReleasesALockItDidNotTake(): void
    {
        \ClaimRevStubState::$globals[\OpenEMR\Modules\ClaimRevConnector\GlobalConfig::CONFIG_ENABLE_AUTO_POST] = '1';
        \ClaimRevStubState::$globals[\OpenEMR\Modules\ClaimRevConnector\GlobalConfig::CONFIG_AUTOMATION_USER] = '7';
        \ClaimRevStubState::$queryResults = [
            null, // isDue
            ['id' => 7, 'username' => 'auto', 'authorized' => 1, 'group_name' => 'Default'],
            0, // GET_LOCK refused
        ];
        AutoPostService::run();
        foreach (\ClaimRevStubState::$queries as $q) {
            self::assertStringNotContainsString('RELEASE_LOCK', $q['sql']);
        }
    }
}
