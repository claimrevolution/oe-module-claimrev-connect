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

use OpenEMR\Common\Database\QueryUtils;

/**
 * Before 2.3.0 the module uploaded the files core queued in
 * x12_remote_tracker, and pointed core's X12_SFTP service at an empty mock.
 * This seeds mod_claimrev_uploads from that history so nothing already sent
 * is sent again, and points X12_SFTP back at core's own file.
 *
 * Idempotent. The seed runs once (AutomationState::UPLOADS_SEEDED); the
 * repoint matches only the module's mock path.
 */
final class ClaimUploadMigration
{
    public const CORE_SFTP_SERVICE = 'X12_SFTP';
    public const CORE_SFTP_REQUIRE_ONCE = '/library/billing_sftp_service.php';
    public const MOCK_REQUIRE_ONCE_LIKE = '%/oe-module-claimrev-connect/src/SFTP_Mock_Service.php';

    /** Tracker error rows newer than this are re-sent: those are the ones the X12_SFTP race broke. */
    public const RESEND_ERRORS_DAYS = 7;

    /** Called from ClaimRevModuleSetup::runMigrations() after table.sql. */
    public static function run(): void
    {
        self::repointCoreSftpService();
        self::seedIfNeeded();
    }

    /**
     * Make sure the uploads table exists and is seeded before a send run.
     * Creates the table on sites that deployed new files without clicking
     * Run Upgrade. Returns true once the seed has run, which is when it is
     * safe to discover files from core's claims table.
     */
    public static function prepare(): bool
    {
        if (!QueryUtils::existsTable(ClaimUploadRepository::TABLE)) {
            ClaimRevModuleSetup::runMigrations();
        }
        return self::seedIfNeeded();
    }

    public static function repointCoreSftpService(): void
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
     * - waiting / in-progress become waiting.
     * - Error rows under 7 days old become waiting. Older ones become
     *   upload-error with no attempts left, for a person to retry.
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
        $resend = "(t.status IN ('waiting', 'in-progress') OR t.created_at >= (NOW() - INTERVAL "
            . self::RESEND_ERRORS_DAYS . " DAY))";
        QueryUtils::sqlStatementThrowException(
            "INSERT IGNORE INTO mod_claimrev_uploads "
            . "(x12_filename, status, messages, attempts, first_seen_at, updated_at, uploaded_at) "
            . "SELECT t.x12_filename, "
            . "CASE WHEN t.status = 'success' THEN ? WHEN $resend THEN ? ELSE ? END, "
            . "CASE WHEN t.status = 'success' OR $resend THEN NULL "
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
                'Not retried automatically after the 2.3.0 upgrade. Last error: ',
                ClaimUpload::MAX_ATTEMPTS,
                $partnerId,
            ]
        );
    }
}
