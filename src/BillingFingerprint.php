<?php

/**
 * A stable hash of what would be billed for an encounter. Stored when the
 * encounter is marked Ready; if it differs at send time, the lines changed
 * after the flag and the claim is held until someone flags it again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Common\Database\QueryUtils;

final class BillingFingerprint
{
    /** @param list<array<string, mixed>> $rows */
    public static function compute(array $rows): string
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalized[] = implode("\x1f", [
                strtoupper(trim(TypeCoerce::asString($row['code_type'] ?? ''))),
                strtoupper(trim(TypeCoerce::asString($row['code'] ?? ''))),
                strtoupper(trim(TypeCoerce::asString($row['modifier'] ?? ''))),
                (string) max(1, TypeCoerce::asInt($row['units'] ?? 0)),
                number_format(TypeCoerce::asFloat($row['fee'] ?? 0), 2, '.', ''),
                trim(TypeCoerce::asString($row['justify'] ?? '')),
                trim(TypeCoerce::asString($row['ndc_info'] ?? '')),
                (string) TypeCoerce::asInt($row['provider_id'] ?? 0),
            ]);
        }
        sort($normalized, SORT_STRING);
        return hash('sha256', implode("\x1e", $normalized));
    }

    /**
     * Rows for the same code types and active filter core's Claim class uses
     * to decide what goes on a claim (code_types.ct_claim / ct_active).
     *
     * @return list<array<string, mixed>>
     */
    public static function loadRows(int $pid, int $encounter): array
    {
        return QueryUtils::fetchRecords(
            'SELECT b.code_type, b.code, b.modifier, b.units, b.fee, b.justify, b.ndc_info, b.provider_id '
            . 'FROM billing b '
            . 'INNER JOIN code_types ct ON ct.ct_key = b.code_type '
            . 'WHERE b.pid = ? AND b.encounter = ? AND b.activity = 1 AND ct.ct_claim = 1 AND ct.ct_active = 1',
            [$pid, $encounter]
        );
    }

    public static function forEncounter(int $pid, int $encounter): string
    {
        return self::compute(self::loadRows($pid, $encounter));
    }
}
