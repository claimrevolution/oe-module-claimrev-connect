<?php

/**
 * Database and core lookups behind AutoBillCheck.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Billing\SLEOB;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

/**
 * Database and core lookups behind AutoBillCheck. Kept thin and free of
 * decisions; covered by the integration checklist, not unit tests.
 */
final class AutoBillFacts
{
    /** generatedFile() outcomes. */
    public const GENERATED = 'generated';
    public const NOT_BILLED = 'not_billed';
    public const NO_FILE = 'no_file';

    public static function claimRevPartnerId(): int
    {
        $name = OEGlobalsBag::getInstance()->getString(GlobalConfig::CONFIG_X12_PARTNER_NAME, 'ClaimRev');
        if ($name === '') {
            $name = 'ClaimRev';
        }
        return TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            'SELECT id FROM x12_partners WHERE name = ? LIMIT 1',
            'id',
            [$name]
        ));
    }

    /**
     * @return array{fingerprint: string, totalLines: int, unbilledLines: int, level: int, payerId: int,
     *               payerPartnerId: int, claimRevPartnerId: int, missingNpi: list<string>, institutional: bool}
     */
    public static function load(int $pid, int $encounter, int $claimRevPartnerId): array
    {
        $counts = QueryUtils::querySingleRow(
            "SELECT COUNT(*) AS total, COALESCE(SUM(b.billed = 0), 0) AS unbilled FROM billing b "
            . "INNER JOIN code_types ct ON ct.ct_key = b.code_type "
            . "WHERE b.pid = ? AND b.encounter = ? AND b.activity = 1 AND ct.ct_claim = 1 AND ct.ct_active = 1",
            [$pid, $encounter]
        );

        // Core re-queues a claim for the next payer by writing a claims version
        // with status 1 at that payer type (SLEOB::arSetupSecondary).
        $claim = QueryUtils::querySingleRow(
            'SELECT status, payer_type, submitted_claim FROM claims WHERE patient_id = ? AND encounter_id = ? '
            . 'ORDER BY version DESC LIMIT 1',
            [$pid, $encounter]
        );
        $level = 1;
        if ($claim !== false && TypeCoerce::asInt($claim['status'] ?? 0) === 1) {
            $queued = TypeCoerce::asInt($claim['payer_type'] ?? 0);
            $level = $queued >= 1 && $queued <= 3 ? $queued : 1;
        }

        $enc = QueryUtils::querySingleRow(
            'SELECT fe.date, u.npi AS provider_npi, f.facility_npi FROM form_encounter fe '
            . 'LEFT JOIN users u ON u.id = fe.provider_id LEFT JOIN facility f ON f.id = fe.billing_facility '
            . 'WHERE fe.pid = ? AND fe.encounter = ?',
            [$pid, $encounter]
        );
        $dos = substr(TypeCoerce::asString($enc === false ? '' : ($enc['date'] ?? '')), 0, 10);

        $payerId = $dos === '' ? 0 : TypeCoerce::asInt(SLEOB::arGetPayerID($pid, $dos, $level));
        $payerPartnerId = $payerId <= 0 ? 0 : TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            'SELECT x12_default_partner_id FROM insurance_companies WHERE id = ?',
            'x12_default_partner_id',
            [$payerId]
        ));

        $missingNpi = [];
        if (trim(TypeCoerce::asString($enc === false ? '' : ($enc['provider_npi'] ?? ''))) === '') {
            $missingNpi[] = 'provider';
        }
        if (trim(TypeCoerce::asString($enc === false ? '' : ($enc['facility_npi'] ?? ''))) === '') {
            $missingNpi[] = 'billing facility';
        }

        return [
            'fingerprint' => BillingFingerprint::forEncounter($pid, $encounter),
            'totalLines' => TypeCoerce::asInt($counts === false ? 0 : ($counts['total'] ?? 0)),
            'unbilledLines' => TypeCoerce::asInt($counts === false ? 0 : ($counts['unbilled'] ?? 0)),
            'level' => $level,
            'payerId' => $payerId,
            'payerPartnerId' => $payerPartnerId,
            'claimRevPartnerId' => $claimRevPartnerId,
            'missingNpi' => $missingNpi,
            // A saved UB04 form on the claim means the practice bills this encounter institutionally.
            'institutional' => $claim !== false && trim(TypeCoerce::asString($claim['submitted_claim'] ?? '')) !== '',
        ];
    }

    /** The database clock, to compare with billing.process_date (stamped by MySQL NOW()). */
    public static function dbNow(): string
    {
        return TypeCoerce::asString(QueryUtils::fetchSingleValue('SELECT NOW() AS now', 'now'));
    }

    /**
     * After a generate() call that started at $since (database clock): did
     * this encounter really go out?
     *
     * - NOT_BILLED: it still has unbilled lines, so generation did not reach
     *   it. Safe to try again.
     * - NO_FILE: core marked it billed, but no line was stamped with a batch
     *   file since $since, the file is not on disk, or (when core queues
     *   uploads) no x12_remote_tracker row exists for it. Core marks each
     *   claim billed before the batch file is written, so a failure part-way
     *   leaves exactly this. Never retried: generating again would bill it
     *   twice.
     * - GENERATED: billed, stamped, on disk and queued. 'file' is the batch.
     *
     * @return array{outcome: string, file: string}
     */
    public static function generatedFile(int $pid, int $encounter, string $since): array
    {
        $unbilled = TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM billing b INNER JOIN code_types ct ON ct.ct_key = b.code_type "
            . "WHERE b.pid = ? AND b.encounter = ? AND b.activity = 1 AND ct.ct_claim = 1 AND ct.ct_active = 1 "
            . "AND b.billed = 0",
            'n',
            [$pid, $encounter]
        ));
        if ($unbilled > 0) {
            return ['outcome' => self::NOT_BILLED, 'file' => ''];
        }
        // Same code-type join as the count above, for consistency with
        // BillingFingerprint::loadRows() (core-billable lines, not a hand-rolled
        // COPAY exclusion).
        $row = QueryUtils::querySingleRow(
            "SELECT b.process_file, b.x12_partner_id FROM billing b INNER JOIN code_types ct ON ct.ct_key = b.code_type "
            . "WHERE b.pid = ? AND b.encounter = ? AND b.activity = 1 AND ct.ct_claim = 1 AND ct.ct_active = 1 "
            . "AND b.process_file <> '' AND b.process_date >= ? ORDER BY b.process_date DESC, b.id DESC LIMIT 1",
            [$pid, $encounter, $since]
        );
        $file = $row === false ? '' : TypeCoerce::asString($row['process_file'] ?? '');
        if ($file === '') {
            return ['outcome' => self::NO_FILE, 'file' => ''];
        }
        $partnerId = TypeCoerce::asInt($row['x12_partner_id'] ?? 0);
        if (!self::batchFileExists($file, $partnerId)) {
            return ['outcome' => self::NO_FILE, 'file' => $file];
        }
        if (TypeCoerce::asBool(OEGlobalsBag::getInstance()->get('auto_sftp_claims_to_x12_partner'))) {
            $queued = TypeCoerce::asInt(QueryUtils::fetchSingleValue(
                'SELECT COUNT(*) AS n FROM x12_remote_tracker WHERE x12_filename = ?',
                'n',
                [$file]
            ));
            if ($queued === 0) {
                return ['outcome' => self::NO_FILE, 'file' => $file];
            }
        }
        return ['outcome' => self::GENERATED, 'file' => $file];
    }

    /**
     * BillingClaimBatch writes to OE_SITE_DIR/documents/edi; the
     * per-insurance generator (gen_x12_based_on_ins_co) writes to the
     * partner's x12_sftp_local_dir instead when one is set. Check both.
     */
    private static function batchFileExists(string $file, int $partnerId): bool
    {
        $name = basename($file);
        $dirs = [];
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir !== '') {
            $dirs[] = $siteDir . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . 'edi';
        }
        if ($partnerId > 0) {
            $partnerDir = TypeCoerce::asString(QueryUtils::fetchSingleValue(
                'SELECT x12_sftp_local_dir FROM x12_partners WHERE id = ?',
                'x12_sftp_local_dir',
                [$partnerId]
            ));
            if ($partnerDir !== '') {
                $dirs[] = rtrim($partnerDir, '/\\');
            }
        }
        foreach ($dirs as $dir) {
            if (is_file($dir . DIRECTORY_SEPARATOR . $name)) {
                return true;
            }
        }
        return false;
    }
}
