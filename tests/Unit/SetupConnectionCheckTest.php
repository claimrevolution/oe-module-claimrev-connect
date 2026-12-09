<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException;
use OpenEMR\Modules\ClaimRevConnector\SetupConnectionCheck;
use PHPUnit\Framework\TestCase;

final class SetupConnectionCheckTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testSuccessfulProbeIsOk(): void
    {
        $calls = 0;
        $result = SetupConnectionCheck::run(function () use (&$calls): array {
            $calls++;
            return ['accountNumber' => 'DEMO1'];
        }, 'S', '2026-12-09 10:00:00');
        self::assertSame(1, $calls);
        self::assertSame(['ok' => true, 'environment' => 'S', 'at' => '2026-12-09 10:00:00', 'message' => '', 'network' => ''], $result);
    }

    public function testASignInTheServiceAnsweredWithAnErrorIsRecordedAsRefused(): void
    {
        $answer = new RequestException(
            'Client error: 401 Unauthorized',
            new Request('POST', 'https://auth.claimrev.com/oauth/v2/token'),
            new Response(401, [], '{"error":"invalid_client"}')
        );
        $result = SetupConnectionCheck::run(
            static fn () => throw new ClaimRevAuthenticationException('invalid_client', 0, $answer),
            'P',
            '2026-12-09 10:00:00'
        );
        self::assertFalse($result['ok']);
        self::assertSame('P', $result['environment']);
        self::assertSame('Sign-in was refused: invalid_client', $result['message']);
    }

    public function testASignInThatGotNoAnswerFailedButWasNotRefused(): void
    {
        $noAnswer = new ConnectException(
            'cURL error 28: Connection timed out after 5001 milliseconds',
            new Request('POST', 'https://auth.claimrev.com/oauth/v2/token')
        );
        $result = SetupConnectionCheck::run(
            static fn () => throw new ClaimRevAuthenticationException('Failed to acquire ClaimRev access token after 1 attempt: cURL error 28', 0, $noAnswer),
            'P',
            '2026-12-09 10:00:00'
        );
        self::assertSame('Sign-in failed: Failed to acquire ClaimRev access token after 1 attempt: cURL error 28', $result['message']);

        $noCause = SetupConnectionCheck::run(
            static fn () => throw new ClaimRevAuthenticationException('ClaimRev token response missing access_token'),
            'P',
            '2026-12-09 10:00:00'
        );
        self::assertSame('Sign-in failed: ClaimRev token response missing access_token', $noCause['message']);
    }

    public function testAnyOtherFailureKeepsItsMessageOnOneShortLine(): void
    {
        $result = SetupConnectionCheck::run(
            static fn () => throw new \RuntimeException("cURL error 28\n" . str_repeat('x', 500)),
            'p',
            '2026-12-09 10:00:00'
        );
        self::assertFalse($result['ok']);
        self::assertSame('P', $result['environment']);
        self::assertStringStartsWith('cURL error 28 x', $result['message']);
        self::assertStringNotContainsString("\n", $result['message']);
        self::assertLessThanOrEqual(SetupConnectionCheck::MESSAGE_MAX, mb_strlen($result['message']));
    }

    public function testAFailureIsDiagnosedAndTheDiagnosisKept(): void
    {
        $seen = null;
        $result = SetupConnectionCheck::run(
            static fn () => throw new ClaimRevAuthenticationException('Failed to acquire ClaimRev access token after 3 attempts: cURL error 28'),
            'P',
            '2026-12-09 10:00:00',
            static function (\Throwable $e) use (&$seen): string {
                $seen = $e;
                return "Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall.";
            }
        );
        self::assertFalse($result['ok']);
        self::assertInstanceOf(ClaimRevAuthenticationException::class, $seen);
        self::assertSame("Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall.", $result['network']);
        self::assertStringStartsWith('Sign-in failed', $result['message'], 'a timeout is not a refusal');
    }

    public function testASuccessIsNeverDiagnosed(): void
    {
        $result = SetupConnectionCheck::run(
            static fn (): array => [],
            'P',
            '2026-12-09 10:00:00',
            static fn (\Throwable $e): string => throw new \LogicException('not called')
        );
        self::assertTrue($result['ok']);
        self::assertSame('', $result['network']);
    }

    public function testADiagnosisThatFailsLeavesTheResultIntact(): void
    {
        $result = SetupConnectionCheck::run(
            static fn () => throw new \RuntimeException('boom'),
            'P',
            '2026-12-09 10:00:00',
            static fn (\Throwable $e): string => throw new \RuntimeException('network check broke')
        );
        self::assertFalse($result['ok']);
        self::assertSame('boom', $result['message']);
        self::assertSame('', $result['network']);
    }

    public function testSaveStoresJsonUnderTheStateKey(): void
    {
        $result = ['ok' => false, 'environment' => 'P', 'at' => '2026-12-09 10:00:00', 'message' => 'x', 'network' => "Couldn't reach auth.claimrev.com: DNS lookup failed."];
        SetupConnectionCheck::save($result);
        $write = end(\ClaimRevStubState::$queries);
        self::assertIsArray($write);
        self::assertStringContainsString('mod_claimrev_automation_state', $write['sql']);
        self::assertSame(AutomationState::SETUP_LAST_CONNECTION_TEST, $write['binds'][0]);
        self::assertSame($result, SetupConnectionCheck::parse((string) $write['binds'][1]));
    }

    public function testLoadReadsTheStoredResult(): void
    {
        \ClaimRevStubState::$queryResults = ['{"ok":false,"environment":"S","at":"2026-12-09 09:00:00","message":"nope"}'];
        self::assertSame(
            ['ok' => false, 'environment' => 'S', 'at' => '2026-12-09 09:00:00', 'message' => 'nope', 'network' => ''],
            SetupConnectionCheck::load(),
            'a result stored before the network check existed reads with no network text'
        );
        self::assertSame([AutomationState::SETUP_LAST_CONNECTION_TEST], \ClaimRevStubState::$queries[0]['binds']);
    }

    public function testParseRejectsMissingOrBrokenValues(): void
    {
        self::assertNull(SetupConnectionCheck::parse(null));
        self::assertNull(SetupConnectionCheck::parse(''));
        self::assertNull(SetupConnectionCheck::parse('not json'));
        self::assertNull(SetupConnectionCheck::parse('"a string"'));
        self::assertNull(SetupConnectionCheck::parse('{"environment":"P","at":"x"}'));
    }
}
