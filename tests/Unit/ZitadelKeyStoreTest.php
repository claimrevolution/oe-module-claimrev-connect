<?php

/**
 * One ZITADEL key per environment: storage, the active environment's key,
 * the lazy move of the 2.2 singleton key, and the fallback to the old table
 * when the new one has not been created yet.
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\FakeAuthTables;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\TestKeys;
use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyStore;
use PHPUnit\Framework\TestCase;

final class ZitadelKeyStoreTest extends TestCase
{
    private FakeAuthTables $tables;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        ZitadelKeyStore::resetMemo();
        $this->tables = new FakeAuthTables();
    }

    private static function encrypt(string $plain): string
    {
        return (new CryptoGen())->encryptStandard($plain);
    }

    private static function activeEnvironment(string $env): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_OPTION_ENVIRONMENT] = $env;
    }

    // --- per-environment storage ------------------------------------------

    public function testEachEnvironmentHasItsOwnKey(): void
    {
        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson(['keyId' => 'prod-key']), 'P');
        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson(['keyId' => 'staging-key']), 'S');

        self::assertSame('prod-key', ZitadelKeyStore::getKeyFile('P')['keyId']);
        self::assertSame('staging-key', ZitadelKeyStore::getKeyFile('S')['keyId']);
        self::assertTrue(ZitadelKeyStore::hasKey('P'));
        self::assertTrue(ZitadelKeyStore::hasKey('S'));
        self::assertFalse(ZitadelKeyStore::hasKey('D'));
    }

    public function testTheKeyIsStoredEncrypted(): void
    {
        $json = TestKeys::keyFileJson();
        ZitadelKeyStore::saveKeyFile($json, 'S');

        self::assertSame(self::encrypt($json), $this->tables->keys['S']['zitadel_key']);
    }

    public function testWithoutAnEnvironmentTheActiveOneIsUsed(): void
    {
        self::activeEnvironment('S');

        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson(['keyId' => 'staging-key']));

        self::assertArrayHasKey('S', $this->tables->keys);
        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame('staging-key', ZitadelKeyStore::getKeyInfo()['keyId'] ?? null);
        self::assertFalse(ZitadelKeyStore::hasKey('P'));
    }

    public function testProductionIsTheActiveEnvironmentWhenTheGlobalIsUnset(): void
    {
        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson());

        self::assertArrayHasKey('P', $this->tables->keys);
    }

    public function testRemovingOneEnvironmentsKeyLeavesTheOthers(): void
    {
        $this->tables->putKey('P', self::encrypt(TestKeys::keyFileJson()));
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()));

        ZitadelKeyStore::removeKey('S');

        self::assertFalse(ZitadelKeyStore::hasKey('S'));
        self::assertTrue(ZitadelKeyStore::hasKey('P'));
    }

    public function testListKeysHasARowForEveryEnvironment(): void
    {
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()), 'staging-key');

        $list = ZitadelKeyStore::listKeys();

        self::assertSame(['P', 'S', 'D'], array_keys($list));
        self::assertNull($list['P']);
        self::assertSame('staging-key', $list['S']['keyId'] ?? null);
        self::assertNull($list['D']);
    }

    public function testTokensAreCachedPerEnvironment(): void
    {
        $this->tables->putKey('P', self::encrypt(TestKeys::keyFileJson()));
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()));

        ZitadelKeyStore::saveToken('staging-token', 43199, 'S');

        self::assertSame('staging-token', ZitadelKeyStore::getCachedToken('S'));
        self::assertNull(ZitadelKeyStore::getCachedToken('P'), "Staging's token is never used for production");
        self::assertSame(self::encrypt('staging-token'), $this->tables->keys['S']['access_token']);
    }

    public function testSavingAKeyDropsThatEnvironmentsCachedToken(): void
    {
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()), '111', self::encrypt('old-token'));

        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson(['keyId' => 'rotated']), 'S');

        self::assertNull(ZitadelKeyStore::getCachedToken('S'));
    }

    public function testHasKeyIsMemoisedPerEnvironment(): void
    {
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()));
        self::assertTrue(ZitadelKeyStore::hasKey('S'));
        $before = count(\ClaimRevStubState::$queries);

        self::assertTrue(ZitadelKeyStore::hasKey('S'));
        self::assertCount($before, \ClaimRevStubState::$queries, 'second S lookup is memoised');

        self::assertFalse(ZitadelKeyStore::hasKey('P'));
        self::assertGreaterThan($before, count(\ClaimRevStubState::$queries), 'P is its own lookup');
    }

    public function testNoKeyForTheEnvironmentIsAnAuthenticationFailure(): void
    {
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()));

        $this->expectException(ClaimRevAuthenticationException::class);
        ZitadelKeyStore::getKeyFile('P');
    }

    public function testAnUnknownEnvironmentIsRejectedOnSave(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson(), 'X');
    }

    // --- migration from the 2.2 singleton -----------------------------------

    public function testTheOldKeyMovesToTheActiveEnvironment(): void
    {
        self::activeEnvironment('S');
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson(['keyId' => 'old'])), 'old', self::encrypt('old-token'));

        self::assertTrue(ZitadelKeyStore::hasKey('S'));

        self::assertSame('old', $this->tables->keys['S']['zitadel_key_id']);
        self::assertSame(self::encrypt('old-token'), $this->tables->keys['S']['access_token'], 'the cached token moves too');
        self::assertFalse(ZitadelKeyStore::hasKey('P'));
        self::assertNull($this->tables->legacy['zitadel_key'] ?? null, "the old row's key is cleared");
        self::assertNull($this->tables->legacy['access_token'] ?? null, "the old row's token is cleared");
    }

    public function testTheOldKeyGoesToProductionWhenTheGlobalIsUnset(): void
    {
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()));

        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame(['P'], array_keys($this->tables->keys));
    }

    public function testMigrationRunsOncePerRequestAndIsIdempotent(): void
    {
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()));

        ZitadelKeyStore::hasKey();
        ZitadelKeyStore::getKeyInfo();
        $copies = array_filter(FakeAuthTables::queriesOn(FakeAuthTables::KEYS), static fn (string $sql): bool => str_starts_with($sql, 'INSERT IGNORE'));
        self::assertCount(1, $copies);

        // The next request: the old row is empty now, so nothing is copied.
        ZitadelKeyStore::resetMemo();
        \ClaimRevStubState::$queries = [];
        self::assertTrue(ZitadelKeyStore::hasKey());
        $copies = array_filter(FakeAuthTables::queriesOn(FakeAuthTables::KEYS), static fn (string $sql): bool => str_starts_with($sql, 'INSERT IGNORE'));
        self::assertCount(0, $copies);
    }

    public function testAnOldKeyIsNotCopiedOverKeysAlreadyInTheNewTable(): void
    {
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()), 'new');
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()), 'old');

        self::assertFalse(ZitadelKeyStore::hasKey('P'));
        self::assertSame(['S'], array_keys($this->tables->keys));
        self::assertSame('old', $this->tables->legacy['zitadel_key_id'] ?? null, 'the old row is left alone');
    }

    public function testMigrationNeverCallsTheNetwork(): void
    {
        // No Guzzle client is involved at all: the move is two statements.
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()));
        ZitadelKeyStore::hasKey();

        foreach (\ClaimRevStubState::$queries as $query) {
            self::assertStringNotContainsString('http', $query['sql']);
        }
    }

    public function testAFailedCopyKeepsSigningInWithTheOldKey(): void
    {
        $this->tables->failCopy = true;
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson(['keyId' => 'old'])), 'old');

        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame('old', ZitadelKeyStore::getKeyFile()['keyId']);
        self::assertSame('old', $this->tables->legacy['zitadel_key_id'] ?? null, 'nothing was cleared');
    }

    // --- before Run Upgrade ---------------------------------------------------

    public function testBeforeTheUpgradeTheOldTableStillSignsIn(): void
    {
        $this->tables->withoutKeysTable();
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson(['keyId' => 'old'])), 'old', self::encrypt('old-token'));

        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame('old', ZitadelKeyStore::getKeyFile()['keyId']);
        self::assertSame('old-token', ZitadelKeyStore::getCachedToken());
        self::assertSame('old', ZitadelKeyStore::listKeys()['P']['keyId'] ?? null);
        self::assertSame([], FakeAuthTables::queriesOn(FakeAuthTables::KEYS));
    }

    public function testBeforeTheUpgradeTheOldKeyOnlyAnswersForTheActiveEnvironment(): void
    {
        $this->tables->withoutKeysTable();
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()));

        self::assertFalse(ZitadelKeyStore::hasKey('S'));
        self::assertNull(ZitadelKeyStore::getCachedToken('S'));
    }

    public function testBeforeTheUpgradeATokenIsCachedInTheOldRow(): void
    {
        $this->tables->withoutKeysTable();
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()));

        ZitadelKeyStore::saveToken('fresh', 43199);

        self::assertSame(self::encrypt('fresh'), $this->tables->legacy['access_token'] ?? null);
    }

    public function testWithNeitherTableThereIsNoKeyAndNoFailingQuery(): void
    {
        $this->tables->withoutKeysTable()->withoutLegacyTable();

        self::assertFalse(ZitadelKeyStore::hasKey());
        self::assertNull(ZitadelKeyStore::getKeyInfo());
        self::assertNull(ZitadelKeyStore::getCachedToken());
        self::assertSame(['P' => null, 'S' => null, 'D' => null], ZitadelKeyStore::listKeys());
        self::assertSame(
            ['EXISTS TABLE mod_claimrev_auth_keys', 'EXISTS TABLE mod_claimrev_auth'],
            array_column(\ClaimRevStubState::$queries, 'sql')
        );
    }

    public function testALookupFailureMeansNoKeyNotACrash(): void
    {
        \ClaimRevStubState::$responder = static function (string $sql): mixed {
            if (str_starts_with($sql, 'EXISTS')) {
                return \ClaimRevStubState::PASS;
            }
            throw new \RuntimeException('database went away');
        };

        self::assertFalse(ZitadelKeyStore::hasKey());
        self::assertNull(ZitadelKeyStore::getKeyInfo());
    }
}
