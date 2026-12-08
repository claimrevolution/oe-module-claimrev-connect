<?php

/**
 * Detects ERA crossover claims and the next payer level to queue.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

/**
 * Crossover = the payer already forwarded the claim to the next payer
 * (CLP02 19/20/21, or a crossover carrier on the ERA). Billing the next
 * payer ourselves would send it a duplicate claim.
 */
final class CrossoverDetector
{
    /** @param array<string, mixed> $paymentInfo */
    public static function isCrossover(array $paymentInfo): bool
    {
        $csc = TypeCoerce::asString($paymentInfo['claimStatusCode'] ?? '');
        if (in_array($csc, ['19', '20', '21'], true)) {
            return true;
        }
        $carrier = $paymentInfo['crossoverCarrier'] ?? null;
        if (!is_array($carrier)) {
            return false;
        }
        return trim(TypeCoerce::asString($carrier['name'] ?? '')) !== ''
            || trim(TypeCoerce::asString($carrier['identifier'] ?? '')) !== '';
    }

    /** The payer level to queue after level $postedLevel posts, or null. */
    public static function nextLevelToQueue(int $postedLevel, bool $isReversal): ?int
    {
        if ($isReversal || $postedLevel >= 3) {
            return null;
        }
        return $postedLevel + 1;
    }
}
