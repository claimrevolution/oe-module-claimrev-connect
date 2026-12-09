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
    use OpenEMR\Core\OEGlobalsBag;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevEnvironment;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevModuleSetup;
    use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
    use OpenEMR\Modules\ClaimRevConnector\EligibilityNpiRepository;
    use OpenEMR\Modules\ClaimRevConnector\EligibilityNpiResolver;
    use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
    use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
    use OpenEMR\Modules\ClaimRevConnector\ModuleNotConfiguredException;
    use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
    use OpenEMR\Modules\ClaimRevConnector\ModuleWeb;
    use OpenEMR\Modules\ClaimRevConnector\NetworkCheck;
    use OpenEMR\Modules\ClaimRevConnector\NpiValidator;
    use OpenEMR\Modules\ClaimRevConnector\SetupChecklist;
    use OpenEMR\Modules\ClaimRevConnector\SetupChecklistFacts;
    use OpenEMR\Modules\ClaimRevConnector\SetupConnectionCheck;
    use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;
    use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyEnrollment;
    use OpenEMR\Modules\ClaimRevConnector\ZitadelKeyStore;

    $tab = "setup";

    //ensure user has proper access
if (!AclMain::aclCheckCore('admin', 'manage_modules')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/manage_modules: ClaimRev Connect - Setup", xl("ClaimRev Connect - Setup"));
}

$actionMessage = '';
$errorMessage = '';
if (ModuleInput::isPostRequest()) {
    if (!CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token_form'), 'ClaimRevModule')) {
        CsrfUtils::csrfNotVerified();
    }
    if (ModuleInput::postExists('backgroundService')) {
        try {
            ClaimRevModuleSetup::createBackGroundServices();
            $actionMessage = xlt("Background services have been reset to defaults.");
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: Set Defaults for background services failed: ' . $e->getMessage());
            $errorMessage = xlt("The background services were not reset. Details are in the server error log.");
        }
    }
    if (ModuleInput::postExists('runMigrations')) {
        ClaimRevModuleSetup::runMigrations();
        $actionMessage = xlt("Upgrade complete. New tables and services have been applied.");
    }
    if (ModuleInput::postExists('activateServices')) {
        try {
            // Creates any missing rows (keeping admins' off toggles), then turns the required ones on.
            ClaimRevModuleSetup::createBackGroundServices();
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: creating background services failed: ' . $e->getMessage());
        }
        try {
            $oeGlobals = OEGlobalsBag::getInstance();
            ClaimRevModuleSetup::activateServices(SetupChecklist::requiredServices(
                TypeCoerce::asBool($oeGlobals->get(GlobalConfig::CONFIG_ENABLE_AUTO_BILL)),
                TypeCoerce::asBool($oeGlobals->get(GlobalConfig::CONFIG_ENABLE_AUTO_POST))
            ));
            $actionMessage = xlt("The required background services are turned on.");
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: turning on background services failed: ' . $e->getMessage());
            $errorMessage = xlt("The background services were not changed. Details are in the server error log.");
        }
    }
    if (ModuleInput::postExists('testConnection')) {
        // On demand only: the checklist never calls ClaimRev on page load.
        /** @var array<string, mixed> $globalsForTest */
        $globalsForTest = $GLOBALS;
        $testConfig = new GlobalConfig($globalsForTest);
        $testEnvironment = ClaimRevEnvironment::active();
        $tested = SetupConnectionCheck::run(
            // Interactive: a blackholed host fails in seconds, not half a minute.
            static fn (): array => ClaimRevApi::makeFromGlobals(true)->getDefaultAccount(),
            $testEnvironment,
            date('Y-m-d H:i:s'),
            // A failed test checks this environment's hosts, so the message says whether the network is to blame.
            static fn (\Throwable $e): string => NetworkCheck::make()->diagnoseFailure(
                $e,
                $testConfig,
                $testEnvironment,
                ZitadelKeyStore::hasKey($testEnvironment),
                date('Y-m-d H:i:s')
            )
        );
        $testedName = text(xl(ClaimRevEnvironment::name($tested['environment'])));
        if ($tested['ok']) {
            $actionMessage = xlt("Signed in to") . ' ' . $testedName . '. ' . xlt("The connection to ClaimRev works.");
        } else {
            $errorMessage = xlt("Signing in to") . ' ' . $testedName . ' ' . xlt("failed.") . '<br><small>' . text($tested['message']) . '</small>'
                . ($tested['network'] !== '' ? '<br>' . text($tested['network']) : '');
        }
        try {
            SetupConnectionCheck::save($tested);
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: saving the connection test result failed: ' . $e->getMessage());
            $errorMessage .= ($errorMessage !== '' ? '<br>' : '') . xlt("The result could not be saved for the Setup checklist. Click Run Upgrade, then test again.");
        }
    }
    if (ModuleInput::postExists('checkNetwork')) {
        // On demand only: never on page load. Checks the active environment's hosts.
        try {
            /** @var array<string, mixed> $globalsForNetwork */
            $globalsForNetwork = $GLOBALS;
            $networkEnvironment = ClaimRevEnvironment::active();
            $networkRun = NetworkCheck::make()->run(
                NetworkCheck::targetsFor(new GlobalConfig($globalsForNetwork), $networkEnvironment, ZitadelKeyStore::hasKey($networkEnvironment)),
                $networkEnvironment,
                date('Y-m-d H:i:s')
            );
            $networkFailed = array_filter($networkRun['results'], static fn (array $r): bool => $r['status'] !== NetworkCheck::REACHABLE);
            if ($networkRun['results'] === []) {
                $errorMessage = xlt("There are no ClaimRev hosts to check: the environment's URLs are not configured.");
            } elseif ($networkFailed === []) {
                $actionMessage = xlt("This server can reach ClaimRev:") . ' ' . text(implode(', ', array_column($networkRun['results'], 'host'))) . '.';
            } else {
                $errorMessage = xlt("This server can't reach every ClaimRev host it needs.") . '<br>' . text(NetworkCheck::diagnosis($networkRun['results']));
            }
            try {
                NetworkCheck::save($networkRun);
            } catch (\Throwable $e) {
                error_log('ClaimRev Connect: saving the network check failed: ' . $e->getMessage());
                $errorMessage .= ($errorMessage !== '' ? '<br>' : '') . xlt("The result could not be saved for the Setup checklist. Click Run Upgrade, then check again.");
            }
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: the network check failed: ' . $e->getMessage());
            $errorMessage = xlt("The network check could not run. Details are in the server error log.");
        }
    }
    if (ModuleInput::postExists('saveZitadelKey')) {
        /** @var array<string, mixed> $globalsForKey */
        $globalsForKey = $GLOBALS;
        $keyConfig = new GlobalConfig($globalsForKey);
        $activeEnvironment = ClaimRevEnvironment::normalize($keyConfig->getEnvironment());
        try {
            $enrolled = ZitadelKeyEnrollment::make()->enroll(
                ModuleInput::postString('zitadelKeyJson'),
                ModuleInput::postString('zitadelKeyEnvironment', ZitadelKeyEnrollment::DETECT),
                $keyConfig
            );
            $savedName = text(xl(ClaimRevEnvironment::name((string) $enrolled->environment)));
            if (!$enrolled->saved) {
                $errorMessage = xlt("The ZITADEL key was not saved.") . ' ' . match ($enrolled->outcome) {
                    ZitadelKeyEnrollment::UNREACHABLE => xlt("ClaimRev sign-in could not be reached to check which environment the key belongs to. Try again, or choose the environment.")
                        . ($enrolled->network !== '' ? '<br>' . text($enrolled->network) : ''),
                    ZitadelKeyEnrollment::REJECTED => xlt("The environment you chose refused it:") . ' ' . $savedName . '.'
                        . ($enrolled->worksIn !== null
                            ? ' ' . xlt("It works on") . ' ' . text(xl(ClaimRevEnvironment::name($enrolled->worksIn))) . '. ' . xlt("Choose Detect automatically to store it there.")
                            : ''),
                    default => xlt("Neither ClaimRev Production nor Staging accepts it. Check that it is the current key file from the ClaimRev Portal and that the key has not been deleted or expired."),
                };
            } elseif ($enrolled->environment !== $activeEnvironment) {
                $actionMessage = xlt("ZITADEL key saved for") . ' ' . $savedName . '. '
                    . xlt("The module is using another environment. Click Use this environment to switch to it.");
            } elseif ($enrolled->outcome === ZitadelKeyEnrollment::SAVED_UNVERIFIED && $enrolled->networkBlocked) {
                // The network check already found the sign-in host unreachable (and stored it for the
                // checklist): signing in now would only wait out the same failure. Say why, once.
                $errorMessage = xlt("ZITADEL key saved for") . ' ' . $savedName . ', '
                    . xlt("but its sign-in service could not be reached, so the key was not checked. Fix the network, then click Test connection.")
                    . ($enrolled->network !== '' ? '<br><small>' . text($enrolled->network) . '</small>' : '');
            } else {
                // The enrollment's own network note (sign-in host reachable) is superseded by the check
                // below, which covers the API host too; showing both would say the same thing twice.
                $unverified = $enrolled->outcome === ZitadelKeyEnrollment::SAVED_UNVERIFIED
                    ? '<br><small>' . xlt("Its sign-in service could not be reached to check the key first.") . '</small>'
                    : '';
                // After a failed sign-in or connection test: is the network to blame? ('' when it can't be.)
                $networkHint = static function (\Throwable $e) use ($keyConfig, $activeEnvironment): string {
                    $found = NetworkCheck::make()->diagnoseFailure($e, $keyConfig, $activeEnvironment, true, date('Y-m-d H:i:s'));
                    return $found !== '' ? '<br>' . text($found) : '';
                };
                // Prove the key end to end: token from ZITADEL, then an authenticated API call.
                try {
                    ClaimRevApi::makeFromGlobals(true)->getDefaultAccount();
                    $actionMessage = xlt("ZITADEL key saved for") . ' ' . $savedName . ' ' . xlt("and the connection to ClaimRev was verified.") . $unverified;
                } catch (ClaimRevAuthenticationException $e) {
                    $errorMessage = xlt("ZITADEL key saved, but signing in to ClaimRev with it failed.") . $unverified
                        . '<br><small>' . text($e->getMessage()) . '</small>' . $networkHint($e);
                } catch (\RuntimeException $e) {
                    $errorMessage = xlt("ZITADEL key saved, but the connection test failed. Check the Connectivity tab, or contact ClaimRev support.") . $unverified
                        . '<br><small>' . text($e->getMessage()) . '</small>' . $networkHint($e);
                }
            }
        } catch (\InvalidArgumentException $e) {
            $errorMessage = xlt("The ZITADEL key was not saved.") . ' ' . text($e->getMessage());
        } catch (ModuleNotConfiguredException) {
            $errorMessage = xlt("The ZITADEL key was not saved.") . ' '
                . xlt("Custom (D) needs its ZITADEL Instance URL and ZITADEL API Project ID set under Administration > Globals > ClaimRev Connect first.");
        } catch (\RuntimeException $e) {
            $errorMessage = xlt("The ZITADEL key was not saved.") . ' ' . text($e->getMessage());
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: saving the ZITADEL key failed: ' . $e->getMessage());
            $errorMessage = xlt("The ZITADEL key was not saved.") . ' ' . xlt("An unexpected error occurred; details are in the server error log.");
        }
    }
    if (ModuleInput::postExists('removeZitadelKey')) {
        $removeEnvironment = ClaimRevEnvironment::canonical(ModuleInput::postString('zitadelKeyEnvironment'));
        if ($removeEnvironment !== null) {
            try {
                ZitadelKeyStore::removeKey($removeEnvironment);
                $actionMessage = xlt("ZITADEL key removed for") . ' ' . text(xl(ClaimRevEnvironment::name($removeEnvironment))) . '.';
                if ($removeEnvironment === ClaimRevEnvironment::active()) {
                    $actionMessage .= ' ' . xlt("The module now uses the Client ID and Client Secret from Globals.");
                }
            } catch (\Throwable $e) {
                error_log('ClaimRev Connect: removing a ZITADEL key failed: ' . $e->getMessage());
                $errorMessage = xlt("The ZITADEL key was not removed. If you just upgraded the module, click Run Upgrade and try again.");
            }
        }
    }
    if (ModuleInput::postExists('useEnvironment')) {
        $useEnvironment = ClaimRevEnvironment::canonical(ModuleInput::postString('useEnvironment'));
        if ($useEnvironment !== null) {
            $useName = text(xl(ClaimRevEnvironment::name($useEnvironment)));
            try {
                /** @var array<string, mixed> $globalsForSwitch */
                $globalsForSwitch = $GLOBALS;
                // Never switch somewhere the module could not sign in.
                $blocked = ClaimRevEnvironment::switchBlocker($useEnvironment, new GlobalConfig($globalsForSwitch));
                if ($blocked === ClaimRevEnvironment::BLOCKED_CUSTOM_NOT_CONFIGURED) {
                    $errorMessage = xlt("The environment was not changed.") . ' '
                        . xlt("Custom (D) needs its URL overrides set under Administration > Globals > ClaimRev Connect first: the API Server URL, plus the ZITADEL Instance URL and ZITADEL API Project ID when it has a key, or the OAuth Authority URL and OAuth Scope when it signs in with the Client ID and Client Secret.");
                } elseif ($blocked === ClaimRevEnvironment::BLOCKED_NO_CREDENTIALS) {
                    $errorMessage = xlt("The environment was not changed.") . ' '
                        . xlt("No ZITADEL key is stored for") . ' ' . $useName . ', '
                        . xlt("and the Client ID and Client Secret in Globals are not set, so the module could not sign in there. Load that environment's key above, or set a Client ID and Client Secret that belong to that environment under Administration > Globals > ClaimRev Connect.");
                } else {
                    ClaimRevEnvironment::switchTo($useEnvironment);
                    $actionMessage = xlt("Now using") . ' ' . $useName . '.';
                    if (!ZitadelKeyStore::hasKey($useEnvironment)) {
                        $actionMessage .= ' ' . xlt("No ZITADEL key is stored for it, so the module signs in with the Client ID and Client Secret from Globals. They must belong to this environment; if sign-in fails, load its key above or switch back.");
                    }
                }
            } catch (\Throwable $e) {
                error_log('ClaimRev Connect: switching the ClaimRev environment failed: ' . $e->getMessage());
                $errorMessage = xlt("The environment was not changed. Set ClaimRev Environment under Administration > Globals > ClaimRev Connect instead.");
            }
        }
    }
    if (ModuleInput::postExists('createPartner')) {
        $idNumber = ModuleInput::postString('partnerIdNumber');
        $senderId = ModuleInput::postString('partnerSenderId');
        ClaimRevModuleSetup::createPartnerRecord($idNumber, $senderId);
        $actionMessage = xlt("X12 partner record has been created.");
    }
    if (ModuleInput::postExists('saveNpiOverride') || ModuleInput::postExists('deleteNpiOverride')) {
        if (!AclMain::aclCheckCore('acct', 'bill')) {
            $errorMessage = xlt("You need billing access (acct/bill) to change payer NPI overrides.");
        } elseif (ModuleInput::postExists('deleteNpiOverride')) {
            try {
                EligibilityNpiRepository::delete(ModuleInput::postInt('npiInsuranceCompanyId'));
                $actionMessage = xlt("Payer NPI override removed.");
            } catch (\Throwable $e) {
                error_log('ClaimRev Connect: deleting a payer NPI override failed: ' . $e->getMessage());
                $errorMessage = xlt("The payer NPI override was not removed. If you just upgraded the module, click Run Upgrade and try again.");
            }
        } else {
            $npiPayerId = ModuleInput::postInt('npiInsuranceCompanyId');
            $npiSource = ModuleInput::postString('npiSource');
            $npiValue = trim(ModuleInput::postString('npiValue'));
            if ($npiPayerId < 1) {
                $errorMessage = xlt("Choose a payer.");
            } elseif (!in_array($npiSource, EligibilityNpiResolver::SOURCES, true)) {
                $errorMessage = xlt("Choose an NPI source.");
            } elseif ($npiSource === EligibilityNpiResolver::SOURCE_CUSTOM && !NpiValidator::isValid($npiValue)) {
                $errorMessage = xlt("The custom NPI is not valid. An NPI is 10 digits and its last digit must match the NPI check digit.");
            } else {
                try {
                    EligibilityNpiRepository::save($npiPayerId, $npiSource, $npiValue, TypeCoerce::asInt(ModuleSession::get('authUserID')));
                    $actionMessage = xlt("Payer NPI override saved.");
                } catch (\Throwable $e) {
                    error_log('ClaimRev Connect: saving a payer NPI override failed: ' . $e->getMessage());
                    $errorMessage = xlt("The payer NPI override was not saved. If you just upgraded the module, click Run Upgrade and try again.");
                }
            }
        }
    }
}

// The rules table may not exist until the SQL upgrade runs; never let that blank the Setup page.
$npiOverrides = [];
$npiPayers = [];
$npiOverridesUnavailable = false;
try {
    $npiPayers = EligibilityNpiRepository::listPayers();
    $npiOverrides = EligibilityNpiRepository::listAll();
} catch (\Throwable $e) {
    error_log('ClaimRev Connect: loading payer NPI overrides failed: ' . $e->getMessage());
    $npiOverridesUnavailable = true;
}
$npiSourceLabels = [
    EligibilityNpiResolver::SOURCE_PROVIDER => xl("Provider NPI"),
    EligibilityNpiResolver::SOURCE_FACILITY => xl("Facility NPI"),
    EligibilityNpiResolver::SOURCE_CUSTOM => xl("Custom NPI"),
];
$hasNpiBillAccess = AclMain::aclCheckCore('acct', 'bill');

$services = ClaimRevModuleSetup::getBackgroundServices();

// The checklist reads facts only (no API call); each fact is guarded in
// SetupChecklistFacts, and this outer guard keeps any surprise off the page.
$checklistItems = null;
try {
    /** @var array<string, mixed> $globalsForChecklist */
    $globalsForChecklist = $GLOBALS;
    $checklistItems = SetupChecklist::evaluate(
        SetupChecklistFacts::gather(new GlobalConfig($globalsForChecklist)),
        SetupChecklist::links(ModuleWeb::webroot())
    );
} catch (\Throwable $e) {
    error_log('ClaimRev Connect: building the Setup checklist failed: ' . $e->getMessage());
}
$checklistBadges = [
    SetupChecklist::PASS => ['badge-success', xl("Pass")],
    SetupChecklist::WARN => ['badge-warning', xl("Warning")],
    SetupChecklist::FAIL => ['badge-danger', xl("Fail")],
    SetupChecklist::INFO => ['badge-info', xl("Info")],
    SetupChecklist::UNKNOWN => ['badge-secondary', xl("Couldn't check")],
];

?>
<html>
    <head>
        <title><?php echo xlt("ClaimRev Connect - Setup"); ?></title>
        <?php Header::setupHeader(); ?>
    </head>
    <body class="body_top">
        <div class="container-fluid">
            <?php require '../templates/navbar.php'; ?>

            <?php if ($actionMessage != '') { ?>
                <div class="alert alert-success alert-dismissible fade show mt-3" role="alert">
                    <?php echo $actionMessage; ?>
                    <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
            <?php } ?>

            <?php if ($errorMessage != '') { ?>
                <div class="alert alert-danger alert-dismissible fade show mt-3" role="alert">
                    <?php echo $errorMessage; ?>
                    <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
            <?php } ?>

            <h3 class="mt-3"><?php echo xlt("Setup"); ?></h3>

            <div class="card mt-3 mb-3" id="claimrev-checklist">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h6 class="mb-0">
                        <?php echo xlt("Setup checklist"); ?>
                        <?php if ($checklistItems !== null) {
                            $checklistSummary = SetupChecklist::summary($checklistItems); ?>
                            <small class="text-muted ml-2"><?php echo text($checklistSummary['passing'] . ' ' . xl("of") . ' ' . $checklistSummary['total'] . ' ' . xl("checks passing")); ?></small>
                        <?php } ?>
                    </h6>
                    <form method="post" action="setup.php" class="mb-0">
                        <button type="submit" name="<?php echo attr(SetupChecklist::ACTION_CHECK_NETWORK); ?>" class="btn btn-outline-secondary btn-sm"><?php echo xlt("Check network"); ?></button>
                        <button type="submit" name="<?php echo attr(SetupChecklist::ACTION_TEST_CONNECTION); ?>" class="btn btn-outline-primary btn-sm"><?php echo xlt("Test connection"); ?></button>
                        <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                    </form>
                </div>
                <?php if ($checklistItems === null) { ?>
                    <div class="card-body">
                        <p class="text-warning mb-0"><?php echo xlt("The setup checklist could not be built. Details are in the server error log."); ?></p>
                    </div>
                <?php } else { ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($checklistItems as $checklistItem) {
                            [$badgeClass, $badgeLabel] = $checklistBadges[$checklistItem['status']] ?? $checklistBadges[SetupChecklist::UNKNOWN];
                            $checklistFix = $checklistItem['fix'];
                            ?>
                            <li class="list-group-item d-flex justify-content-between align-items-start">
                                <div class="mr-3">
                                    <span class="badge <?php echo attr($badgeClass); ?> mr-2"><?php echo text($badgeLabel); ?></span>
                                    <strong><?php echo text(xl($checklistItem['title'])); ?></strong>
                                    <div class="small text-muted"><?php echo text($checklistItem['detail']); ?></div>
                                </div>
                                <?php if ($checklistFix !== null) { ?>
                                    <div class="text-nowrap">
                                        <?php if (isset($checklistFix['action'])) { ?>
                                            <form method="post" action="setup.php" class="d-inline">
                                                <button type="submit" name="<?php echo attr($checklistFix['action']); ?>" class="btn btn-outline-secondary btn-sm"><?php echo text(xl($checklistFix['label'])); ?></button>
                                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                            </form>
                                        <?php } elseif (isset($checklistFix['href'])) { ?>
                                            <?php if (str_starts_with($checklistFix['href'], '#')) { ?>
                                                <a href="<?php echo attr($checklistFix['href']); ?>" class="btn btn-outline-secondary btn-sm"><?php echo text(xl($checklistFix['label'])); ?></a>
                                            <?php } else { ?>
                                                <a href="<?php echo attr($checklistFix['href']); ?>" onclick="top.restoreSession()" class="btn btn-outline-secondary btn-sm"><?php echo text(xl($checklistFix['label'])); ?></a>
                                            <?php } ?>
                                        <?php } ?>
                                    </div>
                                <?php } ?>
                            </li>
                        <?php } ?>
                    </ul>
                <?php } ?>
            </div>

            <div class="row mt-3">
                <div class="col-lg-6">
                    <?php
                    $zitadelKeys = ZitadelKeyStore::listKeys();
                    $activeEnvironment = ClaimRevEnvironment::active();
                    ?>
                    <div class="card mb-3" id="claimrev-keys">
                        <div class="card-header">
                            <h6 class="mb-0"><?php echo xlt("ClaimRev Sign-In Keys (ZITADEL)"); ?></h6>
                        </div>
                        <div class="card-body">
                            <p class="small"><?php echo xlt("Each ClaimRev environment has its own key. The module signs in with the active environment's key. An environment without one uses the Client ID and Client Secret in Globals."); ?></p>
                            <table class="table table-sm small">
                                <thead>
                                    <tr>
                                        <th><?php echo xlt("Environment"); ?></th>
                                        <th><?php echo xlt("Key"); ?></th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($zitadelKeys as $keyEnvironment => $keyInfo) { ?>
                                        <tr>
                                            <td>
                                                <?php echo xlt(ClaimRevEnvironment::name($keyEnvironment)); ?> (<?php echo text($keyEnvironment); ?>)
                                                <?php if ($keyEnvironment === $activeEnvironment) { ?>
                                                    <span class="badge badge-success"><?php echo xlt("Active"); ?></span>
                                                <?php } ?>
                                            </td>
                                            <td>
                                                <?php if ($keyInfo !== null) { ?>
                                                    <?php echo xlt("Key ID"); ?>: <?php echo text($keyInfo['keyId']); ?><br>
                                                    <?php echo xlt("Expires"); ?>: <?php echo text($keyInfo['keyExpires'] !== '' ? $keyInfo['keyExpires'] : xl('Never')); ?>
                                                <?php } else { ?>
                                                    <span class="text-muted"><?php echo xlt("No key"); ?></span>
                                                    <?php if ($keyEnvironment === $activeEnvironment) { ?>
                                                        <br><span class="text-muted"><?php echo xlt("Signs in with the Client ID and Client Secret from Globals"); ?></span>
                                                    <?php } ?>
                                                <?php } ?>
                                            </td>
                                            <td class="text-right text-nowrap">
                                                <?php if ($keyInfo !== null && $keyEnvironment !== $activeEnvironment) { ?>
                                                    <form method="post" action="setup.php" class="d-inline" onsubmit="return confirm(<?php echo attr_js(xl("Switch the module to") . ' ' . xl(ClaimRevEnvironment::name($keyEnvironment)) . ' (' . $keyEnvironment . ')? ' . xl("From then on it signs in there with that environment's key, and claims, eligibility checks and ERAs go to that environment.")); ?>);">
                                                        <button type="submit" name="useEnvironment" value="<?php echo attr($keyEnvironment); ?>" class="btn btn-outline-primary btn-sm"><?php echo xlt("Use this environment"); ?></button>
                                                        <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                                    </form>
                                                <?php } ?>
                                                <?php if ($keyInfo !== null) { ?>
                                                    <form method="post" action="setup.php" class="d-inline" onsubmit="return confirm(<?php echo attr_js(xl("Remove this environment's ZITADEL key? While it is the active environment, the module goes back to the Client ID and Client Secret in Globals.")); ?>);">
                                                        <input type="hidden" name="zitadelKeyEnvironment" value="<?php echo attr($keyEnvironment); ?>" />
                                                        <button type="submit" name="removeZitadelKey" class="btn btn-outline-danger btn-sm"><?php echo xlt("Remove"); ?></button>
                                                        <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                                    </form>
                                                <?php } ?>
                                            </td>
                                        </tr>
                                    <?php } ?>
                                </tbody>
                            </table>
                            <p class="small mb-2"><?php echo xlt("If ClaimRev gave you a key file (cr-…-key.json), load it here. Loading a key for an environment that already has one replaces it, for example after rotating it in the ClaimRev Portal."); ?></p>
                            <form method="post" action="setup.php" autocomplete="off">
                                <div class="form-group">
                                    <input type="file" class="form-control-file mb-2" id="zitadelKeyFile" accept=".json,application/json" />
                                    <textarea class="form-control text-monospace small" id="zitadelKeyJson" name="zitadelKeyJson" rows="4" spellcheck="false" placeholder="<?php echo xla("Choose the key file above, or paste its contents here"); ?>"></textarea>
                                </div>
                                <div class="form-group">
                                    <label for="zitadelKeyEnvironment" class="small mb-1"><?php echo xlt("Environment"); ?></label>
                                    <select class="form-control form-control-sm" id="zitadelKeyEnvironment" name="zitadelKeyEnvironment">
                                        <option value="<?php echo attr(ZitadelKeyEnrollment::DETECT); ?>" selected><?php echo xlt("Detect automatically"); ?></option>
                                        <?php foreach (ClaimRevEnvironment::CODES as $keyEnvironment) { ?>
                                            <option value="<?php echo attr($keyEnvironment); ?>"><?php echo xlt(ClaimRevEnvironment::name($keyEnvironment)); ?></option>
                                        <?php } ?>
                                    </select>
                                    <small class="form-text text-muted"><?php echo xlt("Detect automatically tries the key on Production and Staging and stores it where it works. For Custom (D), choose it here."); ?></small>
                                </div>
                                <button type="submit" name="saveZitadelKey" class="btn btn-primary btn-sm"><?php echo xlt("Save Key and Test Connection"); ?></button>
                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                            </form>
                            <script>
                                document.getElementById('zitadelKeyFile').addEventListener('change', function (e) {
                                    var file = e.target.files[0];
                                    if (!file) { return; }
                                    var reader = new FileReader();
                                    reader.onload = function () { document.getElementById('zitadelKeyJson').value = reader.result; };
                                    reader.readAsText(file);
                                });
                            </script>
                        </div>
                    </div>

                    <div class="card mb-3" id="claimrev-partner">
                        <div class="card-header">
                            <h6 class="mb-0"><?php echo xlt("x12 Partner Record"); ?></h6>
                        </div>
                        <div class="card-body">
                            <?php
                            /** @var array<string, mixed> $globalsForConfig */
                            $globalsForConfig = $GLOBALS;
                            $globalsConfig = new \OpenEMR\Modules\ClaimRevConnector\GlobalConfig($globalsForConfig);
                            if (ClaimRevModuleSetup::doesPartnerExists()) {
                                echo "<span class='text-success'>" . xlt("It looks like your X12 partner record is setup.") . "</span>";
                            } elseif (!$globalsConfig->isConfigured()) {
                                echo "<p class='text-warning'>" . xlt("Before creating a partner record, you need to configure your ClaimRev credentials.") . "</p>";
                                echo "<p>" . xlt("Go to Admin -> Config -> ClaimRev Connect and fill in:") . "</p>";
                                echo "<ul>";
                                echo "<li><strong>" . xlt("ClaimRev Environment") . "</strong> — " . xlt("Set to P for production") . "</li>";
                                echo "<li><strong>" . xlt("Client ID") . "</strong> — " . xlt("Available in the ClaimRev Portal under Client Connect") . "</li>";
                                echo "<li><strong>" . xlt("Client Secret") . "</strong> — " . xlt("Available in the ClaimRev Portal under Client Connect") . "</li>";
                                echo "</ul>";
                                echo "<p class='text-muted'>" . xlt("Once configured, return here to create the partner record.") . "</p>";
                            } else {
                                echo "<p class='text-danger'>" . xlt("Your x12 Partner has not been created. Click below to create it now.") . "</p>";
                                echo "<p class='text-muted'>" . xlt("You will need your practice Tax ID (EIN) and your ClaimRev account number (Submitter ID). If you don't have these handy you can leave them blank and update the partner record later under Admin -> Practice -> X12 Partners.") . "</p>";
                                ?>
                                <button type="button" class="btn btn-success" data-toggle="modal" data-target="#createPartnerModal"><?php echo xlt("Create Partner Record"); ?></button>
                                <?php
                            }
                            ?>
                        </div>
                    </div>

                    <div class="card mb-3">
                        <div class="card-header">
                            <h6 class="mb-0"><?php echo xlt("Background Services"); ?></h6>
                        </div>
                        <div class="card-body">
                            <p><?php echo xlt("There are required background services that are needed to send claims, pick up reports, and check eligibility. They are listed below in a table, but if there is something strange going on use the button to re-create the records."); ?></p>
                            <form method="post" action="setup.php" class="d-inline">
                                <button type="submit" name="backgroundService" class="btn btn-primary"><?php echo xlt("Set Defaults"); ?></button>
                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                            </form>
                            <form method="post" action="setup.php" class="d-inline ml-2">
                                <button type="submit" name="runMigrations" class="btn btn-secondary"><?php echo xlt("Run Upgrade"); ?></button>
                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                            </form>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card mb-3">
                        <div class="card-header">
                            <h6 class="mb-0"><?php echo xlt("Payer NPI Overrides"); ?></h6>
                        </div>
                        <div class="card-body">
                            <p class="small text-muted"><?php echo xlt("Eligibility checks normally send the facility NPI, or the provider NPI when Use Facility for Eligibility is off. Add a rule to send a different NPI to one payer. Rules apply to eligibility checks only, not claims."); ?></p>
                            <?php if ($npiOverridesUnavailable) { ?>
                                <p class="text-warning mb-0"><?php echo xlt("Payer NPI overrides could not be loaded. If you just upgraded the module, click Run Upgrade under Background Services."); ?></p>
                            <?php } else { ?>
                                <?php if (!$hasNpiBillAccess) { ?>
                                    <p class="small text-muted"><?php echo xlt("Billing access is needed to change payer NPI overrides."); ?></p>
                                <?php } ?>
                                <?php if ($npiOverrides === []) { ?>
                                    <p><?php echo xlt("No payer NPI overrides. Every payer gets the default NPI."); ?></p>
                                <?php } else { ?>
                                    <table class="table table-sm table-striped">
                                        <thead>
                                            <tr>
                                                <th scope="col"><?php echo xlt("Payer"); ?></th>
                                                <th scope="col"><?php echo xlt("Source"); ?></th>
                                                <th scope="col"><?php echo xlt("NPI"); ?></th>
                                                <?php if ($hasNpiBillAccess) { ?>
                                                    <th scope="col"></th>
                                                <?php } ?>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($npiOverrides as $npiRule) {
                                                $npiRuleId = TypeCoerce::asInt($npiRule['insurance_company_id'] ?? 0);
                                                $npiRuleName = TypeCoerce::asString($npiRule['payer_name'] ?? '');
                                                $npiRuleSource = TypeCoerce::asString($npiRule['npi_source'] ?? '');
                                                ?>
                                                <tr>
                                                    <td><?php echo text($npiRuleName !== '' ? $npiRuleName : xl('Unknown payer') . ' #' . $npiRuleId); ?></td>
                                                    <td><?php echo text($npiSourceLabels[$npiRuleSource] ?? $npiRuleSource); ?></td>
                                                    <td><?php echo text(TypeCoerce::asString($npiRule['npi'] ?? '')); ?></td>
                                                    <?php if ($hasNpiBillAccess) { ?>
                                                        <td class="text-right">
                                                            <form method="post" action="setup.php" class="d-inline" onsubmit="return confirm(<?php echo attr_js(xl("Remove this payer NPI override? The payer will get the default NPI.")); ?>);">
                                                                <input type="hidden" name="npiInsuranceCompanyId" value="<?php echo attr((string) $npiRuleId); ?>" />
                                                                <button type="submit" name="deleteNpiOverride" class="btn btn-outline-danger btn-sm"><?php echo xlt("Delete"); ?></button>
                                                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                                            </form>
                                                        </td>
                                                    <?php } ?>
                                                </tr>
                                            <?php } ?>
                                        </tbody>
                                    </table>
                                <?php } ?>

                                <?php if ($hasNpiBillAccess) { ?>
                                    <h6 class="mt-3"><?php echo xlt("Add or update"); ?></h6>
                                    <form method="post" action="setup.php" autocomplete="off">
                                        <div class="form-group">
                                            <label for="npiInsuranceCompanyId"><?php echo xlt("Payer"); ?></label>
                                            <select class="form-control form-control-sm" id="npiInsuranceCompanyId" name="npiInsuranceCompanyId" required>
                                                <option value=""><?php echo xlt("Choose a payer"); ?></option>
                                                <?php foreach ($npiPayers as $npiPayer) { ?>
                                                    <option value="<?php echo attr((string) $npiPayer['id']); ?>"><?php echo text($npiPayer['name'] !== '' ? $npiPayer['name'] : '#' . $npiPayer['id']); ?></option>
                                                <?php } ?>
                                            </select>
                                            <small class="form-text text-muted"><?php echo xlt("Saving a payer that already has a rule replaces it."); ?></small>
                                        </div>
                                        <div class="form-group">
                                            <label for="npiSource"><?php echo xlt("Source"); ?></label>
                                            <select class="form-control form-control-sm" id="npiSource" name="npiSource">
                                                <?php foreach ($npiSourceLabels as $npiSourceValue => $npiSourceLabel) { ?>
                                                    <option value="<?php echo attr($npiSourceValue); ?>"><?php echo text($npiSourceLabel); ?></option>
                                                <?php } ?>
                                            </select>
                                            <small class="form-text text-muted"><?php echo xlt("Provider or Facility falls back to the other NPI when the chosen one is blank."); ?></small>
                                        </div>
                                        <div class="form-group" id="npiValueGroup" style="display: none;">
                                            <label for="npiValue"><?php echo xlt("Custom NPI"); ?></label>
                                            <input type="text" class="form-control form-control-sm" id="npiValue" name="npiValue" maxlength="10" pattern="[0-9]{10}" inputmode="numeric" placeholder="<?php echo xla("10 digits"); ?>" />
                                        </div>
                                        <button type="submit" name="saveNpiOverride" class="btn btn-primary btn-sm"><?php echo xlt("Save"); ?></button>
                                        <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                    </form>
                                    <script>
                                        (function () {
                                            var source = document.getElementById('npiSource');
                                            var group = document.getElementById('npiValueGroup');
                                            var input = document.getElementById('npiValue');
                                            var custom = <?php echo js_escape(EligibilityNpiResolver::SOURCE_CUSTOM); ?>;
                                            function sync() {
                                                var isCustom = source.value === custom;
                                                group.style.display = isCustom ? '' : 'none';
                                                input.required = isCustom;
                                            }
                                            source.addEventListener('change', sync);
                                            sync();
                                        })();
                                    </script>
                                <?php } ?>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            </div>

            <h3 class="mt-3"><?php echo xlt("Background Services"); ?></h3>
            <div class="card mt-3">
                <div class="card-body p-0">
                    <table class="table table-striped mb-0">
                        <thead>
                            <tr>
                                <th scope="col"><?php echo xlt("Name"); ?></th>
                                <th scope="col"><?php echo xlt("Active"); ?></th>
                                <th scope="col"><?php echo xlt("Running"); ?></th>
                                <th scope="col"><?php echo xlt("Next Run"); ?></th>
                                <th scope="col"><?php echo xlt("Execute Interval"); ?></th>
                                <th scope="col"><?php echo xlt("Function"); ?></th>
                                <th scope="col"><?php echo xlt("Require Once"); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            foreach ($services as $service) {
                                ?>
                                <tr>
                                    <td><?php echo text(TypeCoerce::asString($service["name"] ?? '')); ?> - <?php echo text(TypeCoerce::asString($service["title"] ?? '')); ?></td>
                                    <td><?php echo text(TypeCoerce::asString($service["active"] ?? '')); ?></td>
                                    <td>
                                        <?php if (TypeCoerce::asInt($service["running"] ?? 0) === 1) { ?>
                                            <span class="text-danger font-weight-bold"><?php echo text(TypeCoerce::asString($service["running"])); ?></span>
                                        <?php } else { ?>
                                            <?php echo text(TypeCoerce::asString($service["running"] ?? '')); ?>
                                        <?php } ?>
                                    </td>
                                    <td><?php echo text(TypeCoerce::asString($service["next_run"] ?? '')); ?></td>
                                    <td><?php echo text(TypeCoerce::asString($service["execute_interval"] ?? '')); ?></td>
                                    <td><?php echo text(TypeCoerce::asString($service["function"] ?? '')); ?></td>
                                    <td><small><?php echo text(TypeCoerce::asString($service["require_once"] ?? '')); ?></small></td>
                                </tr>
                                <?php
                            }
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Create Partner Modal -->
            <div class="modal fade" id="createPartnerModal" tabindex="-1" role="dialog" aria-labelledby="createPartnerModalLabel" aria-hidden="true">
                <div class="modal-dialog" role="document">
                    <div class="modal-content">
                        <form method="post" action="setup.php">
                            <div class="modal-header">
                                <h5 class="modal-title" id="createPartnerModalLabel"><?php echo xlt("Create X12 Partner Record"); ?></h5>
                                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                                    <span aria-hidden="true">&times;</span>
                                </button>
                            </div>
                            <div class="modal-body">
                                <p><?php echo xlt("Enter your practice information below. This will create the X12 partner record needed for ClaimRev to process your claims."); ?></p>
                                <div class="form-group">
                                    <label for="partnerIdNumber"><?php echo xlt("Tax ID (ETIN)"); ?></label>
                                    <input type="text" class="form-control" id="partnerIdNumber" name="partnerIdNumber" placeholder="<?php echo xla("e.g. 123456789"); ?>" maxlength="15"/>
                                    <small class="form-text text-muted"><?php echo xlt("Your practice's federal tax ID number (EIN)."); ?></small>
                                </div>
                                <div class="form-group">
                                    <label for="partnerSenderId"><?php echo xlt("Submitter ID"); ?></label>
                                    <input type="text" class="form-control" id="partnerSenderId" name="partnerSenderId" placeholder="<?php echo xla("e.g. your account number"); ?>" maxlength="15"/>
                                    <small class="form-text text-muted"><?php echo xlt("Your ClaimRev account number. Used in ISA06 and GS02. Leave blank if unsure."); ?></small>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <input type="hidden" name="createPartner" value="1" />
                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                <button type="button" class="btn btn-secondary" data-dismiss="modal"><?php echo xlt("Cancel"); ?></button>
                                <button type="submit" class="btn btn-success"><?php echo xlt("Create"); ?></button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </body>
</html>
