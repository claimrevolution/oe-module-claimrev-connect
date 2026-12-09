<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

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
        self::assertSame(['ok' => true, 'environment' => 'S', 'at' => '2026-12-09 10:00:00', 'message' => ''], $result);
    }

    public function testAuthenticationFailureIsRecordedAsSignInRefused(): void
    {
        $result = SetupConnectionCheck::run(
            static fn () => throw new ClaimRevAuthenticationException('invalid_client'),
            'P',
            '2026-12-09 10:00:00'
        );
        self::assertFalse($result['ok']);
        self::assertSame('P', $result['environment']);
        self::assertSame('Sign-in was refused: invalid_client', $result['message']);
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

    public function testSaveStoresJsonUnderTheStateKey(): void
    {
        $result = ['ok' => true, 'environment' => 'P', 'at' => '2026-12-09 10:00:00', 'message' => ''];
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
            ['ok' => false, 'environment' => 'S', 'at' => '2026-12-09 09:00:00', 'message' => 'nope'],
            SetupConnectionCheck::load()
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
