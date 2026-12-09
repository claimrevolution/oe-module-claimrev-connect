<?php

/**
 * Saving a key from the Setup tab: Detect automatically stores it where a
 * sign-in works, a chosen environment is verified first, and a key that
 * works nowhere is not saved.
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
use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\ModuleNotConfiguredException;
use OpenEMR\Modules\ClaimRevConnector\NetworkCheck;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\FakeAuthTables;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\TestKeys;
use OpenEMR\Modules\ClaimRevConnector\ZitadelEnvironmentCheck;
use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyEnrollment;
use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyStore;
use PHPUnit\Framework\TestCase;

final class ZitadelKeyEnrollmentTest extends TestCase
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

    /** @param list<Response|\Throwable> $responses */
    private function enrollment(array $responses): ZitadelKeyEnrollment
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new ZitadelKeyEnrollment(new ZitadelEnvironmentCheck(new Client(['handler' => $stack])));
    }

    /** @var list<array<string, mixed>> */
    private array $networkHistory = [];

    /**
     * An enrollment that also runs the network check when a sign-in service can't be reached.
     *
     * @param list<Response|\Throwable> $responses key probes
     * @param list<Response|\Throwable> $networkResponses network check GETs
     */
    private function enrollmentWithNetwork(array $responses, array $networkResponses = []): ZitadelKeyEnrollment
    {
        $this->history = [];
        $this->networkHistory = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $networkStack = HandlerStack::create(new MockHandler($networkResponses));
        $networkStack->push(Middleware::history($this->networkHistory));
        return new ZitadelKeyEnrollment(
            new ZitadelEnvironmentCheck(new Client(['handler' => $stack])),
            new NetworkCheck(
                new Client(['handler' => $networkStack]),
                static fn (string $host): array => ['34.0.0.1'],
                static fn (string $name): string|false => false
            )
        );
    }

    private static function timedOut(string $host): ConnectException
    {
        return new ConnectException(
            'cURL error 28: Connection timed out after 5001 milliseconds',
            new Request('POST', "https://{$host}/oauth/v2/token"),
            null,
            ['errno' => 28, 'error' => 'Connection timed out after 5001 milliseconds']
        );
    }

    /** @return list<string> */
    private function probedHosts(): array
    {
        return array_map(
            static function (array $transaction): string {
                $request = $transaction['request'];
                self::assertInstanceOf(Request::class, $request);
                return $request->getUri()->getHost();
            },
            $this->history
        );
    }

    /** @param array<string, mixed> $globals */
    private static function config(array $globals = []): GlobalConfig
    {
        return new GlobalConfig($globals + [GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'P']);
    }

    private static function accepted(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"x","expires_in":43199}');
    }

    private static function rejected(): Response
    {
        return new Response(400, ['Content-Type' => 'application/json'], '{"error":"invalid_grant"}');
    }

    public function testDetectStoresAStagingKeyUnderStaging(): void
    {
        $result = $this->enrollment([self::rejected(), self::accepted()])
            ->enroll(TestKeys::keyFileJson(['keyId' => 'stg']), ZitadelKeyEnrollment::DETECT, self::config());

        self::assertTrue($result->saved);
        self::assertSame(ZitadelKeyEnrollment::SAVED, $result->outcome);
        self::assertSame('S', $result->environment);
        self::assertSame(['S'], array_keys($this->tables->keys));
        self::assertSame('stg', $this->tables->keys['S']['zitadel_key_id']);
    }

    public function testDetectStoresAProductionKeyUnderProductionEvenWhenStagingIsActive(): void
    {
        $result = $this->enrollment([self::accepted()])
            ->enroll(TestKeys::keyFileJson(), ZitadelKeyEnrollment::DETECT, self::config([GlobalConfig::CONFIG_OPTION_ENVIRONMENT => 'S']));

        self::assertSame('P', $result->environment);
        self::assertSame(['P'], array_keys($this->tables->keys));
    }

    public function testAKeyThatWorksNowhereIsNotSaved(): void
    {
        $result = $this->enrollment([self::rejected(), self::rejected()])
            ->enroll(TestKeys::keyFileJson(), ZitadelKeyEnrollment::DETECT, self::config());

        self::assertFalse($result->saved);
        self::assertSame(ZitadelKeyEnrollment::NOT_ACCEPTED, $result->outcome);
        self::assertSame([], $this->tables->keys);
    }

    public function testWhenNoInstanceCanBeReachedTheKeyIsNotSavedAndTheMessageSaysWhy(): void
    {
        $down = new ConnectException('timed out', new Request('POST', 'https://auth.claimrev.com/oauth/v2/token'));
        $result = $this->enrollment([$down, self::rejected()])
            ->enroll(TestKeys::keyFileJson(), ZitadelKeyEnrollment::DETECT, self::config());

        self::assertFalse($result->saved);
        self::assertSame(ZitadelKeyEnrollment::UNREACHABLE, $result->outcome);
        self::assertSame([], $this->tables->keys);
    }

    public function testAChosenEnvironmentIsVerifiedAgainstThatInstanceOnly(): void
    {
        $result = $this->enrollment([self::accepted()])
            ->enroll(TestKeys::keyFileJson(), 'S', self::config());

        self::assertSame(ZitadelKeyEnrollment::SAVED, $result->outcome);
        self::assertSame('S', $result->environment);
        self::assertSame(['auth-staging.claimrev.com'], $this->probedHosts());
    }

    public function testAChosenEnvironmentThatRejectsTheKeySaysWhereItWorks(): void
    {
        // Production chosen, production rejects; only staging is asked next.
        $result = $this->enrollment([self::rejected(), self::accepted()])
            ->enroll(TestKeys::keyFileJson(), 'P', self::config());

        self::assertSame(['auth.claimrev.com', 'auth-staging.claimrev.com'], $this->probedHosts(), 'production is not asked twice');
        self::assertFalse($result->saved);
        self::assertSame(ZitadelKeyEnrollment::REJECTED, $result->outcome);
        self::assertSame('P', $result->environment);
        self::assertSame('S', $result->worksIn);
        self::assertSame([], $this->tables->keys);
    }

    public function testARefusedStagingChoiceAsksOnlyProduction(): void
    {
        $result = $this->enrollment([self::rejected(), self::accepted()])
            ->enroll(TestKeys::keyFileJson(), 's', self::config());

        self::assertSame(ZitadelKeyEnrollment::REJECTED, $result->outcome);
        self::assertSame('S', $result->environment);
        self::assertSame('P', $result->worksIn);
        self::assertSame(['auth-staging.claimrev.com', 'auth.claimrev.com'], $this->probedHosts());
    }

    public function testCustomIsVerifiedAgainstTheOverrideInstance(): void
    {
        $config = self::config([
            GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_AUTHORITY => 'https://auth.example.test',
            GlobalConfig::CONFIG_OPTION_DEV_ZITADEL_PROJECT => '42',
        ]);

        $result = $this->enrollment([self::accepted()])->enroll(TestKeys::keyFileJson(), 'D', $config);

        self::assertSame(ZitadelKeyEnrollment::SAVED, $result->outcome);
        self::assertSame('D', $result->environment);
        self::assertSame(['auth.example.test'], $this->probedHosts());
        self::assertSame(['D'], array_keys($this->tables->keys));
    }

    public function testCustomWithoutTheOverridesIsNotConfigured(): void
    {
        $this->expectException(ModuleNotConfiguredException::class);
        $this->enrollment([])->enroll(TestKeys::keyFileJson(), 'D', self::config());
    }

    public function testAChosenInstanceThatCannotBeReachedStillSavesButSaysItIsUnverified(): void
    {
        $result = $this->enrollment([new Response(503)])->enroll(TestKeys::keyFileJson(), 'S', self::config());

        self::assertTrue($result->saved);
        self::assertSame(ZitadelKeyEnrollment::SAVED_UNVERIFIED, $result->outcome);
        self::assertSame(['S'], array_keys($this->tables->keys));
    }

    public function testDetectWithBothInstancesBlockedNamesEachHostAndTheFirewall(): void
    {
        $result = $this->enrollmentWithNetwork([self::timedOut('auth.claimrev.com'), self::timedOut('auth-staging.claimrev.com')])
            ->enroll(TestKeys::keyFileJson(), ZitadelKeyEnrollment::DETECT, self::config());

        self::assertSame(ZitadelKeyEnrollment::UNREACHABLE, $result->outcome);
        self::assertSame([], $this->networkHistory, 'the probes already said why; nothing is asked twice');
        self::assertStringContainsString(
            "Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall.",
            $result->network
        );
        self::assertStringContainsString(
            "Couldn't reach auth-staging.claimrev.com: connection timed out — likely an outbound firewall.",
            $result->network
        );
        self::assertStringContainsString(
            'Allow outbound HTTPS (443) from this server to auth.claimrev.com, auth-staging.claimrev.com.',
            $result->network
        );
    }

    public function testAChosenInstanceThatTimedOutIsSavedAsBlockedAndTheRunIsStored(): void
    {
        $result = $this->enrollmentWithNetwork([self::timedOut('auth.claimrev.com')])
            ->enroll(TestKeys::keyFileJson(), 'P', self::config());

        self::assertSame(ZitadelKeyEnrollment::SAVED_UNVERIFIED, $result->outcome);
        self::assertTrue($result->networkBlocked, 'setup.php skips the post-save sign-in: it would only time out again');
        self::assertSame([], $this->networkHistory);
        $stored = null;
        foreach (\ClaimRevStubState::$queries as $query) {
            if (($query['binds'][0] ?? null) === AutomationState::SETUP_LAST_NETWORK_CHECK && str_starts_with($query['sql'], 'INSERT')) {
                $stored = NetworkCheck::parse((string) $query['binds'][1]);
            }
        }
        self::assertNotNull($stored, "the checklist's Network row shows what the key save found");
        self::assertSame('P', $stored['scope']);
        self::assertSame([NetworkCheck::BLOCKED], array_column($stored['results'], 'status'));
    }

    public function testDetectChecksOnlyTheInstanceThatCouldNotBeReached(): void
    {
        $result = $this->enrollmentWithNetwork([self::timedOut('auth.claimrev.com'), self::rejected()])
            ->enroll(TestKeys::keyFileJson(), ZitadelKeyEnrollment::DETECT, self::config());

        self::assertSame(ZitadelKeyEnrollment::UNREACHABLE, $result->outcome);
        self::assertStringContainsString("Couldn't reach auth.claimrev.com", $result->network);
        self::assertStringNotContainsString('auth-staging', $result->network);
    }

    public function testAServerErrorFromTheChosenInstanceIsNotBlamedOnTheNetwork(): void
    {
        $result = $this->enrollmentWithNetwork([new Response(503)], [new Response(200, ['Content-Type' => 'application/json'], '{"issuer":"https://auth-staging.claimrev.com"}')])
            ->enroll(TestKeys::keyFileJson(), 'S', self::config());

        self::assertSame(ZitadelKeyEnrollment::SAVED_UNVERIFIED, $result->outcome);
        self::assertCount(1, $this->networkHistory);
        self::assertSame(
            'https://auth-staging.claimrev.com/.well-known/openid-configuration',
            (string) $this->networkHistory[0]['request']->getUri()
        );
        self::assertStringStartsWith('This server reached auth-staging.claimrev.com, so the network is not blocking ClaimRev', $result->network);
        self::assertFalse($result->networkBlocked);
    }

    public function testAcceptedAndRejectedKeysRunNoNetworkCheck(): void
    {
        $saved = $this->enrollmentWithNetwork([self::accepted()])->enroll(TestKeys::keyFileJson(), 'P', self::config());
        self::assertSame('', $saved->network);
        $refused = $this->enrollmentWithNetwork([self::rejected(), self::rejected()])
            ->enroll(TestKeys::keyFileJson(), ZitadelKeyEnrollment::DETECT, self::config());
        self::assertSame(ZitadelKeyEnrollment::NOT_ACCEPTED, $refused->outcome);
        self::assertSame('', $refused->network);
        self::assertSame([], $this->networkHistory);
    }

    public function testANetworkCheckThatBreaksNeverHidesTheOutcome(): void
    {
        // An empty mock queue makes the network check's own request throw a non-Guzzle error.
        $result = $this->enrollmentWithNetwork([new Response(503)], [])
            ->enroll(TestKeys::keyFileJson(), 'S', self::config());
        self::assertSame(ZitadelKeyEnrollment::SAVED_UNVERIFIED, $result->outcome);
        self::assertSame('', $result->network);
        self::assertFalse($result->networkBlocked);
    }

    public function testAnInvalidKeyFileIsRejectedBeforeAnyNetworkCall(): void
    {
        try {
            $this->enrollment([])->enroll('{"clientId":"cr-x"}', ZitadelKeyEnrollment::DETECT, self::config());
            self::fail('expected the key to be rejected');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], $this->history);
        self::assertSame([], $this->tables->keys);
    }

    public function testAnUnknownChoiceIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->enrollment([])->enroll(TestKeys::keyFileJson(), 'X', self::config());
    }
}
