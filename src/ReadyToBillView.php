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
    private const LEVEL_NAMES = [1 => 'primary', 2 => 'secondary', 3 => 'tertiary'];

    /**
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
        $changed = $state === ReadyToBillState::HELD_CHANGED
            || ($state === ReadyToBillState::WAITING && TypeCoerce::asString($row['fingerprint'] ?? '') !== $currentFingerprint);
        if ($changed) {
            return ['status' => 'changed', 'label' => xl('Changed since marked ready — mark ready again to send')];
        }
        return match ($state) {
            ReadyToBillState::WAITING => [
                'status' => 'ready',
                'label' => xl('Ready to bill') . ' — ' . xl('marked by') . ' '
                    . TypeCoerce::asString($row['marked_by_username'] ?? '') . ' '
                    . substr(TypeCoerce::asString($row['marked_at'] ?? ''), 0, 16),
            ],
            ReadyToBillState::SENT => self::sentLabel($row),
            ReadyToBillState::FORWARDED => ['status' => 'forwarded', 'label' => xl('Forwarded by the primary payer (crossover)')],
            ReadyToBillState::SKIPPED => ['status' => $state, 'label' => xl('Skipped') . ': ' . $reason],
            ReadyToBillState::ERROR => ['status' => $state, 'label' => xl('Error') . ': ' . $reason],
            ReadyToBillState::REJECTED => ['status' => $state, 'label' => xl('Rejected') . ': ' . $reason],
            default => ['status' => 'not_marked', 'label' => xl('Not marked ready to bill')],
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array{status: string, label: string}
     */
    private static function sentLabel(array $row): array
    {
        $latestLevel = 0;
        $latestAt = '';
        foreach (self::LEVEL_NAMES as $level => $_) {
            $at = TypeCoerce::asString($row['sent_level_' . $level . '_at'] ?? '');
            if ($at !== '') {
                $latestLevel = $level;
                $latestAt = $at;
            }
        }
        $name = self::LEVEL_NAMES[$latestLevel] ?? '';
        return ['status' => 'sent', 'label' => xl('Sent') . ' (' . xl($name) . ') ' . substr($latestAt, 0, 16)];
    }
}
