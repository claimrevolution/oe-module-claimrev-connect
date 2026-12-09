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
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\TestKeys;
use OpenEMR\Modules\ClaimRevConnector\ZitadelAuth;
use OpenEMR\Modules\ClaimRevConnector\ZitadelEnvironmentCheck;
use PHPUnit\Framework\TestCase;

final class ZitadelEnvironmentCheckTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    /** @param list<Response|\Throwable> $responses */
    private function check(array $responses): ZitadelEnvironmentCheck
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new ZitadelEnvironmentCheck(new Client(['handler' => $stack]));
    }

    /** @return list<string> Hosts the check asked for a token, in order. */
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

    /** @return array{keyId: string, key: string, userId: string, expirationDate: string} */
    private static function key(): array
    {
        return ZitadelAuth::parseKeyFile(TestKeys::keyFileJson());
    }

    private static function tokenResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"x","expires_in":43199}');
    }

    private static function rejected(): Response
    {
        return new Response(400, ['Content-Type' => 'application/json'], '{"error":"invalid_grant"}');
    }

    public function testEveryBuiltInInstanceIsTriedInOrder(): void
    {
        $check = $this->check([self::rejected(), self::tokenResponse()]);

        self::assertSame('S', $check->findEnvironment(self::key()));
        self::assertSame(['auth.claimrev.com', 'auth-staging.claimrev.com'], $this->probedHosts());
    }

    public function testAProductionKeyIsFoundOnProductionWithoutAskingStaging(): void
    {
        $check = $this->check([self::tokenResponse()]);

        self::assertSame('P', $check->findEnvironment(self::key()));
        self::assertSame(['auth.claimrev.com'], $this->probedHosts());
    }

    public function testAKeyNoInstanceAcceptsIsFoundNowhere(): void
    {
        // e.g. a revoked key: the problem is the key, not the environment.
        $check = $this->check([self::rejected(), self::rejected()]);

        $result = $check->detect(self::key());

        self::assertNull($result['environment']);
        self::assertSame(
            ['P' => ZitadelEnvironmentCheck::REJECTED, 'S' => ZitadelEnvironmentCheck::REJECTED],
            $result['statuses']
        );
    }

    public function testAnUnreachableInstanceIsSkippedNotFatal(): void
    {
        $check = $this->check([
            new ConnectException('connection refused', new Request('POST', 'https://auth.claimrev.com/oauth/v2/token')),
            self::tokenResponse(),
        ]);

        $result = $check->detect(self::key());

        self::assertSame('S', $result['environment']);
        self::assertSame(
            ['P' => ZitadelEnvironmentCheck::UNREACHABLE, 'S' => ZitadelEnvironmentCheck::ACCEPTED],
            $result['statuses']
        );
    }

    public function testAServerErrorCountsAsUnreachableNotRejected(): void
    {
        $check = $this->check([new Response(503)]);

        self::assertSame(
            ZitadelEnvironmentCheck::UNREACHABLE,
            $check->probe(self::key(), 'https://auth.claimrev.com', '394259562464542723')
        );
    }

    public function testACustomInstanceCanBeProbedDirectly(): void
    {
        $check = $this->check([self::tokenResponse()]);

        self::assertSame(ZitadelEnvironmentCheck::ACCEPTED, $check->probe(self::key(), 'https://auth.example.test', '42'));
        self::assertSame(['auth.example.test'], $this->probedHosts());
    }

    public function testTheProbeIsARealJwtBearerTokenRequestForThatInstance(): void
    {
        $check = $this->check([self::rejected(), self::tokenResponse()]);

        $check->findEnvironment(self::key());

        $request = $this->history[1]['request'];
        self::assertInstanceOf(Request::class, $request);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://auth-staging.claimrev.com/oauth/v2/token', (string) $request->getUri());
        parse_str((string) $request->getBody(), $form);
        self::assertSame(ZitadelAuth::GRANT_TYPE, $form['grant_type']);
        self::assertSame('openid urn:zitadel:iam:org:project:id:394262572515196931:aud', $form['scope']);
    }

    public function testTheMismatchMessageSaysWhatToDo(): void
    {
        $message = ZitadelEnvironmentCheck::describeMismatch('S', 'P');

        self::assertStringContainsString('stored for Production (P)', $message);
        self::assertStringContainsString('Staging environment (S)', $message);
        self::assertStringContainsString('Detect automatically', $message);
    }
}
