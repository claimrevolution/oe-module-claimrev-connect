<?php

/**
 * Reading and switching the active ClaimRev environment
 * (the oe_claimrev_config_environment global).
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevEnvironment;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\FakeAuthTables;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\TestKeys;
use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyStore;
use PHPUnit\Framework\TestCase;

final class ClaimRevEnvironmentTest extends TestCase
{
    private FakeAuthTables $tables;

    /** @var mixed */
    private $savedGlobal;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        ZitadelKeyStore::resetMemo();
        $this->tables = new FakeAuthTables();
        $this->savedGlobal = $GLOBALS[GlobalConfig::CONFIG_OPTION_ENVIRONMENT] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->savedGlobal === null) {
            unset($GLOBALS[GlobalConfig::CONFIG_OPTION_ENVIRONMENT]);
        } else {
            $GLOBALS[GlobalConfig::CONFIG_OPTION_ENVIRONMENT] = $this->savedGlobal;
        }
    }

    public function testTheActiveEnvironmentComesFromTheGlobal(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_OPTION_ENVIRONMENT] = 'S';

        self::assertSame('S', ClaimRevEnvironment::active());
    }

    public function testProductionIsTheDefault(): void
    {
        self::assertSame('P', ClaimRevEnvironment::active());
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_OPTION_ENVIRONMENT] = '';
        self::assertSame('P', ClaimRevEnvironment::active());
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_OPTION_ENVIRONMENT] = 'nonsense';
        self::assertSame('P', ClaimRevEnvironment::active());
    }

    public function testSwitchingWritesTheGlobalsTableAndThisRequestsGlobals(): void
    {
        ClaimRevEnvironment::switchTo('S');

        self::assertSame(['oe_claimrev_config_environment' => 'S'], $this->tables->globals);
        self::assertSame(['oe_claimrev_config_environment' => 0], $this->tables->globalIndexes, 'core reads gl_index 0');
        $write = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('INSERT INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?)', $write['sql']);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE gl_value', $write['sql']);
        self::assertSame('S', $GLOBALS[GlobalConfig::CONFIG_OPTION_ENVIRONMENT]);
        self::assertSame('S', OEGlobalsBag::getInstance()->get(GlobalConfig::CONFIG_OPTION_ENVIRONMENT));
        self::assertSame('S', ClaimRevEnvironment::active());
    }

    public function testSwitchingForgetsTheOldEnvironmentsKeyAnswer(): void
    {
        $this->tables->putKey('P', (new CryptoGen())->encryptStandard(TestKeys::keyFileJson()));
        self::assertTrue(ZitadelKeyStore::hasKey());

        ClaimRevEnvironment::switchTo('S');

        self::assertFalse(ZitadelKeyStore::hasKey(), 'S has no key, so the module falls back to the client secret');
        self::assertFalse((new GlobalConfig([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'S']))->usesZitadel());
    }

    public function testAnUnknownEnvironmentIsRefused(): void
    {
        try {
            ClaimRevEnvironment::switchTo('X');
            self::fail('expected the environment to be refused');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], \ClaimRevStubState::$queries);
    }

    public function testCodesIgnoreCaseAndSpaces(): void
    {
        self::assertSame('S', ClaimRevEnvironment::canonical(' s '));
        self::assertTrue(ClaimRevEnvironment::isValid('d'));
        self::assertNull(ClaimRevEnvironment::canonical('X'));
        self::assertNull(ClaimRevEnvironment::canonical(null));
        self::assertSame('P', ClaimRevEnvironment::normalize(' x '));
        self::assertSame('Staging', ClaimRevEnvironment::name('s'));

        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_OPTION_ENVIRONMENT] = 'd ';
        self::assertSame('D', ClaimRevEnvironment::active());
    }

    public function testSwitchingStoresTheCanonicalCode(): void
    {
        ClaimRevEnvironment::switchTo(' s');

        self::assertSame(['oe_claimrev_config_environment' => 'S'], $this->tables->globals);
        self::assertSame('S', $GLOBALS[GlobalConfig::CONFIG_OPTION_ENVIRONMENT]);
    }

    // --- switch guards -------------------------------------------------------

    /** @param array<string, string> $globals */
    private static function config(array $globals = []): GlobalConfig
    {
        return new GlobalConfig($globals + [GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'P']);
    }

    /** @return array<string, string> */
    private static function clientCredentials(): array
    {
        return [
            GlobalConfig::CONFIG_OPTION_CLIENTID => 'client',
            GlobalConfig::CONFIG_OPTION_CLIENTSECRET => (new CryptoGen())->encryptStandard('secret'),
        ];
    }

    /** @return array<string, string> */
    private static function customUrls(bool $zitadel, bool $b2c): array
    {
        $urls = [GlobalConfig::CONFIG_OPTION_DEV_API_URL => 'https://api.example.test'];
        if ($zitadel) {
            $urls[GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_AUTHORITY] = 'https://auth.example.test';
            $urls[GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_PROJECT] = '42';
        }
        if ($b2c) {
            $urls[GlobalConfig::CONFIG_OPTION_DEV_AUTHORITY] = 'https://login.example.test/token';
            $urls[GlobalConfig::CONFIG_OPTION_DEV_SCOPE] = 'api://example/.default';
        }
        return $urls;
    }

    public function testAnEnvironmentWithAKeyCanBeSwitchedTo(): void
    {
        $this->tables->putKey('S', (new CryptoGen())->encryptStandard(TestKeys::keyFileJson()));

        self::assertNull(ClaimRevEnvironment::switchBlocker('S', self::config()));
    }

    public function testAnEnvironmentWithoutAKeyOrClientCredentialsIsRefused(): void
    {
        self::assertSame(ClaimRevEnvironment::BLOCKED_NO_CREDENTIALS, ClaimRevEnvironment::switchBlocker('S', self::config()));
        self::assertSame(
            ClaimRevEnvironment::BLOCKED_NO_CREDENTIALS,
            ClaimRevEnvironment::switchBlocker('S', self::config([GlobalConfig::CONFIG_OPTION_CLIENTID => 'client'])),
            'a Client ID alone is not enough'
        );
    }

    public function testAnEnvironmentWithoutAKeyIsAllowedOnClientCredentials(): void
    {
        self::assertNull(ClaimRevEnvironment::switchBlocker('S', self::config(self::clientCredentials())));
    }

    public function testCustomWithAKeyNeedsItsZitadelInstance(): void
    {
        $this->tables->putKey('D', (new CryptoGen())->encryptStandard(TestKeys::keyFileJson()));

        self::assertSame(
            ClaimRevEnvironment::BLOCKED_CUSTOM_NOT_CONFIGURED,
            ClaimRevEnvironment::switchBlocker('D', self::config(self::customUrls(false, true)))
        );
        self::assertSame(
            ClaimRevEnvironment::BLOCKED_CUSTOM_NOT_CONFIGURED,
            ClaimRevEnvironment::switchBlocker('D', self::config([GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_AUTHORITY => 'https://auth.example.test', GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_PROJECT => '42'])),
            'and its API URL'
        );
        self::assertNull(ClaimRevEnvironment::switchBlocker('D', self::config(self::customUrls(true, false))));
    }

    public function testCustomWithoutAKeyNeedsItsSignInUrlsAndClientCredentials(): void
    {
        self::assertSame(
            ClaimRevEnvironment::BLOCKED_CUSTOM_NOT_CONFIGURED,
            ClaimRevEnvironment::switchBlocker('D', self::config(self::customUrls(true, false) + self::clientCredentials()))
        );
        self::assertSame(
            ClaimRevEnvironment::BLOCKED_NO_CREDENTIALS,
            ClaimRevEnvironment::switchBlocker('D', self::config(self::customUrls(false, true)))
        );
        self::assertNull(ClaimRevEnvironment::switchBlocker('D', self::config(self::customUrls(false, true) + self::clientCredentials())));
    }

    public function testTheGuardNeverWrites(): void
    {
        ClaimRevEnvironment::switchBlocker('S', self::config());
        ClaimRevEnvironment::switchBlocker('d', self::config());

        self::assertSame([], $this->tables->globals);
        self::assertArrayNotHasKey(GlobalConfig::CONFIG_OPTION_ENVIRONMENT, \ClaimRevStubState::$globals);
    }

    public function testTheGuardRefusesAnUnknownEnvironment(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ClaimRevEnvironment::switchBlocker('X', self::config());
    }

    public function testEnvironmentNames(): void
    {
        self::assertSame('Staging', ClaimRevEnvironment::name('S'));
        self::assertSame('Custom (D)', ClaimRevEnvironment::name('D'));
        self::assertSame(['P', 'S', 'D'], ClaimRevEnvironment::CODES);
    }
}
