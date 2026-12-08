<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ClaimStatusSyncService;
use PHPUnit\Framework\TestCase;

final class ClaimStatusSyncServiceTest extends TestCase
{
    // syncStatus()'s errorMessage is often empty — ClaimRev's statusName
    // alone ("Rejected") is all that's available. The reason text used to be
    // built as "$statusName $processFile", and $processFile falls back to
    // statusName when there is no error message, producing "Rejected
    // Rejected" on the dashboard.

    public function testReasonIsJustTheStatusNameWhenThereIsNoErrorMessage(): void
    {
        self::assertSame('Rejected', ClaimStatusSyncService::buildRejectedReason('Rejected', ''));
    }

    public function testReasonAppendsTheErrorMessageWhenPresent(): void
    {
        self::assertSame(
            'Rejected: Invalid member id',
            ClaimStatusSyncService::buildRejectedReason('Rejected', 'Invalid member id')
        );
    }
}
