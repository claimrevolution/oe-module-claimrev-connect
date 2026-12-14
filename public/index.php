<?php

/**
 * ClaimRev Connect - RCM Dashboard.
 *
 * Displays key performance indicators for the revenue cycle:
 * claim pipeline, AR metrics, denial rates, collections, and patient balance.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once "../../../../globals.php";

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\ClaimRevConnector\AutomationDashboardService;
use OpenEMR\Modules\ClaimRevConnector\BackgroundRunStatus;
use OpenEMR\Modules\ClaimRevConnector\Bootstrap;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\DashboardService;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\ModuleVersionCheckService;
use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;

$tab = "home";

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill: ClaimRev Connect - Home", xl("ClaimRev Connect - Home"));
}

// Read the cached version-check result for the dashboard banner. This
// never makes a network call; the actual check fires from claim send /
// eligibility paths on the 24h throttle.
$versionCheck = ModuleVersionCheckService::getLastResult();
$installedVersion = Bootstrap::MODULE_VERSION;

$kpis = DashboardService::getKpis();
$claims = $kpis['claims'];
$ar = $kpis['ar'];
$denials = $kpis['denials'];
$collections = $kpis['collections'];
$patientAr = $kpis['patientAr'];

/** @var array<string, mixed> $claimrevGlobals */
$claimrevGlobals = $GLOBALS;
$oeGlobals = OEGlobalsBag::getInstance();
$autoBillEnabled = TypeCoerce::asBool($oeGlobals->get(GlobalConfig::CONFIG_ENABLE_AUTO_BILL));
$autoPostEnabled = TypeCoerce::asBool($oeGlobals->get(GlobalConfig::CONFIG_ENABLE_AUTO_POST));
// A card's query must never be able to blank the rest of the dashboard — a
// table missing before the SQL upgrade has run is enough to throw. Compute
// each card independently and degrade to its own warning banner on failure
// (same fault-boundary rationale as the 2.1.5 calendar / 2.1.7 Portal fixes).
$autoBill = null;
if ($autoBillEnabled) {
    try {
        $autoBill = AutomationDashboardService::autoBill();
    } catch (\Throwable $e) {
        error_log('oe-module-claimrev-connect: auto-bill dashboard card unavailable: ' . $e->getMessage());
        $autoBill = null;
    }
}
$autoPost = null;
if ($autoPostEnabled) {
    try {
        $autoPost = AutomationDashboardService::autoPost(new GlobalConfig($claimrevGlobals));
    } catch (\Throwable $e) {
        error_log('oe-module-claimrev-connect: ERA auto-post dashboard card unavailable: ' . $e->getMessage());
        $autoPost = null;
    }
}

// Claims stop when nothing runs the background services (no cron, nobody
// logged in). Fault-bounded like the cards above.
$sendStalledBanner = null;
try {
    $sendStalledBanner = BackgroundRunStatus::stalledBanner(BackgroundRunStatus::sendLastRun());
} catch (\Throwable $e) {
    error_log('oe-module-claimrev-connect: background services banner unavailable: ' . $e->getMessage());
}

$contactInfo = ClaimRevApi::getSupportInfo();
$contactArr = is_array($contactInfo) ? $contactInfo : [];
$phone = is_string($contactArr['phone'] ?? null) ? $contactArr['phone'] : '918-842-9564';
$supportEmail = is_string($contactArr['supportEmail'] ?? null) ? $contactArr['supportEmail'] : 'support@claimrev.com';
?>
<html>
    <head>
        <title><?php echo xlt("ClaimRev Connect - Dashboard"); ?></title>
        <?php Header::setupHeader(); ?>
        <style>
            .kpi-card { min-height: 110px; }
            .kpi-card .card-body { padding: 12px 16px; }
            .kpi-value { font-size: 1.8em; font-weight: 700; line-height: 1.1; }
            .kpi-label { font-size: 0.8em; color: #666; margin-top: 4px; }
            .kpi-sub { font-size: 0.75em; color: #999; }
            .section-title { font-size: 0.9em; font-weight: 600; color: #555; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 8px; margin-top: 16px; }
            .top-reasons td, .top-reasons th { font-size: 0.85em; padding: 4px 8px; }
            .trend-bar { height: 6px; border-radius: 3px; display: inline-block; vertical-align: middle; }
        </style>
    </head>
    <body class="body_top">
        <div class="container-fluid">
            <?php require '../templates/navbar.php'; ?>

            <?php if ($versionCheck === null) { ?>
                <div class="alert alert-light border mt-3 py-2 small">
                    <i class="fa fa-info-circle text-muted"></i>
                    <?php echo xlt("Version"); ?>: <?php echo text($installedVersion); ?>.
                    <?php echo xlt("Update status not yet checked — runs automatically with the next claim send or eligibility check."); ?>
                </div>
            <?php } elseif ($versionCheck->disabled) { ?>
                <div class="alert alert-danger mt-3">
                    <strong><i class="fa fa-ban"></i> <?php echo xlt("Module disabled by ClaimRev"); ?></strong>
                    <div class="small mt-1">
                        <?php echo xlt("Installed version"); ?>: <?php echo text($installedVersion); ?> &middot;
                        <?php echo xlt("Latest version"); ?>: <?php echo text($versionCheck->currentVersion); ?>
                    </div>
                    <?php if ($versionCheck->disableReason !== '') { ?>
                        <div class="mt-1"><?php echo text($versionCheck->disableReason); ?></div>
                    <?php } ?>
                    <?php if ($versionCheck->downloadUrl !== '') { ?>
                        <div class="mt-1"><a href="<?php echo attr($versionCheck->downloadUrl); ?>" target="_blank"><?php echo xlt("Download the latest version"); ?></a></div>
                    <?php } ?>
                </div>
            <?php } elseif (!$versionCheck->isCurrent) { ?>
                <?php
                $alertClass = match ($versionCheck->severity) {
                    'critical' => 'alert-danger',
                    'warning' => 'alert-warning',
                    default => 'alert-info',
                };
                ?>
                <div class="alert <?php echo attr($alertClass); ?> mt-3 py-2">
                    <i class="fa fa-info-circle"></i>
                    <?php echo xlt("A newer version of ClaimRev Connect is available"); ?>:
                    <strong><?php echo text($installedVersion); ?> &rarr; <?php echo text($versionCheck->currentVersion); ?></strong>
                    <?php if ($versionCheck->message !== '') { ?>
                        &mdash; <?php echo text($versionCheck->message); ?>
                    <?php } ?>
                    <?php if ($versionCheck->downloadUrl !== '') { ?>
                        &middot; <a href="<?php echo attr($versionCheck->downloadUrl); ?>" target="_blank"><?php echo xlt("Download"); ?></a>
                    <?php } ?>
                </div>
            <?php } else { ?>
                <div class="alert alert-success mt-3 py-2 small">
                    <i class="fa fa-check-circle"></i>
                    <?php echo xlt("Version"); ?>: <?php echo text($installedVersion); ?>
                    &mdash; <?php echo xlt("up to date"); ?>
                </div>
            <?php } ?>

            <?php if ($sendStalledBanner !== null) { ?>
                <div class="alert alert-warning mt-3 py-2">
                    <i class="fa fa-exclamation-triangle"></i>
                    <?php echo text($sendStalledBanner); ?>
                    <a href="setup.php#claimrev-checklist" class="ml-1"><?php echo xlt("See the Setup checklist for the cron job or the run URL"); ?></a>
                </div>
            <?php } ?>

            <?php if ($versionCheck !== null && $versionCheck->disabled) { ?>
                <!-- Disabled — KPIs hidden until module is re-enabled. -->
            <?php } else { ?>
            <!-- Claim Pipeline -->
            <div class="section-title mt-3"><?php echo xlt("Claim Pipeline"); ?></div>
            <div class="row">
                <div class="col-md-3">
                    <div class="card kpi-card">
                        <div class="card-body">
                            <div class="kpi-value text-primary"><?php echo text((string) $claims['inFlight']); ?></div>
                            <div class="kpi-label"><?php echo xlt("Claims In Flight"); ?></div>
                            <div class="kpi-sub"><?php echo xlt("Billed, awaiting response"); ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card kpi-card">
                        <div class="card-body">
                            <div class="kpi-value text-warning"><?php echo text((string) $claims['pendingEras']); ?></div>
                            <div class="kpi-label"><?php echo xlt("Pending ERAs"); ?></div>
                            <div class="kpi-sub"><?php echo xlt("ERA received, not posted"); ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card kpi-card">
                        <div class="card-body">
                            <div class="kpi-value text-danger"><?php echo text((string) $claims['rejected']); ?></div>
                            <div class="kpi-label"><?php echo xlt("Rejected / Denied"); ?></div>
                            <div class="kpi-sub"><?php echo xlt("Last 90 days"); ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card kpi-card">
                        <div class="card-body">
                            <div class="kpi-value <?php echo $claims['cleanClaimRate'] >= 95 ? 'text-success' : ($claims['cleanClaimRate'] >= 90 ? 'text-warning' : 'text-danger'); ?>">
                                <?php echo text((string) $claims['cleanClaimRate']); ?>%
                            </div>
                            <div class="kpi-label"><?php echo xlt("Clean Claim Rate"); ?></div>
                            <div class="kpi-sub"><?php echo xlt("90-day first-pass acceptance"); ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($autoBillEnabled || $autoPostEnabled) { ?>
            <!-- Automation -->
            <div class="section-title"><?php echo xlt("Automation"); ?></div>
            <div class="row">
                <?php if ($autoBillEnabled) { ?>
                <div class="col-md-6">
                    <div class="card mb-3">
                        <div class="card-body">
                            <h6 class="card-title"><?php echo xlt("Auto-billing"); ?></h6>
                            <?php if ($autoBill === null) { ?>
                                <div class="alert alert-warning py-1 small"><?php echo xlt("Auto-billing data unavailable — if you just upgraded, run the module's SQL upgrade (Modules → Manage)."); ?></div>
                            <?php } else { ?>
                            <?php if (!$autoBill['userSet']) { ?>
                                <div class="alert alert-danger py-1 small"><?php echo xlt("Automation user not set — auto-billing is not running"); ?></div>
                            <?php } ?>
                            <?php if ($autoBill['autoSendOff']) { ?>
                                <div class="alert alert-warning py-1 small"><?php echo xlt("Auto Send Claim Files is off — generated claims wait in the queue"); ?></div>
                            <?php } ?>
                            <table class="table table-sm mb-0 small">
                                <?php foreach (AutomationDashboardService::stateLabels() as $state => $label) { ?>
                                    <tr>
                                        <td><a href="automation.php?view=bill&amp;state=<?php echo attr_url($state); ?>"><?php echo text($label); ?></a></td>
                                        <td class="text-right"><?php echo text((string) ($autoBill['states'][$state] ?? 0)); ?></td>
                                    </tr>
                                <?php } ?>
                                <tr>
                                    <td><a href="automation.php?view=bill&amp;state=sent"><?php echo xlt("Sent, last 30 days (primary / secondary / tertiary)"); ?></a></td>
                                    <td class="text-right"><?php echo text($autoBill['sentByLevel'][1] . ' / ' . $autoBill['sentByLevel'][2] . ' / ' . $autoBill['sentByLevel'][3]); ?></td>
                                </tr>
                                <tr>
                                    <td><a href="automation.php?view=notflagged"><?php echo xlt("Not flagged (last 12 months)"); ?></a></td>
                                    <td class="text-right"><?php echo text((string) $autoBill['notFlagged']); ?></td>
                                </tr>
                            </table>
                            <div class="mt-2 d-flex align-items-center">
                                <button type="button" class="btn btn-sm btn-primary" id="claimrev-send-now"
                                        title="<?php echo xla("Bill encounters marked Ready and send claim files to ClaimRev now, instead of waiting for the background service"); ?>">
                                    <i class="fa fa-paper-plane"></i> <?php echo xlt("Send now"); ?>
                                </button>
                                <span class="small text-muted ml-2" id="claimrev-send-now-status"></span>
                            </div>
                            <?php } ?>
                        </div>
                    </div>
                </div>
                <?php } ?>
                <?php if ($autoPostEnabled) { ?>
                <div class="col-md-6">
                    <div class="card mb-3">
                        <div class="card-body">
                            <h6 class="card-title"><?php echo xlt("ERA auto-post"); ?></h6>
                            <?php if ($autoPost === null) { ?>
                                <div class="alert alert-warning py-1 small"><?php echo xlt("ERA auto-post data unavailable — if you just upgraded, run the module's SQL upgrade (Modules → Manage)."); ?></div>
                            <?php } else { ?>
                            <?php if (!$autoPost['userSet']) { ?>
                                <div class="alert alert-danger py-1 small"><?php echo xlt("Automation user not set — ERA auto-post is not running"); ?></div>
                            <?php } ?>
                            <table class="table table-sm mb-0 small">
                                <tr><td><?php echo xlt("Posted today / last 7 days"); ?></td>
                                    <td class="text-right"><?php echo text($autoPost['postedToday'] . ' / ' . $autoPost['postedWeek']); ?></td></tr>
                                <?php foreach ($autoPost['held'] as $reason => $count) { ?>
                                    <tr>
                                        <td><a href="automation.php?view=era&amp;reason=<?php echo attr_url($reason); ?>"><?php echo xlt("Held"); ?>: <?php echo text(AutomationDashboardService::reasonLabel($reason)); ?></a></td>
                                        <td class="text-right"><?php echo text((string) $count); ?></td>
                                    </tr>
                                <?php } ?>
                                <tr>
                                    <td><a href="<?php echo attr($autoPost['workbenchUrl']); ?>" target="_blank" rel="noopener"><?php echo xlt("Denials to work"); ?></a></td>
                                    <td class="text-right"><?php echo text((string) $autoPost['deniedHeld']); ?></td>
                                </tr>
                                <tr><td><?php echo xlt("Reading ERAs received on"); ?></td>
                                    <td class="text-right"><?php echo text($autoPost['cursor']); ?></td></tr>
                            </table>
                            <?php } ?>
                        </div>
                    </div>
                </div>
                <?php } ?>
            </div>
            <?php } ?>

            <!-- AR & Collections -->
            <div class="section-title"><?php echo xlt("Accounts Receivable"); ?></div>
            <div class="row">
                <div class="col-md-3">
                    <div class="card kpi-card">
                        <div class="card-body">
                            <div class="kpi-value">$<?php echo text(number_format($ar['totalAr'], 0)); ?></div>
                            <div class="kpi-label"><?php echo xlt("Total AR"); ?></div>
                            <div class="kpi-sub">$<?php echo text(number_format($ar['over90'], 0)); ?> <?php echo xlt("over 90 days"); ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card kpi-card">
                        <div class="card-body">
                            <div class="kpi-value <?php echo $ar['avgDaysInAr'] <= 35 ? 'text-success' : ($ar['avgDaysInAr'] <= 50 ? 'text-warning' : 'text-danger'); ?>">
                                <?php echo text((string) $ar['avgDaysInAr']); ?>
                            </div>
                            <div class="kpi-label"><?php echo xlt("Avg Days in AR"); ?></div>
                            <div class="kpi-sub"><?php echo xlt("Target: under 35"); ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card kpi-card">
                        <div class="card-body">
                            <div class="kpi-value text-success">$<?php echo text(number_format($collections['thisMonth'], 0)); ?></div>
                            <div class="kpi-label"><?php echo xlt("Collections This Month"); ?></div>
                            <div class="kpi-sub"><?php echo xlt("Last month"); ?>: $<?php echo text(number_format($collections['lastMonth'], 0)); ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card kpi-card">
                        <div class="card-body">
                            <div class="kpi-value">$<?php echo text(number_format($collections['thisQuarter'], 0)); ?></div>
                            <div class="kpi-label"><?php echo xlt("Collections This Quarter"); ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Denials & Patient AR -->
            <div class="row mt-2">
                <div class="col-md-6">
                    <div class="section-title"><?php echo xlt("Denials (90 Day)"); ?></div>
                    <div class="row">
                        <div class="col-md-4">
                            <div class="card kpi-card">
                                <div class="card-body">
                                    <div class="kpi-value <?php echo $denials['denialRate'] <= 5 ? 'text-success' : ($denials['denialRate'] <= 10 ? 'text-warning' : 'text-danger'); ?>">
                                        <?php echo text((string) $denials['denialRate']); ?>%
                                    </div>
                                    <div class="kpi-label"><?php echo xlt("Denial Rate"); ?></div>
                                    <div class="kpi-sub"><?php echo text((string) $denials['totalDenied']); ?> / <?php echo text((string) $denials['totalProcessed']); ?></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-8">
                            <?php if ($denials['topReasons'] !== []) { ?>
                            <div class="card" style="min-height: 110px;">
                                <div class="card-body p-2">
                                    <table class="table table-sm table-borderless top-reasons mb-0">
                                        <tr><th><?php echo xlt("Top Adjustment Reasons"); ?></th><th class="text-right">#</th></tr>
                                        <?php foreach ($denials['topReasons'] as $r) { ?>
                                        <tr>
                                            <td class="text-truncate" style="max-width:250px;" title="<?php echo attr($r['reason']); ?>"><?php echo text($r['reason']); ?></td>
                                            <td class="text-right"><?php echo text((string) $r['count']); ?></td>
                                        </tr>
                                        <?php } ?>
                                    </table>
                                </div>
                            </div>
                            <?php } else { ?>
                            <div class="card" style="min-height: 110px;">
                                <div class="card-body d-flex align-items-center justify-content-center text-muted">
                                    <?php echo xlt("No adjustment data yet"); ?>
                                </div>
                            </div>
                            <?php } ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="section-title"><?php echo xlt("Patient Responsibility"); ?></div>
                    <div class="row">
                        <div class="col-md-4">
                            <div class="card kpi-card">
                                <div class="card-body">
                                    <div class="kpi-value text-danger">$<?php echo text(number_format($patientAr['totalPatientAr'], 0)); ?></div>
                                    <div class="kpi-label"><?php echo xlt("Patient AR"); ?></div>
                                    <div class="kpi-sub"><?php echo text((string) $patientAr['encountersWithBalance']); ?> <?php echo xlt("encounters"); ?></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="card kpi-card">
                                <div class="card-body">
                                    <div class="kpi-value text-warning"><?php echo text((string) $patientAr['neverSentStatements']); ?></div>
                                    <div class="kpi-label"><?php echo xlt("Need Statements"); ?></div>
                                    <div class="kpi-sub"><?php echo xlt("Never sent"); ?></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="card kpi-card">
                                <div class="card-body text-center pt-4">
                                    <a href="patient_balance.php" class="btn btn-outline-primary btn-sm"><?php echo xlt("Patient Balance Queue"); ?> &rarr;</a>
                                    <br/>
                                    <a href="aging_report.php" class="btn btn-outline-secondary btn-sm mt-2"><?php echo xlt("Aging Report"); ?> &rarr;</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Quick Links & Support -->
            <div class="row mt-3 mb-3">
                <div class="col-md-8">
                    <div class="section-title"><?php echo xlt("Quick Actions"); ?></div>
                    <div class="d-flex" style="gap: 8px; flex-wrap: wrap;">
                        <a href="claims.php" class="btn btn-outline-primary btn-sm"><i class="fa fa-search"></i> <?php echo xlt("Search Claims"); ?></a>
                        <a href="payment_advice.php" class="btn btn-outline-success btn-sm"><i class="fa fa-dollar-sign"></i> <?php echo xlt("Payment Advice"); ?></a>
                        <a href="reconciliation.php" class="btn btn-outline-info btn-sm"><i class="fa fa-balance-scale"></i> <?php echo xlt("Reconciliation"); ?></a>
                        <a href="claim_status.php" class="btn btn-outline-warning btn-sm"><i class="fa fa-tasks"></i> <?php echo xlt("Claim Status"); ?></a>
                        <a href="denial_analytics.php" class="btn btn-outline-danger btn-sm"><i class="fa fa-chart-bar"></i> <?php echo xlt("Denial Analytics"); ?></a>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="section-title"><?php echo xlt("Support"); ?></div>
                    <small>
                        <i class="fa fa-phone"></i> <a href="tel:<?php echo attr(preg_replace('/[^0-9]/', '', $phone) ?? ''); ?>"><?php echo text($phone); ?></a>
                        &nbsp;|&nbsp;
                        <i class="fa fa-envelope"></i> <a href="mailto:<?php echo attr($supportEmail); ?>"><?php echo text($supportEmail); ?></a>
                    </small>
                </div>
            </div>
            <?php } // end else block — module not disabled, show KPIs ?>
        </div>
        <script>
            (function () {
                var b = document.getElementById('claimrev-send-now');
                if (!b) {
                    return;
                }
                var status = document.getElementById('claimrev-send-now-status');
                b.addEventListener('click', function () {
                    b.disabled = true;
                    status.textContent = <?php echo xlj('Sending…'); ?>;
                    var body = new URLSearchParams({ action: 'send_now', csrf_token: <?php echo js_escape(CsrfHelper::collectCsrfToken('automation')); ?> });
                    fetch('automation_action.php', { method: 'POST', credentials: 'same-origin', body: body })
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (res.success) {
                                status.textContent = res.message + ' ' + <?php echo xlj('Refreshing…'); ?>;
                                setTimeout(function () { window.location.reload(); }, 1500);
                            } else {
                                b.disabled = false;
                                status.textContent = '';
                                alert(res.message);
                            }
                        })
                        .catch(function () {
                            b.disabled = false;
                            status.textContent = '';
                            alert(<?php echo xlj('Action failed'); ?>);
                        });
                });
            })();
        </script>
    </body>
</html>
