<?php

/**
 * Every query on mod_claimrev_uploads, plus the mirror write to core's tracker.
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

final class ClaimUploadRepository
{
    public const TABLE = 'mod_claimrev_uploads';

    /**
     * Batch files on core's claims table that ClaimRev should receive:
     * billed (status 2) to the ClaimRev partner in the last 30 days, with no
     * upload row yet. The 30-day bound keeps old history from being re-sent.
     * Binds: the ClaimRev partner id.
     */
    public const CLAIM_FILES_WHERE = "c.x12_partner_id = ? AND c.status = 2 "
        . "AND c.process_file IS NOT NULL AND c.process_file <> '' "
        . "AND c.process_time >= (NOW() - INTERVAL 30 DAY) "
        . "AND NOT EXISTS (SELECT 1 FROM mod_claimrev_uploads u WHERE u.x12_filename = c.process_file)";

    /** Queue a waiting row for each new ClaimRev batch file in core's claims table. */
    public static function discover(int $claimRevPartnerId): void
    {
        if ($claimRevPartnerId <= 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            "INSERT IGNORE INTO mod_claimrev_uploads (x12_filename, status, attempts, first_seen_at, updated_at) "
            . "SELECT DISTINCT c.process_file, ?, 0, NOW(), NOW() FROM claims c WHERE " . self::CLAIM_FILES_WHERE,
            [ClaimUpload::STATUS_WAITING, $claimRevPartnerId]
        );
    }

    /** Put failed uploads and sign-in failures back in the queue until they run out of attempts. */
    public static function requeueRetryable(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, updated_at = NOW() WHERE status IN (?, ?) AND attempts < ?",
            [ClaimUpload::STATUS_WAITING, ClaimUpload::STATUS_UPLOAD_ERROR, ClaimUpload::STATUS_LOGIN_ERROR, ClaimUpload::MAX_ATTEMPTS]
        );
    }

    /**
     * Waiting rows, oldest first. age_minutes comes from the database clock
     * so it never mixes PHP and MySQL time zones.
     *
     * @return list<array<string, mixed>>
     */
    public static function fetchWaiting(): array
    {
        return QueryUtils::fetchRecords(
            "SELECT id, x12_filename, attempts, TIMESTAMPDIFF(MINUTE, first_seen_at, NOW()) AS age_minutes "
            . "FROM mod_claimrev_uploads WHERE status = ? ORDER BY first_seen_at, id",
            [ClaimUpload::STATUS_WAITING]
        );
    }

    /** Each upload attempt counts toward MAX_ATTEMPTS. */
    public static function markInProgress(int $id): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, messages = NULL, attempts = attempts + 1, updated_at = NOW() WHERE id = ?",
            [ClaimUpload::STATUS_IN_PROGRESS, $id]
        );
    }

    public static function markSuccess(int $id): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, messages = NULL, uploaded_at = NOW(), updated_at = NOW() WHERE id = ?",
            [ClaimUpload::STATUS_SUCCESS, $id]
        );
    }

    public static function markError(int $id, string $status, string $message): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, messages = ?, updated_at = NOW() WHERE id = ?",
            [$status, $message, $id]
        );
    }

    /** Leave the row waiting, with a note on why it was not sent this run. */
    public static function noteWaiting(int $id, string $message): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET messages = ?, updated_at = NOW() WHERE id = ?",
            [$message, $id]
        );
    }

    /** A person asked to send the file again: back to waiting with a fresh set of attempts. */
    public static function resetForRetry(int $id): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, messages = NULL, attempts = 0, updated_at = NOW() WHERE id = ?",
            [ClaimUpload::STATUS_WAITING, $id]
        );
    }

    /** The ClaimRev partner's local claim directory, or '' when it has none. */
    public static function partnerLocalDir(int $claimRevPartnerId): string
    {
        if ($claimRevPartnerId <= 0) {
            return '';
        }
        return TypeCoerce::asString(QueryUtils::fetchSingleValue(
            'SELECT x12_sftp_local_dir FROM x12_partners WHERE id = ?',
            'x12_sftp_local_dir',
            [$claimRevPartnerId]
        ));
    }

    /**
     * Keep core's tracker (Billing Manager's view) in step with ours, when
     * core queued the file. Raw SQL rather than core's X12RemoteTracker so it
     * behaves the same on every supported version. Never fails the upload.
     */
    public static function mirrorToCoreTracker(string $filename, int $claimRevPartnerId, string $status, ?string $message): void
    {
        if ($claimRevPartnerId <= 0) {
            return;
        }
        try {
            QueryUtils::sqlStatementThrowException(
                "UPDATE x12_remote_tracker SET status = ?, messages = ?, updated_at = NOW() "
                . "WHERE x12_filename = ? AND x12_partner_id = ?",
                [$status, $message, $filename, $claimRevPartnerId]
            );
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->warning(
                'ClaimRev could not update core x12_remote_tracker for an uploaded file',
                ['file' => $filename, 'status' => $status, 'exception' => $e]
            );
        }
    }

    /**
     * Uploads first seen in the range, newest first, for the X12 tracker page.
     *
     * @return list<array<string, mixed>>
     */
    public static function search(string $from, string $to): array
    {
        return QueryUtils::fetchRecords(
            "SELECT id, x12_filename, status, messages, attempts, first_seen_at, updated_at, uploaded_at "
            . "FROM mod_claimrev_uploads WHERE first_seen_at BETWEEN ? AND ? ORDER BY first_seen_at DESC, id DESC",
            [$from, $to]
        );
    }
}
