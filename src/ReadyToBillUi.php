<?php

/**
 * Puts the Ready-to-bill panel on the encounter page and the fee sheet.
 * Both listeners run inside core page rendering, so neither may ever throw
 * (see the v2.1.5 calendar and v2.1.7 portal incidents).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Encounter\EncounterFormsListRenderEvent;

final class ReadyToBillUi
{
    public const SCRIPT_PATH = '/interface/modules/custom_modules/oe-module-claimrev-connect/public/assets/js/ready-to-bill.js';

    private const TARGET_SUFFIXES = ['/forms/fee_sheet/new.php', '/patient_file/encounter/forms.php'];

    public static function isTargetPage(string $scriptName): bool
    {
        foreach (self::TARGET_SUFFIXES as $suffix) {
            if ($scriptName !== '' && str_ends_with($scriptName, $suffix)) {
                return true;
            }
        }
        return false;
    }

    public function addScript(ScriptFilterEvent $event): void
    {
        try {
            if (!self::isTargetPage(TypeCoerce::asString($_SERVER['SCRIPT_NAME'] ?? ''))) {
                return;
            }
            $scripts = $event->getScripts();
            $scripts[] = self::SCRIPT_PATH;
            $event->setScripts($scripts);
        } catch (\Throwable $e) {
            error_log('oe-module-claimrev-connect: ready-to-bill script skipped: ' . $e->getMessage());
        }
    }

    public function renderEncounterPanel(EncounterFormsListRenderEvent $event): void
    {
        try {
            $this->echoEncounterPanelHost();
        } catch (\Throwable $e) {
            error_log('oe-module-claimrev-connect: ready-to-bill panel skipped: ' . $e->getMessage());
        }
    }

    public function echoEncounterPanelHost(): void
    {
        echo '<div id="claimrev-ready-to-bill" class="mb-2"></div>';
    }
}
