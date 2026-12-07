<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use PHPUnit\Framework\TestCase;

final class ModuleSessionTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testSetGetHasRemoveUseTheNativeSessionWhenNoWrapperExists(): void
    {
        self::assertFalse(ModuleSession::has('authUserID'));
        ModuleSession::set('authUserID', 7);
        self::assertTrue(ModuleSession::has('authUserID'));
        self::assertSame(7, ModuleSession::get('authUserID'));
        ModuleSession::remove('authUserID');
        self::assertFalse(ModuleSession::has('authUserID'));
        self::assertNull(ModuleSession::get('authUserID'));
    }

    public function testRunWithOverridesMakesOverridesVisibleInsideFnAndReturnsItsValue(): void
    {
        $_SESSION['authUserID'] = 1;
        $_SESSION['authUser'] = 'brad';

        $seenDuring = ModuleSession::runWithOverrides(
            ['authUserID' => 99, 'authUser' => 'automation'],
            function () {
                return [ModuleSession::get('authUserID'), ModuleSession::get('authUser')];
            }
        );

        self::assertSame([99, 'automation'], $seenDuring);
    }

    public function testRunWithOverridesRestoresOriginalValuesAfterward(): void
    {
        $_SESSION['authUserID'] = 1;
        $_SESSION['authUser'] = 'brad';

        ModuleSession::runWithOverrides(
            ['authUserID' => 99, 'authUser' => 'automation'],
            function () {
                return null;
            }
        );

        self::assertSame(1, $_SESSION['authUserID']);
        self::assertSame('brad', $_SESSION['authUser']);
    }

    public function testRunWithOverridesRemovesKeysThatDidNotExistBeforehand(): void
    {
        self::assertArrayNotHasKey('automationFlag', $_SESSION);

        ModuleSession::runWithOverrides(
            ['automationFlag' => true],
            function () {
                return null;
            }
        );

        self::assertArrayNotHasKey('automationFlag', $_SESSION);
    }

    public function testRunWithOverridesRestoresEvenWhenFnThrows(): void
    {
        $_SESSION['authUserID'] = 1;

        try {
            ModuleSession::runWithOverrides(
                ['authUserID' => 99],
                function () {
                    throw new \RuntimeException('boom');
                }
            );
            self::fail('Expected exception to propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(1, $_SESSION['authUserID']);
    }
}
