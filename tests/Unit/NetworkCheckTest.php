<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\NetworkCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NetworkCheckTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    /**
     * @param list<Response|\Throwable> $responses
     * @param array<string, list<string>> $dns host => IPs; a host not listed does not resolve
     * @param array<string, string> $env
     */
    private function network(array $responses, array $dns = [], array $env = [], array $server = [], string $sapi = 'cli'): NetworkCheck
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new NetworkCheck(
            new Client(['handler' => $stack]),
            static fn (string $host): array => $dns[$host] ?? [],
            static fn (string $name): string|false => $env[$name] ?? false,
            $server,
            $sapi
        );
    }

    /** The OpenID discovery document a sign-in host really serves. */
    private static function discovery(string $issuer = 'https://auth.claimrev.com'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['issuer' => $issuer, 'token_endpoint' => $issuer . '/oauth/v2/token']));
    }

    /** @return array<string, mixed> */
    private static function apiTarget(): array
    {
        return NetworkCheck::targetsFor(self::config(), 'P', true)[1];
    }

    private static function config(array $globals = []): GlobalConfig
    {
        return new GlobalConfig($globals);
    }

    /** A cURL failure as Guzzle's curl handler reports it. */
    private static function curlFailure(int $errno, string $error, bool $connect = true): \Throwable
    {
        $request = new Request('GET', 'https://auth.claimrev.com/.well-known/openid-configuration');
        $context = ['errno' => $errno, 'error' => $error];
        $message = "cURL error {$errno}: {$error} (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)";
        return $connect
            ? new ConnectException($message, $request, null, $context)
            : new RequestException($message, $request, null, null, $context);
    }

    /** @return array<string, mixed> */
    private static function zitadelTarget(): array
    {
        return NetworkCheck::targetsFor(self::config(), 'P', true)[0];
    }

    /** @return list<string> */
    private function requestedUrls(): array
    {
        return array_map(static fn (array $t): string => (string) $t['request']->getUri(), $this->history);
    }

    // --- targets ---------------------------------------------------------

    public function testAKeySiteNeedsTheZitadelInstanceAndTheApi(): void
    {
        $targets = NetworkCheck::targetsFor(self::config(), 'P', true);
        self::assertSame(['auth.claimrev.com', 'api.claimrev.com'], array_column($targets, 'host'));
        self::assertSame('https://auth.claimrev.com/.well-known/openid-configuration', $targets[0]['url']);
        self::assertSame(NetworkCheck::PURPOSE_ZITADEL, $targets[0]['purpose']);
        self::assertSame('https://api.claimrev.com/', $targets[1]['url']);
        self::assertSame(NetworkCheck::PURPOSE_API, $targets[1]['purpose']);
        self::assertSame([['P'], ['P']], array_column($targets, 'environments'));
    }

    public function testAClientSecretSiteNeedsTheB2cHostInsteadOfZitadel(): void
    {
        $targets = NetworkCheck::targetsFor(self::config(), 'S', false);
        self::assertSame(['stagingclaimrevcom.b2clogin.com', 'testapi.claimrev.com'], array_column($targets, 'host'));
        self::assertSame(
            'https://stagingclaimrevcom.b2clogin.com/stagingclaimrevcom.onmicrosoft.com/B2C_1_sign-in-service/v2.0/.well-known/openid-configuration',
            $targets[0]['url'],
            'the token URL is never requested; its discovery document is'
        );
        self::assertSame(NetworkCheck::PURPOSE_B2C, $targets[0]['purpose']);
    }

    public function testCustomEnvironmentUsesItsOverridesAndSkipsWhatIsNotSet(): void
    {
        $config = self::config([
            GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_AUTHORITY => 'https://auth.dev.example.com/',
            GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_PROJECT => '1',
        ]);
        $targets = NetworkCheck::targetsFor($config, 'D', true);
        self::assertSame(['auth.dev.example.com'], array_column($targets, 'host'), 'no API Server URL override: nothing to check');
        self::assertSame('https://auth.dev.example.com/.well-known/openid-configuration', $targets[0]['url']);
    }

    public function testAllEnvironmentsListsEveryBuiltInHostOnce(): void
    {
        $targets = NetworkCheck::allTargets(self::config());
        self::assertSame(
            ['auth.claimrev.com', 'portalclaimrev.b2clogin.com', 'api.claimrev.com',
                'auth-staging.claimrev.com', 'stagingclaimrevcom.b2clogin.com', 'testapi.claimrev.com'],
            array_column($targets, 'host')
        );
        foreach ($targets as $target) {
            self::assertCount(1, $target['environments']);
        }
    }

    // --- one host --------------------------------------------------------

    public function testAnyOrdinaryApiResponseIsReachableAndRecordsItsStatusAndIps(): void
    {
        $network = $this->network([new Response(401, ['Content-Type' => 'text/html'])], ['api.claimrev.com' => ['34.1.2.3', '34.1.2.4']]);
        $result = $network->checkTarget(self::apiTarget());

        self::assertSame(NetworkCheck::REACHABLE, $result['status']);
        self::assertSame(401, $result['httpStatus']);
        self::assertSame(['34.1.2.3', '34.1.2.4'], $result['ips']);
        self::assertSame(443, $result['port']);
        self::assertSame(['https://api.claimrev.com/'], $this->requestedUrls());
    }

    public function testASignInHostIsReachableOnlyWhenItServesItsOwnDiscoveryDocument(): void
    {
        $network = $this->network([self::discovery()], ['auth.claimrev.com' => ['34.1.2.3']]);
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertSame(NetworkCheck::REACHABLE, $result['status']);
        self::assertSame(200, $result['httpStatus']);
        self::assertSame(['https://auth.claimrev.com/.well-known/openid-configuration'], $this->requestedUrls());
    }

    /** @return array<string, array{Response}> */
    public static function notASignInAnswer(): array
    {
        return [
            'block page' => [new Response(200, ['Content-Type' => 'text/html'], '<html><title>Web Page Blocked</title></html>')],
            'another issuer' => [new Response(200, ['Content-Type' => 'application/json'], '{"issuer":"https://filter.example.net"}')],
            'json without issuer' => [new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}')],
            'redirect to a block page' => [new Response(302, ['Location' => 'https://filter.example.net/blocked'])],
            'proxy denial' => [new Response(403, ['Content-Type' => 'text/html'], 'Access denied')],
            'not found' => [new Response(404)],
        ];
    }

    #[DataProvider('notASignInAnswer')]
    public function testAnyOtherAnswerFromASignInHostIsIntercepted(Response $response): void
    {
        $network = $this->network([$response], ['auth.claimrev.com' => ['34.1.2.3']]);
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertSame(NetworkCheck::INTERCEPTED, $result['status']);
        self::assertSame($response->getStatusCode(), $result['httpStatus']);
        $described = NetworkCheck::describe($result);
        self::assertStringContainsString('answered, but not by ClaimRev — a web filter or proxy may be blocking it', $described['message']);
        self::assertStringContainsString('web filter or proxy', $described['fix']);
        self::assertStringContainsString('answered, but not by ClaimRev', NetworkCheck::diagnosis([$result]));
    }

    public function testTheBlockPageTitleIsKeptForSupport(): void
    {
        $network = $this->network(
            [new Response(200, ['Content-Type' => 'text/html'], '<html><head><title>FortiGuard Web Filtering</title></head></html>')],
            ['auth.claimrev.com' => ['34.1.2.3']]
        );
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertStringContainsString('FortiGuard Web Filtering', $result['error']);
    }

    /** @return array<string, array{Response, string}> */
    public static function apiAnswers(): array
    {
        $html = ['Content-Type' => 'text/html; charset=utf-8'];
        return [
            '401 from the API' => [new Response(401, $html), NetworkCheck::REACHABLE],
            'redirect' => [new Response(301, $html), NetworkCheck::REACHABLE],
            'plain html page' => [new Response(200, $html, '<html><body>ClaimRev API</body></html>'), NetworkCheck::REACHABLE],
            '500' => [new Response(500), NetworkCheck::REACHABLE],
            '403' => [new Response(403), NetworkCheck::INTERCEPTED],
            '407 proxy auth' => [new Response(407), NetworkCheck::INTERCEPTED],
            '451' => [new Response(451), NetworkCheck::INTERCEPTED],
            'block page' => [new Response(200, $html, '<html><body><h1>Web Page Blocked</h1><p>Zscaler</p></body></html>'), NetworkCheck::INTERCEPTED],
            'markers in json are not a page' => [new Response(200, ['Content-Type' => 'application/json'], '{"note":"blocked by"}'), NetworkCheck::REACHABLE],
        ];
    }

    #[DataProvider('apiAnswers')]
    public function testTheApiHostIsInterceptedOnlyByADenialStatusOrABlockPage(Response $response, string $status): void
    {
        $network = $this->network([$response], ['api.claimrev.com' => ['20.1.1.1']]);
        self::assertSame($status, $network->checkTarget(self::apiTarget())['status']);
    }

    public function testTheProbeIsAPlainGetThatCarriesNoCredentials(): void
    {
        $network = $this->network([new Response(200)], ['auth.claimrev.com' => ['34.1.2.3']]);
        $network->checkTarget(self::zitadelTarget());

        $request = $this->history[0]['request'];
        $options = $this->history[0]['options'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('', (string) $request->getBody());
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertFalse($options['http_errors']);
        self::assertSame(5, $options['connect_timeout']);
        self::assertSame(8, $options['timeout']);
    }

    public function testDnsFailureStopsBeforeAnyRequest(): void
    {
        $network = $this->network([]);
        $result = $network->checkTarget(self::zitadelTarget());

        self::assertSame(NetworkCheck::DNS_FAILED, $result['status']);
        self::assertSame([], $result['ips']);
        self::assertNull($result['httpStatus']);
        self::assertSame([], $this->history);
        self::assertStringContainsString("can't look up auth.claimrev.com", NetworkCheck::describe($result)['message']);
    }

    public function testWithAProxyALocalDnsFailureStillTriesTheRequest(): void
    {
        // Behind a proxy the server may not resolve public names itself; the proxy does.
        $network = $this->network([self::discovery()], [], ['HTTPS_PROXY' => 'http://proxy.local:3128']);
        $result = $network->checkTarget(self::zitadelTarget());

        self::assertSame(NetworkCheck::REACHABLE, $result['status']);
        self::assertCount(1, $this->history);
    }

    /** @return array<string, array{int, string, bool, string}> */
    public static function curlErrors(): array
    {
        return [
            'couldnt resolve host' => [6, 'Could not resolve host: auth.claimrev.com', true, NetworkCheck::DNS_FAILED],
            'couldnt resolve proxy' => [5, 'Could not resolve proxy: proxy.local', true, NetworkCheck::DNS_FAILED],
            'couldnt connect' => [7, 'Failed to connect to auth.claimrev.com port 443: Connection refused', true, NetworkCheck::BLOCKED],
            'timed out' => [28, 'Connection timed out after 5001 milliseconds', true, NetworkCheck::BLOCKED],
            'network unreachable' => [7, 'Failed to connect to auth.claimrev.com port 443 after 1 ms: Network is unreachable', true, NetworkCheck::BLOCKED],
            'handshake syscall' => [35, 'OpenSSL SSL_connect: SSL_ERROR_SYSCALL in connection to auth.claimrev.com:443', true, NetworkCheck::BLOCKED],
            'handshake reset' => [35, 'OpenSSL SSL_connect: Connection reset by peer in connection to auth.claimrev.com:443', true, NetworkCheck::BLOCKED],
            'handshake eof' => [35, 'error:0A000126:SSL routines::unexpected eof while reading', true, NetworkCheck::BLOCKED],
            'schannel handshake' => [35, 'schannel: failed to receive handshake, SSL/TLS connection failed', true, NetworkCheck::BLOCKED],
            'connection closed' => [35, 'Connection closed abruptly', true, NetworkCheck::BLOCKED],
            'send failure' => [55, 'Send failure: Connection was reset', false, NetworkCheck::BLOCKED],
            'empty reply' => [52, 'Empty reply from server', false, NetworkCheck::ERROR],
            'wrong version number' => [35, 'error:0A00010B:SSL routines::wrong version number', true, NetworkCheck::TLS_FAILED],
            'tls alert' => [35, 'error:0A000410:SSL routines::sslv3 alert handshake failure', true, NetworkCheck::TLS_FAILED],
            'bad certificate' => [35, 'schannel: SEC_E_UNTRUSTED_ROOT certificate chain issued by an untrusted authority', true, NetworkCheck::TLS_FAILED],
            'other ssl connect' => [35, 'OpenSSL SSL_connect: something else', true, NetworkCheck::TLS_FAILED],
            'proxy refused the host' => [56, 'Received HTTP code 403 from proxy after CONNECT', false, NetworkCheck::BLOCKED],
            'peer verification' => [60, 'SSL certificate problem: self-signed certificate in certificate chain', false, NetworkCheck::TLS_FAILED],
            'peer failed verification' => [51, "SSL: no alternative certificate subject name matches target host name 'auth.claimrev.com'", false, NetworkCheck::TLS_FAILED],
            'ca cert bad file' => [77, 'error setting certificate verify locations: CAfile: /etc/ssl/certs/ca-certificates.crt', false, NetworkCheck::TLS_FAILED],
            'recv reset' => [56, 'Recv failure: Connection reset by peer', false, NetworkCheck::BLOCKED],
            'recv other' => [56, 'Recv failure: Bad file descriptor', false, NetworkCheck::ERROR],
        ];
    }

    #[DataProvider('curlErrors')]
    public function testCurlErrorsAreClassifiedByErrno(int $errno, string $error, bool $connect, string $status): void
    {
        $network = $this->network([self::curlFailure($errno, $error, $connect)], ['auth.claimrev.com' => ['34.1.2.3']]);
        $result = $network->checkTarget(self::zitadelTarget());

        self::assertSame($status, $result['status']);
        self::assertSame($errno, $result['errno']);
        self::assertSame($error, $result['error']);
        self::assertSame(['34.1.2.3'], $result['ips']);
        self::assertNull($result['httpStatus']);
    }

    public function testErrnoIsReadFromTheMessageWhenTheHandlerGaveNoContext(): void
    {
        $request = new Request('GET', 'https://auth.claimrev.com/');
        $network = $this->network(
            [new ConnectException('cURL error 28: Operation timed out after 8001 milliseconds with 0 bytes received', $request)],
            ['auth.claimrev.com' => ['34.1.2.3']]
        );
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertSame(NetworkCheck::BLOCKED, $result['status']);
        self::assertSame(28, $result['errno']);
    }

    public function testAFailureWithNoErrnoAtAllIsAnError(): void
    {
        $network = $this->network([new \GuzzleHttp\Exception\TransferException('Something odd')], ['auth.claimrev.com' => ['34.1.2.3']]);
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertSame(NetworkCheck::ERROR, $result['status']);
        self::assertNull($result['errno']);
        self::assertSame('Something odd', $result['error']);
    }

    public function testTheFallbackErrorTextDropsGuzzle7sTrailingUrl(): void
    {
        $request = new Request('GET', 'https://auth.claimrev.com/');
        $network = $this->network(
            [new ConnectException('cURL error 7: Failed to connect to auth.claimrev.com port 443: Connection refused (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://auth.claimrev.com/.well-known/openid-configuration', $request)],
            ['auth.claimrev.com' => ['34.1.2.3']]
        );
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertSame('Failed to connect to auth.claimrev.com port 443: Connection refused', $result['error']);
        self::assertSame(7, $result['errno']);
    }

    /** @return array<string, array{int, string, array<string, string>, string}> */
    public static function blockedReasons(): array
    {
        $cut = 'the connection was cut off during the secure handshake — typically a firewall that filters by hostname';
        $held = 'connected but got no response — a firewall or proxy may be holding the connection';
        $proxy = ['HTTPS_PROXY' => 'http://proxy.local:3128'];
        return [
            'handshake cut' => [35, 'OpenSSL SSL_connect: SSL_ERROR_SYSCALL in connection to auth.claimrev.com:443', [], $cut],
            'reset after connect' => [56, 'Recv failure: Connection reset by peer', [], $cut],
            'proxy refused' => [56, 'Received HTTP code 403 from proxy after CONNECT', $proxy, 'the proxy refused this host'],
            'proxy auth' => [56, 'Received HTTP code 407 from proxy after CONNECT', $proxy, 'the proxy refused this host'],
            'proxy down' => [7, 'Failed to connect to proxy.local port 3128 after 2 ms: Connection refused', $proxy, "can't connect to the proxy server"],
            'says to proxy' => [7, 'Failed to connect to proxy port 3128', [], "can't connect to the proxy server"],
            'direct despite a proxy (NO_PROXY)' => [7, 'Failed to connect to auth.claimrev.com port 443 after 2 ms: Connection refused', $proxy, 'connection refused'],
            'network unreachable' => [7, 'Failed to connect to auth.claimrev.com port 443 after 1 ms: Network is unreachable', [], 'network is unreachable'],
            'connect timeout' => [28, 'Connection timed out after 5001 milliseconds', [], 'connection timed out'],
            'connected, no answer' => [28, 'Operation timed out after 8001 milliseconds with 0 bytes received', [], $held],
            'connected, no answer (newer curl)' => [28, 'Operation timed out after 8002 milliseconds with 0 out of -1 bytes received', [], $held],
        ];
    }

    /** @param array<string, string> $env */
    #[DataProvider('blockedReasons')]
    public function testBlockedSaysWhy(int $errno, string $error, array $env, string $reason): void
    {
        $network = $this->network([self::curlFailure($errno, $error)], ['auth.claimrev.com' => ['34.1.2.3']], $env);
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertSame(NetworkCheck::BLOCKED, $result['status']);
        self::assertStringContainsString($reason, NetworkCheck::describe($result)['message']);
        self::assertStringContainsString($reason, NetworkCheck::diagnosis([$result]));
        // Stored runs keep facts only; the reason survives a round trip.
        $stored = NetworkCheck::parse((string) json_encode(['scope' => 'P', 'at' => '', 'results' => [$result], 'proxy' => []]));
        self::assertNotNull($stored);
        self::assertStringContainsString($reason, NetworkCheck::describe($stored['results'][0])['message']);
    }

    public function testProxyFailuresSayToAskTheProxyAdministrator(): void
    {
        $network = $this->network(
            [self::curlFailure(56, 'Received HTTP code 403 from proxy after CONNECT', false), new Response(401)],
            ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']],
            ['HTTPS_PROXY' => 'http://proxy.local:3128']
        );
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00');
        self::assertStringContainsString('ask your proxy administrator to allow these hosts', strtolower(NetworkCheck::describe($run['results'][0])['fix']));
        $text = NetworkCheck::diagnosis($run['results']);
        self::assertStringContainsString('Ask your proxy administrator to allow these hosts: auth.claimrev.com.', $text);
        self::assertStringNotContainsString('Allow outbound HTTPS', $text);
    }

    public function testAHostnameFilteringFirewallIsToldToAllowTheSniNames(): void
    {
        $network = $this->network([self::curlFailure(35, 'OpenSSL SSL_connect: SSL_ERROR_SYSCALL in connection to auth.claimrev.com:443')], ['auth.claimrev.com' => ['34.1.2.3']]);
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertStringContainsString('SNI', NetworkCheck::describe($result)['fix']);
        self::assertStringContainsString('Allow outbound HTTPS (443) from this server to auth.claimrev.com.', NetworkCheck::diagnosis([$result]));
        self::assertStringContainsString('SNI', NetworkCheck::diagnosis([$result]));
    }

    /** @return array<string, array{list<string>}> */
    public static function sinkholes(): array
    {
        return [
            'zero' => [['0.0.0.0']],
            'loopback' => [['127.0.0.1']],
            'loopback range' => [['127.1.2.3']],
            'ipv6 loopback' => [['::1']],
            'rfc1918 10' => [['10.0.0.5']],
            'rfc1918 172' => [['172.16.4.4']],
            'rfc1918 192' => [['192.168.1.10']],
            'link-local' => [['169.254.10.10']],
            'ipv6 link-local' => [['fe80::1']],
            'one of several' => [['34.1.2.3', '0.0.0.0']],
        ];
    }

    /** @param list<string> $ips */
    #[DataProvider('sinkholes')]
    public function testASinkholeAnswerIsDnsFilteredAndNotRequested(array $ips): void
    {
        $network = $this->network([], ['auth.claimrev.com' => $ips]);
        $result = $network->checkTarget(self::zitadelTarget());
        self::assertSame(NetworkCheck::DNS_FILTERED, $result['status']);
        self::assertSame($ips, $result['ips']);
        self::assertSame([], $this->history);
        self::assertStringContainsString('resolves to a blocked/sinkhole address — a DNS filter may be blocking it', NetworkCheck::describe($result)['message']);
        self::assertStringContainsString('resolves to a blocked/sinkhole address — a DNS filter may be blocking it', NetworkCheck::diagnosis([$result]));
    }

    public function testAPublicAnswerIsNotFilteredAndAProxyMakesLocalDnsMoot(): void
    {
        $network = $this->network([self::discovery()], ['auth.claimrev.com' => ['34.1.2.3']]);
        self::assertSame(NetworkCheck::REACHABLE, $network->checkTarget(self::zitadelTarget())['status']);

        $network = $this->network([self::discovery()], ['auth.claimrev.com' => ['10.0.0.5']], ['HTTPS_PROXY' => 'http://proxy.local:3128']);
        self::assertSame(NetworkCheck::REACHABLE, $network->checkTarget(self::zitadelTarget())['status']);
    }

    public function testSignInBlockedLooksAtTheSignInHostsOnly(): void
    {
        $result = static fn (string $purpose, string $status): array => [
            'host' => 'h', 'port' => 443, 'purpose' => $purpose, 'environments' => ['P'], 'url' => 'https://h/', 'status' => $status,
            'ips' => [], 'httpStatus' => null, 'errno' => null, 'error' => '', 'reason' => '',
        ];
        self::assertTrue(NetworkCheck::signInBlocked([$result(NetworkCheck::PURPOSE_ZITADEL, NetworkCheck::BLOCKED), $result(NetworkCheck::PURPOSE_API, NetworkCheck::REACHABLE)]));
        self::assertTrue(NetworkCheck::signInBlocked([$result(NetworkCheck::PURPOSE_B2C, NetworkCheck::INTERCEPTED)]));
        self::assertFalse(NetworkCheck::signInBlocked([$result(NetworkCheck::PURPOSE_ZITADEL, NetworkCheck::REACHABLE), $result(NetworkCheck::PURPOSE_API, NetworkCheck::BLOCKED)]));
        self::assertFalse(NetworkCheck::signInBlocked([]));
    }

    // --- messages ----------------------------------------------------------

    public function testBlockedMessageNamesTheHostPortAndFirewallFix(): void
    {
        $network = $this->network([self::curlFailure(28, 'Connection timed out after 5001 milliseconds')], ['auth.claimrev.com' => ['34.1.2.3']]);
        $described = NetworkCheck::describe($network->checkTarget(self::zitadelTarget()));

        self::assertSame(
            "This server can't connect to auth.claimrev.com on port 443 (connection timed out). Its outbound firewall is probably blocking it.",
            $described['message']
        );
        self::assertSame(
            'Allow outbound HTTPS (443) from this server to the hosts listed below. Allowlist by hostname; the IP addresses can change.',
            $described['fix']
        );
    }

    public function testRefusedAndTlsMessages(): void
    {
        $network = $this->network(
            [
                self::curlFailure(7, 'Failed to connect to auth.claimrev.com port 443 after 3 ms: Connection refused'),
                self::curlFailure(60, 'SSL certificate problem: unable to get local issuer certificate', false),
            ],
            ['auth.claimrev.com' => ['34.1.2.3']]
        );
        $refused = NetworkCheck::describe($network->checkTarget(self::zitadelTarget()));
        self::assertStringContainsString('(connection refused)', $refused['message']);

        $tls = NetworkCheck::describe($network->checkTarget(self::zitadelTarget()));
        self::assertStringContainsString('secure (TLS) connection failed', $tls['message']);
        self::assertStringContainsString('unable to get local issuer certificate', $tls['message']);
        self::assertStringContainsString('inspects HTTPS', $tls['fix']);
        self::assertStringContainsString('CA certificate bundle', $tls['fix']);
    }

    public function testReachableHasNoFix(): void
    {
        $network = $this->network([self::discovery()], ['auth.claimrev.com' => ['34.1.2.3']]);
        $described = NetworkCheck::describe($network->checkTarget(self::zitadelTarget()));
        self::assertSame('Reached auth.claimrev.com (HTTP 200).', $described['message']);
        self::assertSame('', $described['fix']);
    }

    // --- a run -------------------------------------------------------------

    public function testRunChecksEachTargetAndStopsOnlyThatHostAtItsFirstFailure(): void
    {
        $network = $this->network(
            [self::curlFailure(28, 'Connection timed out after 5001 milliseconds'), new Response(401)],
            ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']]
        );
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00');

        self::assertSame('P', $run['scope']);
        self::assertSame('2026-12-09 10:00:00', $run['at']);
        self::assertSame([NetworkCheck::BLOCKED, NetworkCheck::REACHABLE], array_column($run['results'], 'status'));
        self::assertSame(401, $run['results'][1]['httpStatus']);
        self::assertSame([], $run['proxy']);
    }

    public function testDiagnosisNamesEachUnreachableHostWithItsCause(): void
    {
        $network = $this->network(
            [self::curlFailure(28, 'Connection timed out after 5001 milliseconds'), new Response(401)],
            ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']]
        );
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00');

        self::assertSame(
            "Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall. "
            . 'Allow outbound HTTPS (443) from this server to auth.claimrev.com. Allowlist by hostname; the IP addresses can change.',
            NetworkCheck::diagnosis($run['results'])
        );
    }

    public function testDiagnosisWhenEveryHostAnswersSaysTheNetworkIsFine(): void
    {
        $network = $this->network(
            [self::discovery(), new Response(401)],
            ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']]
        );
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00');

        self::assertSame(
            'This server reached auth.claimrev.com and api.claimrev.com, so the network is not blocking ClaimRev; '
            . "the problem is in the request itself (the key or the Client ID / Secret) or on ClaimRev's side.",
            NetworkCheck::diagnosis($run['results'])
        );
        self::assertSame('', NetworkCheck::diagnosis([]));
    }

    public function testDiagnosisListsSeveralFailuresAndEachFixOnce(): void
    {
        $network = $this->network(
            [],
            []
        );
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00');
        $text = NetworkCheck::diagnosis($run['results']);
        self::assertStringContainsString("Couldn't reach auth.claimrev.com: DNS lookup failed.", $text);
        self::assertStringContainsString("Couldn't reach api.claimrev.com: DNS lookup failed.", $text);
        self::assertSame(1, substr_count($text, "Check the server's DNS settings"));
    }

    public function testExplainAppendsTheDiagnosisToTheFailure(): void
    {
        self::assertSame(
            "Couldn't get a token. Couldn't reach auth.claimrev.com: DNS lookup failed.",
            NetworkCheck::explain("Couldn't get a token.", "Couldn't reach auth.claimrev.com: DNS lookup failed.")
        );
        self::assertSame("Couldn't get a token.", NetworkCheck::explain("Couldn't get a token.", ''));
    }

    public function testAKnownTransportFailureIsUsedInsteadOfAskingThatHostAgain(): void
    {
        // The sign-in that just failed already timed out on auth.claimrev.com; only the API is asked.
        $network = $this->network([new Response(401)], ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']]);
        $failure = new \RuntimeException(
            'Failed to acquire ClaimRev access token after 3 attempts',
            0,
            self::curlFailure(28, 'Connection timed out after 5001 milliseconds')
        );
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00', [$failure]);

        self::assertSame(['https://api.claimrev.com/'], $this->requestedUrls());
        self::assertSame([NetworkCheck::BLOCKED, NetworkCheck::REACHABLE], array_column($run['results'], 'status'));
        self::assertSame(28, $run['results'][0]['errno']);
        self::assertSame(['34.1.2.3'], $run['results'][0]['ips']);
    }

    public function testAKnownHttpErrorMeansThatHostWasReached(): void
    {
        $network = $this->network([new Response(200)], ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']]);
        $request = new Request('POST', 'https://auth.claimrev.com/oauth/v2/token');
        $failure = new \RuntimeException('token failed', 0, new RequestException('400 Bad Request', $request, new Response(400)));
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00', [$failure]);

        self::assertSame(['https://api.claimrev.com/'], $this->requestedUrls());
        self::assertSame(NetworkCheck::REACHABLE, $run['results'][0]['status']);
        self::assertSame(400, $run['results'][0]['httpStatus']);
    }

    public function testAKnownBlockPageAnswerIsIntercepted(): void
    {
        $network = $this->network([new Response(401)], ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']]);
        $request = new Request('POST', 'https://auth.claimrev.com/oauth/v2/token');
        $failure = new \RuntimeException('token failed', 0, new RequestException('403 Forbidden', $request, new Response(403, ['Content-Type' => 'text/html'], '<title>Blocked</title>')));
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00', [$failure]);

        self::assertSame([NetworkCheck::INTERCEPTED, NetworkCheck::REACHABLE], array_column($run['results'], 'status'));
        self::assertSame(403, $run['results'][0]['httpStatus']);
    }

    public function testCheckEnvironmentAfterAFailedSignIn(): void
    {
        $network = $this->network(
            [new Response(200)],
            ['portalclaimrev.b2clogin.com' => ['40.1.1.1'], 'api.claimrev.com' => ['20.1.1.1']]
        );
        $failure = new ConnectException(
            'cURL error 7: Failed to connect to portalclaimrev.b2clogin.com port 443: Connection refused',
            new Request('POST', 'https://portalclaimrev.b2clogin.com/portalclaimrev.onmicrosoft.com/B2C_1_sign-in-service/oauth2/v2.0/token'),
            null,
            ['errno' => 7, 'error' => 'Failed to connect to portalclaimrev.b2clogin.com port 443: Connection refused']
        );
        $run = $network->checkEnvironmentAfter($failure, self::config(), 'p', false, '2026-12-09 10:00:00');

        self::assertSame('P', $run['scope']);
        self::assertSame(['portalclaimrev.b2clogin.com', 'api.claimrev.com'], array_column($run['results'], 'host'));
        self::assertSame([NetworkCheck::BLOCKED, NetworkCheck::REACHABLE], array_column($run['results'], 'status'));
        self::assertSame(['https://api.claimrev.com/'], $this->requestedUrls());
    }

    public function testWorthCheckingOnlyForSignInAndTransportFailures(): void
    {
        self::assertTrue(NetworkCheck::worthChecking(new \OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException('x')));
        self::assertTrue(NetworkCheck::worthChecking(new \OpenEMR\Modules\ClaimRevConnector\ClaimRevApiException('x', 503, '', '/api')));
        self::assertTrue(NetworkCheck::worthChecking(new \RuntimeException('wrapped', 0, self::curlFailure(6, 'Could not resolve host'))));
        self::assertFalse(NetworkCheck::worthChecking(new \OpenEMR\Modules\ClaimRevConnector\ModuleNotConfiguredException('x')));
        self::assertFalse(NetworkCheck::worthChecking(new \InvalidArgumentException('x')));
    }

    public function testDiagnoseFailureChecksRemembersAndExplains(): void
    {
        $network = $this->network([new Response(401)], ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']]);
        $failure = new \OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException(
            'Failed to acquire ClaimRev access token after 3 attempts',
            0,
            self::curlFailure(28, 'Connection timed out after 5001 milliseconds')
        );
        $text = $network->diagnoseFailure($failure, self::config(), 'P', true, '2026-12-09 10:00:00');

        self::assertStringStartsWith("Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall.", $text);
        $write = end(\ClaimRevStubState::$queries);
        self::assertIsArray($write);
        self::assertSame(AutomationState::SETUP_LAST_NETWORK_CHECK, $write['binds'][0], 'the checklist sees it too');
        self::assertSame('P', NetworkCheck::parse((string) $write['binds'][1])['scope'] ?? null);
    }

    public function testDiagnoseFailureSkipsFailuresTheNetworkCannotExplain(): void
    {
        $network = $this->network([]);
        $text = $network->diagnoseFailure(
            new \OpenEMR\Modules\ClaimRevConnector\ModuleNotConfiguredException('ClaimRev client ID is not configured'),
            self::config(),
            'P',
            false,
            '2026-12-09 10:00:00'
        );
        self::assertSame('', $text);
        self::assertSame([], $this->history);
        self::assertSame([], \ClaimRevStubState::$queries);
    }

    public function testDiagnoseFailureStillExplainsWhenItCannotBeStored(): void
    {
        $network = $this->network([self::discovery(), new Response(200)], ['auth.claimrev.com' => ['1.1.1.1'], 'api.claimrev.com' => ['2.2.2.2']]);
        \ClaimRevStubState::$queryResults = [new \RuntimeException("Table 'mod_claimrev_automation_state' doesn't exist")];
        $text = $network->diagnoseFailure(
            new \OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException('invalid_grant'),
            self::config(),
            'P',
            true,
            '2026-12-09 10:00:00'
        );
        self::assertStringStartsWith('This server reached auth.claimrev.com and api.claimrev.com', $text);
    }

    // --- proxy -------------------------------------------------------------

    public function testProxySettingsAreReportedWithCredentialsMasked(): void
    {
        $network = $this->network([], [], [
            'HTTPS_PROXY' => 'http://alice:s3cret@proxy.local:3128',
            'http_proxy' => 'proxy.local:3128',
            'NO_PROXY' => 'localhost,.internal',
        ]);
        self::assertSame(
            [
                ['name' => 'HTTPS_PROXY', 'value' => 'http://***@proxy.local:3128'],
                ['name' => 'http_proxy', 'value' => 'proxy.local:3128'],
                ['name' => 'NO_PROXY', 'value' => 'localhost,.internal'],
            ],
            $network->proxySettings()
        );
    }

    public function testMaskingCoversSchemelessAndUserOnlyCredentials(): void
    {
        self::assertSame('***@proxy:8080', NetworkCheck::maskCredentials('bob:pw@proxy:8080'));
        self::assertSame('https://***@proxy:8080', NetworkCheck::maskCredentials('https://bob@proxy:8080'));
        self::assertSame('http://proxy:8080', NetworkCheck::maskCredentials('http://proxy:8080'));
        self::assertSame('http://***@proxy:8080', NetworkCheck::maskCredentials('http://u:p@ss@proxy:8080'), 'an @ in the password');
        self::assertSame('http://***@proxy:8080', NetworkCheck::maskCredentials('http://u:pa/ss@proxy:8080'), 'a / in the password');
        self::assertSame('***@proxy:8080', NetworkCheck::maskCredentials('u:a/b@c@proxy:8080'));
    }

    public function testUnderAWebServerHttpProxyIsIgnoredAndServerVariablesCount(): void
    {
        // httpoxy: a request's "Proxy:" header arrives as HTTP_PROXY, and HTTP_PROXY never applies to HTTPS.
        $network = $this->network(
            [],
            [],
            ['http_proxy' => 'http://evil:1', 'NO_PROXY' => 'localhost'],
            ['HTTP_PROXY' => 'http://evil:2', 'HTTPS_PROXY' => 'http://proxy.local:3128'],
            'fpm-fcgi'
        );
        self::assertSame(
            [
                ['name' => 'HTTPS_PROXY', 'value' => 'http://proxy.local:3128'],
                ['name' => 'NO_PROXY', 'value' => 'localhost'],
            ],
            $network->proxySettings()
        );
    }

    public function testAProxyOnlyInServerVariablesStillCountsForDns(): void
    {
        $network = $this->network([self::discovery()], [], [], ['HTTPS_PROXY' => 'http://proxy.local:3128'], 'apache2handler');
        self::assertSame(NetworkCheck::REACHABLE, $network->checkTarget(self::zitadelTarget())['status']);
    }

    public function testTheSameProxyValueUnderBothCasesIsListedOnce(): void
    {
        // getenv() is case-insensitive on Windows, so both spellings return the same value.
        $network = $this->network([], [], ['HTTPS_PROXY' => 'http://p:3128', 'https_proxy' => 'http://p:3128']);
        self::assertSame([['name' => 'HTTPS_PROXY', 'value' => 'http://p:3128']], $network->proxySettings());
    }

    // --- storage -----------------------------------------------------------

    public function testSaveStoresTheRunWithoutMessagesAndParseRestoresIt(): void
    {
        $network = $this->network(
            [self::curlFailure(7, 'Failed to connect: Connection refused'), new Response(200)],
            ['auth.claimrev.com' => ['34.1.2.3'], 'api.claimrev.com' => ['20.1.1.1']],
            ['HTTPS_PROXY' => 'http://u:p@proxy:3128']
        );
        $run = $network->run(NetworkCheck::targetsFor(self::config(), 'P', true), 'P', '2026-12-09 10:00:00');
        NetworkCheck::save($run);

        $write = end(\ClaimRevStubState::$queries);
        self::assertIsArray($write);
        self::assertSame(AutomationState::SETUP_LAST_NETWORK_CHECK, $write['binds'][0]);
        $json = (string) $write['binds'][1];
        self::assertStringNotContainsString('u:p', $json, 'proxy credentials are never stored');
        self::assertSame($run, NetworkCheck::parse($json));
    }

    public function testParseRejectsAnythingThatIsNotARun(): void
    {
        self::assertNull(NetworkCheck::parse(null));
        self::assertNull(NetworkCheck::parse(''));
        self::assertNull(NetworkCheck::parse('{"ok":true}'));
        self::assertNull(NetworkCheck::parse('{"scope":"P","at":"x","results":[{"st'), 'a truncated value is not a run');
    }

    public function testResultsForPicksTheHostsAnEnvironmentUses(): void
    {
        $network = $this->network(
            [new Response(200), new Response(200), new Response(200), new Response(200), new Response(200), new Response(200)],
            [
                'auth.claimrev.com' => ['1.1.1.1'], 'portalclaimrev.b2clogin.com' => ['1.1.1.2'], 'api.claimrev.com' => ['1.1.1.3'],
                'auth-staging.claimrev.com' => ['1.1.1.4'], 'stagingclaimrevcom.b2clogin.com' => ['1.1.1.5'], 'testapi.claimrev.com' => ['1.1.1.6'],
            ]
        );
        $run = $network->run(NetworkCheck::allTargets(self::config()), NetworkCheck::SCOPE_ALL, '2026-12-09 10:00:00');

        self::assertSame(
            ['auth-staging.claimrev.com', 'stagingclaimrevcom.b2clogin.com', 'testapi.claimrev.com'],
            array_column(NetworkCheck::resultsFor($run, 'S'), 'host')
        );
        self::assertSame([], NetworkCheck::resultsFor($run, 'D'));
    }
}
