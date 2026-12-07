<?php

/**
 * Every query on mod_claimrev_ready_to_bill.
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

final class ReadyToBillRepository
{
    public static function mark(int $pid, int $encounter, int $userId, string $fingerprint): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO mod_claimrev_ready_to_bill (pid, encounter, marked_by, marked_at, fingerprint, state, attempts, updated_at) "
            . "VALUES (?, ?, ?, NOW(), ?, 'waiting', 0, NOW()) "
            . "ON DUPLICATE KEY UPDATE marked_by = VALUES(marked_by), marked_at = NOW(), fingerprint = VALUES(fingerprint), "
            . "state = 'waiting', state_reason = NULL, attempts = 0, updated_at = NOW()",
            [$pid, $encounter, $userId, $fingerprint]
        );
    }

    public static function clear(int $pid, int $encounter): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM mod_claimrev_ready_to_bill WHERE pid = ? AND encounter = ?',
            [$pid, $encounter]
        );
    }

    /** @return array<string, mixed>|null The row plus marked_by_username. */
    public static function find(int $pid, int $encounter): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT r.*, u.username AS marked_by_username FROM mod_claimrev_ready_to_bill r '
            . 'LEFT JOIN users u ON u.id = r.marked_by WHERE r.pid = ? AND r.encounter = ?',
            [$pid, $encounter]
        );
        return $row === false ? null : $row;
    }

    public static function setState(int $pid, int $encounter, string $state, ?string $reason): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = ?, updated_at = NOW() WHERE pid = ? AND encounter = ?',
            [$state, $reason, $pid, $encounter]
        );
    }

    /**
     * Mark a batch as being generated. The reason is what stays visible if
     * the run dies before recording an outcome (core calls die() on some
     * malformed claims). selectDue() never picks these rows up again.
     *
     * @param list<array{pid: int, encounter: int}> $claims
     */
    public static function markGenerating(array $claims): void
    {
        if ($claims === []) {
            return;
        }
        $binds = [ReadyToBillState::GENERATING, ReadyToBillState::GENERATING_REASON];
        foreach ($claims as $claim) {
            $binds[] = $claim['pid'];
            $binds[] = $claim['encounter'];
        }
        QueryUtils::sqlStatementThrowException(
            'UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = ?, updated_at = NOW() '
            . 'WHERE (pid, encounter) IN (' . implode(', ', array_fill(0, count($claims), '(?, ?)')) . ')',
            $binds
        );
    }

    public static function recordError(int $pid, int $encounter, string $reason): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = ?, attempts = attempts + 1, updated_at = NOW() '
            . 'WHERE pid = ? AND encounter = ?',
            [ReadyToBillState::ERROR, $reason, $pid, $encounter]
        );
    }

    /**
     * An error that must not be retried (e.g. core marked the claim billed
     * but wrote no file): attempts jump to MAX_ATTEMPTS so selectDue never
     * picks the row up again until someone re-flags it.
     */
    public static function recordUnrecoverable(int $pid, int $encounter, string $reason): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = ?, attempts = ?, updated_at = NOW() '
            . 'WHERE pid = ? AND encounter = ?',
            [ReadyToBillState::ERROR, $reason, ReadyToBillState::MAX_ATTEMPTS, $pid, $encounter]
        );
    }

    public static function recordSent(int $pid, int $encounter, int $level, string $filename): void
    {
        $column = match ($level) {
            1 => 'sent_level_1_at',
            2 => 'sent_level_2_at',
            3 => 'sent_level_3_at',
            default => throw new \InvalidArgumentException('Unknown payer level ' . $level),
        };
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = NULL, attempts = 0, {$column} = NOW(), "
            . 'last_x12_filename = ?, updated_at = NOW() WHERE pid = ? AND encounter = ?',
            [ReadyToBillState::SENT, $filename, $pid, $encounter]
        );
    }

    public static function markForwarded(int $pid, int $encounter): void
    {
        self::setState($pid, $encounter, ReadyToBillState::FORWARDED, null);
    }

    public static function markRejected(int $pid, int $encounter, string $reason): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = ?, updated_at = NOW() "
            . "WHERE pid = ? AND encounter = ? AND state IN ('sent', 'forwarded')",
            [ReadyToBillState::REJECTED, $reason, $pid, $encounter]
        );
    }

    /**
     * Rows the auto-bill run looks at: never-sent or retryable rows, plus sent
     * rows with unbilled billable lines again (core re-queued them for the
     * next payer level, or someone re-opened them; AutoBillCheck tells the
     * two apart). A sent row with nothing left to bill is never rescanned,
     * and neither is a row left in `generating` by an interrupted run.
     *
     * @return list<array<string, mixed>>
     */
    public static function selectDue(): array
    {
        return QueryUtils::fetchRecords(
            'SELECT * FROM mod_claimrev_ready_to_bill r '
            . "WHERE (r.state IN ('waiting', 'error') AND r.attempts < ?) "
            . "OR (r.state = 'sent' AND EXISTS (SELECT 1 FROM billing b "
            . 'INNER JOIN code_types ct ON ct.ct_key = b.code_type '
            . 'WHERE b.pid = r.pid AND b.encounter = r.encounter AND b.activity = 1 AND b.billed = 0 '
            . 'AND ct.ct_claim = 1 AND ct.ct_active = 1)) '
            . 'ORDER BY r.marked_at',
            [ReadyToBillState::MAX_ATTEMPTS]
        );
    }
}
