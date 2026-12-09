<?php

/**
 * How a stored ZITADEL key switches the module's configuration, and the
 * key store's behaviour around a missing table, the memo and encryption.
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\ModuleNotConfiguredException;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\FakeAuthTables;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\TestKeys;
use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyStore;
use PHPUnit\Framework\TestCase;

final class ZitadelConfigTest extends TestCase
{
    private FakeAuthTables $tables;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        ZitadelKeyStore::resetMemo();
        $this->tables = new FakeAuthTables();
    }

    /** Store (or not) a key for the given environment. */
    private function storedKey(bool $present, string $env = 'P'): void
    {
        if ($present) {
            $this->tables->putKey($env, self::encrypt(TestKeys::keyFileJson()));
        }
    }

    private static function encrypt(string $plain): string
    {
        return (new CryptoGen())->encryptStandard($plain);
    }

    // --- GlobalConfig ---------------------------------------------------

    public function testStagingEnvironmentPointsAtTheStagingInstanceAndProject(): void
    {
        $config = new GlobalConfig([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'S']);

        self::assertSame('https://auth-staging.claimrev.com', $config->getZitadelAuthority());
        self::assertSame('394262572515196931', $config->getZitadelProjectId());
        self::assertSame('https://testapi.claimrev.com', $config->getApiServer());
    }

    public function testTheEnvironmentSettingIgnoresCaseAndSpaces(): void
    {
        $config = new GlobalConfig([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => ' s ']);

        self::assertSame('S', $config->getEnvironment());
        self::assertSame('https://testapi.claimrev.com', $config->getApiServer());
        self::assertSame('https://auth-staging.claimrev.com', $config->zitadelInstanceFor('s')['authority']);
    }

    public function testAnUnknownEnvironmentSettingStillHasNoUrls(): void
    {
        $config = new GlobalConfig([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'X']);

        $this->expectException(ModuleNotConfiguredException::class);
        $config->getApiServer();
    }

    public function testProductionIsTheDefaultEnvironment(): void
    {
        $config = new GlobalConfig([]);

        self::assertSame('https://auth.claimrev.com', $config->getZitadelAuthority());
        self::assertSame('394259562464542723', $config->getZitadelProjectId());
    }

    public function testEnvironmentDUsesTheZitadelOverrides(): void
    {
        $config = new GlobalConfig([
            GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'D',
            GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_AUTHORITY => 'https://auth.example.test',
            GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_PROJECT => '42',
        ]);

        self::assertSame('https://auth.example.test', $config->getZitadelAuthority());
        self::assertSame('42', $config->getZitadelProjectId());
    }

    public function testEnvironmentDWithoutAnOverrideIsNotConfigured(): void
    {
        $config = new GlobalConfig([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'D']);

        $this->expectException(ModuleNotConfiguredException::class);
        $config->getZitadelAuthority();
    }

    public function testAStoredKeyIsEnoughToBeConfiguredWithoutClientIdOrSecret(): void
    {
        $this->storedKey(true, 'S');
        $config = new GlobalConfig([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'S']);

        self::assertTrue($config->usesZitadel());
        self::assertTrue($config->isConfigured());
    }

    public function testWithoutAKeyTheB2cCredentialsAreStillRequired(): void
    {
        $this->storedKey(false);
        $config = new GlobalConfig([
            GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'P',
            GlobalConfig::CONFIG_OPTION_CLIENTID => 'abc',
        ]);

        self::assertFalse($config->usesZitadel());
        self::assertFalse($config->isConfigured());
    }

    public function testB2cSitesStayConfiguredExactlyAsBefore(): void
    {
        $this->storedKey(false);
        $config = new GlobalConfig([
            GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'P',
            GlobalConfig::CONFIG_OPTION_CLIENTID => 'abc',
            GlobalConfig::CONFIG_OPTION_CLIENTSECRET => 'encrypted-secret',
        ]);

        self::assertFalse($config->usesZitadel());
        self::assertTrue($config->isConfigured());
    }

    public function testAKeyDoesNotHelpWithoutAnEnvironment(): void
    {
        $config = new GlobalConfig([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => '']);

        self::assertFalse($config->isConfigured());
    }

    public function testAKeyForAnotherEnvironmentDoesNotCount(): void
    {
        $this->storedKey(true, 'S');
        $config = new GlobalConfig([
            GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'P',
            GlobalConfig::CONFIG_OPTION_CLIENTID => 'abc',
        ]);

        self::assertFalse($config->usesZitadel(), 'production has no key, so it falls back to Client ID / Secret');
        self::assertFalse($config->isConfigured());
    }

    public function testTheZitadelInstanceForAnyEnvironmentCanBeLookedUp(): void
    {
        $config = new GlobalConfig([
            GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'P',
            GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_AUTHORITY => 'https://auth.example.test',
            GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_PROJECT => '42',
        ]);

        self::assertSame(['authority' => 'https://auth-staging.claimrev.com', 'projectId' => '394262572515196931'], $config->zitadelInstanceFor('S'));
        self::assertSame(['authority' => 'https://auth.example.test', 'projectId' => '42'], $config->zitadelInstanceFor('D'));
        self::assertSame('P', $config->getEnvironment(), 'looking up another environment does not change this one');
    }

    // --- ZitadelKeyStore ------------------------------------------------

    public function testCachedTokenIsDecrypted(): void
    {
        $this->tables->putKey('P', self::encrypt(TestKeys::keyFileJson()), '111', self::encrypt('eyJ.token.sig'));

        self::assertSame('eyJ.token.sig', ZitadelKeyStore::getCachedToken());
        $tokenReads = array_values(array_filter(
            FakeAuthTables::queriesOn(FakeAuthTables::KEYS),
            static fn (string $sql): bool => str_starts_with($sql, 'SELECT access_token')
        ));
        self::assertStringContainsString('access_token_expires_at > DATE_ADD(NOW()', $tokenReads[0]);
    }

    public function testNoCachedTokenMeansNull(): void
    {
        self::assertNull(ZitadelKeyStore::getCachedToken());
    }

    public function testAnUndecryptableKeyIsAnAuthenticationFailure(): void
    {
        $this->tables->putKey('P', 'not-encrypted-by-this-install');

        $this->expectException(ClaimRevAuthenticationException::class);
        ZitadelKeyStore::getKeyFile();
    }

    public function testNoStoredKeyIsAnAuthenticationFailure(): void
    {
        $this->expectException(ClaimRevAuthenticationException::class);
        ZitadelKeyStore::getKeyFile();
    }

    public function testAnInvalidKeyIsRejectedBeforeTouchingTheDatabase(): void
    {
        try {
            ZitadelKeyStore::saveKeyFile('{"clientId":"cr-x","secret":"pasted the wrong thing"}');
            self::fail('expected the key to be rejected');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], \ClaimRevStubState::$queries);
    }
}
