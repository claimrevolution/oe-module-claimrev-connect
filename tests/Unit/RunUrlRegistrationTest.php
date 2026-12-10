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

    // --- self-check --------------------------------------------------------

    /** @param list<Response|\Throwable> $queue */
    private static function selfCheck(array $queue, array &$history = []): RunUrlSelfCheck
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));
        return new RunUrlSelfCheck(new Client(['handler' => $stack]));
    }

    public function testAnyHttpAnswerMeansTheCertificateVerified(): void
    {
        $history = [];
        self::assertSame(RunUrlSelfCheck::OK, self::selfCheck([new Response(403)], $history)->check(self::URL));
        self::assertSame(RunUrlSelfCheck::OK, self::selfCheck([new Response(503)])->check(self::URL));
        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('', $request->getHeaderLine('Authorization'));
        self::assertSame('', $request->getHeaderLine('X-ClaimRev-Signature'));
        $options = $history[0]['options'];
        self::assertTrue($options['verify']);
        self::assertSame(5, $options['connect_timeout']);
        self::assertSame(10, $options['timeout']);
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
