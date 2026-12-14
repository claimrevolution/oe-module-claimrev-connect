<?php

/**
 * The dashboard's Send now: run auto-billing and the claim upload right away
 * instead of waiting for the background services' next turn.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

final class SendNow
{
    /** In this order: auto-bill writes the batch file, then Send uploads it. */
    public const SERVICES = ['ClaimRev_Auto_Bill', 'ClaimRev_Send'];

    public const DONE = 'Ready claims were billed and claim files sent to ClaimRev.';
    public const BUSY = 'Claims are already being sent by the background service. Refresh in a minute.';
    public const FAILED = 'Sending failed. Check the OpenEMR log, or try again in a few minutes.';
    public const SEND_OFF = "The 'Send Claims To ClaimRev' background service is turned off (Admin → Config → Background Services), so nothing was sent.";

    /** @return list<array{name: string, status: string}> */
    public static function run(): array
    {
        // Files made in Billing Manager are picked up now, not after the
        // 5-minute discovery wait.
        ClaimUpload::requestDiscovery();
        return RunUrlServiceRunner::make()->runNow(self::SERVICES);
    }

    /**
     * @param list<array{name: string, status: string}> $results
     * @return array{success: bool, message: string}
     */
    public static function outcome(array $results): array
    {
        $status = array_column($results, 'status', 'name');
        if (in_array('error', $status, true)) {
            return ['success' => false, 'message' => self::FAILED];
        }
        if (($status['ClaimRev_Send'] ?? 'skipped') === 'skipped') {
            return ['success' => false, 'message' => self::SEND_OFF];
        }
        if (in_array('already_running', $status, true)) {
            return ['success' => true, 'message' => self::BUSY];
        }
        return ['success' => true, 'message' => self::DONE];
    }
}
