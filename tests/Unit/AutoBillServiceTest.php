<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutoBillCheck;
use OpenEMR\Modules\ClaimRevConnector\AutoBillFacts;
use OpenEMR\Modules\ClaimRevConnector\AutoBillService;
use OpenEMR\Modules\ClaimRevConnector\ClaimGenerator;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use PHPUnit\Framework\TestCase;

final class AutoBillServiceTest extends TestCase
{
    /** @var list<list<array<string, int>>> */
    private array $generated = [];
    /** @var array<string, array{outcome: string, file: string}> "pid-enc" => verification result after generation */
    private array $files = [];
    /** @var array<string, array<string, mixed>> "pid-enc" => facts overrides */
    private array $facts = [];
    /** @var list<int> encounters the generator throws on when batched alone */
    private array $explodeAlone = [];
    private bool $explodeBatch = false;
    /** @var list<int> encounters core silently leaves unbilled (no exception) */
    private array $silentlySkipped = [];
    /** @var list<int> encounters core marks billed but writes no file for */
    private array $billedWithoutFile = [];
    /** @var list<string> messages the generator returns */
    private array $messages = [];
    /** @var list<string> the "since" each verification was asked about */
    private array $verifiedSince = [];
    private int $clock = 0;
    /** @var list<int> encounters a Clear raced away between selectDue and markGenerating */
    private array $raced = [];

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    private function service(): AutoBillService
    {
        $test = $this;
        $generator = new class ($test) implements ClaimGenerator {
            public function __construct(private readonly AutoBillServiceTest $t)
            {
            }

            public function generate(array $claims): array
            {
                return $this->t->recordGenerate($claims);
            }
        };
        return new AutoBillService(
            $generator,
            fn (int $pid, int $enc, int $partner): array => ($this->facts["$pid-$enc"] ?? []) + [
                'fingerprint' => 'fp', 'totalLines' => 1, 'unbilledLines' => 1, 'level' => 1, 'payerId' => 12,
                'payerPartnerId' => 4, 'claimRevPartnerId' => $partner, 'missingNpi' => [], 'institutional' => false,
                'denied' => false,
            ],
            function (int $pid, int $enc, string $since): array {
                $this->verifiedSince[] = $since;
                return $this->files["$pid-$enc"] ?? ['outcome' => AutoBillFacts::NOT_BILLED, 'file' => ''];
            },
            fn (): string => 'now-' . ++$this->clock,
            4,
            fn (array $claims): array => array_values(array_filter(
                $claims,
                fn (array $c): bool => !in_array($c['encounter'], $this->raced, true)
            ))
        );
    }

    /**
     * @param list<array<string, int>> $claims
     * @return list<string>
     */
    public function recordGenerate(array $claims): array
    {
        $this->generated[] = $claims;
        foreach ($claims as $c) {
            if (in_array($c['encounter'], $this->billedWithoutFile, true)) {
                $this->files[$c['pid'] . '-' . $c['encounter']] = ['outcome' => AutoBillFacts::NO_FILE, 'file' => ''];
            }
        }
        if (count($claims) > 1 && $this->explodeBatch) {
            throw new \RuntimeException('batch failed');
        }
        if (count($claims) === 1 && in_array($claims[0]['encounter'], $this->explodeAlone, true)) {
            throw new \RuntimeException('bad claim ' . $claims[0]['encounter']);
        }
        foreach ($claims as $c) {
            $key = $c['pid'] . '-' . $c['encounter'];
            $skipped = in_array($c['encounter'], $this->explodeAlone, true)
                || in_array($c['encounter'], $this->silentlySkipped, true);
            if (!$skipped && !isset($this->files[$key])) {
                $this->files[$key] = ['outcome' => AutoBillFacts::GENERATED, 'file' => 'batch.txt'];
            }
        }
        return $this->messages;
    }

    private static function row(int $enc, string $state = ReadyToBillState::WAITING): array
    {
        return ['pid' => 1, 'encounter' => $enc, 'state' => $state, 'fingerprint' => 'fp'];
    }

    /** @return list<array{sql: string, binds: array<int|string, mixed>}> */
    private static function updates(): array
    {
        return array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_starts_with($q['sql'], 'UPDATE')));
    }

    /** @return list<array{sql: string, binds: array<int|string, mixed>}> */
    private static function errorUpdates(): array
    {
        return array_values(array_filter(self::updates(), fn ($u) => str_contains($u['sql'], 'attempts = attempts + 1')));
    }

    public function testCleanEncountersAreGeneratedInOneBatchAndRecordedSent(): void
    {
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        self::assertCount(1, $this->generated);
        self::assertSame([5, 6], array_column($this->generated[0], 'encounter'));
        self::assertSame(2, $summary['sent']);
        $sent = array_values(array_filter(self::updates(), fn ($u) => str_contains($u['sql'], 'sent_level_1_at = NOW()')));
        self::assertCount(2, $sent);
    }

    public function testSkippedAndHeldRowsAreNotGenerated(): void
    {
        $this->facts['1-5'] = ['payerPartnerId' => 9];
        $this->facts['1-6'] = ['fingerprint' => 'changed'];
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        self::assertSame([], $this->generated);
        self::assertSame(1, $summary['skipped']);
        self::assertSame(1, $summary['held']);
        self::assertSame([ReadyToBillState::SKIPPED, 'Payer not routed to ClaimRev', 1, 5], self::updates()[0]['binds']);
        self::assertSame(ReadyToBillState::HELD_CHANGED, self::updates()[1]['binds'][0]);
        self::assertCount(1, $summary['problems']);
    }

    public function testBatchFailureRetriesOneAtATimeAndIsolatesTheBadClaim(): void
    {
        $this->explodeBatch = true;
        $this->explodeAlone = [6];
        $summary = $this->service()->process([self::row(5), self::row(6), self::row(7)]);
        // 1 batch + 3 singles
        self::assertCount(4, $this->generated);
        self::assertSame(2, $summary['sent']);
        self::assertSame(1, $summary['errors']);
        $errors = self::errorUpdates();
        self::assertCount(1, $errors);
        self::assertSame(['error', 'bad claim 6', 1, 6], $errors[0]['binds']);
    }

    public function testSingleClaimFailureIsRecordedWithoutARetry(): void
    {
        $this->explodeAlone = [5];
        $summary = $this->service()->process([self::row(5)]);
        self::assertCount(1, $this->generated);
        self::assertSame(1, $summary['errors']);
    }

    public function testClaimSilentlyNotGeneratedIsAnError(): void
    {
        $this->explodeAlone = [5]; // no file recorded, but the batch call does not throw
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        self::assertSame(1, $summary['sent']);
        self::assertSame(1, $summary['errors']);
    }

    public function testSecondaryLevelIsPassedToTheGenerator(): void
    {
        $this->facts['1-5'] = ['level' => 2];
        $this->service()->process([self::row(5)]);
        self::assertSame(2, $this->generated[0][0]['level']);
        $sent = array_values(array_filter(self::updates(), fn ($u) => str_contains($u['sql'], 'sent_level_2_at')));
        self::assertCount(1, $sent);
    }

    public function testSilentFailureReasonUsesCoreMessages(): void
    {
        $this->silentlySkipped = [5];
        $this->messages = ['<b>No X-12 partner assigned for claim 1-5</b>', ''];
        $this->service()->process([self::row(5)]);
        self::assertSame(
            'Claim was not generated: No X-12 partner assigned for claim 1-5',
            self::errorUpdates()[0]['binds'][1]
        );
    }

    public function testBilledButNoFileIsUnrecoverableAndNotRetried(): void
    {
        $this->explodeBatch = true;
        $this->billedWithoutFile = [5];
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        // batch + retry of 6 only; 5 must never be generated again
        self::assertCount(2, $this->generated);
        self::assertSame([6], array_column($this->generated[1], 'encounter'));
        self::assertSame(1, $summary['sent']);
        self::assertSame(1, $summary['errors']);
        self::assertSame([], self::errorUpdates());
        $unrecoverable = array_values(array_filter(self::updates(), fn ($u) => str_contains($u['sql'], 'attempts = ?')));
        self::assertCount(1, $unrecoverable);
        self::assertSame(
            [ReadyToBillState::ERROR, AutoBillService::UNRECOVERABLE_REASON, ReadyToBillState::MAX_ATTEMPTS, 1, 5],
            $unrecoverable[0]['binds']
        );
    }

    public function testBilledButNoFileWithoutAnExceptionIsUnrecoverable(): void
    {
        $this->billedWithoutFile = [5];
        $summary = $this->service()->process([self::row(5)]);
        self::assertCount(1, $this->generated);
        self::assertSame(1, $summary['errors']);
        self::assertStringContainsString(AutoBillService::UNRECOVERABLE_REASON, $summary['problems'][0]);
    }

    public function testVerificationUsesTheClockReadBeforeEachAttempt(): void
    {
        $this->explodeBatch = true;
        $this->service()->process([self::row(5), self::row(6)]);
        // the batch is verified against now-1, each single against its own reading
        self::assertSame(['now-1', 'now-1', 'now-2', 'now-3'], $this->verifiedSince);
    }

    public function testExceptionIsLoggedEvenWhenEveryClaimVerifies(): void
    {
        $this->explodeBatch = true;
        $this->files['1-5'] = ['outcome' => AutoBillFacts::GENERATED, 'file' => 'b.txt'];
        $this->files['1-6'] = ['outcome' => AutoBillFacts::GENERATED, 'file' => 'b.txt'];
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        self::assertSame(2, $summary['sent']);
        self::assertCount(1, $this->generated);
        $warnings = array_values(array_filter(\ClaimRevStubState::$logs, fn ($l) => $l['level'] === 'warning'));
        self::assertCount(1, $warnings);
        self::assertSame('batch failed', $warnings[0]['context']['error']);
    }

    public function testFailureReasonPrefersTheExceptionAndKeepsTheLastLines(): void
    {
        self::assertSame('boom', AutoBillService::failureReason('boom', ['x']));
        self::assertSame(
            'Claim was not generated: b / c / d',
            AutoBillService::failureReason('', ['a', ' b ', 'c', '', 'd'])
        );
        self::assertSame(
            'Claim was not generated (no message from core billing)',
            AutoBillService::failureReason('', [])
        );
    }

    public function testSentRowQueuedForTheNextLevelIsGenerated(): void
    {
        $this->facts['1-5'] = ['level' => 2];
        $row = self::row(5, ReadyToBillState::SENT) + ['sent_level_1_at' => '2026-12-01 10:00:00'];
        $this->service()->process([$row]);
        self::assertCount(1, $this->generated);
        self::assertSame(2, $this->generated[0][0]['level']);
    }

    public function testSentRowReopenedAtTheSentLevelIsSkippedNotResent(): void
    {
        $row = self::row(5, ReadyToBillState::SENT) + ['sent_level_1_at' => '2026-12-01 10:00:00'];
        $summary = $this->service()->process([$row]);
        self::assertSame([], $this->generated);
        self::assertSame(1, $summary['skipped']);
        self::assertSame([ReadyToBillState::SKIPPED, AutoBillCheck::REOPENED_REASON, 1, 5], self::updates()[0]['binds']);
    }

    public function testBatchIsMarkedGeneratingBeforeTheGeneratorRuns(): void
    {
        $this->facts['1-7'] = ['payerPartnerId' => 9];
        $this->service()->process([self::row(5), self::row(6), self::row(7)]);
        $first = self::updates()[1]; // [0] is the skip of encounter 7
        self::assertStringContainsString('(pid, encounter) IN ((?, ?), (?, ?))', $first['sql']);
        self::assertSame(
            [ReadyToBillState::GENERATING, ReadyToBillState::GENERATING_REASON, 1, 5, 1, 6],
            $first['binds']
        );
        $last = self::updates()[array_key_last(self::updates())];
        self::assertSame(ReadyToBillState::SENT, $last['binds'][0]);
    }

    public function testNothingIsMarkedGeneratingWhenNothingIsGenerated(): void
    {
        $this->facts['1-5'] = ['payerPartnerId' => 9];
        $this->service()->process([self::row(5)]);
        foreach (self::updates() as $u) {
            self::assertNotSame(ReadyToBillState::GENERATING, $u['binds'][0]);
        }
    }

    public function testEveryHoldIsReported(): void
    {
        $this->facts['1-5'] = ['fingerprint' => 'changed'];
        $this->facts['1-6'] = ['fingerprint' => 'changed'];
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        self::assertSame(2, $summary['held']);
        self::assertCount(2, $summary['problems']);
    }

    public function testConfigProblemNeedsThePartnerAndCoreUploadQueueing(): void
    {
        self::assertNull(AutoBillService::configProblem(4, '1'));
        self::assertNull(AutoBillService::configProblem(4, true));
        self::assertStringContainsString('X12 partner', (string) AutoBillService::configProblem(0, '1'));
        self::assertStringContainsString('Automatically SFTP', (string) AutoBillService::configProblem(4, '0'));
        self::assertNotNull(AutoBillService::configProblem(4, ''));
        self::assertNotNull(AutoBillService::configProblem(4, null));
    }

    public function testConfigNoticeIsSentAtMostOncePerDay(): void
    {
        self::assertTrue(AutoBillService::configNoticeDue(null, '2026-12-07'));
        self::assertTrue(AutoBillService::configNoticeDue('2026-12-06', '2026-12-07'));
        self::assertFalse(AutoBillService::configNoticeDue('2026-12-07', '2026-12-07'));
    }

    /** Globals and query results that take run() past the cheap checks and the lock. */
    private static function primeRunUpToTheLock(): void
    {
        \ClaimRevStubState::$globals[\OpenEMR\Modules\ClaimRevConnector\GlobalConfig::CONFIG_ENABLE_AUTO_BILL] = '1';
        \ClaimRevStubState::$globals[\OpenEMR\Modules\ClaimRevConnector\GlobalConfig::CONFIG_AUTOMATION_USER] = '7';
        \ClaimRevStubState::$queryResults = [
            null, // isDue: never run
            ['id' => 7, 'username' => 'auto', 'authorized' => 1, 'group_name' => 'Default'], // AutomationUser::resolve
            1, // GET_LOCK
        ];
    }

    /** @return list<string> */
    private static function sqlLog(): array
    {
        return array_column(\ClaimRevStubState::$queries, 'sql');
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

    public function testRunReapsGeneratingRowsRightAfterTakingTheLockEvenWhenConfigIsBroken(): void
    {
        self::primeRunUpToTheLock();
        array_push(
            \ClaimRevStubState::$queryResults,
            true, // reapGenerating
            null, // isDue again, under the lock
            true, // AutomationState::set last run
            0, // claimRevPartnerId: not found, a config problem
            date('Y-m-d') // config notice already sent today
        );
        AutoBillService::run();

        $lock = self::indexOf('GET_LOCK');
        $reap = self::indexOf("WHERE state = ?");
        $partner = self::indexOf('FROM x12_partners');
        self::assertGreaterThan(-1, $lock);
        self::assertSame($lock + 1, $reap, 'reaper runs straight after the lock');
        self::assertGreaterThan($reap, $partner, 'reaper runs before the config check');
        self::assertSame(
            [ReadyToBillState::ERROR, ReadyToBillState::MAX_ATTEMPTS, ReadyToBillState::INTERRUPTED_REASON, ReadyToBillState::GENERATING],
            \ClaimRevStubState::$queries[$reap]['binds']
        );
        self::assertStringContainsString('RELEASE_LOCK', self::sqlLog()[array_key_last(self::sqlLog())]);
    }

    public function testRunNeverReapsWithoutTheLock(): void
    {
        self::primeRunUpToTheLock();
        \ClaimRevStubState::$queryResults[2] = 0; // GET_LOCK refused: another run is live
        AutoBillService::run();
        self::assertSame(-1, self::indexOf('WHERE state = ?'));
        self::assertSame(-1, self::indexOf('RELEASE_LOCK'), 'a lock this call never took is not released');
    }

    public function testRunSwallowsAFailureBeforeTheLockAndReleasesNothing(): void
    {
        \ClaimRevStubState::$globals[\OpenEMR\Modules\ClaimRevConnector\GlobalConfig::CONFIG_ENABLE_AUTO_BILL] = '1';
        \ClaimRevStubState::$queryResults = [new \RuntimeException('db down')]; // isDue
        AutoBillService::run();
        self::assertSame(-1, self::indexOf('RELEASE_LOCK'));
        $errors = array_values(array_filter(\ClaimRevStubState::$logs, fn ($l) => $l['level'] === 'error'));
        self::assertCount(1, $errors);
        self::assertSame('ClaimRev auto-bill run failed', $errors[0]['message']);
    }

    public function testRunReleasesTheLockWhenTheReaperFails(): void
    {
        self::primeRunUpToTheLock();
        \ClaimRevStubState::$queryResults[] = new \RuntimeException('reap failed');
        AutoBillService::run();
        self::assertStringContainsString('RELEASE_LOCK', self::sqlLog()[array_key_last(self::sqlLog())]);
        $errors = array_values(array_filter(\ClaimRevStubState::$logs, fn ($l) => $l['level'] === 'error'));
        self::assertCount(1, $errors);
    }

    public function testClaimsRacedAwayBeforeMarkGeneratingAreNotGenerated(): void
    {
        $this->raced = [6];
        $summary = $this->service()->process([self::row(5), self::row(6), self::row(7)]);
        self::assertCount(1, $this->generated);
        self::assertSame([5, 7], array_column($this->generated[0], 'encounter'));
        self::assertSame(2, $summary['sent']);
        self::assertSame(0, $summary['errors']);
        foreach (self::updates() as $u) {
            if ($u['binds'][0] === ReadyToBillState::GENERATING) {
                continue;
            }
            self::assertNotSame(6, $u['binds'][array_key_last($u['binds'])], 'no outcome is written for the raced row');
        }
    }

    public function testNothingIsGeneratedWhenEveryClaimRacedAway(): void
    {
        $this->raced = [5];
        $summary = $this->service()->process([self::row(5)]);
        self::assertSame([], $this->generated);
        self::assertSame(0, $summary['sent'] + $summary['errors']);
    }
}
