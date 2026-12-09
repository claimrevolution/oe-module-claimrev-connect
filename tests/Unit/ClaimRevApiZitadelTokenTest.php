<?php

/**
 * ClaimRevApi's ZITADEL token: the cache read, the key read and the token
 * save all use the active environment, never another environment's row.
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\FakeAuthTables;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\TestKeys;
use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyStore;
use PHPUnit\Framework\TestCase;

final class ClaimRevApiZitadelTokenTest extends TestCase
{
    private FakeAuthTables $tables;

    /** @var list<array<string, mixed>> */
    private array $history = [];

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

    /** @param list<Response> $responses */
    private function acquire(string $environment, array $responses): string
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $method = new \ReflectionMethod(ClaimRevApi::class, 'acquireZitadelToken');
        $token = $method->invoke(
            null,
            new GlobalConfig([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => $environment]),
            new Client(['handler' => $stack])
        );
        self::assertIsString($token);
        return $token;
    }

    /** @return list<list<mixed>> the binds of every query on the keys table that starts with $prefix */
    private static function bindsOf(string $prefix): array
    {
        $out = [];
        foreach (\ClaimRevStubState::$queries as $query) {
            if (str_starts_with($query['sql'], $prefix) && str_contains($query['sql'], '`' . FakeAuthTables::KEYS . '`')) {
                $out[] = array_values($query['binds']);
            }
        }
        return $out;
    }

    public function testATokenIsRequestedWithTheActiveEnvironmentsKeyAndCachedThere(): void
    {
        $this->tables->putKey('P', self::encrypt(TestKeys::keyFileJson(['keyId' => 'prod'])), 'prod', self::encrypt('prod-token'));
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson(['keyId' => 'stg'])), 'stg');

        $token = $this->acquire('S', [
            new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"stg-token","expires_in":43199}'),
        ]);

        self::assertSame('stg-token', $token, "production's cached token is never used for staging");
        self::assertSame([['S']], self::bindsOf('SELECT access_token'), 'cache read');
        self::assertSame([['S']], self::bindsOf('SELECT zitadel_key '), 'key read');
        $saves = self::bindsOf('UPDATE');
        self::assertCount(1, $saves);
        self::assertSame('S', $saves[0][2], 'token save');
        self::assertSame(self::encrypt('stg-token'), $this->tables->keys['S']['access_token']);
        self::assertSame(self::encrypt('prod-token'), $this->tables->keys['P']['access_token']);

        $request = $this->history[0]['request'];
        self::assertInstanceOf(Request::class, $request);
        self::assertSame('https://auth-staging.claimrev.com/oauth/v2/token', (string) $request->getUri());
    }

    public function testAFreshCachedTokenForTheActiveEnvironmentIsReused(): void
    {
        $this->tables->putKey('S', self::encrypt(TestKeys::keyFileJson()), '111', self::encrypt('cached-stg'));

        self::assertSame('cached-stg', $this->acquire('S', []));
        self::assertSame([], $this->history);
        self::assertSame([['S']], self::bindsOf('SELECT access_token'));
    }
}
