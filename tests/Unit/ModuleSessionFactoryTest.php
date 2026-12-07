<?php

/**
 * ModuleSession::runWithOverrides on the 8.x SessionWrapperFactory path.
 *
 * The factory and the Symfony session classes are not in vendor, and
 * defining them would flip every other test onto the factory path
 * (ModuleSession checks class_exists), so each test runs in its own process
 * and declares minimal doubles there.
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ModuleSessionFactoryTest extends TestCase
{
    private static function declareDoubles(): void
    {
        require __DIR__ . '/../Stubs/SessionFactoryDoubles.php';
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOverrideSwapsInTheMockStorageAndRestoresTheRealOne(): void
    {
        self::declareDoubles();
        $factory = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance();
        $realStorage = new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage();
        $real = new \Symfony\Component\HttpFoundation\Session\Session($realStorage);
        $real->set('authUserID', 1);
        $factory->setActiveSession($real, $realStorage);

        $seen = ModuleSession::runWithOverrides(['authUserID' => 99], function () use ($factory, $realStorage): array {
            return [
                ModuleSession::get('authUserID'),
                $factory->getActiveStorage() !== $realStorage && $factory->getActiveStorage() !== null,
            ];
        });

        self::assertSame([99, true], $seen);
        self::assertSame($real, $factory->getActiveSession());
        self::assertSame($realStorage, $factory->getActiveStorage());
        self::assertSame(1, $real->get('authUserID'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNullPreviousStorageIsRestoredToNullEvenWhenFnThrows(): void
    {
        self::declareDoubles();
        $factory = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance();
        $real = new \Symfony\Component\HttpFoundation\Session\Session(
            new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage()
        );
        $factory->setActiveSession($real);
        self::assertNull($factory->getActiveStorage());

        $storageDuring = null;
        try {
            ModuleSession::runWithOverrides(['authUserID' => 99], function () use ($factory, &$storageDuring): void {
                $storageDuring = $factory->getActiveStorage();
                throw new \RuntimeException('boom');
            });
            self::fail('Expected exception');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertNotNull($storageDuring);
        self::assertSame($real, $factory->getActiveSession());
        self::assertNull($factory->getActiveStorage());
    }
}
