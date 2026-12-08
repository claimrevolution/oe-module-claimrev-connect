<?php

/**
 * Data access for ERAs that ERA auto-post held for a person to review.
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

/** Every query on mod_claimrev_era_exceptions (ERAs held for a person). */
final class EraExceptionRepository
{
    public const MAX_POST_ATTEMPTS = 3;

    /** Column widths in table.sql; strict SQL mode rejects longer values. */
    private const REASON_WIDTH = 40;
    private const CLASSIFICATION_WIDTH = 40;
    private const STATUS_CODE_WIDTH = 4;

    /** @param array<string, mixed> $advice */
    public static function recordHold(array $advice, string $reason, string $detail): void
    {
        self::upsert($advice, $reason, $detail, 'attempts = 0');
    }

    /** @param array<string, mixed> $advice */
    public static function recordPostError(array $advice, string $message): void
    {
        self::upsert($advice, 'post_error', $message, 'attempts = attempts + 1');
    }

    public static function exists(string $paymentAdviceId): bool
    {
        return QueryUtils::fetchSingleValue(
            'SELECT 1 AS x FROM mod_claimrev_era_exceptions WHERE payment_advice_id = ?',
            'x',
            [$paymentAdviceId]
        ) !== null;
    }

    public static function clear(string $paymentAdviceId): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM mod_claimrev_era_exceptions WHERE payment_advice_id = ?',
            [$paymentAdviceId]
        );
    }

    /**
     * Move a row to the back of the recheck queue without changing it. For a
     * held advice ClaimRev did not return: it stays held, but must not hold a
     * recheck slot ahead of every other row on each run.
     */
    public static function touch(string $paymentAdviceId): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE mod_claimrev_era_exceptions SET last_seen_at = NOW() WHERE payment_advice_id = ?',
            [$paymentAdviceId]
        );
    }

    /** @return list<string> Oldest-seen first, excluding post errors that used up their retries. */
    public static function forRecheck(int $limit): array
    {
        $limit = max(1, $limit);
        $rows = QueryUtils::fetchRecords(
            "SELECT payment_advice_id FROM mod_claimrev_era_exceptions "
            . "WHERE NOT (reason = 'post_error' AND attempts >= " . self::MAX_POST_ATTEMPTS . ") "
            . "ORDER BY last_seen_at ASC LIMIT " . $limit
        );
        return array_values(array_map(static fn (array $r): string => TypeCoerce::asString($r['payment_advice_id'] ?? ''), $rows));
    }

    /**
     * Which of $ids are post errors that used up their retries. They stay held
     * until someone acts on them, so the run must not post them again when a
     * day read (today is re-read every run) returns them.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public static function exhaustedPostErrors(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = QueryUtils::fetchRecords(
            "SELECT payment_advice_id FROM mod_claimrev_era_exceptions "
            . "WHERE reason = 'post_error' AND attempts >= " . self::MAX_POST_ATTEMPTS
            . " AND payment_advice_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ")",
            $ids
        );
        return array_values(array_map(static fn (array $r): string => TypeCoerce::asString($r['payment_advice_id'] ?? ''), $rows));
    }

    /** @param array<string, mixed> $advice */
    private static function upsert(array $advice, string $reason, string $detail, string $attemptsClause): void
    {
        $info = is_array($advice['paymentInfo'] ?? null) ? $advice['paymentInfo'] : [];
        $pcn = PaymentAdvicePostingService::parsePatientControlNumber(TypeCoerce::asString($info['patientControlNumber'] ?? ''));
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO mod_claimrev_era_exceptions (payment_advice_id, pid, encounter, reason, detail, era_classification, '
            . 'claim_status_code, amount, attempts, first_seen_at, last_seen_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '
            . ($attemptsClause === 'attempts = 0' ? '0' : '1') . ', NOW(), NOW()) '
            . 'ON DUPLICATE KEY UPDATE reason = VALUES(reason), detail = VALUES(detail), '
            . 'era_classification = VALUES(era_classification), claim_status_code = VALUES(claim_status_code), '
            . 'amount = VALUES(amount), ' . $attemptsClause . ', last_seen_at = NOW()',
            [
                TypeCoerce::asString($advice['paymentAdviceId'] ?? ''),
                $pcn === null ? null : $pcn['pid'],
                $pcn === null ? null : $pcn['encounter'],
                mb_substr($reason, 0, self::REASON_WIDTH),
                $detail,
                mb_substr(TypeCoerce::asString($advice['eraClassification'] ?? ''), 0, self::CLASSIFICATION_WIDTH),
                mb_substr(TypeCoerce::asString($info['claimStatusCode'] ?? ''), 0, self::STATUS_CODE_WIDTH),
                TypeCoerce::asFloat($info['claimPaymentAmount'] ?? 0),
            ]
        );
    }
}
