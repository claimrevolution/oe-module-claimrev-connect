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
    private function network(array $responses, array $dns = [], array $env = []): NetworkCheck
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new NetworkCheck(
            new Client(['handler' => $stack]),
            static fn (string $host): array => $dns[$host] ?? [],
            static fn (string $name): string|false => $env[$name] ?? false
        );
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

    public function testAnyHttpResponseIsReachableAndRecordsItsStatusAndIps(): void
    {
        $network = $this->network([new Response(404)], ['auth.claimrev.com' => ['34.1.2.3', '34.1.2.4']]);
        $result = $network->checkTarget(self::zitadelTarget());

        self::assertSame(NetworkCheck::REACHABLE, $result['status']);
        self::assertSame(404, $result['httpStatus']);
        self::assertSame(['34.1.2.3', '34.1.2.4'], $result['ips']);
        self::assertSame(443, $result['port']);
        self::assertSame(['https://auth.claimrev.com/.well-known/openid-configuration'], $this->requestedUrls());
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
        $network = $this->network([new Response(200)], [], ['HTTPS_PROXY' => 'http://proxy.local:3128']);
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
            'ssl connect' => [35, 'OpenSSL SSL_connect: SSL_ERROR_SYSCALL in connection to auth.claimrev.com:443', true, NetworkCheck::TLS_FAILED],
            'peer verification' => [60, 'SSL certificate problem: self-signed certificate in certificate chain', false, NetworkCheck::TLS_FAILED],
            'peer failed verification' => [51, "SSL: no alternative certificate subject name matches target host name 'auth.claimrev.com'", false, NetworkCheck::TLS_FAILED],
            'ca cert bad file' => [77, 'error setting certificate verify locations: CAfile: /etc/ssl/certs/ca-certificates.crt', false, NetworkCheck::TLS_FAILED],
            'recv error' => [56, 'Recv failure: Connection reset by peer', false, NetworkCheck::ERROR],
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
        $network = $this->network([new Response(200)], ['auth.claimrev.com' => ['34.1.2.3']]);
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
            [new Response(200), new Response(401)],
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
        $network = $this->network([new Response(200), new Response(200)], ['auth.claimrev.com' => ['1.1.1.1'], 'api.claimrev.com' => ['2.2.2.2']]);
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
        self::assertSame('http://***@proxy:8080/path@x', NetworkCheck::maskCredentials('http://u:p@ss@proxy:8080/path@x'));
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
