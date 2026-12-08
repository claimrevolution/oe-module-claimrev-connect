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
        self::assertSame('claimrev-automation', \ClaimRevStubState::$pnotes[0]['background_user']);
        self::assertSame('New', \ClaimRevStubState::$pnotes[0]['message_status']);
    }

    public function testALongListIsCutAtFiftyLines(): void
    {
        $lines = array_map(fn ($i) => "ERA e$i: unmatched", range(1, 53));
        AutomationNotifier::send('ERAs held for review', $lines);
        $text = \ClaimRevStubState::$pnotes[0]['text'];
        self::assertStringContainsString('- ERA e50: unmatched', $text);
        self::assertStringNotContainsString('ERA e51:', $text);
        self::assertStringEndsWith("\n…and 3 more", $text);
        self::assertSame(50, substr_count($text, "\n- "));
    }

    public function testExactlyFiftyLinesHasNoMoreNote(): void
    {
        AutomationNotifier::send('ERAs held for review', array_map(fn ($i) => "line $i", range(1, 50)));
        self::assertStringNotContainsString('more', \ClaimRevStubState::$pnotes[0]['text']);
    }

    public function testDefaultsToAdmin(): void
    {
        AutomationNotifier::send('ERA auto-post', ['x']);
        self::assertSame('admin', \ClaimRevStubState::$pnotes[0]['assigned_to']);
    }

    public function testEmptyRecipientSettingFallsBackToAdmin(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT] = '';
        AutomationNotifier::send('ERA auto-post', ['x']);
        self::assertCount(1, \ClaimRevStubState::$pnotes);
        self::assertSame('admin', \ClaimRevStubState::$pnotes[0]['assigned_to']);
    }

    // Note: a test that addPnote() throwing doesn't propagate was intentionally
    // skipped. tests/Stubs/support.php defines addPnote() as a plain global
    // function guarded by function_exists(), so a test cannot redefine or make
    // it throw without changing that stub's shape for every other test file
    // that relies on it recording calls. The try/catch around the addPnote
    // loop in AutomationNotifier::send() was verified by reading the code.
}
