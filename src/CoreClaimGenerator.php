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
 * button does (bn_x12 + btn-continue), so core marks lines billed and
 * writes claims history. ClaimUpload finds the batch file on core's claims
 * table and uploads it.
 */
final class CoreClaimGenerator implements ClaimGenerator
{
    /** time() when the previous generate() call in this process finished. */
    private static int $lastCallEndedAt = 0;

    public function generate(array $claims): array
    {
        if ($claims === []) {
            return [];
        }
        self::waitForNextSecond();
        // Core prints progress for the Billing Manager pop-up; nothing reads it here.
        ob_start();
        try {
            $logger = (new BillingProcessor(self::buildPost($claims)))->execute();
            try {
                // Writes core's billing log (process_bills.log), as
                // billing_process.php does after rendering. The log is
                // written before the generator's completion callback runs,
                // so a throw here (e.g. from a completion callback that
                // needs a CSRF key or prints download JS) only loses that
                // callback's side effect, not the log -- but log it, since a
                // silent catch here would hide a real problem.
                $logger->onLogComplete();
            } catch (\Throwable $e) {
                error_log('ClaimRev auto-bill: onLogComplete() threw: ' . $e->getMessage());
            }
            $messages = [];
            foreach ((array) $logger->bill_info() as $line) {
                $messages[] = TypeCoerce::asString($line);
            }
            return $messages;
        } finally {
            ob_end_clean();
            self::$lastCallEndedAt = time();
        }
    }

    /**
     * The POST array Billing Manager's "Generate X12" sends for these claims.
     *
     * @param list<array{pid: int, encounter: int, partnerId: int, payerId: int, level: int}> $claims
     * @return array{bn_x12: string, 'btn-continue': string, claims: array<string, array{bill: string, partner: string, payer: string}>}
     */
    public static function buildPost(array $claims): array
    {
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
        return $post;
    }

    /**
     * Core names the batch file date('Y-m-d-His') (plus "-p<partner>" for the
     * per-insurance generator) and appends to it, and ClaimUpload uploads
     * each filename once. Two calls in the same second would merge into one
     * file that may already have been uploaded after the first call, so
     * every call starts in a later second than the previous call ended in.
     */
    private static function waitForNextSecond(): void
    {
        while (time() <= self::$lastCallEndedAt) {
            usleep(50_000);
        }
    }
}
