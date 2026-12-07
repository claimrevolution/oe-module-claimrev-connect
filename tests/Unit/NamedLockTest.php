<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\NamedLock;
use PHPUnit\Framework\TestCase;

final class NamedLockTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testAcquireReturnsTrueOnlyWhenMysqlGrantsTheLock(): void
    {
        \ClaimRevStubState::$queryResults = [1, 0, null];
        self::assertTrue(NamedLock::acquire('x'));
        self::assertFalse(NamedLock::acquire('x'));
        self::assertFalse(NamedLock::acquire('x'));
        self::assertStringContainsString('GET_LOCK(?, 0)', \ClaimRevStubState::$queries[0]['sql']);
        self::assertSame(['x'], \ClaimRevStubState::$queries[0]['binds']);
    }

    public function testReleaseIssuesReleaseLock(): void
    {
        NamedLock::release('x');
        self::assertStringContainsString('RELEASE_LOCK(?)', \ClaimRevStubState::$queries[0]['sql']);
    }

    public function testAcquireAcceptsStringResultsBecauseAdodbReturnsStrings(): void
    {
        \ClaimRevStubState::$queryResults = ['1', '0'];
        self::assertTrue(NamedLock::acquire('x'));
        self::assertFalse(NamedLock::acquire('x'));
    }

    public function testReleaseNeverThrowsWhenTheQueryFails(): void
    {
        \ClaimRevStubState::$queryResults = [new \RuntimeException('connection gone')];
        NamedLock::release('x');
        self::assertStringContainsString('RELEASE_LOCK(?)', \ClaimRevStubState::$queries[0]['sql']);
    }
}
