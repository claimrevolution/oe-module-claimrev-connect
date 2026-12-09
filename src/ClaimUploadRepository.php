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
     * Batch files on core's claims table billed to the ClaimRev partner with
     * no upload row yet. Binds: the ClaimRev partner id.
     *
     * Only status 2 (billed): a status 7 (denied) row stores the denial
     * reason in process_file instead of a batch filename, and rows in the
     * other statuses have no batch file.
     */
    public const CLAIM_FILES_BASE_WHERE = "c.x12_partner_id = ? AND c.status = 2 "
        . "AND c.process_file IS NOT NULL AND c.process_file <> '' "
        . "AND NOT EXISTS (SELECT 1 FROM mod_claimrev_uploads u WHERE u.x12_filename = c.process_file)";

    /** CLAIM_FILES_BASE_WHERE limited to the last 30 days, which the upgrade seed uses. */
    public const CLAIM_FILES_WHERE = self::CLAIM_FILES_BASE_WHERE
        . " AND c.process_time >= (NOW() - INTERVAL 30 DAY)";

    /**
     * Discovery's window: the last 30 days, widened back to one day before
     * the previous discovery when that was longer ago (ClaimRev_Send was off
     * for a while), so a gap is never skipped. Binds: the previous discovery
     * time (database clock), or null for 30 days.
     */
    public const DISCOVERY_WINDOW = "c.process_time >= LEAST(NOW() - INTERVAL 30 DAY, "
        . "COALESCE(CAST(? AS DATETIME), NOW()) - INTERVAL 1 DAY)";

    /** Statuses a person may send again with Retry. */
    public const RETRYABLE_BY_HAND = [
        ClaimUpload::STATUS_UPLOAD_ERROR,
        ClaimUpload::STATUS_LOGIN_ERROR,
        ClaimUpload::STATUS_CLAIM_FILE_ERROR,
        ClaimUpload::STATUS_CHANGED_AFTER_UPLOAD,
    ];

    /**
     * Queue a waiting row for each new ClaimRev batch file in core's claims
     * table, then mark core's tracker rows for those files in-progress so
     * core's own SFTP service never picks them up.
     */
    public static function discover(int $claimRevPartnerId, ?string $lastDiscovery): void
    {
        if ($claimRevPartnerId <= 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            "INSERT IGNORE INTO mod_claimrev_uploads (x12_filename, status, attempts, first_seen_at, updated_at) "
            . "SELECT DISTINCT c.process_file, ?, 0, NOW(), NOW() FROM claims c WHERE "
            . self::CLAIM_FILES_BASE_WHERE . " AND " . self::DISCOVERY_WINDOW,
            [ClaimUpload::STATUS_WAITING, $claimRevPartnerId, $lastDiscovery]
        );
        self::claimCoreTrackerRows($claimRevPartnerId);
    }

    /**
     * Core's waiting tracker rows for files the module is about to send
     * become in-progress. Never fails discovery: the table may not exist.
     */
    public static function claimCoreTrackerRows(int $claimRevPartnerId): void
    {
        try {
            QueryUtils::sqlStatementThrowException(
                "UPDATE x12_remote_tracker t SET t.status = ?, t.updated_at = NOW() "
                . "WHERE t.x12_partner_id = ? AND t.status = ? AND EXISTS "
                . "(SELECT 1 FROM mod_claimrev_uploads u WHERE u.x12_filename = t.x12_filename AND u.status = ?)",
                [ClaimUpload::STATUS_IN_PROGRESS, $claimRevPartnerId, ClaimUpload::STATUS_WAITING, ClaimUpload::STATUS_WAITING]
            );
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->warning(
                'ClaimRev could not mark core x12_remote_tracker rows in-progress',
                ['exception' => $e]
            );
        }
    }

    /**
     * Put failed uploads back in the queue, with backoff: after attempt n
     * fails, the row waits BACKOFF_BASE_MINUTES * 2^(n-1) minutes (5, 10,
     * 20, 40). Sign-in failures never reached ClaimRev and go back every run.
     * Re-sending is safe: ClaimRev marks a file whose content it has already
     * received as a duplicate and does not process it again.
     */
    public static function requeueRetryable(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, updated_at = NOW() "
            . "WHERE attempts < ? AND (status = ? OR (status = ? "
            . "AND TIMESTAMPDIFF(MINUTE, updated_at, NOW()) >= ? * POW(2, GREATEST(attempts, 1) - 1)))",
            [
                ClaimUpload::STATUS_WAITING,
                ClaimUpload::MAX_ATTEMPTS,
                ClaimUpload::STATUS_LOGIN_ERROR,
                ClaimUpload::STATUS_UPLOAD_ERROR,
                ClaimUpload::BACKOFF_BASE_MINUTES,
            ]
        );
    }

    /**
     * Rows left in-progress by a run that died. Called only while holding
     * the send lock, so no live run owns them. They go back to waiting
     * (ClaimRev ignores identical content), unless they are out of attempts.
     */
    public static function resetInterrupted(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = CASE WHEN attempts >= ? THEN ? ELSE ? END, "
            . "messages = ?, updated_at = NOW() "
            . "WHERE status = ? AND updated_at < (NOW() - INTERVAL " . ClaimUpload::STUCK_MINUTES . " MINUTE)",
            [
                ClaimUpload::MAX_ATTEMPTS,
                ClaimUpload::STATUS_UPLOAD_ERROR,
                ClaimUpload::STATUS_WAITING,
                ClaimUpload::MESSAGE_INTERRUPTED,
                ClaimUpload::STATUS_IN_PROGRESS,
            ]
        );
    }

    /**
     * Waiting rows, oldest first, at most MAX_FILES_PER_RUN. age_minutes
     * comes from the database clock so it never mixes PHP and MySQL time
     * zones.
     *
     * @return list<array<string, mixed>>
     */
    public static function fetchWaiting(): array
    {
        return QueryUtils::fetchRecords(
            "SELECT id, x12_filename, attempts, TIMESTAMPDIFF(MINUTE, first_seen_at, NOW()) AS age_minutes "
            . "FROM mod_claimrev_uploads WHERE status = ? ORDER BY first_seen_at, id LIMIT " . ClaimUpload::MAX_FILES_PER_RUN,
            [ClaimUpload::STATUS_WAITING]
        );
    }

    /**
     * Take a waiting row for this run: in-progress, one more attempt, and
     * this run's token. True only when the read-back shows this run holds
     * it; the UPDATE matches nothing once another run or a person has
     * changed the row. Affected-row counts are not used because core's
     * QueryUtils::affectedRows() exists only from OpenEMR 8.4.
     */
    public static function claim(int $id, string $token): bool
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, claim_token = ?, messages = NULL, "
            . "attempts = attempts + 1, updated_at = NOW() WHERE id = ? AND status = ?",
            [ClaimUpload::STATUS_IN_PROGRESS, $token, $id, ClaimUpload::STATUS_WAITING]
        );
        $row = QueryUtils::querySingleRow(
            'SELECT status, claim_token FROM mod_claimrev_uploads WHERE id = ?',
            [$id]
        );
        return is_array($row)
            && TypeCoerce::asString($row['status'] ?? '') === ClaimUpload::STATUS_IN_PROGRESS
            && TypeCoerce::asString($row['claim_token'] ?? '') === $token;
    }

    /** Records the size and hash of what was sent, so a later change to the file shows. */
    public static function markSuccess(int $id, int $bytes, string $sha256): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, messages = NULL, uploaded_at = NOW(), "
            . "uploaded_bytes = ?, uploaded_sha256 = ?, updated_at = NOW() WHERE id = ?",
            [ClaimUpload::STATUS_SUCCESS, $bytes, $sha256, $id]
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

    /**
     * Files sent in the last CHANGED_CHECK_HOURS with a recorded size and
     * hash (rows seeded from core's tracker have none).
     *
     * @return list<array<string, mixed>>
     */
    public static function fetchRecentlyUploaded(): array
    {
        return QueryUtils::fetchRecords(
            "SELECT id, x12_filename, uploaded_bytes, uploaded_sha256 FROM mod_claimrev_uploads "
            . "WHERE status = ? AND uploaded_sha256 IS NOT NULL "
            . "AND uploaded_at >= (NOW() - INTERVAL " . ClaimUpload::CHANGED_CHECK_HOURS . " HOUR)",
            [ClaimUpload::STATUS_SUCCESS]
        );
    }

    /** Core added claims to the file after it was sent. It is never sent again without a person. */
    public static function markChangedAfterUpload(int $id, string $message): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, messages = ?, updated_at = NOW() WHERE id = ? AND status = ?",
            [ClaimUpload::STATUS_CHANGED_AFTER_UPLOAD, $message, $id, ClaimUpload::STATUS_SUCCESS]
        );
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT id, x12_filename, status, attempts FROM mod_claimrev_uploads WHERE id = ?',
            [$id]
        );
        return is_array($row) ? $row : null;
    }

    /**
     * A person asked to send the file again: back to waiting with a fresh
     * set of attempts, but only from a RETRYABLE_BY_HAND status, so a click
     * can never re-send a file that was sent or is being sent.
     */
    public static function resetForRetry(int $id): void
    {
        $placeholders = implode(', ', array_fill(0, count(self::RETRYABLE_BY_HAND), '?'));
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_uploads SET status = ?, messages = NULL, attempts = 0, updated_at = NOW() "
            . "WHERE id = ? AND status IN ($placeholders)",
            [ClaimUpload::STATUS_WAITING, $id, ...self::RETRYABLE_BY_HAND]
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
