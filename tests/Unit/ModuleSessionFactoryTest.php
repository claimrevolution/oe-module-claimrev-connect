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

    /** An active 8.x session holding authUser, with $_SESSION left empty. */
    private static function activeSessionAs(string $user): void
    {
        self::declareDoubles();
        $storage = new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage();
        $session = new \Symfony\Component\HttpFoundation\Session\Session($storage);
        $session->set('authUser', $user);
        \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->setActiveSession($session, $storage);
        $_SESSION = [];
        \ClaimRevStubState::reset();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClaimEventsAreAttributedToTheSessionUser(): void
    {
        self::activeSessionAs('biller1');
        \OpenEMR\Modules\ClaimRevConnector\ClaimTrackingService::logEvent(1, 5, 1, 'posted', 'era');
        $insert = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('INSERT INTO mod_claimrev_claim_events', $insert['sql']);
        self::assertSame('biller1', $insert['binds'][9]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPatientStatementsAreAttributedToTheSessionUser(): void
    {
        self::activeSessionAs('biller1');
        // statementsTableExists() finds the table.
        \ClaimRevStubState::$queryResults = [1];
        \OpenEMR\Modules\ClaimRevConnector\PatientBalanceService::logStatement(1, 5, 'mail', 10.0);
        $insert = \ClaimRevStubState::$queries[1];
        self::assertStringContainsString('INSERT INTO mod_claimrev_patient_statements', $insert['sql']);
        self::assertSame('biller1', $insert['binds'][6]);
    }
}
