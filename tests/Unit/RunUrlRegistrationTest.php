<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApiException;
use OpenEMR\Modules\ClaimRevConnector\RunUrl;
use OpenEMR\Modules\ClaimRevConnector\RunUrlRegistration;
use OpenEMR\Modules\ClaimRevConnector\RunUrlSelfCheck;
use PHPUnit\Framework\TestCase;

final class RunUrlRegistrationTest extends TestCase
{
    private const URL = 'https://emr.example.com/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php';

    /** @var list<array{0: string, 1: string}> register calls */
    private array $registered = [];

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $this->registered = [];
    }

    /** @param array{isError: bool, message: string}|\Throwable $answer */
    private function register(string $url, string $selfCheck, array|\Throwable $answer = ['isError' => false, 'message' => 'ok']): array
    {
        return RunUrlRegistration::register(
            $url,
            'the-secret',
            static fn (string $u): string => $selfCheck,
            function (string $u, string $s) use ($answer): array {
                $this->registered[] = [$u, $s];
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }
                return $answer;
            }
        );
    }

    // --- register ----------------------------------------------------------

    public function testRegistersAfterAPassingSelfCheck(): void
    {
        $result = $this->register(self::URL, RunUrlSelfCheck::OK);
        self::assertSame(RunUrlRegistration::OUTCOME_REGISTERED, $result['outcome']);
        self::assertSame([[self::URL, 'the-secret']], $this->registered);
        self::assertSame('', $result['note']);
    }

    public function testInvalidUrlIsNotSentAndSaysWhy(): void
    {
        $selfChecked = false;
        $result = RunUrlRegistration::register(
            'http://localhost/run.php',
            'the-secret',
            static function () use (&$selfChecked): string {
                $selfChecked = true;
                return RunUrlSelfCheck::OK;
            },
            function (): array {
                $this->registered[] = ['', ''];
                return ['isError' => false, 'message' => ''];
            }
        );
        self::assertSame(RunUrlRegistration::OUTCOME_INVALID_URL, $result['outcome']);
        self::assertContains(RunUrl::PROBLEM_NOT_HTTPS, $result['problems']);
        self::assertContains(RunUrl::PROBLEM_INTERNAL_NAME, $result['problems']);
        self::assertStringContainsString('https://', $result['message']);
        self::assertFalse($selfChecked);
        self::assertSame([], $this->registered);
    }

    public function testUntrustedCertificateBlocksRegistration(): void
    {
        $result = $this->register(self::URL, RunUrlSelfCheck::CERTIFICATE);
        self::assertSame(RunUrlRegistration::OUTCOME_CERTIFICATE, $result['outcome']);
        self::assertSame(
            "ClaimRev will refuse this site's certificate (self-signed or untrusted). Use a publicly trusted certificate (e.g. Let's Encrypt), or set up cron / an external pinger instead.",
            $result['message']
        );
        self::assertSame([], $this->registered);
    }

    public function testUnreachableSelfCheckStillRegistersWithANote(): void
    {
        $result = $this->register(self::URL, RunUrlSelfCheck::UNREACHABLE);
        self::assertSame(RunUrlRegistration::OUTCOME_REGISTERED, $result['outcome']);
        self::assertCount(1, $this->registered);
        self::assertStringContainsString("ClaimRev's status", $result['note']);
    }

    public function test404MeansClaimRevHasNotEnabledItYet(): void
    {
        $result = $this->register(self::URL, RunUrlSelfCheck::OK, new ClaimRevApiException('HTTP 404', 404, '', '/api/OpenEmrRunner/v1/Register'));
        self::assertSame(RunUrlRegistration::OUTCOME_NOT_ENABLED, $result['outcome']);
        self::assertStringContainsString("ClaimRev hasn't enabled this yet", $result['message']);
        self::assertStringContainsString('external pinger', $result['message']);
    }

    public function testServerRefusalShowsItsMessage(): void
    {
        $result = $this->register(self::URL, RunUrlSelfCheck::OK, ['isError' => true, 'message' => 'Host does not resolve publicly']);
        self::assertSame(RunUrlRegistration::OUTCOME_REFUSED, $result['outcome']);
        self::assertStringContainsString('Host does not resolve publicly', $result['message']);
    }

    /** ClaimRev answers 403 when the key's user has no default ClaimRev account. */
    public function test403SaysTheAccountIsNotAllowed(): void
    {
        $result = $this->register(self::URL, RunUrlSelfCheck::OK, new ClaimRevApiException('HTTP 403', 403, '', '/api/OpenEmrRunner/v1/Register'));
        self::assertSame(RunUrlRegistration::OUTCOME_FAILED, $result['outcome']);
        self::assertSame(RunUrlRegistration::FORBIDDEN_MESSAGE, $result['message']);
    }

    public function testOtherFailuresAreReportedWithoutTheSecret(): void
    {
        $result = $this->register(self::URL, RunUrlSelfCheck::OK, new \RuntimeException('token failed'));
        self::assertSame(RunUrlRegistration::OUTCOME_FAILED, $result['outcome']);
        self::assertStringNotContainsString('the-secret', $result['message']);
    }

    // --- status ------------------------------------------------------------

    public function testStatusNormalizesTheAgreedFields(): void
    {
        $status = RunUrlRegistration::status(self::URL, static fn (string $u): array => [
            'registered' => true,
            'lastPingAt' => '2026-12-10T15:04:05Z',
            'lastStatusCode' => 204,
            'lastError' => null,
            'consecutiveFailures' => 0,
            'paused' => false,
        ]);
        self::assertSame([
            'state' => RunUrlRegistration::STATUS_OK,
            'registered' => true,
            'lastPingAt' => '2026-12-10T15:04:05Z',
            'lastStatusCode' => 204,
            'lastError' => '',
            'consecutiveFailures' => 0,
            'paused' => false,
        ], $status);
    }

    public function testPausedStatusKeepsTheReason(): void
    {
        $status = RunUrlRegistration::status(self::URL, static fn (): array => [
            'registered' => true,
            'lastPingAt' => '2026-12-10T15:04:05Z',
            'lastStatusCode' => 403,
            'lastError' => 'HTTP 403 for 20 calls in a row',
            'consecutiveFailures' => 20,
            'paused' => true,
        ]);
        self::assertTrue($status['paused']);
        self::assertSame('HTTP 403 for 20 calls in a row', $status['lastError']);
        self::assertSame(20, $status['consecutiveFailures']);
    }

    public function testStatus404IsNotEnabled(): void
    {
        $status = RunUrlRegistration::status(self::URL, static fn (): array => throw new ClaimRevApiException('404', 404, '', '/x'));
        self::assertSame(RunUrlRegistration::STATUS_NOT_ENABLED, $status['state']);
    }

    public function testAnyOtherStatusFailureIsUnavailable(): void
    {
        foreach ([new ClaimRevApiException('500', 500, '', '/x'), new \RuntimeException('timeout'), new \TypeError('bad')] as $e) {
            $status = RunUrlRegistration::status(self::URL, static fn (): array => throw $e);
            self::assertSame(RunUrlRegistration::STATUS_UNAVAILABLE, $status['state']);
        }
    }

    public function testCachedStatusIsReusedUntilRefresh(): void
    {
        $cache = null;
        $fetches = 0;
        $fetch = static function () use (&$fetches): array {
            $fetches++;
            return ['registered' => true, 'paused' => false, 'consecutiveFailures' => $fetches];
        };
        $read = static function (string $u) use (&$cache): ?array {
            return $cache;
        };
        $write = static function (string $u, array $status) use (&$cache): void {
            $cache = $status;
        };
        $first = RunUrlRegistration::cachedStatus(self::URL, $fetch, $read, $write, false);
        $second = RunUrlRegistration::cachedStatus(self::URL, $fetch, $read, $write, false);
        self::assertSame(1, $fetches);
        self::assertSame($first, $second);
        $refreshed = RunUrlRegistration::cachedStatus(self::URL, $fetch, $read, $write, true);
        self::assertSame(2, $fetches);
        self::assertSame(2, $refreshed['consecutiveFailures']);
    }

    public function testUnavailableStatusIsNotCachedAndCacheFaultsAreSkipped(): void
    {
        $writes = 0;
        $status = RunUrlRegistration::cachedStatus(
            self::URL,
            static fn (): array => throw new \RuntimeException('timeout'),
            static fn (): ?array => throw new \RuntimeException('cache unreadable'),
            static function () use (&$writes): void {
                $writes++;
            },
            false
        );
        self::assertSame(RunUrlRegistration::STATUS_UNAVAILABLE, $status['state']);
        self::assertSame(0, $writes);

        $status = RunUrlRegistration::cachedStatus(
            self::URL,
            static fn (): array => ['registered' => true],
            static fn (): ?array => null,
            static fn (): never => throw new \RuntimeException('value too long'),
            false
        );
        self::assertSame(RunUrlRegistration::STATUS_OK, $status['state']);
    }

    public function testCachedNotEnabledStaysNotEnabled(): void
    {
        $status = RunUrlRegistration::cachedStatus(
            self::URL,
            static fn (): array => throw new \LogicException('not called'),
            static fn (): ?array => ['state' => RunUrlRegistration::STATUS_NOT_ENABLED],
            static function (): void {
            },
            false
        );
        self::assertSame(RunUrlRegistration::STATUS_NOT_ENABLED, $status['state']);
    }

    // --- self-check --------------------------------------------------------

    /** @param list<Response|\Throwable> $queue */
    private static function selfCheck(array $queue, array &$history = []): RunUrlSelfCheck
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));
        return new RunUrlSelfCheck(new Client(['handler' => $stack]));
    }

    public function testSelfCheckIsAGetThatTouchesNoState(): void
    {
        $history = [];
        self::assertSame(RunUrlSelfCheck::OK, self::selfCheck([new Response(405)], $history)->check(self::URL));
        $request = $history[0]['request'];
        // precheck() answers a GET with 405 before OpenEMR loads: no counter, no last call.
        self::assertSame('GET', $request->getMethod());
        self::assertSame('', $request->getHeaderLine('Authorization'));
        self::assertSame('', $request->getHeaderLine('X-ClaimRev-Signature'));
        $options = $history[0]['options'];
        self::assertTrue($options['verify']);
        self::assertSame(5, $options['connect_timeout']);
        self::assertSame(10, $options['timeout']);
    }

    public function testAnyOtherHttpAnswerMeansTheCertificateVerified(): void
    {
        foreach ([new Response(503), new Response(404), new Response(403, [], 'Blocked by WAF'), new Response(200)] as $response) {
            self::assertSame(RunUrlSelfCheck::OK, self::selfCheck([$response])->check(self::URL), (string) $response->getStatusCode());
        }
    }

    public function testEmpty403ToAGetMeansPhpDoesNotSeeHttps(): void
    {
        // run.php checks HTTPS before the method, so only "not HTTPS" answers a GET with an empty 403.
        self::assertSame(RunUrlSelfCheck::NOT_HTTPS, self::selfCheck([new Response(403)])->check(self::URL));
    }

    public function testNotHttpsBlocksRegistrationWithTheProxyHint(): void
    {
        $result = $this->register(self::URL, RunUrlSelfCheck::NOT_HTTPS);
        self::assertSame(RunUrlRegistration::OUTCOME_NOT_HTTPS, $result['outcome']);
        self::assertStringContainsString("doesn't see requests as HTTPS", $result['message']);
        self::assertStringContainsString('HTTPS=on', $result['message']);
        self::assertSame([], $this->registered);
    }

    public function testCertificateErrorsAreCertificate(): void
    {
        foreach ([
            'cURL error 60: SSL certificate problem: self-signed certificate',
            'cURL error 60: SSL certificate problem: unable to get local issuer certificate',
            'cURL error 51: SSL: no alternative certificate subject name matches target host name',
            'cURL error 77: error setting certificate verify locations',
            'cURL error 35: error:0A000086:SSL routines::certificate verify failed',
        ] as $message) {
            $check = self::selfCheck([new ConnectException($message, new Request('POST', self::URL))]);
            self::assertSame(RunUrlSelfCheck::CERTIFICATE, $check->check(self::URL), $message);
        }
    }

    public function testConnectionFailuresAreUnreachable(): void
    {
        foreach ([
            'cURL error 7: Failed to connect to emr.example.com port 443: Connection refused',
            'cURL error 28: Connection timed out after 5001 milliseconds',
            'cURL error 6: Could not resolve host: emr.example.com',
            'cURL error 35: OpenSSL SSL_connect: Connection reset by peer',
        ] as $message) {
            $check = self::selfCheck([new ConnectException($message, new Request('POST', self::URL))]);
            self::assertSame(RunUrlSelfCheck::UNREACHABLE, $check->check(self::URL), $message);
        }
    }
}
