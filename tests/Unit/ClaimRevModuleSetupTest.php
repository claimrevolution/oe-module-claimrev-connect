<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ClaimRevModuleSetup;
use PHPUnit\Framework\TestCase;

final class ClaimRevModuleSetupTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testActivateServicesTurnsOnOnlyClaimRevServices(): void
    {
        ClaimRevModuleSetup::activateServices(['ClaimRev_Send', 'X12_SFTP', 'ClaimRev_Auto_Post', 'ClaimRev_Send']);
        self::assertCount(1, \ClaimRevStubState::$queries);
        $q = \ClaimRevStubState::$queries[0];
        self::assertSame("UPDATE background_services SET active = 1 WHERE name IN (?, ?)", $q['sql']);
        self::assertSame(['ClaimRev_Send', 'ClaimRev_Auto_Post'], $q['binds']);
    }

    public function testActivateServicesWithNothingToDoRunsNoQuery(): void
    {
        ClaimRevModuleSetup::activateServices(['X12_SFTP', 'Other']);
        self::assertSame([], \ClaimRevStubState::$queries);
    }
}
