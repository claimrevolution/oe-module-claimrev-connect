<?php

/**
 * Data access for per-payer eligibility NPI overrides.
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

/** Every query on mod_claimrev_eligibility_npi (one rule per insurance company). */
final class EligibilityNpiRepository
{
    /** @return array{npi_source: string, npi: string}|null */
    public static function findForPayer(int $insuranceCompanyId): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT npi_source, npi FROM mod_claimrev_eligibility_npi WHERE insurance_company_id = ?',
            [$insuranceCompanyId]
        );
        if (!is_array($row)) {
            return null;
        }
        return [
            'npi_source' => TypeCoerce::asString($row['npi_source'] ?? ''),
            'npi' => TypeCoerce::asString($row['npi'] ?? ''),
        ];
    }

    /** @return list<array<string, mixed>> Every rule with its payer's name, by payer name. */
    public static function listAll(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT n.insurance_company_id, c.name AS payer_name, n.npi_source, n.npi, n.updated_by, n.updated_at '
            . 'FROM mod_claimrev_eligibility_npi n '
            . 'LEFT JOIN insurance_companies c ON c.id = n.insurance_company_id '
            . 'ORDER BY c.name, n.insurance_company_id',
            []
        );
        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Active insurance companies for the Setup page's payer dropdown.
     *
     * @return list<array{id: int, name: string}>
     */
    public static function listPayers(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT id, name FROM insurance_companies WHERE inactive = 0 ORDER BY name, id',
            []
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => TypeCoerce::asInt($row['id'] ?? 0),
                'name' => TypeCoerce::asString($row['name'] ?? ''),
            ];
        }
        return $out;
    }

    /** Add the payer's rule, or replace the one it has. The NPI is kept only for a custom rule. */
    public static function save(int $insuranceCompanyId, string $source, string $npi, int $userId): void
    {
        if (!in_array($source, EligibilityNpiResolver::SOURCES, true)) {
            throw new \InvalidArgumentException('Unknown NPI source: ' . $source);
        }
        $npi = $source === EligibilityNpiResolver::SOURCE_CUSTOM ? trim($npi) : '';
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO mod_claimrev_eligibility_npi (insurance_company_id, npi_source, npi, updated_by, updated_at) '
            . 'VALUES (?, ?, ?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE npi_source = VALUES(npi_source), npi = VALUES(npi), '
            . 'updated_by = VALUES(updated_by), updated_at = NOW()',
            [$insuranceCompanyId, $source, $npi, $userId]
        );
    }

    public static function delete(int $insuranceCompanyId): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM mod_claimrev_eligibility_npi WHERE insurance_company_id = ?',
            [$insuranceCompanyId]
        );
    }
}
