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
    private const OLD_SECRET = 'Zz9Yy8Xx7Ww6Vv5Uu4Tt3Ss2Rr1Qq0Pp9Oo8Nn7Mm6L';
    private const PATH = '/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php';
    private const NOW = 1765400000;

    private FakeRunState $state;
    private int $now = self::NOW;
    /** @var int how many times the services ran */
    private int $runs = 0;
    /** @var list<string> accept / run, in order */
    private array $events = [];
    private bool $detached = true;
    private ?int $deadline = null;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $this->state = new FakeRunState();
        $this->state->enabled = true;
        $this->state->secret = self::SECRET;
        $this->now = self::NOW;
        $this->runs = 0;
        $this->events = [];
        $this->detached = true;
        $this->deadline = null;
    }

    /** @param list<array{name: string, status: string}> $results */
    private function endpoint(?\Closure $run = null, array $results = [['name' => 'ClaimRev_Send', 'status' => 'executed']]): RunEndpoint
    {
        return new RunEndpoint(
            $this->state,
            $run ?? function (int $deadline) use ($results): array {
                $this->events[] = 'run';
                $this->deadline = $deadline;
                $this->runs++;
                return $results;
            },
            fn (): int => $this->now,
            function (): bool {
                $this->events[] = 'accept';
                return $this->detached;
            }
        );
    }

    /** @param array<string, string> $headers */
    private function call(array $headers, string $address = '198.51.100.7', string $path = self::PATH, string $method = 'POST', ?string $peer = null): array
    {
        return $this->endpoint()->handle($method, $path, $headers, $address, $peer);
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

    // --- auth and the answer -------------------------------------------------

    public function testGoodSignatureAnswers202BeforeRunning(): void
    {
        $result = $this->call($this->signed());
        self::assertSame(202, $result['status']);
        self::assertSame('', $result['body']);
        self::assertTrue($result['sent']);
        self::assertSame(['accept', 'run'], $this->events);
        self::assertSame(1, $this->runs);
        self::assertSame(['at' => self::NOW, 'address' => '198.51.100.7', 'result' => RunEndpoint::RESULT_RAN], $this->state->lastCall);
        self::assertNull($this->state->lastDenied);
    }

    public function testDetachedRunGetsTheFullDeadline(): void
    {
        $this->call($this->signed());
        self::assertSame(RunEndpoint::RUN_DEADLINE_SECONDS, $this->deadline);
    }

    public function testRunStillAttachedToTheCallerGetsTheShortDeadline(): void
    {
        $this->detached = false;
        self::assertSame(202, $this->call($this->signed())['status']);
        self::assertSame(RunEndpoint::ATTACHED_DEADLINE_SECONDS, $this->deadline);
    }

    public function testGoodBearerRuns(): void
    {
        $result = $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::SECRET]);
        self::assertSame(202, $result['status']);
        self::assertSame(1, $this->runs);
    }

    public function testWrongSignatureIs403AndDoesNotRun(): void
    {
        $result = $this->call($this->signed(self::PATH, null, 'wrong-secret'));
        self::assertSame(403, $result['status']);
        self::assertFalse($result['sent']);
        self::assertSame(0, $this->runs);
        self::assertSame([], $this->events);
        self::assertNull($this->state->lastCall);
        self::assertSame(['at' => self::NOW, 'address' => '198.51.100.7'], $this->state->lastDenied);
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
        self::assertSame(202, $this->call($this->signed(self::PATH, self::NOW - 300))['status']);
    }

    public function testSignatureForAnotherPathIs403(): void
    {
        $headers = $this->signed(self::PATH);
        self::assertSame(403, $this->call($headers, '198.51.100.7', self::PATH . '?site=other')['status']);
    }

    public function testSignatureCoversTheQueryString(): void
    {
        $path = self::PATH . '?site=clinic2';
        self::assertSame(202, $this->call($this->signed($path), '198.51.100.7', $path)['status']);
    }

    public function testSignatureHeadersWinOverAWrongBearer(): void
    {
        $headers = $this->signed() + [RunEndpoint::HEADER_AUTHORIZATION => 'Bearer nope'];
        self::assertSame(202, $this->call($headers)['status']);
    }

    public function testSignatureOverTheRegisteredRunUrlPathIsAccepted(): void
    {
        // A proxy rewrote the path: the web server saw /run.php, ClaimRev signed the registered URL's path.
        $this->state->registeredRunUrl = 'https://emr.example.com' . self::PATH . '?site=clinic2';
        $headers = $this->signed(self::PATH . '?site=clinic2');
        self::assertSame(202, $this->call($headers, '198.51.100.7', '/run.php')['status']);
    }

    public function testSignatureOverAnUnregisteredPathIsStillRefused(): void
    {
        $this->state->registeredRunUrl = 'https://emr.example.com' . self::PATH;
        self::assertSame(403, $this->call($this->signed('/elsewhere.php'), '198.51.100.7', '/run.php')['status']);
    }

    // --- replay -------------------------------------------------------------

    public function testSignedTimestampsMustIncrease(): void
    {
        self::assertSame(202, $this->call($this->signed())['status']);
        self::assertSame(self::NOW, $this->state->lastSigned);
        // The same signed request again is a replay, even after the rate limit has passed.
        $this->now += 61;
        $replay = $this->signed(self::PATH, self::NOW);
        self::assertSame(403, $this->call($replay)['status']);
        self::assertSame(1, $this->runs);
        // An older timestamp is refused too.
        self::assertSame(403, $this->call($this->signed(self::PATH, self::NOW - 1))['status']);
        // A newer one is fine.
        self::assertSame(202, $this->call($this->signed())['status']);
        self::assertSame(self::NOW + 61, $this->state->lastSigned);
    }

    public function testRateLimitedSignedCallStillAdvancesTheTimestamp(): void
    {
        self::assertSame(202, $this->call($this->signed())['status']);
        $this->now += 10;
        self::assertSame(429, $this->call($this->signed())['status']);
        self::assertSame(self::NOW + 10, $this->state->lastSigned);
    }

    public function testBearerIsNotSubjectToTheTimestampRule(): void
    {
        $this->state->lastSigned = self::NOW + 1000;
        self::assertSame(202, $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::SECRET])['status']);
        self::assertSame(self::NOW + 1000, $this->state->lastSigned);
    }

    // --- grace secret after Regenerate --------------------------------------

    public function testThePreviousSecretWorksDuringItsGraceWindow(): void
    {
        $this->state->graceSecret = self::OLD_SECRET;
        $this->state->graceUntil = self::NOW + 600;
        self::assertSame(202, $this->call($this->signed(self::PATH, null, self::OLD_SECRET))['status']);
        $this->now += 61;
        self::assertSame(202, $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::OLD_SECRET])['status']);
        $this->now = self::NOW + 600;
        self::assertSame(403, $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::OLD_SECRET])['status']);
        // The current secret is unaffected.
        self::assertSame(202, $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::SECRET])['status']);
    }

    // --- method, disabled ----------------------------------------------------

    public function testNotPostIs405(): void
    {
        $result = $this->call($this->signed(), '198.51.100.7', self::PATH, 'GET');
        self::assertSame(405, $result['status']);
        self::assertSame(0, $this->runs);
    }

    public function testDisabledIs503WithTheDisabledHeaderAndNoBody(): void
    {
        $this->state->enabled = false;
        $result = $this->call($this->signed());
        self::assertSame(503, $result['status']);
        self::assertSame('', $result['body']);
        self::assertSame([RunEndpoint::HEADER_RUN => RunEndpoint::HEADER_RUN_DISABLED], $result['headers']);
        self::assertSame(0, $this->runs);
    }

    public function testEnabledWithoutAUsableSecretIs503WithTheDisabledHeader(): void
    {
        $this->state->secret = null;
        $result = $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::SECRET]);
        self::assertSame(503, $result['status']);
        self::assertSame('', $result['body']);
        self::assertSame([RunEndpoint::HEADER_RUN => RunEndpoint::HEADER_RUN_DISABLED], $result['headers']);
        self::assertSame(0, $this->runs);
    }

    public function testNoOtherAnswerCarriesTheDisabledHeader(): void
    {
        $answers = [
            $this->call($this->signed()),
            $this->call($this->signed(self::PATH, self::NOW + 1)),
            $this->call([]),
            $this->call([], '198.51.100.7', self::PATH, 'GET'),
        ];
        self::assertSame([202, 429, 403, 405], array_column($answers, 'status'));
        foreach ($answers as $answer) {
            self::assertSame([], $answer['headers'], (string) $answer['status']);
        }
    }

    public function testDisabledIsAnsweredBeforeAuthAndCountsNothing(): void
    {
        $this->state->enabled = false;
        self::assertSame(503, $this->call([])['status']);
        self::assertSame(0, $this->state->failureWrites);
        self::assertNull($this->state->lastDenied);
    }

    // --- rate limit and the run ---------------------------------------------

    public function testSecondRunWithin60SecondsIs429(): void
    {
        self::assertSame(202, $this->call($this->signed())['status']);
        $this->now += 59;
        $result = $this->call($this->signed());
        self::assertSame(429, $result['status']);
        self::assertFalse($result['sent']);
        self::assertSame(1, $this->runs);
        self::assertSame(RunEndpoint::RESULT_RATE_LIMITED, $this->state->lastCall['result'] ?? null);
        $this->now += 1;
        self::assertSame(202, $this->call($this->signed())['status']);
        self::assertSame(2, $this->runs);
    }

    public function testRunAlreadyInProgressIs429(): void
    {
        $this->state->locked = true;
        self::assertSame(429, $this->call($this->signed())['status']);
        self::assertSame(0, $this->runs);
        self::assertSame([], $this->events);
    }

    public function testTheRunLockIsReleasedEvenWhenServicesThrow(): void
    {
        $result = $this->endpoint(static function (int $deadline): array {
            throw new \RuntimeException('database went away');
        })->handle('POST', self::PATH, $this->signed(), '198.51.100.7');
        // The 202 already went out; the failure is recorded for Setup.
        self::assertSame(202, $result['status']);
        self::assertTrue($result['sent']);
        self::assertFalse($this->state->locked);
        self::assertSame(RunEndpoint::RESULT_ERROR, $this->state->lastCall['result'] ?? null);
    }

    public function testAServiceErrorIsRecordedAsRanWithErrors(): void
    {
        $result = $this->endpoint(null, [
            ['name' => 'ClaimRev_Send', 'status' => 'executed'],
            ['name' => 'ClaimRev_Receive', 'status' => 'error'],
        ])->handle('POST', self::PATH, $this->signed(), '198.51.100.7');
        self::assertSame(202, $result['status']);
        self::assertSame(RunEndpoint::RESULT_RAN_WITH_ERRORS, $this->state->lastCall['result'] ?? null);
    }

    public function testRateLimitIsCheckedOnlyAfterAuth(): void
    {
        self::assertSame(202, $this->call($this->signed())['status']);
        self::assertSame(403, $this->call([])['status']);
    }

    // --- failed-auth throttle ----------------------------------------------

    public function testTenFailuresIn10MinutesBlockCountingButNeverAValidCaller(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(403, $this->call([], '203.0.113.9')['status']);
            $this->now += 30;
        }
        self::assertGreaterThan($this->now, $this->state->failures['203.0.113.9']['until'] ?? 0);
        // Blocked: a failing call is refused without being counted or recorded.
        $writes = $this->state->failureWrites;
        self::assertSame(403, $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer nope'], '203.0.113.9')['status']);
        self::assertSame($writes, $this->state->failureWrites);
        // A correct signature from the blocked address still runs.
        self::assertSame(202, $this->call($this->signed(), '203.0.113.9')['status']);
        self::assertSame(1, $this->runs);
    }

    public function testAValidCallFromABlockedAddressSucceeds(): void
    {
        $this->state->failures['203.0.113.9'] = ['n' => 0, 'since' => self::NOW, 'until' => self::NOW + RunEndpoint::BLOCK_SECONDS];
        self::assertSame(202, $this->call([RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::SECRET], '203.0.113.9')['status']);
        self::assertSame(RunEndpoint::RESULT_RAN, $this->state->lastCall['result'] ?? null);
    }

    public function testBlockedCallsAreNotRecordedOrCounted(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->call([], '203.0.113.9');
        }
        $writes = $this->state->failureWrites;
        $this->state->lastDenied = null;
        $this->call([], '203.0.113.9');
        self::assertSame($writes, $this->state->failureWrites);
        self::assertNull($this->state->lastDenied);
        self::assertNull($this->state->lastCall);
    }

    public function testFailuresSpreadOverMoreThan10MinutesDoNotBlock(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->call([], '203.0.113.9');
            $this->now += 70;
        }
        self::assertSame(0, $this->state->failures['203.0.113.9']['until'] ?? null);
    }

    public function testFailuresAreKeyedOnThePeerNotForwardedFor(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->call([], '10.0.0.2 (203.0.113.' . $i . ')', self::PATH, 'POST', '10.0.0.2');
        }
        self::assertSame(['10.0.0.2'], array_keys($this->state->failures));
        self::assertGreaterThan(self::NOW, $this->state->failures['10.0.0.2']['until']);
        // The recorded address keeps the forwarded part for display.
        self::assertSame('10.0.0.2 (203.0.113.9)', $this->state->lastDenied['address'] ?? null);
    }

    public function testAReplayCountsAsAFailure(): void
    {
        $this->call($this->signed());
        $this->now += 61;
        $this->call($this->signed(self::PATH, self::NOW));
        self::assertSame(1, $this->state->failures['198.51.100.7']['n'] ?? null);
    }

    // --- pre-bootstrap checks ---------------------------------------------------

    /** @return array<string, string> a well-formed bearer header */
    private static function bearer(): array
    {
        return [RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::SECRET];
    }

    public function testGeneratedSecretsAreExactly43Base64UrlCharacters(): void
    {
        for ($i = 0; $i < 200; $i++) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', RunUrlSignature::generateSecret());
        }
    }

    public function testPrecheckRefusesMissingOrMalformedAuthWithoutTheDatabase(): void
    {
        $base = $this->sitesBase();
        $sig = str_repeat('a', 64);
        $ts = (string) self::NOW;
        $cases = [
            'none' => [],
            'timestamp only' => [RunEndpoint::HEADER_TIMESTAMP => $ts],
            'signature only' => [RunEndpoint::HEADER_SIGNATURE => $sig],
            'timestamp not digits' => [RunEndpoint::HEADER_TIMESTAMP => '17654e5', RunEndpoint::HEADER_SIGNATURE => $sig],
            'timestamp too long' => [RunEndpoint::HEADER_TIMESTAMP => '1234567890123', RunEndpoint::HEADER_SIGNATURE => $sig],
            'timestamp too old' => [RunEndpoint::HEADER_TIMESTAMP => (string) (self::NOW - 301), RunEndpoint::HEADER_SIGNATURE => $sig],
            'timestamp too new' => [RunEndpoint::HEADER_TIMESTAMP => (string) (self::NOW + 301), RunEndpoint::HEADER_SIGNATURE => $sig],
            'signature short' => [RunEndpoint::HEADER_TIMESTAMP => $ts, RunEndpoint::HEADER_SIGNATURE => str_repeat('a', 63)],
            'signature not hex' => [RunEndpoint::HEADER_TIMESTAMP => $ts, RunEndpoint::HEADER_SIGNATURE => str_repeat('g', 64)],
            'signature pair beats a good bearer' => [RunEndpoint::HEADER_TIMESTAMP => 'x', RunEndpoint::HEADER_SIGNATURE => $sig] + self::bearer(),
            'bearer short' => [RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . substr(self::SECRET, 1)],
            'bearer long' => [RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . self::SECRET . 'A'],
            'bearer padded' => [RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . substr(self::SECRET, 1) . '='],
            'bearer base64 not url' => [RunEndpoint::HEADER_AUTHORIZATION => 'Bearer ' . substr(self::SECRET, 1) . '+'],
            'basic auth' => [RunEndpoint::HEADER_AUTHORIZATION => 'Basic ' . self::SECRET],
        ];
        foreach ($cases as $name => $headers) {
            self::assertSame(403, RunEndpoint::precheck(true, 'POST', [], $base, $headers, self::NOW), $name);
        }
    }

    public function testPrecheckAcceptsWellFormedAuth(): void
    {
        $base = $this->sitesBase();
        $ok = [
            'bearer' => self::bearer(),
            'bearer lowercase scheme' => [RunEndpoint::HEADER_AUTHORIZATION => 'bearer ' . self::SECRET],
            'signed' => [RunEndpoint::HEADER_TIMESTAMP => (string) (self::NOW - 300), RunEndpoint::HEADER_SIGNATURE => strtoupper(str_repeat('ab', 32))],
        ];
        foreach ($ok as $name => $headers) {
            self::assertNull(RunEndpoint::precheck(true, 'POST', [], $base, $headers, self::NOW), $name);
        }
    }

    public function testPrecheckOrderIsHttpsThenMethodThenAuth(): void
    {
        self::assertSame(403, RunEndpoint::precheck(false, 'GET', [], __DIR__, [], self::NOW));
        self::assertSame(405, RunEndpoint::precheck(true, 'GET', [], __DIR__, [], self::NOW));
    }

    public function testPrecheckRefusesPlainHttpBeforeAnythingElse(): void
    {
        $base = $this->sitesBase();
        self::assertSame(403, RunEndpoint::precheck(false, 'POST', [], $base, self::bearer(), self::NOW));
        self::assertSame(403, RunEndpoint::precheck(false, 'GET', [], $base, self::bearer(), self::NOW));
        self::assertNull(RunEndpoint::precheck(true, 'POST', [], $base, self::bearer(), self::NOW));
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
        self::assertSame(405, RunEndpoint::precheck(true, 'GET', [], __DIR__, self::bearer(), self::NOW));
        self::assertSame(405, RunEndpoint::precheck(true, 'HEAD', [], __DIR__, self::bearer(), self::NOW));
    }

    public function testPrecheckRejectsAnyQueryStringKey(): void
    {
        foreach (['key', 'secret', 'token', 'signature', 'sig', 'auth', 'x'] as $param) {
            self::assertSame(403, RunEndpoint::precheck(true, 'POST', [$param => self::SECRET], __DIR__, self::bearer(), self::NOW), $param);
        }
        self::assertSame(403, RunEndpoint::precheck(true, 'POST', ['site' => 'default', 'key' => self::SECRET], __DIR__, self::bearer(), self::NOW));
    }

    public function testPrecheckAcceptsNoQueryOrAnExistingSite(): void
    {
        $base = $this->sitesBase();
        self::assertNull(RunEndpoint::precheck(true, 'POST', [], $base, self::bearer(), self::NOW));
        self::assertNull(RunEndpoint::precheck(true, 'POST', ['site' => 'default'], $base, self::bearer(), self::NOW));
        self::assertNull(RunEndpoint::precheck(true, 'POST', ['site' => 'clinic-2'], $base, self::bearer(), self::NOW));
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
        self::assertSame(403, RunEndpoint::precheck(true, 'POST', ['site' => 'nosuchsite'], $base, self::bearer(), self::NOW));
        self::assertSame(403, RunEndpoint::precheck(true, 'POST', ['site' => '../default'], $base, self::bearer(), self::NOW));
        self::assertSame(403, RunEndpoint::precheck(true, 'POST', ['site' => ['default']], $base, self::bearer(), self::NOW));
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

    public function testHeadersFromFallsBackToRawRequestHeadersForAuthorization(): void
    {
        // Apache strips Authorization from $_SERVER unless configured; getallheaders() still has it.
        $headers = RunEndpoint::headersFrom([], ['authorization' => 'Bearer abc', 'X-Other' => 'x']);
        self::assertSame('Bearer abc', $headers[RunEndpoint::HEADER_AUTHORIZATION]);
    }

    public function testHeadersFromPrefersServerValues(): void
    {
        $headers = RunEndpoint::headersFrom(
            ['HTTP_AUTHORIZATION' => 'Bearer from-server'],
            ['Authorization' => 'Bearer from-raw']
        );
        self::assertSame('Bearer from-server', $headers[RunEndpoint::HEADER_AUTHORIZATION]);
    }

    public function testHeadersFromIgnoresNonStringRawHeaders(): void
    {
        self::assertSame([], RunEndpoint::headersFrom([], [0 => 'x', 'Authorization' => '']));
    }
}

/** In-memory RunEndpointState. */
final class FakeRunState implements RunEndpointState
{
    public bool $enabled = false;
    public ?string $secret = null;
    public ?string $graceSecret = null;
    public int $graceUntil = 0;
    public ?string $registeredRunUrl = null;
    public int $lastSigned = 0;
    /** @var array{at: int, address: string}|null */
    public ?array $lastDenied = null;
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

    public function graceSecret(int $now): ?string
    {
        return $this->graceUntil > $now ? $this->graceSecret : null;
    }

    public function registeredRunUrl(): ?string
    {
        return $this->registeredRunUrl;
    }

    public function lastSignedTimestamp(): int
    {
        return $this->lastSigned;
    }

    public function saveSignedTimestamp(int $timestamp): void
    {
        $this->lastSigned = $timestamp;
    }

    public function recordDenied(int $now, string $address): void
    {
        $this->lastDenied = ['at' => $now, 'address' => $address];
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
