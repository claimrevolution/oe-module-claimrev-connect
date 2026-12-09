<?php

/**
 * Format and check-digit validation for a National Provider Identifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

final class NpiValidator
{
    /**
     * True for 10 digits whose last digit is the Luhn check digit of the
     * first nine, prefixed with 80840 (the CMS NPI check-digit rule).
     */
    public static function isValid(string $npi): bool
    {
        if (preg_match('/^\d{10}$/', $npi) !== 1) {
            return false;
        }

        $digits = '80840' . substr($npi, 0, 9);
        $sum = 0;
        $double = true;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = !$double;
        }

        return (10 - $sum % 10) % 10 === (int) $npi[9];
    }
}
