<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutomationNotifier;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use PHPUnit\Framework\TestCase;

final class AutomationNotifierTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testNothingIsSentWithoutLines(): void
    {
        AutomationNotifier::send('Auto-bill', []);
        self::assertSame([], \ClaimRevStubState::$pnotes);
    }

    public function testOneNotePerRecipientWithEveryLine(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT] = 'admin; biller1';
        AutomationNotifier::send('Auto-bill', ['Encounter 5: changed since Ready', 'Encounter 6: Missing NPI']);
        self::assertCount(2, \ClaimRevStubState::$pnotes);
        self::assertSame('admin', \ClaimRevStubState::$pnotes[0]['assigned_to']);
        self::assertSame('biller1', \ClaimRevStubState::$pnotes[1]['assigned_to']);
        self::assertStringContainsString("ClaimRev: Auto-bill", \ClaimRevStubState::$pnotes[0]['text']);
        self::assertStringContainsString('- Encounter 6: Missing NPI', \ClaimRevStubState::$pnotes[0]['text']);
    }

    public function testDefaultsToAdmin(): void
    {
        AutomationNotifier::send('ERA auto-post', ['x']);
        self::assertSame('admin', \ClaimRevStubState::$pnotes[0]['assigned_to']);
    }
}
