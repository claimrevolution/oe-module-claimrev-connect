<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\RunUrlServiceRunner;
use PHPUnit\Framework\TestCase;

final class RunUrlServiceRunnerTest extends TestCase
{
    /** @var list<string> services invoked (legacy path) */
    private array $invoked = [];
    private int $affected = 1;
    private int $now = 0;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $this->invoked = [];
        $this->affected = 1;
        $this->now = 0;
    }

    /** @param list<array<string, mixed>> $dueRows */
    private function respondDue(array $dueRows): void
    {
        \ClaimRevStubState::$responder = static fn (string $sql, array $binds): mixed => $sql === RunUrlServiceRunner::DUE_SQL
            ? $dueRows
            : \ClaimRevStubState::PASS;
    }

    private function legacy(): RunUrlServiceRunner
    {
        return new RunUrlServiceRunner(
            null,
            fn (): int => $this->affected,
            function (array $definition): void {
                $this->invoked[] = $definition['name'];
            },
            fn (): int => $this->now
        );
    }

    /** @return list<string> */
    private static function sqlLike(string $fragment): array
    {
        return array_values(array_filter(
            array_column(\ClaimRevStubState::$queries, 'sql'),
            static fn (string $sql): bool => str_contains($sql, $fragment)
        ));
    }

    public function testDueQuerySelectsOnlyActiveDueClaimRevServices(): void
    {
        self::assertStringContainsString("name LIKE 'ClaimRev\\_%'", RunUrlServiceRunner::DUE_SQL);
        self::assertStringContainsString('active = 1', RunUrlServiceRunner::DUE_SQL);
        self::assertStringContainsString('execute_interval > 0', RunUrlServiceRunner::DUE_SQL);
        self::assertStringContainsString('NOW() > next_run', RunUrlServiceRunner::DUE_SQL);
    }

    public function testRunsOnlyDueClaimRevServicesItDefines(): void
    {
        $this->respondDue([
            ['name' => 'ClaimRev_Send', 'execute_interval' => '1'],
            ['name' => 'phimail', 'execute_interval' => '5'],
            ['name' => 'ClaimRevX', 'execute_interval' => '5'],
            ['name' => 'ClaimRev_Unknown', 'execute_interval' => '5'],
            ['name' => 'ClaimRev_Auto_Post', 'execute_interval' => '5'],
        ]);
        $results = $this->legacy()->runDue();
        self::assertSame(['ClaimRev_Send', 'ClaimRev_Auto_Post'], $this->invoked);
        self::assertSame([
            ['name' => 'ClaimRev_Send', 'status' => 'executed'],
            ['name' => 'ClaimRev_Auto_Post', 'status' => 'executed'],
        ], $results);
    }

    public function testLegacyClaimUsesCoresRunningFlagAndReleasesIt(): void
    {
        $this->respondDue([['name' => 'ClaimRev_Send', 'execute_interval' => '1']]);
        $this->legacy()->runDue();

        $claim = array_values(array_filter(\ClaimRevStubState::$queries, static fn (array $q): bool => $q['sql'] === RunUrlServiceRunner::LEGACY_CLAIM_SQL));
        self::assertCount(1, $claim);
        self::assertSame([1, 'ClaimRev_Send'], $claim[0]['binds']);
        self::assertStringContainsString('SET running = 1', RunUrlServiceRunner::LEGACY_CLAIM_SQL);
        self::assertStringContainsString('next_run = NOW() + INTERVAL ? MINUTE', RunUrlServiceRunner::LEGACY_CLAIM_SQL);
        self::assertStringContainsString('running < 1', RunUrlServiceRunner::LEGACY_CLAIM_SQL);
        self::assertStringContainsString('NOW() > next_run', RunUrlServiceRunner::LEGACY_CLAIM_SQL);

        $release = array_values(array_filter(\ClaimRevStubState::$queries, static fn (array $q): bool => $q['sql'] === RunUrlServiceRunner::LEGACY_RELEASE_SQL));
        self::assertCount(1, $release);
        self::assertSame(['ClaimRev_Send'], $release[0]['binds']);
        self::assertGreaterThan($claim[0]['seq'], $release[0]['seq']);
    }

    public function testLostClaimDoesNotRunOrRelease(): void
    {
        $this->respondDue([['name' => 'ClaimRev_Send', 'execute_interval' => '1']]);
        $this->affected = 0;
        $results = $this->legacy()->runDue();
        self::assertSame([], $this->invoked);
        self::assertSame([['name' => 'ClaimRev_Send', 'status' => 'not_due']], $results);
        self::assertSame([], self::sqlLike('SET running = 0'));
    }

    public function testAFailingServiceIsReleasedAndTheNextOneStillRuns(): void
    {
        $this->respondDue([
            ['name' => 'ClaimRev_Send', 'execute_interval' => '1'],
            ['name' => 'ClaimRev_Receive', 'execute_interval' => '240'],
        ]);
        $runner = new RunUrlServiceRunner(
            null,
            static fn (): int => 1,
            function (array $definition): void {
                $this->invoked[] = $definition['name'];
                if ($definition['name'] === 'ClaimRev_Send') {
                    throw new \RuntimeException('upload failed');
                }
            },
            static fn (): int => 0
        );
        $results = $runner->runDue();
        self::assertSame([
            ['name' => 'ClaimRev_Send', 'status' => 'error'],
            ['name' => 'ClaimRev_Receive', 'status' => 'executed'],
        ], $results);
        self::assertCount(2, self::sqlLike('SET running = 0'));
    }

    public function testCoreRunnerIsUsedWhenItExists(): void
    {
        $this->respondDue([
            ['name' => 'ClaimRev_Send', 'execute_interval' => '1'],
            ['name' => 'ClaimRev_Receive', 'execute_interval' => '240'],
        ]);
        $asked = [];
        $runner = new RunUrlServiceRunner(
            static function (string $name) use (&$asked): string {
                $asked[] = $name;
                return 'executed';
            },
            static fn (): int => throw new \LogicException('legacy path must not run'),
            static fn (array $d): never => throw new \LogicException('legacy path must not run'),
            static fn (): int => 0
        );
        $results = $runner->runDue();
        self::assertSame(['ClaimRev_Send', 'ClaimRev_Receive'], $asked);
        self::assertSame('executed', $results[1]['status']);
        self::assertSame([], self::sqlLike('UPDATE background_services'));
    }

    public function testStopsStartingServicesAfterTheDeadline(): void
    {
        $this->respondDue([
            ['name' => 'ClaimRev_Send', 'execute_interval' => '1'],
            ['name' => 'ClaimRev_Receive', 'execute_interval' => '240'],
        ]);
        $runner = new RunUrlServiceRunner(
            null,
            static fn (): int => 1,
            function (array $definition): void {
                $this->invoked[] = $definition['name'];
                $this->now += RunUrlServiceRunner::DEADLINE_SECONDS + 1;
            },
            fn (): int => $this->now
        );
        $results = $runner->runDue();
        self::assertSame(['ClaimRev_Send'], $this->invoked);
        self::assertSame('deferred', $results[1]['status']);
    }

    public function testAShorterDeadlineIsHonoured(): void
    {
        $this->respondDue([
            ['name' => 'ClaimRev_Send', 'execute_interval' => '1'],
            ['name' => 'ClaimRev_Receive', 'execute_interval' => '240'],
        ]);
        $runner = new RunUrlServiceRunner(
            null,
            static fn (): int => 1,
            function (array $definition): void {
                $this->invoked[] = $definition['name'];
                $this->now += 26;
            },
            fn (): int => $this->now
        );
        $results = $runner->runDue(25);
        self::assertSame(['ClaimRev_Send'], $this->invoked);
        self::assertSame('deferred', $results[1]['status']);
    }

    // --- runNow (the dashboard's Send now) ----------------------------------

    /** @param array<string, array<string, mixed>> $rows service row by name; a missing name has no row */
    private function respondNamed(array $rows): void
    {
        \ClaimRevStubState::$responder = static fn (string $sql, array $binds): mixed => $sql === RunUrlServiceRunner::NAMED_SQL
            ? (isset($rows[$binds[0]]) ? [$rows[$binds[0]]] : [])
            : \ClaimRevStubState::PASS;
    }

    public function testRunNowRunsTheNamedServicesInOrderWhetherOrNotTheyAreDue(): void
    {
        $this->respondNamed([
            'ClaimRev_Auto_Bill' => ['name' => 'ClaimRev_Auto_Bill', 'execute_interval' => '5', 'active' => '1'],
            'ClaimRev_Send' => ['name' => 'ClaimRev_Send', 'execute_interval' => '1', 'active' => '1'],
        ]);
        $results = $this->legacy()->runNow(['ClaimRev_Auto_Bill', 'ClaimRev_Send']);
        self::assertSame(['ClaimRev_Auto_Bill', 'ClaimRev_Send'], $this->invoked);
        self::assertSame([
            ['name' => 'ClaimRev_Auto_Bill', 'status' => 'executed'],
            ['name' => 'ClaimRev_Send', 'status' => 'executed'],
        ], $results);

        $claims = array_values(array_filter(\ClaimRevStubState::$queries, static fn (array $q): bool => $q['sql'] === RunUrlServiceRunner::LEGACY_FORCE_CLAIM_SQL));
        self::assertSame([[5, 'ClaimRev_Auto_Bill'], [1, 'ClaimRev_Send']], array_column($claims, 'binds'));
        self::assertStringContainsString('running < 1', RunUrlServiceRunner::LEGACY_FORCE_CLAIM_SQL);
        self::assertStringNotContainsString('next_run <', RunUrlServiceRunner::LEGACY_FORCE_CLAIM_SQL);
        self::assertStringNotContainsString('NOW() > next_run', RunUrlServiceRunner::LEGACY_FORCE_CLAIM_SQL);
        self::assertCount(2, self::sqlLike('SET running = 0'));
    }

    public function testRunNowNeverRunsAServiceAlreadyRunning(): void
    {
        $this->respondNamed(['ClaimRev_Send' => ['name' => 'ClaimRev_Send', 'execute_interval' => '1', 'active' => '1']]);
        $this->affected = 0;
        $results = $this->legacy()->runNow(['ClaimRev_Send']);
        self::assertSame([], $this->invoked);
        self::assertSame([['name' => 'ClaimRev_Send', 'status' => 'already_running']], $results);
        self::assertSame([], self::sqlLike('SET running = 0'));
    }

    public function testRunNowSkipsInactiveMissingAndForeignServices(): void
    {
        $this->respondNamed([
            'ClaimRev_Auto_Bill' => ['name' => 'ClaimRev_Auto_Bill', 'execute_interval' => '5', 'active' => '0'],
            'phimail' => ['name' => 'phimail', 'execute_interval' => '5', 'active' => '1'],
        ]);
        $results = $this->legacy()->runNow(['ClaimRev_Auto_Bill', 'ClaimRev_Send', 'phimail']);
        self::assertSame([], $this->invoked);
        self::assertSame([
            ['name' => 'ClaimRev_Auto_Bill', 'status' => 'skipped'],
            ['name' => 'ClaimRev_Send', 'status' => 'skipped'],
            ['name' => 'phimail', 'status' => 'skipped'],
        ], $results);
        self::assertSame([], self::sqlLike('UPDATE background_services'));
    }

    public function testRunNowForcesCoresRunner(): void
    {
        $this->respondNamed(['ClaimRev_Send' => ['name' => 'ClaimRev_Send', 'execute_interval' => '1', 'active' => '1']]);
        $asked = [];
        $runner = new RunUrlServiceRunner(
            static function (string $name, bool $force) use (&$asked): string {
                $asked[] = [$name, $force];
                return 'executed';
            },
            static fn (): int => throw new \LogicException('legacy path must not run'),
            static fn (array $d): never => throw new \LogicException('legacy path must not run'),
            static fn (): int => 0
        );
        self::assertSame([['name' => 'ClaimRev_Send', 'status' => 'executed']], $runner->runNow(['ClaimRev_Send']));
        self::assertSame([['ClaimRev_Send', true]], $asked);
    }

    public function testRunDueDoesNotForceCoresRunner(): void
    {
        $this->respondDue([['name' => 'ClaimRev_Send', 'execute_interval' => '1']]);
        $forced = null;
        $runner = new RunUrlServiceRunner(
            static function (string $name, bool $force) use (&$forced): string {
                $forced = $force;
                return 'executed';
            },
            static fn (): int => 0,
            static fn (array $d): never => throw new \LogicException('legacy path must not run'),
            static fn (): int => 0
        );
        $runner->runDue();
        self::assertFalse($forced);
    }

    public function testNothingDueRunsNothing(): void
    {
        $this->respondDue([]);
        self::assertSame([], $this->legacy()->runDue());
        self::assertSame([], $this->invoked);
    }
}
