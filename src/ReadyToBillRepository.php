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
    /**
     * A generating row is being read by a batch run right now (core can
     * die() mid-generation, so nothing here may race that). The endpoint
     * already checks find() and refuses with 409 before calling mark()/
     * clear(), but that check and this write are not atomic — a batch run
     * can flip the row to generating in between. Guard it here too, in the
     * one upsert statement, so the two can never race: every assigned
     * column keeps its current value when the current row is generating.
     *
     * MySQL evaluates ON DUPLICATE KEY UPDATE assignments left to right,
     * and later assignments in the same statement see earlier ones' new
     * values — so `state` is assigned last; every other column's
     * `IF(state = 'generating', ...)` still reads the pre-update state.
     */
    public static function mark(int $pid, int $encounter, int $userId, string $fingerprint): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO mod_claimrev_ready_to_bill (pid, encounter, marked_by, marked_at, fingerprint, state, attempts, updated_at) "
            . "VALUES (?, ?, ?, NOW(), ?, 'waiting', 0, NOW()) "
            . "ON DUPLICATE KEY UPDATE "
            . "marked_by = IF(state = 'generating', marked_by, VALUES(marked_by)), "
            . "marked_at = IF(state = 'generating', marked_at, NOW()), "
            . "fingerprint = IF(state = 'generating', fingerprint, VALUES(fingerprint)), "
            . "state_reason = IF(state = 'generating', state_reason, NULL), "
            . "attempts = IF(state = 'generating', attempts, 0), "
            . "updated_at = IF(state = 'generating', updated_at, NOW()), "
            . "state = IF(state = 'generating', state, 'waiting')",
            [$pid, $encounter, $userId, $fingerprint]
        );
    }

    /**
     * Never deletes a row a batch run is generating right now — see mark().
     *
     * @return bool True if a row was deleted; false if there was no row, or
     *              the row was left alone because it is generating.
     */
    public static function clear(int $pid, int $encounter): bool
    {
        // Read the state first: QueryUtils::affectedRows() only exists on
        // OpenEMR 8.4+, and this must run on 7.x through 8.5. The DELETE keeps
        // its own guard so a run that starts generating in between still wins.
        $state = QueryUtils::fetchSingleValue(
            'SELECT state FROM mod_claimrev_ready_to_bill WHERE pid = ? AND encounter = ?',
            'state',
            [$pid, $encounter]
        );
        if ($state === null || TypeCoerce::asString($state) === ReadyToBillState::GENERATING) {
            return false;
        }
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM mod_claimrev_ready_to_bill WHERE pid = ? AND encounter = ? AND state <> 'generating'",
            [$pid, $encounter]
        );
        return true;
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
     * malformed claims). selectDue() never picks these rows up; the next
     * run's reapGenerating() turns a left-behind one into an error.
     *
     * Only rows still in a state selectDue() returns are claimed: a Clear
     * (or anything else) that landed since then wins. Follow with
     * filterGenerating() to drop the claims this did not take.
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
            . 'WHERE (pid, encounter) IN (' . self::pairPlaceholders(count($claims)) . ') '
            . "AND state IN ('waiting', 'error', 'sent')",
            $binds
        );
    }

    /**
     * The claims whose rows are generating now, i.e. the ones markGenerating()
     * actually took, in their original order.
     *
     * @template T of array{pid: int, encounter: int}
     * @param list<T> $claims
     * @return list<T>
     */
    public static function filterGenerating(array $claims): array
    {
        if ($claims === []) {
            return [];
        }
        $binds = [ReadyToBillState::GENERATING];
        foreach ($claims as $claim) {
            $binds[] = $claim['pid'];
            $binds[] = $claim['encounter'];
        }
        $taken = [];
        foreach (
            QueryUtils::fetchRecords(
                'SELECT pid, encounter FROM mod_claimrev_ready_to_bill '
                . 'WHERE state = ? AND (pid, encounter) IN (' . self::pairPlaceholders(count($claims)) . ')',
                $binds
            ) as $row
        ) {
            $taken[TypeCoerce::asInt($row['pid'] ?? 0) . '-' . TypeCoerce::asInt($row['encounter'] ?? 0)] = true;
        }
        return array_values(array_filter(
            $claims,
            static fn (array $c): bool => isset($taken[$c['pid'] . '-' . $c['encounter']])
        ));
    }

    private static function pairPlaceholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '(?, ?)'));
    }

    /**
     * Release rows a dead run left in generating. Only call while holding the
     * auto-bill lock: GET_LOCK is freed when the holder's connection closes,
     * so holding it proves no live run is generating right now.
     *
     * Core may have billed (and even written the file for) an interrupted
     * claim, so the row becomes a non-retryable error (attempts at
     * MAX_ATTEMPTS) for someone to check; mark() accepts error rows, so
     * re-flagging works once they have.
     */
    public static function reapGenerating(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE mod_claimrev_ready_to_bill SET state = ?, attempts = ?, state_reason = ?, updated_at = NOW() '
            . 'WHERE state = ?',
            [
                ReadyToBillState::ERROR,
                ReadyToBillState::MAX_ATTEMPTS,
                ReadyToBillState::INTERRUPTED_REASON,
                ReadyToBillState::GENERATING,
            ]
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

    /**
     * Own UPDATE rather than setState(): called from inside ERA posting
     * right after a crossover queues the next level, which can race a
     * batch run that just flipped this same row to generating. Leave a
     * generating row alone rather than overwriting its state.
     */
    public static function markForwarded(int $pid, int $encounter): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = NULL, updated_at = NOW() "
            . "WHERE pid = ? AND encounter = ? AND state <> 'generating'",
            [ReadyToBillState::FORWARDED, $pid, $encounter]
        );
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
     * and neither is a generating row (reapGenerating() handles those).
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
