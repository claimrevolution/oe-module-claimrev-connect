<?php

/**
 * One summary message per automation run that found problems, delivered as
 * an OpenEMR message (pnote) to the same recipients as ClaimRev notifications.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Core\OEGlobalsBag;

/**
 * One summary message per automation run that found problems, delivered as
 * an OpenEMR message (pnote) to the same recipients as ClaimRev notifications.
 */
final class AutomationNotifier
{
    private const MAX_LINES = 50;

    /** @param list<string> $lines */
    public static function send(string $title, array $lines): void
    {
        if ($lines === []) {
            return;
        }
        $globals = OEGlobalsBag::getInstance();
        $fileroot = $globals->getString('fileroot');
        if ($fileroot !== '' && is_file($fileroot . '/library/pnotes.inc.php')) {
            require_once $fileroot . '/library/pnotes.inc.php';
        }

        // A run summary is a nice-to-have, not part of the work the run did.
        // Never let a missing/throwing notification path fail the run.
        if (!function_exists('addPnote')) {
            error_log('ClaimRev Connect: addPnote() is not available; skipping run summary notification');
            return;
        }

        $setting = $globals->getString(GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT, 'admin');
        $recipients = array_values(array_filter(array_map(trim(...), explode(';', $setting))));
        if ($recipients === []) {
            $recipients = ['admin'];
        }

        // A first run over a long lookback can hold hundreds of ERAs; the
        // message points at the held list, it does not replace it.
        $text = 'ClaimRev: ' . $title . "\n\n- " . implode("\n- ", array_slice($lines, 0, self::MAX_LINES));
        if (count($lines) > self::MAX_LINES) {
            $text .= "\n…and " . (count($lines) - self::MAX_LINES) . ' more';
        }
        try {
            foreach ($recipients as $recipient) {
                addPnote(0, $text, 0, 1, 'ClaimRev', $recipient, '', 'New', 'claimrev-automation');
            }
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: run summary notification failed: ' . $e->getMessage());
        }
    }
}
