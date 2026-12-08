<?php

/**
 * ModuleSession on OpenEMR 8.0.0-8.0.0.3's SessionWrapperFactory shape: the
 * class exists but only has getWrapper() (no getInstance/getActiveSession/
 * getActiveStorage/setActiveSession). A plain class_exists() check would
 * call those missing methods and fatal; ModuleSession must instead fall
 * back to the legacy $_SESSION path, exactly as it does when the class
 * doesn't exist at all (7.x and the other unit tests).
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ModuleSessionLegacyFactoryTest extends TestCase
{
    private static function declareDouble(): void
    {
        require __DIR__ . '/../Stubs/SessionFactoryDoubles800x.php';
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHasModernFactoryIsFalseOnTheOldFactoryShape(): void
    {
        self::declareDouble();

        self::assertTrue(class_exists(\OpenEMR\Common\Session\SessionWrapperFactory::class));
        self::assertFalse(ModuleSession::hasModernFactory());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSetGetHasRemoveFallBackToTheNativeSessionOnTheOldFactoryShape(): void
    {
        self::declareDouble();
        $_SESSION = [];

        self::assertFalse(ModuleSession::has('authUserID'));
        ModuleSession::set('authUserID', 7);
        self::assertTrue(ModuleSession::has('authUserID'));
        self::assertSame(7, ModuleSession::get('authUserID'));
        ModuleSession::remove('authUserID');
        self::assertFalse(ModuleSession::has('authUserID'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRunWithOverridesFallsBackToTheNativeSessionOnTheOldFactoryShape(): void
    {
        self::declareDouble();
        $_SESSION = ['authUserID' => 1];

        $seenDuring = ModuleSession::runWithOverrides(
            ['authUserID' => 99],
            function () {
                return ModuleSession::get('authUserID');
            }
        );

        self::assertSame(99, $seenDuring);
        self::assertSame(1, $_SESSION['authUserID']);
    }
}
