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
        \ClaimRevStubState::$queryResults = [['id' => 9, 'username' => 'claimrev-auto', 'authorized' => 1, 'group_name' => 'Clinicians']];
        self::assertSame(
            ['id' => 9, 'username' => 'claimrev-auto', 'authorized' => 1, 'group' => 'Clinicians'],
            AutomationUser::resolve()
        );
    }

    public function testResolveCoercesStringDbValuesToInts(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTOMATION_USER] = '9';
        \ClaimRevStubState::$queryResults = [['id' => '9', 'username' => 'claimrev-auto', 'authorized' => '1', 'group_name' => 'Clinicians']];
        self::assertSame(
            ['id' => 9, 'username' => 'claimrev-auto', 'authorized' => 1, 'group' => 'Clinicians'],
            AutomationUser::resolve()
        );
    }

    public function testResolveDefaultsGroupWhenNull(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTOMATION_USER] = '9';
        \ClaimRevStubState::$queryResults = [['id' => 9, 'username' => 'claimrev-auto', 'authorized' => 1, 'group_name' => null]];
        self::assertSame(
            ['id' => 9, 'username' => 'claimrev-auto', 'authorized' => 1, 'group' => 'Default'],
            AutomationUser::resolve()
        );
    }

    public function testRunAsSwapsTheSessionUserAndRestoresIt(): void
    {
        $_SESSION = ['authUserID' => 1, 'authUser' => 'admin', 'authProvider' => 'Default', 'userauthorized' => 1];
        $user = ['id' => 9, 'username' => 'claimrev-auto', 'authorized' => 1, 'group' => 'Clinicians'];
        $seen = AutomationUser::runAs(
            $user,
            fn () => [
                $_SESSION['authUserID'],
                $_SESSION['authUser'],
                $_SESSION['authProvider'],
                $_SESSION['userauthorized'],
            ]
        );
        self::assertSame([9, 'claimrev-auto', 'Clinicians', 1], $seen);
        self::assertSame(
            ['authUserID' => 1, 'authUser' => 'admin', 'authProvider' => 'Default', 'userauthorized' => 1],
            $_SESSION
        );
    }

    public function testRunAsRemovesKeysThatWereNotThereBefore(): void
    {
        AutomationUser::runAs(['id' => 9, 'username' => 'claimrev-auto', 'authorized' => 1, 'group' => 'Default'], fn () => null);
        self::assertSame([], $_SESSION);
    }

    public function testRunAsRestoresEvenWhenTheCallableThrows(): void
    {
        $_SESSION = ['authUserID' => 1, 'authUser' => 'admin', 'authProvider' => 'Default', 'userauthorized' => 1];
        try {
            AutomationUser::runAs(['id' => 9, 'username' => 'x', 'authorized' => 0, 'group' => 'Default'], function (): void {
                throw new \RuntimeException('boom');
            });
            self::fail('expected exception');
        } catch (\RuntimeException) {
        }
        self::assertSame(
            ['authUserID' => 1, 'authUser' => 'admin', 'authProvider' => 'Default', 'userauthorized' => 1],
            $_SESSION
        );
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
