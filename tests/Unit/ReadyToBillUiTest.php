<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ReadyToBillUi;
use PHPUnit\Framework\TestCase;

final class ReadyToBillUiTest extends TestCase
{
    public function testTargetsTheFeeSheetAndTheEncounterPageOnly(): void
    {
        self::assertTrue(ReadyToBillUi::isTargetPage('/openemr/interface/forms/fee_sheet/new.php'));
        self::assertTrue(ReadyToBillUi::isTargetPage('/interface/patient_file/encounter/forms.php'));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/forms/fee_sheet/review/fee_sheet_ajax.php'));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/main/main_screen.php'));
        self::assertFalse(ReadyToBillUi::isTargetPage(''));
    }

    public function testEncounterPanelHostIsAnEmptyDiv(): void
    {
        ob_start();
        (new ReadyToBillUi())->echoEncounterPanelHost();
        self::assertSame('<div id="claimrev-ready-to-bill" class="mb-2"></div>', trim((string) ob_get_clean()));
    }
}
