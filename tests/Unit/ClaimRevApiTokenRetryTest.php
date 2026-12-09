<?php

/**
 * The token request retries only the transient failures it was written for
 * (TLS resets, 5xx and rate limiting), never a host that can't be resolved,
 * connected to, or that timed out: those fail the same way on every try and
 * only make the person waiting wait longer.
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClaimRevApiTokenRetryTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    /**
     * @param list<Response|\Throwable> $responses
     * @return array<string, mixed>
     */
    private function requestToken(array $responses): array
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $method = new \ReflectionMethod(ClaimRevApi::class, 'requestToken');
        $data = $method->invoke(null, 'https://auth.claimrev.com/oauth/v2/token', ['grant_type' => 'x'], new Client(['handler' => $stack]));
        self::assertIsArray($data);
        return $data;
    }

    private static function curl(int $errno, string $error): ConnectException
    {
        return new ConnectException(
            "cURL error {$errno}: {$error} (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)",
            new Request('POST', 'https://auth.claimrev.com/oauth/v2/token'),
            null,
            ['errno' => $errno, 'error' => $error]
        );
    }

    private static function token(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"t","expires_in":60}');
    }

    /** @return array<string, array{ConnectException}> */
    public static function unreachable(): array
    {
        return [
            "can't resolve" => [self::curl(6, 'Could not resolve host: auth.claimrev.com')],
            "can't connect" => [self::curl(7, 'Failed to connect to auth.claimrev.com port 443: Connection refused')],
            'timed out' => [self::curl(28, 'Connection timed out after 5001 milliseconds')],
        ];
    }

    #[DataProvider('unreachable')]
    public function testAnUnreachableHostIsAskedOnce(ConnectException $failure): void
    {
        try {
            $this->requestToken([$failure, self::token()]);
            self::fail('expected the sign-in to fail');
        } catch (ClaimRevAuthenticationException $e) {
            self::assertSame($failure, $e->getPrevious(), 'the transport failure stays in the chain for NetworkCheck');
        }
        self::assertCount(1, $this->history);
    }

    public function testATlsResetIsRetried(): void
    {
        $data = $this->requestToken([self::curl(35, 'OpenSSL SSL_connect: Connection reset by peer'), self::token()]);
        self::assertSame('t', $data['access_token']);
        self::assertCount(2, $this->history);
    }

    public function testAServerErrorIsRetried(): void
    {
        $data = $this->requestToken([new Response(503), self::token()]);
        self::assertSame('t', $data['access_token']);
        self::assertCount(2, $this->history);
    }

    public function testRateLimitingIsRetried(): void
    {
        $data = $this->requestToken([new Response(429), self::token()]);
        self::assertSame('t', $data['access_token']);
        self::assertCount(2, $this->history);
    }

    public function testARefusedRequestIsNotRetried(): void
    {
        $this->expectException(ClaimRevAuthenticationException::class);
        try {
            $this->requestToken([new Response(400, [], '{"error":"invalid_grant"}'), self::token()]);
        } finally {
            self::assertCount(1, $this->history, 'the same key is refused the same way every time');
        }
    }

    public function testInteractiveCallersWaitAtMostFiveSecondsToConnect(): void
    {
        self::assertSame(5, ClaimRevApi::httpOptions(true)['connect_timeout']);
        self::assertSame(30, ClaimRevApi::httpOptions(false)['connect_timeout'], 'background services keep room for slow starts');
        self::assertSame(ClaimRevApi::httpOptions(false)['timeout'], ClaimRevApi::httpOptions(true)['timeout'], 'a cold start delays the answer, not the connection');
    }
}
