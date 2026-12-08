<?php

/**
 * Decide what the auto-bill run does with one flagged encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

/**
 * Decide what the auto-bill run does with one flagged encounter. Pure: every
 * input comes from AutoBillFacts.
 */
final class AutoBillCheck
{
    public const GENERATE = 'generate';
    public const SKIP = 'skip';
    public const HOLD = 'hold';
    public const NONE = 'none';

    /**
     * A sent row with unbilled lines at a level already sent: someone used
     * Re-Open in Billing Manager, or added charges after the claim went out.
     */
    public const REOPENED_REASON = 'New or re-opened charges after the claim was sent — bill manually';

    /**
     * Core's denied status (claims.status 7) leaves billing.billed = 1, so a
     * rejected claim marked ready again without Re-Open has nothing unbilled.
     */
    public const DENIED_REASON = 'Claim is marked denied — re-open it in Billing Manager, then mark ready again';

    /**
     * @param array{state: string, fingerprint: string, sentLevel: int} $row sentLevel: highestSentLevel()
     * @param array{fingerprint: string, totalLines: int, unbilledLines: int, level: int, payerId: int,
     *              payerPartnerId: int, claimRevPartnerId: int, missingNpi: list<string>, institutional: bool,
     *              denied: bool} $facts
     * @return array{action: string, reason: string}
     */
    public static function evaluate(array $row, array $facts): array
    {
        if ($facts['totalLines'] === 0) {
            return ['action' => self::SKIP, 'reason' => 'No billable lines'];
        }
        if ($facts['unbilledLines'] === 0) {
            if ($row['state'] === ReadyToBillState::SENT) {
                return ['action' => self::NONE, 'reason' => ''];
            }
            return ['action' => self::SKIP, 'reason' => $facts['denied'] ? self::DENIED_REASON : 'Billed manually'];
        }
        // A sent row only goes out again when core queued it for a later
        // payer. Unbilled lines at a level already sent mean someone used
        // Re-Open in Billing Manager or added charges; resending would bill
        // that payer twice.
        if ($row['state'] === ReadyToBillState::SENT && $facts['level'] <= $row['sentLevel']) {
            return ['action' => self::SKIP, 'reason' => self::REOPENED_REASON];
        }
        if ($facts['fingerprint'] !== $row['fingerprint']) {
            return ['action' => self::HOLD, 'reason' => 'Billing lines changed since marked Ready'];
        }
        if ($facts['institutional']) {
            return ['action' => self::SKIP, 'reason' => 'Institutional (837I), bill manually'];
        }
        if ($facts['payerId'] <= 0) {
            return ['action' => self::SKIP, 'reason' => 'No insurance at payer level ' . $facts['level']];
        }
        if ($facts['claimRevPartnerId'] <= 0 || $facts['payerPartnerId'] !== $facts['claimRevPartnerId']) {
            return ['action' => self::SKIP, 'reason' => 'Payer not routed to ClaimRev'];
        }
        if ($facts['missingNpi'] !== []) {
            return ['action' => self::SKIP, 'reason' => 'Missing NPI: ' . implode(', ', $facts['missingNpi'])];
        }
        return ['action' => self::GENERATE, 'reason' => ''];
    }

    /**
     * The highest payer level the row records as sent (sent_level_N_at), or
     * 0 when none is.
     *
     * @param array<string, mixed> $row mod_claimrev_ready_to_bill row
     */
    public static function highestSentLevel(array $row): int
    {
        $highest = 0;
        foreach ([1, 2, 3] as $level) {
            if (TypeCoerce::asString($row['sent_level_' . $level . '_at'] ?? '') !== '') {
                $highest = $level;
            }
        }
        return $highest;
    }
}
