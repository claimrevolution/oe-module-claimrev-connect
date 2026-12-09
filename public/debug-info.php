<?php

/**
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 *
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

    require_once "../../../../globals.php";

    use OpenEMR\Common\Acl\AccessDeniedHelper;
    use OpenEMR\Common\Acl\AclMain;
    use OpenEMR\Common\Csrf\CsrfUtils;
    use OpenEMR\Core\Header;
    use OpenEMR\Modules\ClaimRevConnector\Bootstrap;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevEnvironment;
    use OpenEMR\Modules\ClaimRevConnector\ConnectivityInfo;
    use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
    use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
    use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
    use OpenEMR\Modules\ClaimRevConnector\ModuleVersionCheckService;
    use OpenEMR\Modules\ClaimRevConnector\NetworkCheck;
    use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyStore;

    $tab = "connectivity";

    //ensure user has proper access
if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill: ClaimRev Connect - Connectivity", xl("ClaimRev Connect - Connectivity"));
}

// Manual "Check for Updates" trigger. Bypasses the 24h throttle so the
// operator gets a fresh response on every click. The check method is
// best-effort — null return means the API was unreachable or returned
// something we couldn't parse, and we render that as a soft warning.
$forceCheckResult = null;
$forceCheckRan = false;
$forceCheckFailed = false;
if (ModuleInput::isPostRequest() && ModuleInput::postString('action') === 'check_version') {
    if (!CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token_form'), 'ClaimRevModule')) {
        CsrfUtils::csrfNotVerified();
    }
    $forceCheckRan = true;
    $forceCheckResult = ModuleVersionCheckService::check(true);
    $forceCheckFailed = ($forceCheckResult === null);
}

// "Check network": on demand only (a button), never on page load. Sends no
// key or token; see NetworkCheck. The result is stored so the Setup
// checklist shows it too.
$networkRun = null;
$networkError = '';
if (ModuleInput::isPostRequest() && ModuleInput::postString('action') === 'check_network') {
    if (!CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token_form'), 'ClaimRevModule')) {
        CsrfUtils::csrfNotVerified();
    }
    try {
        /** @var array<string, mixed> $globalsForNetwork */
        $globalsForNetwork = $GLOBALS;
        $networkConfig = new GlobalConfig($globalsForNetwork);
        $networkEnvironment = ClaimRevEnvironment::active();
        $networkAll = ModuleInput::postString('scope') === NetworkCheck::SCOPE_ALL;
        $networkRun = NetworkCheck::make()->run(
            $networkAll
                ? NetworkCheck::allTargets($networkConfig)
                : NetworkCheck::targetsFor($networkConfig, $networkEnvironment, ZitadelKeyStore::hasKey($networkEnvironment)),
            $networkAll ? NetworkCheck::SCOPE_ALL : $networkEnvironment,
            date('Y-m-d H:i:s')
        );
        try {
            NetworkCheck::save($networkRun);
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: saving the network check failed: ' . $e->getMessage());
            $networkError = xl("The result could not be saved for the Setup checklist. Click Run Upgrade on the Setup tab, then check again.");
        }
    } catch (\Throwable $e) {
        error_log('ClaimRev Connect: the network check failed: ' . $e->getMessage());
        $networkError = xl("The network check could not run. Details are in the server error log.");
    }
}
if ($networkRun === null && $networkError === '') {
    // The last stored result (no request is made).
    try {
        $networkRun = NetworkCheck::load();
    } catch (\Throwable $e) {
        error_log('ClaimRev Connect: loading the last network check failed: ' . $e->getMessage());
    }
}
// Never wait out a sign-in to a host the network check just found blocked,
// and never sign in on the Check network POST itself.
$signInSkip = '';
try {
    $skipEnvironment = ClaimRevEnvironment::active();
    $signInSkip = ConnectivityInfo::signInSkipReason(
        $networkRun,
        $skipEnvironment,
        ZitadelKeyStore::hasKey($skipEnvironment),
        time(),
        ModuleInput::isPostRequest() && ModuleInput::postString('action') === 'check_network'
    );
} catch (\Throwable $e) {
    error_log('ClaimRev Connect: deciding whether to sign in on the Connectivity tab failed: ' . $e->getMessage());
}
$networkBadges = [
    NetworkCheck::REACHABLE => 'badge-success',
    NetworkCheck::DNS_FAILED => 'badge-danger',
    NetworkCheck::BLOCKED => 'badge-danger',
    NetworkCheck::TLS_FAILED => 'badge-danger',
    NetworkCheck::INTERCEPTED => 'badge-danger',
    NetworkCheck::DNS_FILTERED => 'badge-danger',
    NetworkCheck::ERROR => 'badge-warning',
];

$versionCheck = $forceCheckResult ?? ModuleVersionCheckService::getLastResult();
$installedVersion = Bootstrap::MODULE_VERSION;
?>

<html>
    <head>
        <title><?php echo xlt("ClaimRev Connect - Connectivity"); ?></title>
        <?php Header::setupHeader(); ?>
    </head>
    <body class="body_top">
        <div class="container-fluid">
            <?php require '../templates/navbar.php'; ?>
            <?php $connectivityInfo = new ConnectivityInfo($signInSkip); ?>
            <div class="card mt-3">
                <div class="card-header">
                    <h5 class="mb-0"><?php echo xlt("Client Connection Information"); ?></h5>
                </div>
                <div class="card-body">
                    <ul class="mb-0">
                        <li><?php echo xlt("Environment");?>: <?php echo text($connectivityInfo->environment); ?></li>
                        <li><?php echo xlt("Identity Provider");?>: <?php echo text($connectivityInfo->identityProvider); ?></li>
                        <li><?php echo xlt("Authority");?>:<?php echo text($connectivityInfo->client_authority); ?></li>
                        <li><?php echo xlt("Client ID");?>: <?php echo text($connectivityInfo->clientId); ?></li>
                        <li><?php echo xlt("Client Scope");?>: <?php echo text($connectivityInfo->client_scope); ?></li>
                        <li><?php echo xlt("API Server");?>: <?php echo text($connectivityInfo->api_server); ?></li>
                        <?php if ($connectivityInfo->signInSkipped !== '') { ?>
                            <li><?php echo xlt("Sign-in");?>: <?php echo xlt($connectivityInfo->signInSkipped); ?></li>
                        <?php } else { ?>
                            <li><?php echo xlt("Default Account");?>: <?php echo text($connectivityInfo->defaultAccount); ?></li>
                            <li><?php echo xlt("Token");?>: <?php echo $connectivityInfo->hasToken ? xlt("Yes") : xlt("No"); ?></li>
                        <?php } ?>
                    </ul>
                    <?php if ($connectivityInfo->environmentHint !== '' || $connectivityInfo->authError !== '') { ?>
                        <div class="alert alert-danger mt-3 mb-0">
                            <?php if ($connectivityInfo->environmentHint !== '') { ?>
                                <p class="mb-2"><strong><?php echo text($connectivityInfo->environmentHint); ?></strong></p>
                            <?php } ?>
                            <?php if ($connectivityInfo->authError !== '') { ?>
                                <small class="text-break"><?php echo text($connectivityInfo->authError); ?></small>
                            <?php } ?>
                            <p class="mb-0 mt-2 small"><?php echo xlt("If this looks like a connection problem, use Check network below to see whether this server can reach ClaimRev."); ?></p>
                        </div>
                    <?php } ?>
                </div>
            </div>

            <div class="card mt-3" id="claimrev-network">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><?php echo xlt("Network"); ?></h5>
                    <form method="post" class="mb-0">
                        <input type="hidden" name="action" value="check_network" />
                        <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                        <button type="submit" name="scope" value="active" class="btn btn-sm btn-primary"><?php echo xlt("Check network"); ?></button>
                        <button type="submit" name="scope" value="<?php echo attr(NetworkCheck::SCOPE_ALL); ?>" class="btn btn-sm btn-outline-secondary"><?php echo xlt("Check all environments"); ?></button>
                    </form>
                </div>
                <div class="card-body">
                    <p class="small text-muted"><?php echo xlt("Checks whether this server can reach the ClaimRev sign-in and API hosts over HTTPS (port 443): a DNS lookup, then one plain request per host. No key, secret or token is sent. Allowlist by hostname; the IP addresses can change."); ?></p>
                    <?php if ($networkError !== '') { ?>
                        <div class="alert alert-danger py-2 small"><?php echo text($networkError); ?></div>
                    <?php } ?>
                    <?php if ($networkRun === null) { ?>
                        <p class="mb-0"><?php echo xlt("Not checked yet. Click Check network."); ?></p>
                    <?php } else { ?>
                        <p class="small mb-2">
                            <?php echo xlt("Checked"); ?>: <?php echo text($networkRun['at']); ?> &middot;
                            <?php echo $networkRun['scope'] === NetworkCheck::SCOPE_ALL
                                ? xlt("All environments")
                                : text(xl(ClaimRevEnvironment::name($networkRun['scope'])) . ' (' . $networkRun['scope'] . ')'); ?>
                        </p>
                        <div class="table-responsive">
                            <table class="table table-sm small mb-2">
                                <thead>
                                    <tr>
                                        <th scope="col"><?php echo xlt("Host"); ?></th>
                                        <th scope="col"><?php echo xlt("Used for"); ?></th>
                                        <th scope="col"><?php echo xlt("Environment"); ?></th>
                                        <th scope="col"><?php echo xlt("Result"); ?></th>
                                        <th scope="col"><?php echo xlt("IP addresses"); ?></th>
                                        <th scope="col"><?php echo xlt("HTTP"); ?></th>
                                        <th scope="col"><?php echo xlt("Details"); ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach (ConnectivityInfo::networkRows($networkRun) as $networkRow) { ?>
                                        <tr>
                                            <td class="text-nowrap"><?php echo text($networkRow['host']); ?></td>
                                            <td><?php echo text(xl($networkRow['purpose'])); ?></td>
                                            <td><?php echo text($networkRow['environments']); ?></td>
                                            <td><span class="badge <?php echo attr($networkBadges[$networkRow['status']] ?? 'badge-secondary'); ?>"><?php echo text(xl($networkRow['statusLabel'])); ?></span></td>
                                            <td class="text-break"><?php echo text($networkRow['ips']); ?></td>
                                            <td><?php echo text($networkRow['httpStatus']); ?></td>
                                            <td>
                                                <?php echo text($networkRow['message']); ?>
                                                <?php if ($networkRow['fix'] !== '') { ?>
                                                    <br><strong><?php echo xlt("Fix"); ?>:</strong> <?php echo text($networkRow['fix']); ?>
                                                <?php } ?>
                                            </td>
                                        </tr>
                                    <?php } ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="small mb-0">
                            <?php echo xlt("Proxy settings PHP sees"); ?>:
                            <?php if ($networkRun['proxy'] === []) { ?>
                                <?php echo xlt("none (HTTPS_PROXY, ALL_PROXY and NO_PROXY are not set; HTTP_PROXY is never used for HTTPS)"); ?>
                            <?php } else { ?>
                                <?php foreach ($networkRun['proxy'] as $proxySetting) { ?>
                                    <code><?php echo text($proxySetting['name'] . '=' . $proxySetting['value']); ?></code>
                                <?php } ?>
                            <?php } ?>
                        </p>
                    <?php } ?>
                </div>
            </div>

            <div class="card mt-3">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><?php echo xlt("Module Version"); ?></h5>
                    <form method="post" class="mb-0">
                        <input type="hidden" name="action" value="check_version" />
                        <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                        <button type="submit" class="btn btn-sm btn-primary">
                            <i class="fa fa-sync"></i> <?php echo xlt("Check for Updates"); ?>
                        </button>
                    </form>
                </div>
                <div class="card-body">
                    <?php if ($forceCheckRan && $forceCheckFailed) { ?>
                        <div class="alert alert-warning py-2 small mb-3">
                            <i class="fa fa-exclamation-triangle"></i>
                            <?php echo xlt("Couldn't reach the ClaimRev version-check service. Showing the last known result if any."); ?>
                        </div>
                    <?php } elseif ($forceCheckRan) { ?>
                        <div class="alert alert-success py-2 small mb-3">
                            <i class="fa fa-check"></i>
                            <?php echo xlt("Version check completed."); ?>
                        </div>
                    <?php } ?>

                    <ul class="mb-0">
                        <li><?php echo xlt("Installed Version"); ?>: <strong><?php echo text($installedVersion); ?></strong></li>
                        <?php if ($versionCheck === null) { ?>
                            <li class="text-muted"><?php echo xlt("No version check has succeeded yet — click \"Check for Updates\" to try now."); ?></li>
                        <?php } else { ?>
                            <li><?php echo xlt("Latest Version"); ?>: <strong><?php echo text($versionCheck->currentVersion); ?></strong>
                                <?php if ($versionCheck->isCurrent) { ?>
                                    <span class="badge badge-success ml-2"><?php echo xlt("Up to date"); ?></span>
                                <?php } else { ?>
                                    <span class="badge badge-warning ml-2"><?php echo xlt("Update available"); ?></span>
                                <?php } ?>
                            </li>
                            <li><?php echo xlt("Supported"); ?>:
                                <?php if ($versionCheck->isSupported) { ?>
                                    <span class="text-success"><i class="fa fa-check"></i> <?php echo xlt("Yes"); ?></span>
                                <?php } else { ?>
                                    <span class="text-warning"><i class="fa fa-exclamation-triangle"></i> <?php echo xlt("No — past end-of-support"); ?></span>
                                <?php } ?>
                            </li>
                            <li><?php echo xlt("Severity"); ?>: <code><?php echo text($versionCheck->severity); ?></code></li>
                            <?php if ($versionCheck->disabled) { ?>
                                <li class="text-danger">
                                    <i class="fa fa-ban"></i> <strong><?php echo xlt("Disabled by ClaimRev"); ?></strong>
                                    <?php if ($versionCheck->disableReason !== '') { ?>
                                        — <?php echo text($versionCheck->disableReason); ?>
                                    <?php } ?>
                                </li>
                            <?php } ?>
                            <?php if ($versionCheck->message !== '') { ?>
                                <li><?php echo xlt("Message"); ?>: <?php echo text($versionCheck->message); ?></li>
                            <?php } ?>
                            <?php if ($versionCheck->downloadUrl !== '') { ?>
                                <li><a href="<?php echo attr($versionCheck->downloadUrl); ?>" target="_blank"><?php echo xlt("Download the latest version"); ?></a></li>
                            <?php } ?>
                        <?php } ?>
                    </ul>
                </div>
            </div>
        </div>
    </body>
</html>
