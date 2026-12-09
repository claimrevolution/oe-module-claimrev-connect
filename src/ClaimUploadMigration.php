<?php

/**
 * One-time move from core's x12_remote_tracker to mod_claimrev_uploads.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;

/**
 * Before 2.3.0 the module uploaded the files core queued in
 * x12_remote_tracker, and pointed core's X12_SFTP service at an empty mock.
 * This seeds mod_claimrev_uploads from that history so nothing already sent
 * is sent again, and points X12_SFTP back at core's own file when that is
 * safe.
 *
 * Idempotent. The seed runs once (AutomationState::UPLOADS_SEEDED); the
 * repoint matches only the module's mock path.
 */
final class ClaimUploadMigration
{
    public const CORE_SFTP_SERVICE = 'X12_SFTP';
    public const CORE_SFTP_REQUIRE_ONCE = '/library/billing_sftp_service.php';
    public const MOCK_REQUIRE_ONCE_LIKE = '%/oe-module-claimrev-connect/src/SFTP_Mock_Service.php';

    /** Tracker rows newer than this that were not sent are re-sent; older ones wait for a person. */
    public const RESEND_ERRORS_DAYS = 7;

    /**
     * Columns added to mod_claimrev_uploads after it first shipped. New
     * installs get them from table.sql's CREATE; table.sql has no
     * add-column directive, so existing tables get them here.
     */
    public const ADDED_COLUMNS = [
        'claim_token' => 'VARCHAR(32) DEFAULT NULL',
        'uploaded_bytes' => 'BIGINT DEFAULT NULL',
        'uploaded_sha256' => 'CHAR(64) DEFAULT NULL',
        'uploaded_mtime' => 'INT(11) DEFAULT NULL',
        'attempt_bytes' => 'BIGINT DEFAULT NULL',
        'attempt_sha256' => 'CHAR(64) DEFAULT NULL',
    ];

    public const REPOINT_BLOCKED_NO_PARTNER = 'The ClaimRev X12 partner was not found, so its SFTP settings could not be checked. '
        . "Core's X12_SFTP service was left on the module's no-op file. Fix the partner name, then click Run Upgrade.";

    public const REPOINT_BLOCKED_CREDENTIALS = 'The ClaimRev X12 partner has an SFTP host or login. '
        . "Core's own SFTP service would also send every claim file to it, so X12_SFTP was left on the module's no-op file. "
        . 'Clear the SFTP host and login on the partner, then click Run Upgrade.';

    /** Called from ClaimRevModuleSetup::runMigrations() after table.sql. */
    public static function run(): void
    {
        self::ensureColumns();
        self::repointCoreSftpService();
        self::seedIfNeeded();
    }

    /**
     * Make sure the uploads table exists, has its columns and is seeded
     * before a send run. Creates the table on sites that deployed new files
     * without clicking Run Upgrade. Returns true once the seed has run,
     * which is when it is safe to discover files from core's claims table.
     */
    public static function prepare(): bool
    {
        if (!QueryUtils::existsTable(ClaimUploadRepository::TABLE)) {
            ClaimRevModuleSetup::runMigrations();
        } else {
            self::ensureColumns();
        }
        return self::seedIfNeeded();
    }

    /**
     * Add any ADDED_COLUMNS the table is missing (information_schema check).
     *
     * Two PHP workers can both see a column missing and both ALTER at once;
     * MySQL lets one through and fails the other with error 1060 (duplicate
     * column). That failure means the column exists now, not that
     * ensureColumns() failed, so it is swallowed — but the present-columns
     * set is re-queried afterward (rather than trusting the snapshot taken
     * before the race), so the loop does not also try, and fail, on a
     * column the other worker already added.
     */
    public static function ensureColumns(): void
    {
        $present = self::presentColumns();
        foreach (self::ADDED_COLUMNS as $column => $definition) {
            if (isset($present[$column])) {
                continue;
            }
            try {
                QueryUtils::sqlStatementThrowException(
                    'ALTER TABLE `' . ClaimUploadRepository::TABLE . "` ADD COLUMN `$column` $definition",
                    []
                );
            } catch (\Throwable $e) {
                if (!self::isDuplicateColumnError($e)) {
                    throw $e;
                }
                $present = self::presentColumns();
            }
        }
    }

    /** @return array<string, true> Lower-cased column names present on the uploads table. */
    private static function presentColumns(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT COLUMN_NAME AS column_name FROM information_schema.columns '
            . 'WHERE table_schema = DATABASE() AND table_name = ?',
            [ClaimUploadRepository::TABLE]
        );
        $present = [];
        foreach ($rows as $row) {
            $present[strtolower(TypeCoerce::asString($row['column_name'] ?? ''))] = true;
        }
        return $present;
    }

    /** MySQL error 1060: "Duplicate column name '...'" — another worker's ALTER won the race. */
    private static function isDuplicateColumnError(\Throwable $e): bool
    {
        return preg_match('/\b1060\b|duplicate column/i', $e->getMessage()) === 1;
    }

    /**
     * Point X12_SFTP back at core's file, but only when the ClaimRev partner
     * has no SFTP host or login: otherwise core's real service would SFTP
     * every file to ClaimRev as well as the module uploading it. When it is
     * blocked, the mock stays (it does nothing), a warning is logged, and
     * AutomationState::UPLOADS_REPOINT_BLOCKED holds the reason.
     *
     * Before repointing, core's waiting tracker rows for the partner become
     * in-progress, so core's service never picks them up; the seed still
     * treats them as unsent.
     */
    public static function repointCoreSftpService(): void
    {
        $mock = QueryUtils::fetchSingleValue(
            'SELECT require_once FROM background_services WHERE name = ? AND require_once LIKE ?',
            'require_once',
            [self::CORE_SFTP_SERVICE, self::MOCK_REQUIRE_ONCE_LIKE]
        );
        if ($mock === null) {
            return;
        }

        $partnerId = AutoBillFacts::claimRevPartnerId();
        $blocked = null;
        if ($partnerId <= 0) {
            $blocked = self::REPOINT_BLOCKED_NO_PARTNER;
        } else {
            $partner = QueryUtils::querySingleRow(
                'SELECT x12_sftp_host, x12_sftp_login FROM x12_partners WHERE id = ?',
                [$partnerId]
            );
            $partner = is_array($partner) ? $partner : [];
            if (
                trim(TypeCoerce::asString($partner['x12_sftp_host'] ?? '')) !== ''
                || trim(TypeCoerce::asString($partner['x12_sftp_login'] ?? '')) !== ''
            ) {
                $blocked = self::REPOINT_BLOCKED_CREDENTIALS;
            }
        }
        if ($blocked !== null) {
            ServiceContainer::getLogger()->warning('ClaimRev left core X12_SFTP on the module mock: ' . $blocked);
            AutomationState::set(AutomationState::UPLOADS_REPOINT_BLOCKED, $blocked);
            return;
        }

        if (QueryUtils::existsTable('x12_remote_tracker')) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE x12_remote_tracker SET status = ?, updated_at = NOW() WHERE x12_partner_id = ? AND status = ?',
                [ClaimUpload::STATUS_IN_PROGRESS, $partnerId, ClaimUpload::STATUS_WAITING]
            );
        }
        self::restoreCoreSftpService();
        AutomationState::set(AutomationState::UPLOADS_REPOINT_BLOCKED, '');
    }

    /**
     * Unconditional repoint, for removing the module: the mock file goes
     * with the module, and core must not be left requiring a missing file.
     */
    public static function restoreCoreSftpService(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE background_services SET require_once = ? WHERE name = ? AND require_once LIKE ?',
            [self::CORE_SFTP_REQUIRE_ONCE, self::CORE_SFTP_SERVICE, self::MOCK_REQUIRE_ONCE_LIKE]
        );
    }

    /**
     * Seed once, when the ClaimRev partner is known. Without the partner the
     * seed waits: discovery would otherwise re-send its last 30 days of files
     * once the partner is found.
     *
     * - Tracker success rows become success, so they are never re-sent.
     * - Unsent rows (waiting, in-progress, any error) under 7 days old
     *   become waiting. Re-sending one that did arrive is harmless: ClaimRev
     *   ignores a file whose content it already has.
     * - Older ones become upload-error with no attempts left, for a person
     *   to retry, so a large backlog is never bulk-sent.
     * - Billed files with no tracker row at all (core's SFTP setting was off,
     *   so the module never sent them; the site may have uploaded them by
     *   hand) become upload-error with no attempts left, so they are shown
     *   but never sent without a person asking.
     */
    public static function seedIfNeeded(): bool
    {
        if (AutomationState::get(AutomationState::UPLOADS_SEEDED) !== null) {
            return true;
        }
        $partnerId = AutoBillFacts::claimRevPartnerId();
        if ($partnerId <= 0) {
            return false;
        }

        if (QueryUtils::existsTable('x12_remote_tracker')) {
            self::seedFromCoreTracker($partnerId);
        }
        QueryUtils::sqlStatementThrowException(
            "INSERT IGNORE INTO mod_claimrev_uploads (x12_filename, status, messages, attempts, first_seen_at, updated_at) "
            . "SELECT DISTINCT c.process_file, ?, ?, ?, NOW(), NOW() FROM claims c WHERE " . ClaimUploadRepository::CLAIM_FILES_WHERE,
            [
                ClaimUpload::STATUS_UPLOAD_ERROR,
                'Billed before the 2.3.0 upgrade with no upload record, so it was not sent automatically. Retry to send it.',
                ClaimUpload::MAX_ATTEMPTS,
                $partnerId,
            ]
        );
        AutomationState::set(AutomationState::UPLOADS_SEEDED, date('Y-m-d H:i:s'));
        return true;
    }

    /**
     * Success rows sort first so that, where core has several rows for one
     * filename, INSERT IGNORE keeps the success.
     */
    private static function seedFromCoreTracker(int $partnerId): void
    {
        $resend = "(t.created_at >= (NOW() - INTERVAL " . self::RESEND_ERRORS_DAYS . " DAY))";
        $queued = "t.status IN ('waiting', 'in-progress')";
        QueryUtils::sqlStatementThrowException(
            "INSERT IGNORE INTO mod_claimrev_uploads "
            . "(x12_filename, status, messages, attempts, first_seen_at, updated_at, uploaded_at) "
            . "SELECT t.x12_filename, "
            . "CASE WHEN t.status = 'success' THEN ? WHEN $resend THEN ? ELSE ? END, "
            . "CASE WHEN t.status = 'success' OR $resend THEN NULL "
            . "WHEN $queued THEN ? "
            . "ELSE CONCAT(?, COALESCE(NULLIF(t.messages, ''), t.status)) END, "
            . "CASE WHEN t.status = 'success' OR $resend THEN 0 ELSE ? END, "
            . "COALESCE(t.created_at, NOW()), NOW(), "
            . "CASE WHEN t.status = 'success' THEN COALESCE(t.updated_at, t.created_at, NOW()) ELSE NULL END "
            . "FROM x12_remote_tracker t WHERE t.x12_filename <> '' AND t.x12_partner_id = ? "
            . "ORDER BY CASE WHEN t.status = 'success' THEN 0 ELSE 1 END, t.id DESC",
            [
                ClaimUpload::STATUS_SUCCESS,
                ClaimUpload::STATUS_WAITING,
                ClaimUpload::STATUS_UPLOAD_ERROR,
                'Queued before the 2.3.0 upgrade and older than 7 days — retry if it was never sent',
                'Not retried automatically after the 2.3.0 upgrade. Last error: ',
                ClaimUpload::MAX_ATTEMPTS,
                $partnerId,
            ]
        );
    }
}
