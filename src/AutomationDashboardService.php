<?php

/**
 * Numbers for the Auto-billing and ERA auto-post dashboard cards.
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
use OpenEMR\Core\OEGlobalsBag;

/** Numbers for the Auto-billing and ERA auto-post dashboard cards. */
final class AutomationDashboardService
{
    /**
     * @return array{enabled: bool, userSet: bool, autoSendOff: bool, states: array<string, int>,
     *               sentByLevel: array{1: int, 2: int, 3: int}, notFlagged: int}
     */
    public static function autoBill(): array
    {
        $globals = OEGlobalsBag::getInstance();
        $states = [];
        foreach (QueryUtils::fetchRecords('SELECT state, COUNT(*) AS n FROM mod_claimrev_ready_to_bill GROUP BY state') as $row) {
            $states[TypeCoerce::asString($row['state'] ?? '')] = TypeCoerce::asInt($row['n'] ?? 0);
        }
        // Last 30 days only: an all-time count only ever grows. Each level
        // counts the claims sent to that payer level inside the window.
        $sent = QueryUtils::querySingleRow(
            "SELECT COALESCE(SUM(sent_level_1_at >= DATE_SUB(NOW(), INTERVAL ? DAY)), 0) AS l1, "
            . "COALESCE(SUM(sent_level_2_at >= DATE_SUB(NOW(), INTERVAL ? DAY)), 0) AS l2, "
            . "COALESCE(SUM(sent_level_3_at >= DATE_SUB(NOW(), INTERVAL ? DAY)), 0) AS l3 "
            . "FROM mod_claimrev_ready_to_bill WHERE state = 'sent'",
            [self::SENT_WINDOW_DAYS, self::SENT_WINDOW_DAYS, self::SENT_WINDOW_DAYS]
        );
        $days = max(1, TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS) ?? 3, 3));
        // Driven from form_encounter (one row per pid/encounter) rather than
        // billing (one row per line), with a 365-day floor on fe.date so the
        // query can't scan every encounter ever billed on a long-lived site.
        // Billable-line definition matches BillingFingerprint::loadRows(): the
        // code_types join, not a hard-coded exclusion list.
        $notFlagged = TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM form_encounter fe "
            . "WHERE fe.date >= DATE_SUB(NOW(), INTERVAL 365 DAY) AND fe.date < DATE_SUB(NOW(), INTERVAL ? DAY) "
            . "AND EXISTS (SELECT 1 FROM billing b INNER JOIN code_types ct ON ct.ct_key = b.code_type "
            . "WHERE b.pid = fe.pid AND b.encounter = fe.encounter AND b.activity = 1 AND b.billed = 0 "
            . "AND ct.ct_claim = 1 AND ct.ct_active = 1) "
            . "AND NOT EXISTS (SELECT 1 FROM mod_claimrev_ready_to_bill r WHERE r.pid = fe.pid AND r.encounter = fe.encounter)",
            'n',
            [$days]
        ));
        // A waiting flag whose lines changed is only moved to held_changed by
        // the next auto-bill run; count it as changed now so the dashboard
        // agrees with the Ready-to-bill panel.
        $changed = count(self::changedWaitingRows());
        if ($changed > 0) {
            $states[ReadyToBillState::WAITING] = max(0, ($states[ReadyToBillState::WAITING] ?? 0) - $changed);
            $states[ReadyToBillState::HELD_CHANGED] = ($states[ReadyToBillState::HELD_CHANGED] ?? 0) + $changed;
        }
        return [
            'enabled' => TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_ENABLE_AUTO_BILL)),
            'userSet' => AutomationUser::resolve() !== null,
            'autoSendOff' => !TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_AUTO_SEND_CLAIM_FILES)),
            'states' => $states,
            'sentByLevel' => [
                1 => TypeCoerce::asInt($sent === false ? 0 : ($sent['l1'] ?? 0)),
                2 => TypeCoerce::asInt($sent === false ? 0 : ($sent['l2'] ?? 0)),
                3 => TypeCoerce::asInt($sent === false ? 0 : ($sent['l3'] ?? 0)),
            ],
            'notFlagged' => $notFlagged,
        ];
    }

    /** The dashboard's Sent row, and the Sent list's default range, cover this many days. */
    public const SENT_WINDOW_DAYS = 30;

    /** Sent rows shown per list page. */
    public const SENT_LIST_LIMIT = 500;

    /**
     * A flag's latest send across payer levels. GREATEST() is NULL if any
     * argument is NULL, so unsent levels are floored first.
     */
    private const LATEST_SENT_SQL = "GREATEST(COALESCE(r.sent_level_1_at, '1000-01-01'), "
        . "COALESCE(r.sent_level_2_at, '1000-01-01'), COALESCE(r.sent_level_3_at, '1000-01-01'))";

    /**
     * The Sent list's date range from the request: Y-m-d dates, defaulting to
     * the last SENT_WINDOW_DAYS days ending today; reversed dates are swapped.
     *
     * @return array{from: string, to: string}
     */
    public static function sentDateRange(string $from, string $to, string $today): array
    {
        $valid = static fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1
            && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        $todayTs = strtotime($today) ?: time();
        $to = $valid($to) ? $to : date('Y-m-d', $todayTs);
        $from = $valid($from) ? $from : date('Y-m-d', strtotime('-' . self::SENT_WINDOW_DAYS . ' days', $todayTs) ?: $todayTs);
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        return ['from' => $from, 'to' => $to];
    }

    /**
     * Sent flags whose latest send falls in the range (inclusive), newest
     * first, plus the total in range so the page can say when it is capped.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function sentInRange(string $from, string $to): array
    {
        $where = "FROM mod_claimrev_ready_to_bill r JOIN patient_data p ON p.pid = r.pid "
            . "WHERE r.state = ? AND " . self::LATEST_SENT_SQL . " BETWEEN ? AND ?";
        $binds = [ReadyToBillState::SENT, $from . ' 00:00:00', $to . ' 23:59:59'];
        $rows = QueryUtils::fetchRecords(
            "SELECT r.*, CONCAT(p.lname, ', ', p.fname) AS patient, " . self::LATEST_SENT_SQL . " AS latest_sent_at "
            . $where . " ORDER BY latest_sent_at DESC LIMIT " . self::SENT_LIST_LIMIT,
            $binds
        );
        $total = TypeCoerce::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n " . $where, 'n', $binds));
        return ['rows' => $rows, 'total' => $total];
    }

    /** Waiting flags checked per page load; there are normally only a handful. */
    private const CHANGED_CHECK_LIMIT = 200;

    /**
     * Waiting flags whose billing lines no longer match the fingerprint taken
     * when they were marked. The next auto-bill run holds these; the dashboard
     * and the list page show them as changed now. Read-only.
     *
     * @param (callable(int, int): string)|null $fingerprint defaults to BillingFingerprint::forEncounter
     * @return list<array<string, mixed>> the flag rows
     */
    public static function changedWaitingRows(?callable $fingerprint = null): array
    {
        $fingerprint ??= BillingFingerprint::forEncounter(...);
        $rows = QueryUtils::fetchRecords(
            'SELECT * FROM mod_claimrev_ready_to_bill WHERE state = ? ORDER BY marked_at LIMIT ' . self::CHANGED_CHECK_LIMIT,
            [ReadyToBillState::WAITING]
        );
        $changed = [];
        foreach ($rows as $row) {
            $current = $fingerprint(TypeCoerce::asInt($row['pid'] ?? 0), TypeCoerce::asInt($row['encounter'] ?? 0));
            if ($current !== TypeCoerce::asString($row['fingerprint'] ?? '')) {
                $changed[] = $row;
            }
        }
        return $changed;
    }

    /**
     * @return array{enabled: bool, userSet: bool, postedToday: int, postedWeek: int, held: array<string, int>,
     *               deniedHeld: int, cursor: string, workbenchUrl: string}
     */
    public static function autoPost(GlobalConfig $config): array
    {
        $globals = OEGlobalsBag::getInstance();
        $user = AutomationUser::resolve();
        $posted = ['today' => 0, 'week' => 0];
        if ($user !== null) {
            // Core's SLEOB::arPostSession stores the reference as 'ePay - '
            // . $check_number, and PaymentAdvicePostingService passes its
            // REFERENCE_PREFIX . paymentAdviceId as the check number -- so
            // the prefix can be anywhere in the stored value, never at the
            // start. Same lookup shape as PaymentAdvicePostingService::isAlreadyPosted().
            $row = QueryUtils::querySingleRow(
                "SELECT COALESCE(SUM(created_time >= CURDATE()), 0) AS today, COUNT(*) AS week FROM ar_session "
                . "WHERE reference LIKE ? AND user_id = ? AND created_time >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)",
                ['%' . PaymentAdvicePostingService::REFERENCE_PREFIX . '%', $user['id']]
            );
            $posted = [
                'today' => TypeCoerce::asInt($row === false ? 0 : ($row['today'] ?? 0)),
                'week' => TypeCoerce::asInt($row === false ? 0 : ($row['week'] ?? 0)),
            ];
        }
        $held = [];
        foreach (QueryUtils::fetchRecords('SELECT reason, COUNT(*) AS n FROM mod_claimrev_era_exceptions GROUP BY reason') as $r) {
            $held[TypeCoerce::asString($r['reason'] ?? '')] = TypeCoerce::asInt($r['n'] ?? 0);
        }
        $deniedHeld = TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM mod_claimrev_era_exceptions WHERE era_classification IN ('Denied', 'PartiallyDenied')",
            'n'
        ));
        return [
            'enabled' => TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_ENABLE_AUTO_POST)),
            'userSet' => $user !== null,
            'postedToday' => $posted['today'],
            'postedWeek' => $posted['week'],
            'held' => $held,
            'deniedHeld' => $deniedHeld,
            'cursor' => AutomationState::get(AutomationState::AUTO_POST_CURSOR) ?? '',
            'workbenchUrl' => $config->getPortalUrl() . '/denialworkbench',
        ];
    }

    /**
     * Human labels for `mod_claimrev_ready_to_bill.state`, shared by the
     * dashboard's auto-bill breakdown (public/index.php) and the automation
     * list page heading (public/automation.php). Excludes 'sent': both pages
     * show sent rows split by payer level rather than as one state row.
     *
     * @return array<string, string>
     */
    public static function stateLabels(): array
    {
        return [
            ReadyToBillState::WAITING => xl('Waiting'),
            ReadyToBillState::HELD_CHANGED => xl('Changed since Ready'),
            ReadyToBillState::SKIPPED => xl('Skipped'),
            ReadyToBillState::ERROR => xl('Error'),
            ReadyToBillState::GENERATING => xl('Interrupted'),
            ReadyToBillState::FORWARDED => xl('Forwarded (crossover)'),
            ReadyToBillState::REJECTED => xl('Rejected'),
        ];
    }

    /**
     * Human label for a `mod_claimrev_era_exceptions.reason` code, for the
     * dashboard's held-ERA breakdown. Falls back to the raw code for anything
     * not in AutoPostClassifier's known set (keeps this list from going stale
     * silently if a new reason is ever added there).
     */
    public static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'unclassified' => xl('Not yet classified by ClaimRev'),
            'reversal' => xl('Payment reversal'),
            'pended' => xl('Pended by the payer'),
            'unsupported_status' => xl('Unsupported claim status'),
            'secondary_before_primary' => xl('Secondary received before primary'),
            'tertiary_before_secondary' => xl('Tertiary received before secondary'),
            'requires_approval' => xl('Requires approval'),
            'unmatched' => xl('Could not match to a claim'),
            'classification_not_auto' => xl('Classification not eligible for auto-post'),
            'post_error' => xl('Posting error'),
            default => $reason,
        };
    }
}
