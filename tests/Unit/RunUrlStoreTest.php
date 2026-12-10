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
    private int $failRows = 0;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $this->rows = [];
        $this->lockFree = true;
        $this->failRows = 0;
        \ClaimRevStubState::$responder = function (string $sql, array $binds): mixed {
            if (str_starts_with($sql, 'SELECT COUNT(*)')) {
                return $this->failRows;
            }
            if (str_contains($sql, 'GET_LOCK')) {
                return $this->lockFree ? 1 : 0;
            }
            if (str_starts_with($sql, 'SELECT `value` FROM mod_claimrev_automation_state')) {
                return $this->rows[(string) $binds[0]] ?? null;
            }
            if ($sql === RunUrlStore::SAVE_SIGNED_SQL) {
                $name = (string) $binds[0];
                if ((int) ($this->rows[$name] ?? 0) < (int) $binds[1]) {
                    $this->rows[$name] = (string) $binds[1];
                }
                return true;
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

    public function testEnableRefusesWhenAlreadyOn(): void
    {
        $store = new RunUrlStore();
        $first = $store->enable();
        try {
            $store->enable();
            self::fail('enable() rotated the secret silently');
        } catch (\LogicException) {
        }
        self::assertSame($first, $store->secret());
    }

    public function testRegenerateReplacesTheSecretAndKeepsTheOldOneFor10Minutes(): void
    {
        $store = new RunUrlStore();
        $first = $store->enable();
        $second = $store->regenerate(1000);
        self::assertNotSame($first, $second);
        self::assertSame($second, $store->secret());
        self::assertSame($first, $store->graceSecret(1000));
        self::assertSame($first, $store->graceSecret(1000 + RunUrlStore::GRACE_SECONDS - 1));
        self::assertNull($store->graceSecret(1000 + RunUrlStore::GRACE_SECONDS));
        self::assertSame(1600, $store->graceUntil(1000));
        self::assertNull($store->graceUntil(1600));
        // The grace secret is stored encrypted.
        self::assertStringNotContainsString($first, $this->rows[AutomationState::RUN_URL_PREV_SECRET]);
        self::assertLessThanOrEqual(AutomationState::LEGACY_VALUE_MAX, strlen($this->rows[AutomationState::RUN_URL_PREV_SECRET]));
    }

    public function testNoGraceSecretBeforeAnyRegenerate(): void
    {
        $store = new RunUrlStore();
        $store->enable();
        self::assertNull($store->graceSecret(0));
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
        self::assertArrayNotHasKey(AutomationState::RUN_URL_PREV_SECRET, $this->rows);
    }

    public function testDisableAlsoForgetsTheGraceSecret(): void
    {
        $store = new RunUrlStore();
        $store->enable();
        $store->regenerate(1000);
        $store->disable();
        self::assertNull($store->graceSecret(1000));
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

    public function testNoNewCounterIsWrittenPastTheCap(): void
    {
        $store = new RunUrlStore();
        $this->failRows = RunUrlStore::FAIL_ROWS_MAX + 1;
        $store->saveFailures('203.0.113.9', ['n' => 1, 'since' => 100, 'until' => 0]);
        self::assertNull($store->failures('203.0.113.9'));
        // At the cap, and for an address that already has a row, it is still written.
        $this->failRows = RunUrlStore::FAIL_ROWS_MAX;
        $store->saveFailures('203.0.113.9', ['n' => 1, 'since' => 100, 'until' => 0]);
        $this->failRows = RunUrlStore::FAIL_ROWS_MAX + 50;
        $store->saveFailures('203.0.113.9', ['n' => 2, 'since' => 100, 'until' => 0]);
        self::assertSame(2, $store->failures('203.0.113.9')['n'] ?? null);
    }

    public function testRunUrlBookkeepingWritesSkipTheAuditLog(): void
    {
        $store = new RunUrlStore();
        $store->saveFailures('203.0.113.9', ['n' => 1, 'since' => 100, 'until' => 0]);
        $store->recordCall(1, '203.0.113.9', 'ran');
        $store->recordDenied(1, '203.0.113.9');
        $store->saveSignedTimestamp(1);
        self::assertTrue($store->tryBeginRun(1000, 60));
        $store->endRun();
        $store->saveStatus('https://emr.example.com/run.php', ['state' => 'ok'], 1);
        $writes = array_filter(
            \ClaimRevStubState::$queries,
            static fn (array $q): bool => str_starts_with($q['sql'], 'INSERT') || str_starts_with($q['sql'], 'DELETE')
        );
        self::assertCount(7, $writes);
        foreach ($writes as $q) {
            self::assertTrue($q['noLog'], $q['sql']);
        }
    }

    public function testSetupChangesStayAudited(): void
    {
        $store = new RunUrlStore();
        $store->enable();
        foreach (\ClaimRevStubState::$queries as $q) {
            if (str_starts_with($q['sql'], 'INSERT')) {
                self::assertFalse($q['noLog'], (string) $q['binds'][0]);
            }
        }
    }

    public function testDeniedCallsAreRecordedSeparately(): void
    {
        $store = new RunUrlStore();
        $store->recordCall(100, '198.51.100.7', 'ran');
        $store->recordDenied(200, '203.0.113.9');
        self::assertSame(['at' => 100, 'address' => '198.51.100.7', 'result' => 'ran'], $store->lastCall());
        self::assertSame(['at' => 200, 'address' => '203.0.113.9'], $store->lastDenied());
    }

    public function testSignedTimestampRoundTrips(): void
    {
        $store = new RunUrlStore();
        self::assertSame(0, $store->lastSignedTimestamp());
        $store->saveSignedTimestamp(1765400000);
        self::assertSame(1765400000, $store->lastSignedTimestamp());
    }

    public function testSignedTimestampNeverDecreasesAndIsOneUnloggedStatement(): void
    {
        $store = new RunUrlStore();
        $store->saveSignedTimestamp(2000);
        $store->saveSignedTimestamp(1500);
        self::assertSame(2000, $store->lastSignedTimestamp());
        $writes = array_values(array_filter(
            \ClaimRevStubState::$queries,
            static fn (array $q): bool => $q['sql'] === RunUrlStore::SAVE_SIGNED_SQL
        ));
        self::assertCount(2, $writes);
        self::assertSame([AutomationState::RUN_URL_LAST_SIGNED, '1500'], $writes[1]['binds']);
        self::assertTrue($writes[1]['noLog']);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE value = IF(CAST(value AS UNSIGNED) < CAST(VALUES(value) AS UNSIGNED)', RunUrlStore::SAVE_SIGNED_SQL);
    }

    public function testStatusIsCachedFor90SecondsPerUrl(): void
    {
        $store = new RunUrlStore();
        $url = 'https://emr.example.com/run.php';
        self::assertNull($store->cachedStatus($url, 1000));
        $store->saveStatus($url, ['state' => 'ok', 'paused' => false], 1000);
        self::assertSame(['state' => 'ok', 'paused' => false], $store->cachedStatus($url, 1089));
        self::assertNull($store->cachedStatus($url, 1090));
        self::assertNull($store->cachedStatus('https://other.example.com/run.php', 1001));
        $store->saveRegistration($url, 'now');
        self::assertNull($store->cachedStatus($url, 1001));
    }

    public function testRegisteredRunUrl(): void
    {
        $store = new RunUrlStore();
        self::assertNull($store->registeredRunUrl());
        $store->saveRegistration('https://emr.example.com/run.php?site=a', 'now');
        self::assertSame('https://emr.example.com/run.php?site=a', $store->registeredRunUrl());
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
