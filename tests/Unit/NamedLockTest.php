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

    /** The scoping expression every GET_LOCK/RELEASE_LOCK call must wrap the name in. */
    private const SCOPE_EXPR = "CONCAT('claimrev.', SHA1(CONCAT(DATABASE(), '/', ?)))";

    public function testAcquireReturnsTrueOnlyWhenMysqlGrantsTheLock(): void
    {
        \ClaimRevStubState::$queryResults = [1, 0];
        self::assertTrue(NamedLock::acquire('x'));
        self::assertFalse(NamedLock::acquire('x'));
        self::assertStringContainsString('GET_LOCK(' . self::SCOPE_EXPR . ', ?)', \ClaimRevStubState::$queries[0]['sql']);
        self::assertSame(['x', 0], \ClaimRevStubState::$queries[0]['binds']);
    }

    public function testAcquirePassesAWaitTimeoutWhenGiven(): void
    {
        \ClaimRevStubState::$queryResults = [1];
        self::assertTrue(NamedLock::acquire('x', 5));
        self::assertSame(['x', 5], \ClaimRevStubState::$queries[0]['binds']);
    }

    public function testAcquireScopesTheLockNameToTheCurrentDatabaseSoSitesSharingAMysqlServerDoNotCollide(): void
    {
        // Scoped name is always 'claimrev.' + a 40-char SHA1 hex digest = 49 chars, under MySQL's 64 limit.
        \ClaimRevStubState::$queryResults = [1];
        NamedLock::acquire('openemr.claimrev_send');
        self::assertStringContainsString('DATABASE()', \ClaimRevStubState::$queries[0]['sql']);
    }

    public function testAcquireLogsAWarningAndReturnsFalseWhenGetLockReturnsNullBecauseThatIsAnErrorNotBusy(): void
    {
        \ClaimRevStubState::$queryResults = [null];
        self::assertFalse(NamedLock::acquire('x'));
        self::assertSame('warning', \ClaimRevStubState::$logs[0]['level']);
        self::assertSame('x', \ClaimRevStubState::$logs[0]['context']['name']);
    }

    public function testReleaseIssuesReleaseLock(): void
    {
        NamedLock::release('x');
        self::assertStringContainsString('RELEASE_LOCK(' . self::SCOPE_EXPR . ')', \ClaimRevStubState::$queries[0]['sql']);
        self::assertSame(['x'], \ClaimRevStubState::$queries[0]['binds']);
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
        self::assertStringContainsString('RELEASE_LOCK(' . self::SCOPE_EXPR . ')', \ClaimRevStubState::$queries[0]['sql']);
    }
}
