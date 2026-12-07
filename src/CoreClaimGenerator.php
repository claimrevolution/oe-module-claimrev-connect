<?php

/**
 * ClaimGenerator backed by core BillingProcessor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Billing\BillingProcessor\BillingProcessor;

/**
 * Drives core BillingProcessor exactly as Billing Manager's "Generate X12"
 * button does (bn_x12 + btn-continue), so core marks lines billed, writes
 * claims history and queues the file in x12_remote_tracker for upload.
 */
final class CoreClaimGenerator implements ClaimGenerator
{
    public function generate(array $claims): void
    {
        if ($claims === []) {
            return;
        }
        $post = ['bn_x12' => '1', 'btn-continue' => '1', 'claims' => []];
        foreach ($claims as $claim) {
            $prefix = match ($claim['level']) {
                2 => 's',
                3 => 't',
                default => 'p',
            };
            $post['claims'][$claim['pid'] . '-' . $claim['encounter']] = [
                'bill' => '1',
                'partner' => (string) $claim['partnerId'],
                'payer' => $prefix . $claim['payerId'],
            ];
        }
        // Core prints progress for the Billing Manager pop-up; nothing reads it here.
        ob_start();
        try {
            (new BillingProcessor($post))->execute();
        } finally {
            ob_end_clean();
        }
    }
}
