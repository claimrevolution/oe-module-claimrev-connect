<?php

/**
 * Lists behind the dashboard's Auto-billing and ERA auto-post cards.
 *   ?view=bill&state=<state>   Ready-to-bill rows in one state
 *   ?view=notflagged           coded, unbilled, unflagged encounters
 *   ?view=era&reason=<reason>  held ERAs for one reason
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once "../../../../globals.php";

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\ClaimRevConnector\AutomationDashboardService;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;

$tab = "home";

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill: ClaimRev Connect - Automation", xl("ClaimRev Connect - Automation"));
}

$view = ModuleInput::getString('view', 'bill');
$state = ModuleInput::getString('state', 'waiting');
$reason = ModuleInput::getString('reason');
$rows = [];
$heading = '';
$sentRange = null;
$sentTotal = 0;
// A render fault here (e.g. a table missing before the SQL upgrade has run)
// must show an explanatory banner, not a fatal — same fault-boundary
// rationale as the dashboard cards in public/index.php.
$dataUnavailable = false;
try {
    if ($view === 'era') {
        $heading = AutomationDashboardService::reasonLabel($reason);
        $rows = QueryUtils::fetchRecords(
            'SELECT * FROM mod_claimrev_era_exceptions WHERE reason = ? ORDER BY first_seen_at',
            [$reason]
        );
    } elseif ($view === 'notflagged') {
        $heading = xl('Not flagged (last 12 months)');
        $days = max(1, TypeCoerce::asInt(OEGlobalsBag::getInstance()->get(GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS) ?? 3, 3));
        // Same shape as AutomationDashboardService::autoBill()'s notFlagged
        // count: driven from form_encounter with a 365-day floor so this
        // can't scan every encounter ever billed on a long-lived site.
        // Billable-line definition matches BillingFingerprint::loadRows().
        $rows = QueryUtils::fetchRecords(
            "SELECT fe.pid, fe.encounter, fe.date, CONCAT(p.lname, ', ', p.fname) AS patient FROM form_encounter fe "
            . "JOIN patient_data p ON p.pid = fe.pid "
            . "WHERE fe.date >= DATE_SUB(NOW(), INTERVAL 365 DAY) AND fe.date < DATE_SUB(NOW(), INTERVAL ? DAY) "
            . "AND EXISTS (SELECT 1 FROM billing b INNER JOIN code_types ct ON ct.ct_key = b.code_type "
            . "WHERE b.pid = fe.pid AND b.encounter = fe.encounter AND b.activity = 1 AND b.billed = 0 "
            . "AND ct.ct_claim = 1 AND ct.ct_active = 1) "
            . "AND NOT EXISTS (SELECT 1 FROM mod_claimrev_ready_to_bill r WHERE r.pid = fe.pid AND r.encounter = fe.encounter) "
            . "ORDER BY fe.date LIMIT 500",
            [$days]
        );
    } elseif ($state === ReadyToBillState::SENT) {
        $sentRange = AutomationDashboardService::sentDateRange(
            ModuleInput::getString('from'),
            ModuleInput::getString('to'),
            date('Y-m-d')
        );
        $heading = xl('Sent');
        $sent = AutomationDashboardService::sentInRange($sentRange['from'], $sentRange['to']);
        $rows = $sent['rows'];
        $sentTotal = $sent['total'];
    } else {
        $heading = AutomationDashboardService::stateLabels()[$state] ?? $state;
        // Waiting flags whose lines changed are listed under Changed since
        // Ready, matching the dashboard count and the Ready-to-bill panel.
        $listStates = $state === ReadyToBillState::HELD_CHANGED
            ? [ReadyToBillState::HELD_CHANGED, ReadyToBillState::WAITING]
            : [$state];
        $rows = QueryUtils::fetchRecords(
            "SELECT r.*, CONCAT(p.lname, ', ', p.fname) AS patient FROM mod_claimrev_ready_to_bill r "
            . "JOIN patient_data p ON p.pid = r.pid WHERE r.state IN (" . implode(', ', array_fill(0, count($listStates), '?'))
            . ") ORDER BY r.updated_at DESC LIMIT 500",
            $listStates
        );
        if ($state === ReadyToBillState::WAITING || $state === ReadyToBillState::HELD_CHANGED) {
            $changedKeys = [];
            foreach (AutomationDashboardService::changedWaitingRows() as $changedRow) {
                $changedKeys[TypeCoerce::asInt($changedRow['pid'] ?? 0) . '-' . TypeCoerce::asInt($changedRow['encounter'] ?? 0)] = true;
            }
            $rows = array_values(array_filter($rows, static function (array $r) use ($state, $changedKeys): bool {
                if (TypeCoerce::asString($r['state'] ?? '') !== ReadyToBillState::WAITING) {
                    return true;
                }
                $isChanged = isset($changedKeys[TypeCoerce::asInt($r['pid'] ?? 0) . '-' . TypeCoerce::asInt($r['encounter'] ?? 0)]);
                return $state === ReadyToBillState::HELD_CHANGED ? $isChanged : !$isChanged;
            }));
        }
    }
} catch (\Throwable $e) {
    error_log('oe-module-claimrev-connect: automation list unavailable: ' . $e->getMessage());
    $dataUnavailable = true;
    $rows = [];
}
$csrf = CsrfHelper::collectCsrfToken('automation');
?>
<html>
    <head>
        <title><?php echo xlt("ClaimRev Connect - Automation"); ?></title>
        <?php Header::setupHeader(); ?>
    </head>
    <body class="body_top">
        <div class="container-fluid">
            <?php require '../templates/navbar.php'; ?>
            <p class="mt-3"><a href="index.php">&larr; <?php echo xlt("Dashboard"); ?></a></p>
            <h5><?php echo text($heading); ?></h5>
            <?php if ($sentRange !== null) { ?>
                <form method="get" action="automation.php" class="form-inline mb-2">
                    <input type="hidden" name="view" value="bill">
                    <input type="hidden" name="state" value="sent">
                    <label class="mr-1" for="sent-from"><?php echo xlt("From"); ?></label>
                    <input type="date" class="form-control form-control-sm mr-2" id="sent-from" name="from" value="<?php echo attr($sentRange['from']); ?>">
                    <label class="mr-1" for="sent-to"><?php echo xlt("To"); ?></label>
                    <input type="date" class="form-control form-control-sm mr-2" id="sent-to" name="to" value="<?php echo attr($sentRange['to']); ?>">
                    <button type="submit" class="btn btn-sm btn-secondary"><?php echo xlt("Show"); ?></button>
                </form>
                <?php if (!$dataUnavailable) { ?>
                    <p class="small text-muted mb-2">
                        <?php echo text(sprintf(xl('%d sent between %s and %s, by latest send date.'), $sentTotal, $sentRange['from'], $sentRange['to'])); ?>
                        <?php if ($sentTotal > count($rows)) { ?>
                            <?php echo text(sprintf(xl('Showing the most recent %d — narrow the dates to see the rest.'), count($rows))); ?>
                        <?php } ?>
                    </p>
                <?php } ?>
            <?php } ?>
            <?php if ($dataUnavailable) { ?>
                <div class="alert alert-warning">
                    <?php if ($view === 'era') { ?>
                        <?php echo xlt("ERA auto-post data unavailable — if you just upgraded, run the module's SQL upgrade (Modules → Manage)."); ?>
                    <?php } else { ?>
                        <?php echo xlt("Auto-billing data unavailable — if you just upgraded, run the module's SQL upgrade (Modules → Manage)."); ?>
                    <?php } ?>
                </div>
            <?php } else { ?>
            <table class="table table-sm table-striped small">
                <?php if ($view === 'era') { ?>
                    <thead><tr><th><?php echo xlt("ERA"); ?></th><th><?php echo xlt("Patient / encounter"); ?></th><th><?php echo xlt("Classification"); ?></th><th><?php echo xlt("Amount"); ?></th><th><?php echo xlt("Detail"); ?></th><th><?php echo xlt("First seen"); ?></th><th></th></tr></thead>
                    <?php foreach ($rows as $r) { ?>
                        <tr>
                            <td><?php echo text(TypeCoerce::asString($r['payment_advice_id'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['pid'] ?? '') . '-' . TypeCoerce::asString($r['encounter'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['era_classification'] ?? '')); ?></td>
                            <td><?php echo text(number_format(TypeCoerce::asFloat($r['amount'] ?? 0), 2)); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['detail'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['first_seen_at'] ?? '')); ?></td>
                            <td><button class="btn btn-sm btn-secondary claimrev-act" data-action="dismiss_era" data-payment-advice-id="<?php echo attr(TypeCoerce::asString($r['payment_advice_id'] ?? '')); ?>"><?php echo xlt("Dismiss"); ?></button></td>
                        </tr>
                    <?php } ?>
                <?php } elseif ($view === 'notflagged') { ?>
                    <thead><tr><th><?php echo xlt("Patient"); ?></th><th><?php echo xlt("Encounter"); ?></th><th><?php echo xlt("Date"); ?></th></tr></thead>
                    <?php foreach ($rows as $r) { ?>
                        <tr>
                            <td><?php echo text(TypeCoerce::asString($r['patient'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['encounter'] ?? '')); ?></td>
                            <td><?php echo text(substr(TypeCoerce::asString($r['date'] ?? ''), 0, 10)); ?></td>
                        </tr>
                    <?php } ?>
                <?php } else { ?>
                    <thead><tr><th><?php echo xlt("Patient"); ?></th><th><?php echo xlt("Encounter"); ?></th><th><?php echo xlt("Reason"); ?></th><th><?php echo xlt("Attempts"); ?></th><th><?php echo xlt("Last file"); ?></th><th><?php echo $sentRange !== null ? xlt("Last sent") : xlt("Updated"); ?></th><th></th></tr></thead>
                    <?php foreach ($rows as $r) {
                        $rowState = TypeCoerce::asString($r['state'] ?? '');
                        // Clearing a generating row would race the batch run reading
                        // it right now (ReadyToBillRepository::clear refuses it
                        // anyway); clearing a sent row deletes its sent-level history.
                        $canClear = !in_array($rowState, [ReadyToBillState::GENERATING, ReadyToBillState::SENT], true);
                        ?>
                        <tr>
                            <td><?php echo text(TypeCoerce::asString($r['patient'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['encounter'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['state_reason'] ?? '')); ?></td>
                            <td><?php echo text((string) TypeCoerce::asInt($r['attempts'] ?? 0)); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['last_x12_filename'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($sentRange !== null ? ($r['latest_sent_at'] ?? '') : ($r['updated_at'] ?? ''))); ?></td>
                            <td>
                                <?php if ($canClear) { ?>
                                    <button class="btn btn-sm btn-secondary claimrev-act" data-action="clear_flag" data-pid="<?php echo attr(TypeCoerce::asString($r['pid'] ?? '')); ?>" data-encounter="<?php echo attr(TypeCoerce::asString($r['encounter'] ?? '')); ?>"><?php echo xlt("Clear flag"); ?></button>
                                <?php } ?>
                            </td>
                        </tr>
                    <?php } ?>
                <?php } ?>
            </table>
            <?php } ?>
        </div>
        <script>
            document.querySelectorAll('.claimrev-act').forEach(function (b) {
                b.addEventListener('click', function () {
                    b.disabled = true;
                    var body = new URLSearchParams({ action: b.dataset.action, csrf_token: <?php echo js_escape($csrf); ?> });
                    if (b.dataset.pid) { body.set('pid', b.dataset.pid); body.set('encounter', b.dataset.encounter); }
                    if (b.dataset.paymentAdviceId) { body.set('paymentAdviceId', b.dataset.paymentAdviceId); }
                    fetch('automation_action.php', { method: 'POST', credentials: 'same-origin', body: body })
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (res.success) {
                                b.closest('tr').remove();
                            } else {
                                b.disabled = false;
                                alert(res.message);
                            }
                        })
                        .catch(function () {
                            b.disabled = false;
                            alert(<?php echo xlj('Action failed'); ?>);
                        });
                });
            });
        </script>
    </body>
</html>
