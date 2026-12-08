<?php

/**
 * ModuleSession's legacy path against core's 7.x / 8.0.0.x SessionUtil,
 * which session_start()s (replacing $_SESSION with the stored session) on
 * every write. BillingProcessor writes bn_x12 that way mid-run, so an
 * in-memory-only override would be wiped before core records the billing
 * user. In a CLI run the overrides are persisted so they survive.
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ModuleSessionLegacyPersistTest extends TestCase
{
    public function testPersistsOnlyInCliAndOnlyWhenCoreCanPersist(): void
    {
        // This process has no SessionUtil (see the separate-process tests).
        self::assertFalse(class_exists(\OpenEMR\Common\Session\SessionUtil::class, false));
        self::assertFalse(ModuleSession::persistsLegacyOverrides('cli'));
        self::assertFalse(ModuleSession::persistsLegacyOverrides('apache2handler'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBrowserRequestsNeverPersistIntoTheUsersLogin(): void
    {
        require __DIR__ . '/../Stubs/SessionUtilLegacyDouble.php';
        self::assertTrue(ModuleSession::persistsLegacyOverrides('cli'));
        self::assertFalse(ModuleSession::persistsLegacyOverrides('apache2handler'));
        self::assertFalse(ModuleSession::persistsLegacyOverrides('fpm-fcgi'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCliOverridesSurviveCoreReloadingTheSession(): void
    {
        require __DIR__ . '/../Stubs/SessionUtilLegacyDouble.php';
        SessionUtil::$stored = ['site_id' => 'default'];
        $_SESSION = ['site_id' => 'default', 'inMemoryOnly' => 'x', 'authUserID' => 1];

        $seen = ModuleSession::runWithOverrides(['authUserID' => 99, 'authUser' => 'auto'], function (): array {
            // What BillingProcessor::buildProcessingTaskFromPost() does.
            SessionUtil::unsetSession(['bn_x12']);
            SessionUtil::setSession('bn_x12', true);
            return [$_SESSION['authUserID'] ?? null, $_SESSION['authUser'] ?? null, $_SESSION['inMemoryOnly'] ?? null];
        });

        self::assertSame([99, 'auto', 'x'], $seen);
        self::assertSame(1, $_SESSION['authUserID']);
        self::assertArrayNotHasKey('authUser', $_SESSION);
        self::assertSame(1, SessionUtil::$stored['authUserID']);
        self::assertArrayNotHasKey('authUser', SessionUtil::$stored);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCliOverridesAreRestoredWhenFnThrows(): void
    {
        require __DIR__ . '/../Stubs/SessionUtilLegacyDouble.php';
        $_SESSION = [];
        try {
            ModuleSession::runWithOverrides(['authUserID' => 99], function (): void {
                SessionUtil::setSession('bn_x12', true);
                throw new \RuntimeException('boom');
            });
            self::fail('expected the exception');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertArrayNotHasKey('authUserID', $_SESSION);
        self::assertArrayNotHasKey('authUserID', SessionUtil::$stored);
    }
}
