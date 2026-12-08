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
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;

$tab = "home";

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill: ClaimRev Connect - Automation", xl("ClaimRev Connect - Automation"));
}

$view = ModuleInput::getString('view', 'bill');
$rows = [];
if ($view === 'era') {
    $rows = QueryUtils::fetchRecords(
        'SELECT * FROM mod_claimrev_era_exceptions WHERE reason = ? ORDER BY first_seen_at',
        [ModuleInput::getString('reason')]
    );
} elseif ($view === 'notflagged') {
    $days = max(1, TypeCoerce::asInt(OEGlobalsBag::getInstance()->get(GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS) ?? 3, 3));
    // Billable-line definition matches BillingFingerprint::loadRows(): the
    // code_types join, not a hard-coded exclusion list.
    $rows = QueryUtils::fetchRecords(
        "SELECT b.pid, b.encounter, MIN(fe.date) AS date, CONCAT(p.lname, ', ', p.fname) AS patient FROM billing b "
        . "INNER JOIN code_types ct ON ct.ct_key = b.code_type AND ct.ct_claim = 1 AND ct.ct_active = 1 "
        . "JOIN form_encounter fe ON fe.pid = b.pid AND fe.encounter = b.encounter "
        . "JOIN patient_data p ON p.pid = b.pid "
        . "LEFT JOIN mod_claimrev_ready_to_bill r ON r.pid = b.pid AND r.encounter = b.encounter "
        . "WHERE b.activity = 1 AND b.billed = 0 AND r.id IS NULL "
        . "AND fe.date < DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY b.pid, b.encounter ORDER BY date LIMIT 500",
        [$days]
    );
} else {
    $rows = QueryUtils::fetchRecords(
        "SELECT r.*, CONCAT(p.lname, ', ', p.fname) AS patient FROM mod_claimrev_ready_to_bill r "
        . "JOIN patient_data p ON p.pid = r.pid WHERE r.state = ? ORDER BY r.updated_at DESC LIMIT 500",
        [ModuleInput::getString('state', 'waiting')]
    );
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
                    <thead><tr><th><?php echo xlt("Patient"); ?></th><th><?php echo xlt("Encounter"); ?></th><th><?php echo xlt("Reason"); ?></th><th><?php echo xlt("Last file"); ?></th><th><?php echo xlt("Updated"); ?></th><th></th></tr></thead>
                    <?php foreach ($rows as $r) { ?>
                        <tr>
                            <td><?php echo text(TypeCoerce::asString($r['patient'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['encounter'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['state_reason'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['last_x12_filename'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['updated_at'] ?? '')); ?></td>
                            <td><button class="btn btn-sm btn-secondary claimrev-act" data-action="clear_flag" data-pid="<?php echo attr(TypeCoerce::asString($r['pid'] ?? '')); ?>" data-encounter="<?php echo attr(TypeCoerce::asString($r['encounter'] ?? '')); ?>"><?php echo xlt("Clear flag"); ?></button></td>
                        </tr>
                    <?php } ?>
                <?php } ?>
            </table>
        </div>
        <script>
            document.querySelectorAll('.claimrev-act').forEach(function (b) {
                b.addEventListener('click', function () {
                    var body = new URLSearchParams({ action: b.dataset.action, csrf_token: <?php echo js_escape($csrf); ?> });
                    if (b.dataset.pid) { body.set('pid', b.dataset.pid); body.set('encounter', b.dataset.encounter); }
                    if (b.dataset.paymentAdviceId) { body.set('paymentAdviceId', b.dataset.paymentAdviceId); }
                    fetch('automation_action.php', { method: 'POST', credentials: 'same-origin', body: body })
                        .then(function (r) { return r.json(); })
                        .then(function (res) { if (res.success) { b.closest('tr').remove(); } else { alert(res.message); } });
                });
            });
        </script>
    </body>
</html>
