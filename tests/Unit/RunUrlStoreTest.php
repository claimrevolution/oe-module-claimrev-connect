<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use OpenEMR\Modules\ClaimRevConnector\RunUrlStore;
use PHPUnit\Framework\TestCase;

final class RunUrlStoreTest extends TestCase
{
    /** @var array<string, string> the automation_state rows */
    private array $rows = [];
    private bool $lockFree = true;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $this->rows = [];
        $this->lockFree = true;
        \ClaimRevStubState::$responder = function (string $sql, array $binds): mixed {
            if (str_contains($sql, 'GET_LOCK')) {
                return $this->lockFree ? 1 : 0;
            }
            if (str_starts_with($sql, 'SELECT `value` FROM mod_claimrev_automation_state')) {
                return $this->rows[(string) $binds[0]] ?? null;
            }
            if (str_starts_with($sql, 'INSERT INTO mod_claimrev_automation_state')) {
                $this->rows[(string) $binds[0]] = (string) $binds[1];
                return true;
            }
            if (str_starts_with($sql, 'DELETE FROM mod_claimrev_automation_state WHERE `name` = ?')) {
                unset($this->rows[(string) $binds[0]]);
                return true;
            }
            return \ClaimRevStubState::PASS;
        };
    }

    public function testOffByDefault(): void
    {
        $store = new RunUrlStore();
        self::assertFalse($store->isEnabled());
        self::assertNull($store->secret());
    }

    public function testEnableGeneratesAnEncryptedSecretAndShowsItOnce(): void
    {
        $store = new RunUrlStore();
        $secret = $store->enable();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $secret);
        self::assertTrue($store->isEnabled());
        // Stored encrypted, never as plaintext.
        $stored = $this->rows[AutomationState::RUN_URL_SECRET];
        self::assertStringStartsWith(CryptoGen::PREFIX, $stored);
        self::assertStringNotContainsString($secret, $stored);
        // The stored form decrypts to the same base64url text that was shown.
        self::assertSame($secret, $store->secret());
    }

    public function testRegenerateReplacesTheSecret(): void
    {
        $store = new RunUrlStore();
        $first = $store->enable();
        $second = $store->regenerate();
        self::assertNotSame($first, $second);
        self::assertSame($second, $store->secret());
    }

    public function testDisableForgetsTheSecretAndRegistration(): void
    {
        $store = new RunUrlStore();
        $store->enable();
        $store->saveRegistration('https://emr.example.com/run.php', '2026-12-10 10:00:00');
        $store->disable();
        self::assertFalse($store->isEnabled());
        self::assertNull($store->secret());
        self::assertNull($store->registration());
        self::assertArrayNotHasKey(AutomationState::RUN_URL_SECRET, $this->rows);
    }

    public function testUndecryptableSecretIsNotUsable(): void
    {
        $this->rows[AutomationState::RUN_URL_ENABLED] = '1';
        $this->rows[AutomationState::RUN_URL_SECRET] = 'garbage';
        self::assertNull((new RunUrlStore())->secret());
    }

    public function testFailuresAreKeyedByAHashOfTheAddress(): void
    {
        $store = new RunUrlStore();
        $store->saveFailures('203.0.113.9', ['n' => 3, 'since' => 100, 'until' => 0]);
        self::assertSame(['n' => 3, 'since' => 100, 'until' => 0], $store->failures('203.0.113.9'));
        self::assertNull($store->failures('198.51.100.7'));
        foreach (array_keys($this->rows) as $name) {
            self::assertStringNotContainsString('203.0.113.9', $name);
            self::assertLessThanOrEqual(64, strlen($name));
            self::assertStringStartsWith(AutomationState::RUN_URL_FAIL_PREFIX, $name);
        }
    }

    public function testSavingFailuresPrunesOldCounters(): void
    {
        (new RunUrlStore())->saveFailures('203.0.113.9', ['n' => 1, 'since' => 100, 'until' => 0]);
        $prune = array_values(array_filter(
            \ClaimRevStubState::$queries,
            static fn (array $q): bool => str_contains($q['sql'], 'DELETE') && str_contains($q['sql'], 'LIKE')
        ));
        self::assertCount(1, $prune);
        self::assertSame(['run\_url\_fail\_%'], $prune[0]['binds']);
    }

    public function testCorruptFailureRowIsIgnored(): void
    {
        $store = new RunUrlStore();
        $store->saveFailures('203.0.113.9', ['n' => 1, 'since' => 100, 'until' => 0]);
        foreach (array_keys($this->rows) as $name) {
            if (str_starts_with($name, AutomationState::RUN_URL_FAIL_PREFIX)) {
                $this->rows[$name] = 'not json';
            }
        }
        self::assertNull($store->failures('203.0.113.9'));
    }

    public function testTryBeginRunHonoursTheGapAndTheLock(): void
    {
        $store = new RunUrlStore();
        self::assertTrue($store->tryBeginRun(1000, 60));
        $store->endRun();
        self::assertSame('1000', $this->rows[AutomationState::RUN_URL_LAST_RUN]);
        self::assertFalse($store->tryBeginRun(1059, 60));
        self::assertTrue($store->tryBeginRun(1060, 60));
        $store->endRun();

        $this->lockFree = false;
        self::assertFalse($store->tryBeginRun(5000, 60));
    }

    public function testRejectedRunReleasesTheLock(): void
    {
        $store = new RunUrlStore();
        $this->rows[AutomationState::RUN_URL_LAST_RUN] = '1000';
        self::assertFalse($store->tryBeginRun(1010, 60));
        $released = array_filter(\ClaimRevStubState::$queries, static fn (array $q): bool => str_contains($q['sql'], 'RELEASE_LOCK'));
        self::assertCount(1, $released);
    }

    public function testRecordsAndReadsTheLastCall(): void
    {
        $store = new RunUrlStore();
        $store->recordCall(1765400000, '198.51.100.7', 'ran');
        self::assertSame(['at' => 1765400000, 'address' => '198.51.100.7', 'result' => 'ran'], $store->lastCall());
    }

    public function testRegistrationRoundTrips(): void
    {
        $store = new RunUrlStore();
        self::assertNull($store->registration());
        $store->saveRegistration('https://emr.example.com/run.php', '2026-12-10 10:00:00');
        self::assertSame(['runUrl' => 'https://emr.example.com/run.php', 'at' => '2026-12-10 10:00:00'], $store->registration());
        $store->clearRegistration();
        self::assertNull($store->registration());
    }

    public function testDeleteRemovesTheRow(): void
    {
        AutomationState::delete('x');
        $last = end(\ClaimRevStubState::$queries);
        self::assertIsArray($last);
        self::assertSame('DELETE FROM mod_claimrev_automation_state WHERE `name` = ?', $last['sql']);
        self::assertSame(['x'], $last['binds']);
    }
}
