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
        self::assertSame('S', $this->tables->state['zitadel_keys_migrated'] ?? null, 'the marker records where the old key went');
    }

    public function testTheOldRowKeepsItsKeySoARollbackTo22StillSignsIn(): void
    {
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson(['keyId' => 'old'])), 'old', self::encrypt('old-token'));

        self::assertTrue(ZitadelKeyStore::hasKey());

        self::assertSame('old', $this->tables->legacy['zitadel_key_id'] ?? null);
        self::assertSame(self::encrypt(TestKeys::keyFileJson(['keyId' => 'old'])), $this->tables->legacy['zitadel_key'] ?? null);
        foreach (FakeAuthTables::queriesOn(FakeAuthTables::LEGACY) as $sql) {
            self::assertStringNotContainsString('UPDATE', $sql, 'the old row is never written by the move');
        }
    }

    public function testTheOldKeyGoesToProductionWhenTheGlobalIsUnset(): void
    {
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()));

        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame(['P'], array_keys($this->tables->keys));
    }

    public function testMigrationRunsOnceAndLaterRequestsNeverReadTheOldRow(): void
    {
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()));

        ZitadelKeyStore::hasKey();
        ZitadelKeyStore::getKeyInfo();
        self::assertCount(1, self::copies());

        // The next request: the marker is set, so the old row is not even looked at.
        ZitadelKeyStore::resetMemo();
        \ClaimRevStubState::$queries = [];
        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame('111', ZitadelKeyStore::getKeyFile()['keyId']);
        self::assertSame([], self::copies());
        self::assertSame([], FakeAuthTables::queriesOn(FakeAuthTables::LEGACY));
    }

    public function testOnceMigratedTheOldRowsTokenIsNeverUsed(): void
    {
        $this->tables->state['zitadel_keys_migrated'] = 'P';
        $this->tables->putKey('P', self::encrypt(TestKeys::keyFileJson()));
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()), '111', self::encrypt('legacy-token'));

        self::assertNull(ZitadelKeyStore::getCachedToken(), 'only the new row is read for the token');
        ZitadelKeyStore::saveToken('new-token', 43199);

        self::assertSame(self::encrypt('new-token'), $this->tables->keys['P']['access_token']);
        self::assertSame(self::encrypt('legacy-token'), $this->tables->legacy['access_token'] ?? null);
        self::assertSame([], FakeAuthTables::queriesOn(FakeAuthTables::LEGACY));
    }

    public function testAnOldKeyIsNotCopiedOverKeysAlreadyInTheNewTable(): void
    {
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()), 'new');
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()), 'old');

        self::assertFalse(ZitadelKeyStore::hasKey('P'));
        self::assertSame(['S'], array_keys($this->tables->keys));
        self::assertSame('old', $this->tables->legacy['zitadel_key_id'] ?? null, 'the old row is left alone');
        self::assertSame('', $this->tables->state['zitadel_keys_migrated'] ?? null, 'marked done, with no environment of its own');
    }

    public function testAfterAPrepopulatedTableIsEmptiedTheOldKeyIsNeverImported(): void
    {
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()), 'new');
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()), 'old');
        ZitadelKeyStore::hasKey('S');

        ZitadelKeyStore::removeKey('S');
        ZitadelKeyStore::resetMemo();

        self::assertFalse(ZitadelKeyStore::hasKey('P'));
        self::assertSame([], $this->tables->keys);
        self::assertSame([], self::copies());
        self::assertSame('old', $this->tables->legacy['zitadel_key_id'] ?? null, 'that key was never moved, so it is not ours to clear');
    }

    public function testRemovingTheMigratedKeyAlsoClearsTheOldRowAndNothingComesBack(): void
    {
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()), 'old', self::encrypt('old-token'));
        self::assertTrue(ZitadelKeyStore::hasKey('P'));

        ZitadelKeyStore::removeKey('P');

        self::assertSame([], $this->tables->keys);
        self::assertNull($this->tables->legacy['zitadel_key'] ?? null, 'a rollback to 2.2 cannot bring the removed key back');
        self::assertNull($this->tables->legacy['access_token'] ?? null);

        // The next request: no re-import, the environment stays on client credentials.
        ZitadelKeyStore::resetMemo();
        \ClaimRevStubState::$queries = [];
        self::assertFalse(ZitadelKeyStore::hasKey('P'));
        self::assertSame([], self::copies());
    }

    public function testRemovingAnotherEnvironmentsKeyLeavesTheOldRow(): void
    {
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson()), 'old');
        ZitadelKeyStore::hasKey('P');
        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson(['keyId' => 'stg']), 'S');

        ZitadelKeyStore::removeKey('S');

        self::assertSame('old', $this->tables->legacy['zitadel_key_id'] ?? null);
        self::assertTrue(ZitadelKeyStore::hasKey('P'));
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

    public function testAFailedCopyKeepsSigningInWithTheOldKeyAndTriesAgainNextRequest(): void
    {
        $this->tables->failCopy = true;
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson(['keyId' => 'old'])), 'old');

        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame('old', ZitadelKeyStore::getKeyFile()['keyId']);
        self::assertArrayNotHasKey('zitadel_keys_migrated', $this->tables->state, 'not marked: the copy did not happen');

        $this->tables->failCopy = false;
        ZitadelKeyStore::resetMemo();
        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame('old', $this->tables->keys['P']['zitadel_key_id'] ?? null);
        self::assertSame('P', $this->tables->state['zitadel_keys_migrated'] ?? null);
    }

    public function testARequestThatStartedOnTheOldTableSwitchesToTheNewOneWhenTheOldRowEmpties(): void
    {
        $this->tables->withoutKeysTable();
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson(['keyId' => 'old'])), 'old');
        self::assertNull(ZitadelKeyStore::getCachedToken(), 'this request is now reading the old table');

        // Meanwhile another request ran the upgrade, moved the key, then removed and reloaded it.
        \ClaimRevStubState::$missingTables = [];
        $this->tables->putKey('P', self::encrypt(TestKeys::keyFileJson(['keyId' => 'new'])), 'new');
        $this->tables->state['zitadel_keys_migrated'] = 'P';
        $this->tables->legacy = null;

        self::assertTrue(ZitadelKeyStore::hasKey());
        self::assertSame('new', ZitadelKeyStore::getKeyFile()['keyId']);
    }

    public function testAKeySavedBeforeRunUpgradeMovesTheOldKeyFirst(): void
    {
        $this->tables->withoutKeysTable();
        $this->tables->putLegacyKey(self::encrypt(TestKeys::keyFileJson(['keyId' => 'old'])), 'old');

        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson(['keyId' => 'stg']), 'S');

        self::assertSame(['P', 'S'], array_keys($this->tables->keys), 'the old key moved to P before S was saved');
        self::assertSame('old', $this->tables->keys['P']['zitadel_key_id']);
        self::assertSame('stg', $this->tables->keys['S']['zitadel_key_id']);
        self::assertSame('P', $this->tables->state['zitadel_keys_migrated'] ?? null);
        self::assertSame('old', ZitadelKeyStore::getKeyFile('P')['keyId']);
    }

    public function testEnvironmentCodesAreNormalised(): void
    {
        ZitadelKeyStore::saveKeyFile(TestKeys::keyFileJson(['keyId' => 'stg']), ' s ');

        self::assertSame(['S'], array_keys($this->tables->keys));
        self::assertTrue(ZitadelKeyStore::hasKey('s'));
        self::assertSame('stg', ZitadelKeyStore::getKeyFile(' S')['keyId']);
    }

    /** @return list<string> the copy statements run against the new table */
    private static function copies(): array
    {
        return array_values(array_filter(
            FakeAuthTables::queriesOn(FakeAuthTables::KEYS),
            static fn (string $sql): bool => str_starts_with($sql, 'INSERT IGNORE')
        ));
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
