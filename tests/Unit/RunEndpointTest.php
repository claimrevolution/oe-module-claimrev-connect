<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\RunEndpoint;
use OpenEMR\Modules\ClaimRevConnector\RunEndpointState;
use OpenEMR\Modules\ClaimRevConnector\RunUrlSignature;
use PHPUnit\Framework\TestCase;

final class RunEndpointTest extends TestCase
{
    private const SECRET = 'q0Zx3cJb2yH9Kk1WmN4pR7sT8uV5wX6yZ0aB1cD2eF3';
    private const PATH = '/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php';
    private const NOW = 1765400000;

    private FakeRunState $state;
    private int $now = self::NOW;
    /** @var int how many times the services ran */
    private int $runs = 0;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $this->state = new FakeRunState();
        $this->state->enabled = true;
        $this->state->secret = self::SECRET;
        $this->now = self::NOW;
        $this->runs = 0;
    }

    private function endpoint(?\Closure $run = null): RunEndpoint
    {
        return new RunEndpoint(
            $this->state,
            $run ?? function (): array {
                $this->runs++;
                return [['name' => 'ClaimRev_Send', 'status' => 'executed']];
            },
            fn (): int => $this->now
        );
    }

    /** @param array<string, string> $headers */
    private function call(array $headers, string $address = '198.51.100.7', string $path = self::PATH, string $method = 'POST'): array
    {
        return $this->endpoint()->handle($method, $path, $headers, $address);
    }

    /** @return array<string, string> */
    private function signed(string $path = self::PATH, ?int $ts = null, string $secret = self::SECRET): array
    {
        $ts = (string) ($ts ?? $this->now);
        return [
            RunEndpoint::HEADER_TIMESTAMP => $ts,
            RunEndpoint::HEADER_SIGNATURE => RunUrlSignature::compute($secret, $ts, $path),
        ];
    }

    // --- auth --------------------------------------------------------------

    public function testGoodSignatureRunsAndReturns204(): void
    {
        $result = $this->call($this->signed());
        self::assertSame(204, $result['status']);
        self::assertSame('', $result['body']);
        self::assertSame(1, $this->runs);
        self::assertSame(['at' => self::NOW, 'address' => '198.51.100.7', 'result' => RunEndpoint::RESULT_RAN], $this->state->lastCall);
    }

    public function testGoodBearerRuns(): void
    {
        $result = $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::SECRET]);
        self::assertSame(204, $result['status']);
        self::assertSame(1, $this->runs);
    }

    public function testWrongSignatureIs403AndDoesNotRun(): void
    {
        $result = $this->call($this->signed(self::PATH, null, 'wrong-secret'));
        self::assertSame(403, $result['status']);
        self::assertSame(0, $this->runs);
        self::assertSame(RunEndpoint::RESULT_DENIED, $this->state->lastCall['result'] ?? null);
    }

    public function testWrongBearerIs403(): void
    {
        self::assertSame(403, $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer nope'])['status']);
        self::assertSame(0, $this->runs);
    }

    public function testNoAuthIs403(): void
    {
        self::assertSame(403, $this->call([])['status']);
        self::assertSame(0, $this->runs);
    }

    public function testSignatureOutsideTheWindowIs403(): void
    {
        self::assertSame(403, $this->call($this->signed(self::PATH, self::NOW - 301))['status']);
        self::assertSame(403, $this->call($this->signed(self::PATH, self::NOW + 301))['status']);
        self::assertSame(204, $this->call($this->signed(self::PATH, self::NOW - 300))['status']);
    }

    public function testSignatureForAnotherPathIs403(): void
    {
        $headers = $this->signed(self::PATH);
        self::assertSame(403, $this->call($headers, '198.51.100.7', self::PATH . '?site=other')['status']);
    }

    public function testSignatureCoversTheQueryString(): void
    {
        $path = self::PATH . '?site=clinic2';
        self::assertSame(204, $this->call($this->signed($path), '198.51.100.7', $path)['status']);
    }

    public function testSignatureHeadersWinOverAWrongBearer(): void
    {
        $headers = $this->signed() + [RunEndpoint::HEADER_AUTHORIZATION => 'Bearer nope'];
        self::assertSame(204, $this->call($headers)['status']);
    }

    // --- method, disabled ----------------------------------------------------

    public function testNotPostIs405(): void
    {
        $result = $this->call($this->signed(), '198.51.100.7', self::PATH, 'GET');
        self::assertSame(405, $result['status']);
        self::assertSame(0, $this->runs);
    }

    public function testDisabledIs503(): void
    {
        $this->state->enabled = false;
        self::assertSame(503, $this->call($this->signed())['status']);
        self::assertSame(0, $this->runs);
    }

    public function testEnabledWithoutAUsableSecretIs503(): void
    {
        $this->state->secret = null;
        self::assertSame(503, $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer '])['status']);
        self::assertSame(0, $this->runs);
    }

    // --- rate limit ------------------------------------------------------

    public function testSecondRunWithin60SecondsIs429(): void
    {
        self::assertSame(204, $this->call($this->signed())['status']);
        $this->now += 59;
        $result = $this->call($this->signed());
        self::assertSame(429, $result['status']);
        self::assertSame(1, $this->runs);
        self::assertSame(RunEndpoint::RESULT_RATE_LIMITED, $this->state->lastCall['result'] ?? null);
        $this->now += 1;
        self::assertSame(204, $this->call($this->signed())['status']);
        self::assertSame(2, $this->runs);
    }

    public function testRunAlreadyInProgressIs429(): void
    {
        $this->state->locked = true;
        self::assertSame(429, $this->call($this->signed())['status']);
        self::assertSame(0, $this->runs);
    }

    public function testTheRunLockIsReleasedEvenWhenServicesThrow(): void
    {
        $result = $this->endpoint(static function (): array {
            throw new \RuntimeException('database went away');
        })->handle('POST', self::PATH, $this->signed(), '198.51.100.7');
        self::assertSame(500, $result['status']);
        self::assertFalse($this->state->locked);
        self::assertSame(RunEndpoint::RESULT_ERROR, $this->state->lastCall['result'] ?? null);
    }

    public function testRateLimitIsCheckedOnlyAfterAuth(): void
    {
        self::assertSame(204, $this->call($this->signed())['status']);
        self::assertSame(403, $this->call([])['status']);
    }

    // --- failed-auth throttle ----------------------------------------------

    public function testTenFailuresIn10MinutesBlockTheAddressFor15Minutes(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(403, $this->call([], '203.0.113.9')['status']);
            $this->now += 30;
        }
        // Now blocked: even a correct signature is refused without checking.
        $result = $this->call($this->signed(), '203.0.113.9');
        self::assertSame(403, $result['status']);
        self::assertSame(0, $this->runs);
        // Other addresses are unaffected.
        self::assertSame(204, $this->call($this->signed(), '198.51.100.7')['status']);

        $this->now = self::NOW + 9 * 30 + RunEndpoint::BLOCK_SECONDS;
        $this->now += 1;
        self::assertSame(204, $this->call($this->signed(), '203.0.113.9')['status']);
    }

    public function testBlockedCallsAreNotRecordedOrCounted(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->call([], '203.0.113.9');
        }
        $writes = $this->state->failureWrites;
        $this->state->lastCall = null;
        $this->call([], '203.0.113.9');
        self::assertSame($writes, $this->state->failureWrites);
        self::assertNull($this->state->lastCall);
    }

    public function testFailuresSpreadOverMoreThan10MinutesDoNotBlock(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->call([], '203.0.113.9');
            $this->now += 70;
        }
        self::assertSame(204, $this->call($this->signed(), '203.0.113.9')['status']);
    }

    public function testThrottleIsCheckedBeforeDisabled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->call([], '203.0.113.9');
        }
        $this->state->enabled = false;
        self::assertSame(403, $this->call([], '203.0.113.9')['status']);
    }

    // --- pre-bootstrap checks ---------------------------------------------------

    public function testPrecheckRefusesPlainHttpBeforeAnythingElse(): void
    {
        $base = $this->sitesBase();
        self::assertSame(403, RunEndpoint::precheck(false, 'POST', [], $base));
        self::assertSame(403, RunEndpoint::precheck(false, 'GET', [], $base));
        self::assertNull(RunEndpoint::precheck(true, 'POST', [], $base));
    }

    public function testDirectHttpsIsHttps(): void
    {
        self::assertTrue(RunEndpoint::isHttps(['HTTPS' => 'on']));
        self::assertTrue(RunEndpoint::isHttps(['HTTPS' => '1']));
        self::assertTrue(RunEndpoint::isHttps(['HTTPS' => 'ON']));
        self::assertTrue(RunEndpoint::isHttps(['REQUEST_SCHEME' => 'https']));
        self::assertFalse(RunEndpoint::isHttps([]));
        self::assertFalse(RunEndpoint::isHttps(['HTTPS' => 'off']));
        self::assertFalse(RunEndpoint::isHttps(['HTTPS' => '']));
        self::assertFalse(RunEndpoint::isHttps(['REQUEST_SCHEME' => 'http']));
    }

    public function testWebServerHttpsWinsWhateverTheProxyHeadersSay(): void
    {
        self::assertTrue(RunEndpoint::isHttps(['HTTPS' => 'on', 'REQUEST_SCHEME' => 'http', 'HTTP_X_FORWARDED_PROTO' => 'http', 'REMOTE_ADDR' => '203.0.113.9']));
    }

    /** @return iterable<string, array{0: string}> */
    public static function privateProxyAddresses(): iterable
    {
        foreach (['127.0.0.1', '127.255.0.9', '::1', '10.0.0.2', '10.255.255.255', '172.16.0.1', '172.31.255.254', '192.168.1.10', '100.64.0.1', '100.127.255.254', 'fc00::1', 'fd12:3456::1', 'fe80::1', 'febf::1', '::ffff:10.0.0.2'] as $a) {
            yield $a => [$a];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateProxyAddresses')]
    public function testForwardedProtoFromAPrivateOrLoopbackProxyCounts(string $address): void
    {
        self::assertTrue(RunEndpoint::isHttps(['REQUEST_SCHEME' => 'http', 'HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => $address]), $address);
        self::assertTrue(RunEndpoint::isHttps(['HTTP_X_FORWARDED_PROTO' => 'HTTPS', 'REMOTE_ADDR' => $address]), $address);
        self::assertTrue(RunEndpoint::isHttps(['HTTP_X_FORWARDED_PROTO' => 'https, http', 'REMOTE_ADDR' => $address]), $address);
        self::assertTrue(RunEndpoint::isHttps(['HTTP_X_FORWARDED_SSL' => 'on', 'REMOTE_ADDR' => $address]), $address);
        self::assertFalse(RunEndpoint::isHttps(['HTTP_X_FORWARDED_PROTO' => 'http, https', 'REMOTE_ADDR' => $address]), $address);
        self::assertFalse(RunEndpoint::isHttps(['HTTP_X_FORWARDED_PROTO' => 'http', 'REMOTE_ADDR' => $address]), $address);
        self::assertFalse(RunEndpoint::isHttps(['REMOTE_ADDR' => $address]), $address);
    }

    /** @return iterable<string, array{0: string}> */
    public static function publicAddresses(): iterable
    {
        foreach (['203.0.113.9', '8.8.8.8', '172.32.0.1', '172.15.255.255', '100.63.255.255', '100.128.0.1', '11.0.0.1', '192.169.0.1', '2001:db8::1', 'fec0::1', '::ffff:8.8.8.8', '', 'not-an-ip'] as $a) {
            yield $a === '' ? 'empty' : $a => [$a];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicAddresses')]
    public function testForwardedProtoFromAPublicAddressIsIgnored(string $address): void
    {
        self::assertFalse(RunEndpoint::isHttps(['REQUEST_SCHEME' => 'http', 'HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => $address]), $address);
        self::assertFalse(RunEndpoint::isHttps(['HTTP_X_FORWARDED_SSL' => 'on', 'REMOTE_ADDR' => $address]), $address);
    }

    public function testForwardedHeadersWithoutRemoteAddrAreIgnored(): void
    {
        self::assertFalse(RunEndpoint::isHttps(['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_SSL' => 'on']));
    }

    public function testPrecheckRejectsNonPost(): void
    {
        self::assertSame(405, RunEndpoint::precheck(true, 'GET', [], __DIR__));
        self::assertSame(405, RunEndpoint::precheck(true, 'HEAD', [], __DIR__));
    }

    public function testPrecheckRejectsAnyQueryStringKey(): void
    {
        foreach (['key', 'secret', 'token', 'signature', 'sig', 'auth', 'x'] as $param) {
            self::assertSame(403, RunEndpoint::precheck(true, 'POST', [$param => self::SECRET], __DIR__), $param);
        }
        self::assertSame(403, RunEndpoint::precheck(true, 'POST', ['site' => 'default', 'key' => self::SECRET], __DIR__));
    }

    public function testPrecheckAcceptsNoQueryOrAnExistingSite(): void
    {
        $base = $this->sitesBase();
        self::assertNull(RunEndpoint::precheck(true, 'POST', [], $base));
        self::assertNull(RunEndpoint::precheck(true, 'POST', ['site' => 'default'], $base));
        self::assertNull(RunEndpoint::precheck(true, 'POST', ['site' => 'clinic-2'], $base));
    }

    public function testSiteMustNameAnExistingSiteDirectory(): void
    {
        $base = $this->sitesBase();
        self::assertTrue(RunEndpoint::validSite('default', $base));
        self::assertTrue(RunEndpoint::validSite('clinic-2', $base));
        self::assertFalse(RunEndpoint::validSite('nosuchsite', $base));
        self::assertFalse(RunEndpoint::validSite('nosqlconf', $base));
        foreach (['', '..', '../default', 'default/', 'de fault', 'default%00', '.hidden', 'a_b', str_repeat('a', 65)] as $bad) {
            self::assertFalse(RunEndpoint::validSite($bad, $base), "site '$bad'");
        }
        self::assertSame(403, RunEndpoint::precheck(true, 'POST', ['site' => 'nosuchsite'], $base));
        self::assertSame(403, RunEndpoint::precheck(true, 'POST', ['site' => '../default'], $base));
        self::assertSame(403, RunEndpoint::precheck(true, 'POST', ['site' => ['default']], $base));
    }

    public function testSiteToLoadDefaultsToDefault(): void
    {
        self::assertSame('default', RunEndpoint::siteFrom([]));
        self::assertSame('clinic-2', RunEndpoint::siteFrom(['site' => 'clinic-2']));
    }

    public function testHeadersAreReadFromServerVariables(): void
    {
        $headers = RunEndpoint::headersFrom([
            'HTTP_X_CLAIMREV_TIMESTAMP' => '1765400000',
            'HTTP_X_CLAIMREV_SIGNATURE' => 'abc',
            'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer x',
            'HTTP_COOKIE' => 'ignored',
        ]);
        self::assertSame([
            RunEndpoint::HEADER_TIMESTAMP => '1765400000',
            RunEndpoint::HEADER_SIGNATURE => 'abc',
            RunEndpoint::HEADER_AUTHORIZATION => 'Bearer x',
        ], $headers);
    }

    public function testAddressFollowsCoresIpString(): void
    {
        self::assertSame('198.51.100.7', RunEndpoint::addressFrom(['REMOTE_ADDR' => '198.51.100.7']));
        self::assertSame('10.0.0.2 (203.0.113.9)', RunEndpoint::addressFrom(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']));
        self::assertSame(100, strlen(RunEndpoint::addressFrom(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => str_repeat('1', 300)])));
    }

    private function sitesBase(): string
    {
        $base = sys_get_temp_dir() . '/claimrev-sites-' . getmypid();
        foreach (['default', 'clinic-2'] as $site) {
            @mkdir($base . '/' . $site, 0777, true);
            touch($base . '/' . $site . '/sqlconf.php');
        }
        @mkdir($base . '/nosqlconf', 0777, true);
        return $base;
    }
}

/** In-memory RunEndpointState. */
final class FakeRunState implements RunEndpointState
{
    public bool $enabled = false;
    public ?string $secret = null;
    public bool $locked = false;
    public ?int $lastRun = null;
    /** @var array{at: int, address: string, result: string}|null */
    public ?array $lastCall = null;
    /** @var array<string, array{n: int, since: int, until: int}> */
    public array $failures = [];
    public int $failureWrites = 0;

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function secret(): ?string
    {
        return $this->secret;
    }

    public function failures(string $address): ?array
    {
        return $this->failures[$address] ?? null;
    }

    public function saveFailures(string $address, array $failures): void
    {
        $this->failureWrites++;
        $this->failures[$address] = $failures;
    }

    public function tryBeginRun(int $now, int $minGapSeconds): bool
    {
        if ($this->locked) {
            return false;
        }
        if ($this->lastRun !== null && $now - $this->lastRun < $minGapSeconds) {
            return false;
        }
        $this->locked = true;
        $this->lastRun = $now;
        return true;
    }

    public function endRun(): void
    {
        $this->locked = false;
    }

    public function recordCall(int $now, string $address, string $result): void
    {
        $this->lastCall = ['at' => $now, 'address' => $address, 'result' => $result];
    }
}
