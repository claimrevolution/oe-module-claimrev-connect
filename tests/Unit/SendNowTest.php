<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\SendNow;
use PHPUnit\Framework\TestCase;

final class SendNowTest extends TestCase
{
    public function testRunsAutoBillThenSend(): void
    {
        self::assertSame(['ClaimRev_Auto_Bill', 'ClaimRev_Send'], SendNow::SERVICES);
    }

    public function testAllRanIsDone(): void
    {
        self::assertSame(
            ['success' => true, 'message' => SendNow::DONE],
            SendNow::outcome([['name' => 'ClaimRev_Auto_Bill', 'status' => 'executed'], ['name' => 'ClaimRev_Send', 'status' => 'executed']])
        );
    }

    public function testABusyServiceSaysItIsAlreadyRunning(): void
    {
        self::assertSame(
            ['success' => true, 'message' => SendNow::BUSY],
            SendNow::outcome([['name' => 'ClaimRev_Auto_Bill', 'status' => 'executed'], ['name' => 'ClaimRev_Send', 'status' => 'already_running']])
        );
    }

    public function testAFailureWins(): void
    {
        self::assertSame(
            ['success' => false, 'message' => SendNow::FAILED],
            SendNow::outcome([['name' => 'ClaimRev_Auto_Bill', 'status' => 'error'], ['name' => 'ClaimRev_Send', 'status' => 'already_running']])
        );
    }

    public function testSendTurnedOffSaysSo(): void
    {
        self::assertSame(
            ['success' => false, 'message' => SendNow::SEND_OFF],
            SendNow::outcome([['name' => 'ClaimRev_Auto_Bill', 'status' => 'executed'], ['name' => 'ClaimRev_Send', 'status' => 'skipped']])
        );
    }
}
