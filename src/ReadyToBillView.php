<?php

/**
 * What the Ready-to-bill panel shows for an encounter. Pure.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

final class ReadyToBillView
{
    /** Payer levels, in the order sent_level_N_at columns are checked. */
    private const LEVELS = [1, 2, 3];

    /**
     * Labels are plain text (they may embed payer- or user-supplied text such
     * as a skip reason or a username) and are never HTML. Callers must escape
     * them before inserting into markup; the ready-to-bill panel renders them
     * via textContent, not innerHTML.
     *
     * @param array<string, mixed>|null $row ReadyToBillRepository::find() result
     * @return array{status: string, label: string}
     */
    public static function describe(?array $row, string $currentFingerprint): array
    {
        if ($row === null) {
            return ['status' => 'not_marked', 'label' => xl('Not marked ready to bill')];
        }
        $state = TypeCoerce::asString($row['state'] ?? '');
        $reason = TypeCoerce::asString($row['state_reason'] ?? '');
        // held_changed is always a mismatch; waiting/error/sent rows are only
        // "changed" once the lines actually differ from what was flagged (for
        // sent rows, that can only happen after core re-opens them for the
        // next payer level).
        $fingerprintMismatch = TypeCoerce::asString($row['fingerprint'] ?? '') !== $currentFingerprint;
        $changed = $state === ReadyToBillState::HELD_CHANGED
            || (in_array($state, [ReadyToBillState::WAITING, ReadyToBillState::ERROR, ReadyToBillState::SENT], true)
                && $fingerprintMismatch);
        if ($changed) {
            return ['status' => 'changed', 'label' => xl('Changed since marked ready — mark ready again to send')];
        }
        return match ($state) {
            ReadyToBillState::WAITING => ['status' => 'ready', 'label' => self::readyLabel($row)],
            ReadyToBillState::SENT => self::sentLabel($row),
            ReadyToBillState::FORWARDED => ['status' => 'forwarded', 'label' => xl('Forwarded by the primary payer (crossover)')],
            ReadyToBillState::SKIPPED => ['status' => $state, 'label' => sprintf(xl('Skipped: %s'), $reason)],
            ReadyToBillState::ERROR => ['status' => $state, 'label' => sprintf(xl('Error: %s'), $reason)],
            // Core's denied status leaves the lines billed: marking ready
            // again without Re-Open would only be skipped.
            ReadyToBillState::REJECTED => [
                'status' => $state,
                'label' => sprintf(xl('Rejected: %s — re-open the claim in Billing Manager, fix it, then mark ready again'), $reason),
            ],
            ReadyToBillState::GENERATING => ['status' => $state, 'label' => xl('Claim generation in progress, or interrupted — check Billing Manager if this persists')],
            default => ['status' => 'not_marked', 'label' => xl('Not marked ready to bill')],
        };
    }

    /** @param array<string, mixed> $row */
    private static function readyLabel(array $row): string
    {
        $when = substr(TypeCoerce::asString($row['marked_at'] ?? ''), 0, 16);
        return sprintf(xl('Ready to bill — marked by %s on %s'), self::markedBy($row), $when);
    }

    /** @param array<string, mixed> $row */
    private static function markedBy(array $row): string
    {
        $username = TypeCoerce::asString($row['marked_by_username'] ?? '');
        if ($username !== '') {
            return $username;
        }
        // The user who marked it ready was deleted; fall back to their id.
        return '#' . TypeCoerce::asString($row['marked_by'] ?? '');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{status: string, label: string}
     */
    private static function sentLabel(array $row): array
    {
        $latestLevel = 0;
        $latestAt = '';
        foreach (self::LEVELS as $level) {
            $at = TypeCoerce::asString($row['sent_level_' . $level . '_at'] ?? '');
            if ($at !== '') {
                $latestLevel = $level;
                $latestAt = $at;
            }
        }
        if ($latestLevel === 0) {
            return ['status' => 'sent', 'label' => xl('Sent')];
        }
        $levelName = match ($latestLevel) {
            1 => xl('primary'),
            2 => xl('secondary'),
            3 => xl('tertiary'),
            default => '',
        };
        return ['status' => 'sent', 'label' => sprintf(xl('Sent (%s) %s'), $levelName, substr($latestAt, 0, 16))];
    }
}
