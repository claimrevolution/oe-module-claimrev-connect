<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutomationUser;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use PHPUnit\Framework\TestCase;

final class AutomationUserTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $_SESSION = [];
    }

    public function testResolveReturnsNullWhenTheSettingIsEmpty(): void
    {
        self::assertNull(AutomationUser::resolve());
        self::assertSame([], \ClaimRevStubState::$queries);
    }

    public function testResolveReturnsNullWhenTheUserIsMissingOrInactive(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTOMATION_USER] = '9';
        self::assertNull(AutomationUser::resolve());
        self::assertStringContainsString('active = 1', \ClaimRevStubState::$queries[0]['sql']);
    }

    public function testResolveReturnsTheUser(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTOMATION_USER] = '9';
        \ClaimRevStubState::$queryResults = [['id' => 9, 'username' => 'claimrev-auto']];
        self::assertSame(['id' => 9, 'username' => 'claimrev-auto'], AutomationUser::resolve());
    }

    public function testRunAsSwapsTheSessionUserAndRestoresIt(): void
    {
        $_SESSION = ['authUserID' => 1, 'authUser' => 'admin'];
        $seen = AutomationUser::runAs(['id' => 9, 'username' => 'claimrev-auto'], fn () => [$_SESSION['authUserID'], $_SESSION['authUser']]);
        self::assertSame([9, 'claimrev-auto'], $seen);
        self::assertSame(['authUserID' => 1, 'authUser' => 'admin'], $_SESSION);
    }

    public function testRunAsRemovesKeysThatWereNotThereBefore(): void
    {
        AutomationUser::runAs(['id' => 9, 'username' => 'claimrev-auto'], fn () => null);
        self::assertSame([], $_SESSION);
    }

    public function testRunAsRestoresEvenWhenTheCallableThrows(): void
    {
        $_SESSION = ['authUserID' => 1, 'authUser' => 'admin'];
        try {
            AutomationUser::runAs(['id' => 9, 'username' => 'x'], function (): void {
                throw new \RuntimeException('boom');
            });
            self::fail('expected exception');
        } catch (\RuntimeException) {
        }
        self::assertSame(['authUserID' => 1, 'authUser' => 'admin'], $_SESSION);
    }

    public function testUserOptionsStartsWithNotSetAndLabelsUsers(): void
    {
        \ClaimRevStubState::$queryResults = [[
            ['id' => 9, 'username' => 'claimrev-auto', 'fname' => 'ClaimRev', 'lname' => 'Auto'],
        ]];
        self::assertSame(['' => '(not set)', '9' => 'Auto, ClaimRev (claimrev-auto)'], AutomationUser::userOptions());
    }

    public function testUserOptionsSurvivesADatabaseError(): void
    {
        \ClaimRevStubState::$queryResults = [new \RuntimeException('no db')];
        self::assertSame(['' => '(not set)'], AutomationUser::userOptions());
    }
}
