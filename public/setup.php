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
    use OpenEMR\Modules\ClaimRevConnector\BackgroundRunStatus;
    use OpenEMR\Modules\ClaimRevConnector\Bootstrap;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevApiException;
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
    use OpenEMR\Modules\ClaimRevConnector\RunEndpoint;
    use OpenEMR\Modules\ClaimRevConnector\RunUrl;
    use OpenEMR\Modules\ClaimRevConnector\RunUrlRegistration;
    use OpenEMR\Modules\ClaimRevConnector\RunUrlSelfCheck;
    use OpenEMR\Modules\ClaimRevConnector\RunUrlStore;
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

// Never cached: a response can carry the run URL secret (shown once).
header('Cache-Control: no-store');

$actionMessage = '';
$errorMessage = '';
// Set by "Refresh status" on the Run URL card: ask ClaimRev now instead of using the 90-second cache.
$runUrlRefreshStatus = false;
// The run URL secret, set only in the response that generated it: shown once, never stored in the session.
$runUrlShownSecret = null;
// The run URL is HTTPS only: generating a secret or registering is refused unless this page came over HTTPS.
$runUrlPageHttps = RunEndpoint::isHttps($_SERVER);
$runUrlHttpsRequired = xl("The run URL needs this site to be served over HTTPS with a trusted certificate. Set up HTTPS first, or use cron.");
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
    $runUrlActions = ['runUrlEnable', 'runUrlRegenerate', 'runUrlDisable', 'runUrlRegister', 'runUrlUnregister', 'runUrlRefreshStatus'];
    if (array_filter($runUrlActions, static fn (string $a): bool => ModuleInput::postExists($a)) !== []) {
        // Run URL card. Never logs or echoes the secret except into the one-time display.
        try {
            $runUrlStore = new RunUrlStore();
            $runUrlCurrent = RunUrl::forThisSite();
            $runUrlOeGlobals = OEGlobalsBag::getInstance();
            $runUrlLabel = RunUrl::siteLabel(
                $runUrlOeGlobals->getString('openemr_name'),
                SetupChecklistFacts::siteId($runUrlOeGlobals->getString('OE_SITE_DIR'))
            );
            // Checks the URL and certificate first; signs in to ClaimRev only when it gets that far.
            $runUrlRegister = static function (string $url, #[\SensitiveParameter] string $secret) use ($runUrlLabel): array {
                return RunUrlRegistration::register(
                    $url,
                    $secret,
                    static fn (string $u): string => RunUrlSelfCheck::make()->check($u),
                    static fn (string $u, #[\SensitiveParameter] string $s): array => ClaimRevApi::makeFromGlobals(true)->registerRunner($u, $s, Bootstrap::MODULE_VERSION, $runUrlLabel)
                );
            };
            // Message for a register result; records the registration when it worked.
            $runUrlReport = static function (array $result, string $url) use ($runUrlStore, &$actionMessage, &$errorMessage): void {
                if ($result['outcome'] === RunUrlRegistration::OUTCOME_REGISTERED) {
                    $runUrlStore->saveRegistration($url, date('Y-m-d H:i:s'));
                    $actionMessage .= ($actionMessage !== '' ? ' ' : '') . xlt("Registered with ClaimRev. ClaimRev will call the run URL.")
                        . ($result['note'] !== '' ? '<br><small>' . text($result['note']) . '</small>' : '');
                } else {
                    $errorMessage .= ($errorMessage !== '' ? '<br>' : '') . xlt("Not registered with ClaimRev.") . ' ' . text($result['message']);
                }
            };
            $runUrlUnregister = static function (string $url): void {
                try {
                    ClaimRevApi::makeFromGlobals(true)->unregisterRunner($url);
                } catch (ClaimRevApiException $e) {
                    if ($e->httpStatusCode !== 404) {
                        throw $e;
                    }
                }
            };

            $runUrlNeedsHttps = ModuleInput::postExists('runUrlEnable') || ModuleInput::postExists('runUrlRegenerate') || ModuleInput::postExists('runUrlRegister');
            if ($runUrlNeedsHttps && !$runUrlPageHttps) {
                $errorMessage = text($runUrlHttpsRequired);
            } elseif (ModuleInput::postExists('runUrlEnable')) {
                if ($runUrlStore->isEnabled()) {
                    // Never a silent rotation: a second Turn on (another tab, a resubmitted form) changes nothing.
                    $errorMessage = xlt("The run URL is already on. To replace its secret, click Regenerate secret.");
                } else {
                    $runUrlShownSecret = $runUrlStore->enable();
                    $actionMessage = xlt("The run URL is on. Copy the secret below now: it is not shown again.");
                }
            } elseif (ModuleInput::postExists('runUrlRegenerate')) {
                $runUrlShownSecret = $runUrlStore->regenerate(time());
                $actionMessage = xlt("New secret generated. The old one keeps working for 10 minutes, then stops. Copy the new one below now: it is not shown again.");
                $runUrlRegistered = $runUrlStore->registration();
                if ($runUrlRegistered !== null) {
                    // ClaimRev holds the old secret: send it the new one. If that fails, the old one
                    // still works for 10 minutes; Re-register before then.
                    $runUrlReport($runUrlRegister($runUrlRegistered['runUrl'], $runUrlShownSecret), $runUrlRegistered['runUrl']);
                }
            } elseif (ModuleInput::postExists('runUrlDisable')) {
                $runUrlRegistered = $runUrlStore->registration();
                if ($runUrlRegistered !== null) {
                    try {
                        $runUrlUnregister($runUrlRegistered['runUrl']);
                    } catch (\Throwable $e) {
                        error_log('ClaimRev Connect: unregistering the run URL failed: ' . $e->getMessage());
                        $errorMessage = xlt("ClaimRev could not be told to stop calling the run URL. It is off here, so its calls are refused.");
                    }
                }
                $runUrlStore->disable();
                $actionMessage = xlt("The run URL is off and its secret is deleted.");
            } elseif (ModuleInput::postExists('runUrlRegister')) {
                $runUrlSecret = $runUrlStore->isEnabled() ? $runUrlStore->secret() : null;
                if ($runUrlSecret === null) {
                    $errorMessage = xlt("Turn on the run URL first. If it is on, click Regenerate secret.");
                } else {
                    $runUrlReport($runUrlRegister($runUrlCurrent, $runUrlSecret), $runUrlCurrent);
                }
            } elseif (ModuleInput::postExists('runUrlRefreshStatus')) {
                $runUrlRefreshStatus = true;
            } elseif (ModuleInput::postExists('runUrlUnregister')) {
                $runUrlRegistered = $runUrlStore->registration();
                if ($runUrlRegistered !== null) {
                    $runUrlUnregister($runUrlRegistered['runUrl']);
                }
                $runUrlStore->clearRegistration();
                $actionMessage = xlt("ClaimRev will stop calling the run URL.");
            }
        } catch (\Throwable $e) {
            error_log('ClaimRev Connect: run URL action failed: ' . get_class($e) . ': ' . $e->getMessage());
            $errorMessage = xlt("The run URL was not changed. If you just upgraded the module, click Run Upgrade and try again. Details are in the server error log.");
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

// Cron lines for this install (shown on the background services card).
$cronLines = null;
try {
    $cronGlobals = OEGlobalsBag::getInstance();
    $cronHasConsole = BackgroundRunStatus::hasConsoleCommand();
    $cronRoot = $cronGlobals->getString('fileroot');
    $cronSite = SetupChecklistFacts::siteId($cronGlobals->getString('OE_SITE_DIR'));
    $cronLines = [
        'plain' => BackgroundRunStatus::cronLine($cronHasConsole, $cronRoot, $cronSite),
        'docker' => BackgroundRunStatus::dockerCronLine($cronHasConsole, $cronRoot, $cronSite),
    ];
} catch (\Throwable $e) {
    error_log('oe-module-claimrev-connect: cron line unavailable: ' . $e->getMessage());
}

// Run URL card: stored state only, plus ClaimRev's Status when a registration is
// recorded. Fault-bounded so it never blanks the Setup page.
$runUrlCard = null;
try {
    $runUrlCardStore = new RunUrlStore();
    $runUrlCardRegistration = $runUrlCardStore->registration();
    $runUrlCardNow = time();
    $runUrlCard = [
        'enabled' => $runUrlCardStore->isEnabled(),
        'url' => RunUrl::forThisSite(),
        'lastCall' => $runUrlCardStore->lastCall(),
        'lastDenied' => $runUrlCardStore->lastDenied(),
        'graceUntil' => $runUrlCardStore->graceUntil($runUrlCardNow),
        'registration' => $runUrlCardRegistration,
        'status' => null,
    ];
    $runUrlCard['problems'] = RunUrl::problems($runUrlCard['url']);
    if ($runUrlCard['enabled'] && $runUrlCardRegistration !== null) {
        // ClaimRev's answer is reused for 90 seconds; "Refresh status" asks again.
        $runUrlCard['status'] = RunUrlRegistration::cachedStatus(
            $runUrlCardRegistration['runUrl'],
            static fn (string $u): array => ClaimRevApi::makeFromGlobals(true)->runnerStatus($u),
            static fn (string $u): ?array => $runUrlCardStore->cachedStatus($u, $runUrlCardNow),
            static function (string $u, array $status) use ($runUrlCardStore, $runUrlCardNow): void {
                $runUrlCardStore->saveStatus($u, $status, $runUrlCardNow);
            },
            $runUrlRefreshStatus
        );
    }
} catch (\Throwable $e) {
    error_log('ClaimRev Connect: loading the run URL card failed: ' . $e->getMessage());
}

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

// Folding sections. Each opens by itself when its checklist rows have a
// problem, or when the button just used lives in it (so its result, and a
// run URL secret shown only once, is in view). Otherwise the browser
// remembers what the user opened (see the script at the end).
$claimrevSectionStatus = $checklistItems !== null ? SetupChecklist::sectionStatus($checklistItems) : [];
$claimrevPostedSection = ModuleInput::isPostRequest() ? SetupChecklist::sectionForPost($_POST) : null;
$claimrevRunUrlOpen = ($runUrlCard !== null && $runUrlCard['enabled'])
    || array_filter(array_keys($_POST), static fn ($name): bool => is_string($name) && str_starts_with($name, 'runUrl')) !== [];
$claimrevSectionStart = static function (string $id, string $title, string $extraBadgesHtml = '') use ($claimrevSectionStatus, $claimrevPostedSection, $checklistBadges): void {
    $status = $claimrevSectionStatus[$id] ?? null;
    $problem = $status === SetupChecklist::FAIL || $status === SetupChecklist::WARN;
    $open = $problem || $claimrevPostedSection === $id;
    $badge = '';
    if ($status === SetupChecklist::PASS) {
        $badge = '<span class="badge badge-success">' . xlt("OK") . '</span>';
    } elseif ($status !== null) {
        [$badgeClass, $badgeLabel] = $checklistBadges[$status];
        $badge = '<span class="badge ' . attr($badgeClass) . '">' . text($badgeLabel) . '</span>';
    }
    echo '<details class="card mb-2 claimrev-section" id="' . attr($id) . '"'
        . ($open ? ' open data-claimrev-forced="1"' : '') . '>'
        . '<summary class="card-header d-flex justify-content-between align-items-center" style="cursor: pointer;">'
        . '<h6 class="mb-0 d-inline">' . text($title) . '</h6>'
        . '<span>' . $extraBadgesHtml . $badge . '</span>'
        . '</summary><div class="card-body">';
};
$claimrevSectionEnd = static function (): void {
    echo '</div></details>';
};

?>
<html>
    <head>
        <title><?php echo xlt("ClaimRev Connect - Setup"); ?></title>
        <?php Header::setupHeader(); ?>
        <style>
            .claimrev-section > summary { list-style: none; }
            .claimrev-section > summary::-webkit-details-marker { display: none; }
            .claimrev-section > summary h6::before { content: "\25B8"; display: inline-block; width: 1.1em; transition: transform .15s; }
            .claimrev-section[open] > summary h6::before { transform: rotate(90deg); }
            .claimrev-section:not([open]) > summary { border-bottom: 0; }
            #claimrev-run-url > summary { cursor: pointer; }
        </style>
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

            <div id="claimrev-sections" class="mt-3">
                    <?php
                    $zitadelKeys = ZitadelKeyStore::listKeys();
                    $activeEnvironment = ClaimRevEnvironment::active();
                    $claimrevSectionStart(
                        SetupChecklist::SECTION_KEYS,
                        xl("Sign-in keys (ZITADEL)"),
                        '<span class="badge badge-light border mr-1">' . text(xl(ClaimRevEnvironment::name($activeEnvironment))) . '</span>'
                    );
                    ?>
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
                    <?php $claimrevSectionEnd(); ?>

                    <?php $claimrevSectionStart(SetupChecklist::SECTION_PARTNER, xl("X12 partner record")); ?>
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
                    <?php $claimrevSectionEnd(); ?>

                    <?php
                    $claimrevSectionStart(
                        SetupChecklist::SECTION_SERVICES,
                        xl("Background services"),
                        $runUrlCard !== null && $runUrlCard['enabled'] ? '<span class="badge badge-light border mr-1">' . xlt("Run URL on") . '</span>' : ''
                    );
                    ?>
                        <div class="small">
                            <p class="mb-1"><?php echo xlt("OpenEMR runs background services (sending claims, picking up reports, auto-billing, posting ERAs) only while someone is logged in, unless something runs them on a schedule."); ?></p>
                            <?php if ($cronLines !== null) { ?>
                                <p class="mb-1 font-weight-bold"><?php echo xlt("Best: a cron job, every minute"); ?></p>
                                <p class="mb-1"><?php echo xlt("On the OpenEMR server, open the web server user's crontab (for example: sudo crontab -u apache -e, or www-data on Debian/Ubuntu) and add this line:"); ?></p>
                                <input type="text" readonly class="form-control form-control-sm text-monospace mb-2" value="<?php echo attr($cronLines['plain']); ?>" onclick="this.select();" aria-label="<?php echo xla("Cron line"); ?>" />
                                <p class="mb-1"><?php echo xlt("OpenEMR in Docker (the official image): add this to the host's crontab instead (sudo crontab -e), replacing <container> with the OpenEMR container's name from docker ps:"); ?></p>
                                <input type="text" readonly class="form-control form-control-sm text-monospace mb-2" value="<?php echo attr($cronLines['docker']); ?>" onclick="this.select();" aria-label="<?php echo xla("Docker cron line"); ?>" />
                                <p class="mb-3 text-muted"><?php echo xlt("Within a few minutes the checklist's Background services row turns green. Nothing else needs to be on."); ?></p>
                            <?php } ?>
                            <details class="border rounded p-2 mb-3" id="<?php echo attr(SetupChecklist::ANCHOR_RUN_URL); ?>"<?php echo $claimrevRunUrlOpen ? ' open' : ''; ?>>
                            <summary class="font-weight-bold"><?php echo xlt("No cron? Use the run URL"); ?>
                                <?php if ($runUrlCard !== null) { ?>
                                    <span class="badge <?php echo $runUrlCard['enabled'] ? 'badge-success' : 'badge-secondary'; ?> ml-1"><?php echo $runUrlCard['enabled'] ? xlt("On") : xlt("Off"); ?></span>
                                <?php } ?>
                            </summary>
                            <div class="mt-2">
                            <?php if ($runUrlCard === null) { ?>
                                <p class="text-warning mb-0"><?php echo xlt("The run URL settings could not be loaded. If you just upgraded the module, click Run Upgrade. Details are in the server error log."); ?></p>
                            <?php } else {
                                $runUrlHidden = '<input type="hidden" name="csrf_token_form" value="' . attr(CsrfHelper::collectCsrfToken('ClaimRevModule')) . '" />';
                                ?>
                                <p><?php echo xlt("If you can't add cron, ClaimRev (or any external pinger) can call this URL every few minutes instead. A call runs only the ClaimRev services that are due, and only with the secret."); ?></p>
                                <?php if (!$runUrlPageHttps) { ?>
                                    <div class="alert alert-warning py-1 mb-2"><?php echo text($runUrlHttpsRequired); ?></div>
                                <?php } ?>
                                <?php $runUrlHttpsOnly = $runUrlPageHttps ? '' : ' disabled'; ?>
                                <?php if (!$runUrlCard['enabled']) { ?>
                                    <form method="post" action="setup.php" class="mb-0">
                                        <button type="submit" name="runUrlEnable" class="btn btn-primary btn-sm"<?php echo $runUrlHttpsOnly; ?>><?php echo xlt("Turn on and generate a secret"); ?></button>
                                        <?php echo $runUrlHidden; ?>
                                    </form>
                                <?php } else { ?>
                                    <div class="form-group mb-2">
                                        <label class="mb-1 font-weight-bold" for="claimrevRunUrl"><?php echo xlt("Run URL"); ?></label>
                                        <input type="text" readonly class="form-control form-control-sm text-monospace" id="claimrevRunUrl" value="<?php echo attr($runUrlCard['url']); ?>" onclick="this.select();" />
                                    </div>
                                    <?php if ($runUrlCard['problems'] !== []) { ?>
                                        <div class="alert alert-warning py-1 mb-2">
                                            <?php echo xlt("ClaimRev can't call this URL:"); ?>
                                            <ul class="mb-0 pl-3">
                                                <?php foreach ($runUrlCard['problems'] as $runUrlProblem) { ?>
                                                    <li><?php echo text(xl(RunUrl::reason($runUrlProblem))); ?></li>
                                                <?php } ?>
                                            </ul>
                                            <?php echo xlt("Use cron, or a pinger inside your network, instead."); ?>
                                        </div>
                                    <?php } ?>

                                    <?php if ($runUrlShownSecret !== null) { ?>
                                        <div class="alert alert-info py-2 mb-2">
                                            <label class="mb-1 font-weight-bold" for="claimrevRunSecret"><?php echo xlt("Secret (shown once)"); ?></label>
                                            <input type="text" readonly class="form-control form-control-sm text-monospace" id="claimrevRunSecret" value="<?php echo attr($runUrlShownSecret); ?>" onclick="this.select();" autocomplete="off" />
                                            <small><?php echo xlt("Copy it now. It is stored encrypted and is not shown again; Regenerate secret replaces it."); ?></small>
                                        </div>
                                    <?php } else { ?>
                                        <p class="mb-2"><?php echo xlt("Secret"); ?>: <span class="text-muted"><?php echo xlt("set (hidden). Lost it? Regenerate it."); ?></span></p>
                                    <?php } ?>
                                    <?php if ($runUrlCard['graceUntil'] !== null) { ?>
                                        <p class="mb-2 text-muted"><?php echo xlt("The previous secret keeps working until"); ?> <?php echo text(date('Y-m-d H:i:s', $runUrlCard['graceUntil'])); ?>.</p>
                                    <?php } ?>

                                    <div class="border rounded p-2 mb-2">
                                        <strong><?php echo xlt("ClaimRev"); ?></strong>
                                        <?php $runUrlRegistered = $runUrlCard['registration']; ?>
                                        <?php if ($runUrlRegistered === null) { ?>
                                            <p class="mb-1"><?php echo xlt("Not registered. Register to have ClaimRev call the run URL every few minutes. This server first checks that ClaimRev would accept its certificate."); ?></p>
                                            <form method="post" action="setup.php" class="mb-0">
                                                <button type="submit" name="runUrlRegister" class="btn btn-outline-primary btn-sm"<?php echo $runUrlCard['problems'] !== [] || !$runUrlPageHttps ? ' disabled' : ''; ?>><?php echo xlt("Register with ClaimRev"); ?></button>
                                                <?php echo $runUrlHidden; ?>
                                            </form>
                                        <?php } else {
                                            $runUrlStatus = $runUrlCard['status'];
                                            ?>
                                            <p class="mb-1"><?php echo xlt("Registered"); ?> <?php echo text($runUrlRegistered['at']); ?>.
                                                <?php if ($runUrlRegistered['runUrl'] !== $runUrlCard['url']) { ?>
                                                    <br><span class="text-warning"><?php echo xlt("It was registered as"); ?> <span class="text-monospace"><?php echo text($runUrlRegistered['runUrl']); ?></span>. <?php echo xlt("Click Re-register to use the URL above."); ?></span>
                                                <?php } ?>
                                            </p>
                                            <?php if ($runUrlStatus === null || $runUrlStatus['state'] === RunUrlRegistration::STATUS_UNAVAILABLE) { ?>
                                                <p class="mb-1 text-muted"><?php echo xlt("ClaimRev status unavailable."); ?></p>
                                            <?php } elseif ($runUrlStatus['state'] === RunUrlRegistration::STATUS_NOT_ENABLED) { ?>
                                                <p class="mb-1 text-muted"><?php echo xlt("ClaimRev hasn't enabled this yet. Use an external pinger with the URL and secret."); ?></p>
                                            <?php } else { ?>
                                                <?php if ($runUrlStatus['paused']) { ?>
                                                    <div class="alert alert-danger py-1 mb-1">
                                                        <?php echo xlt("ClaimRev has paused calling this site"); ?><?php echo $runUrlStatus['lastError'] !== '' ? ': ' . text($runUrlStatus['lastError']) : '.'; ?>
                                                        <?php echo xlt("Fix the cause, then click Re-register."); ?>
                                                    </div>
                                                <?php } elseif (!$runUrlStatus['registered']) { ?>
                                                    <p class="mb-1 text-warning"><?php echo xlt("ClaimRev has no registration for this URL. Click Re-register."); ?></p>
                                                <?php } ?>
                                                <table class="table table-sm table-borderless mb-1">
                                                    <tr><td class="p-0 pr-2"><?php echo xlt("Last call by ClaimRev"); ?></td><td class="p-0"><?php echo text($runUrlStatus['lastPingAt'] !== '' ? $runUrlStatus['lastPingAt'] : xl('Not yet')); ?></td></tr>
                                                    <tr><td class="p-0 pr-2"><?php echo xlt("Last answer"); ?></td><td class="p-0"><?php echo text($runUrlStatus['lastStatusCode'] !== null ? (string) $runUrlStatus['lastStatusCode'] : '-'); ?></td></tr>
                                                    <?php if ($runUrlStatus['lastError'] !== '' && !$runUrlStatus['paused']) { ?>
                                                        <tr><td class="p-0 pr-2"><?php echo xlt("Last error"); ?></td><td class="p-0"><?php echo text($runUrlStatus['lastError']); ?></td></tr>
                                                    <?php } ?>
                                                    <tr><td class="p-0 pr-2"><?php echo xlt("Failures in a row"); ?></td><td class="p-0"><?php echo text((string) $runUrlStatus['consecutiveFailures']); ?></td></tr>
                                                </table>
                                            <?php } ?>
                                            <form method="post" action="setup.php" class="d-inline">
                                                <button type="submit" name="runUrlRegister" class="btn btn-outline-primary btn-sm"<?php echo $runUrlCard['problems'] !== [] || !$runUrlPageHttps ? ' disabled' : ''; ?>><?php echo xlt("Re-register"); ?></button>
                                                <?php echo $runUrlHidden; ?>
                                            </form>
                                            <form method="post" action="setup.php" class="d-inline">
                                                <button type="submit" name="runUrlRefreshStatus" class="btn btn-outline-secondary btn-sm"><?php echo xlt("Refresh status"); ?></button>
                                                <?php echo $runUrlHidden; ?>
                                            </form>
                                            <form method="post" action="setup.php" class="d-inline">
                                                <button type="submit" name="runUrlUnregister" class="btn btn-outline-secondary btn-sm"><?php echo xlt("Unregister"); ?></button>
                                                <?php echo $runUrlHidden; ?>
                                            </form>
                                        <?php } ?>
                                    </div>

                                    <?php
                                    $runUrlResultLabels = [
                                        RunEndpoint::RESULT_RAN => xl("ran"),
                                        RunEndpoint::RESULT_RAN_WITH_ERRORS => xl("ran with errors; see the server error log"),
                                        RunEndpoint::RESULT_ERROR => xl("the run failed; see the server error log"),
                                        RunEndpoint::RESULT_RATE_LIMITED => xl("too soon after the last run (429)"),
                                    ];
                                    $runUrlLastCall = $runUrlCard['lastCall'];
                                    $runUrlLastCallBad = $runUrlLastCall !== null && in_array($runUrlLastCall['result'], [RunEndpoint::RESULT_RAN_WITH_ERRORS, RunEndpoint::RESULT_ERROR], true);
                                    ?>
                                    <p class="mb-1"><?php echo xlt("Last call"); ?>:
                                        <?php if ($runUrlLastCall === null) { ?>
                                            <span class="text-muted"><?php echo xlt("none yet"); ?></span>
                                        <?php } else { ?>
                                            <?php echo text(date('Y-m-d H:i:s', $runUrlLastCall['at'])); ?>
                                            <?php echo xlt("from"); ?> <?php echo text($runUrlLastCall['address']); ?>
                                            <span class="<?php echo $runUrlLastCallBad ? 'text-danger' : ''; ?>">(<?php echo text($runUrlResultLabels[$runUrlLastCall['result']] ?? $runUrlLastCall['result']); ?>)</span>
                                        <?php } ?>
                                    </p>
                                    <p class="mb-2"><?php echo xlt("Last refused call"); ?>:
                                        <?php if ($runUrlCard['lastDenied'] === null) { ?>
                                            <span class="text-muted"><?php echo xlt("none"); ?></span>
                                        <?php } else { ?>
                                            <?php echo text(date('Y-m-d H:i:s', $runUrlCard['lastDenied']['at'])); ?>
                                            <?php echo xlt("from"); ?> <?php echo text($runUrlCard['lastDenied']['address']); ?>
                                            (<?php echo xlt("wrong or missing secret"); ?>)
                                        <?php } ?>
                                    </p>

                                    <details class="mb-2">
                                        <summary><?php echo xlt("Use an external pinger instead"); ?></summary>
                                        <p class="mt-1 mb-1"><?php echo xlt("Have it POST to the run URL every 5 minutes with the secret in a header (never in the URL):"); ?></p>
                                        <pre class="bg-light p-1 mb-1 small"><?php echo text('curl -fsS -X POST -H "' . RunEndpoint::HEADER_AUTHORIZATION . ': Bearer <secret>" ' . $runUrlCard['url']); ?></pre>
                                        <p class="mb-0"><?php echo xlt("Or sign each call: header X-ClaimRev-Timestamp (unix seconds) and X-ClaimRev-Signature = lowercase hex HMAC-SHA256 of timestamp, newline, POST, newline, the URL path with its query string, keyed with the secret text. Answers: 202 accepted and running (the outcome shows above as the last call), 429 called again within 60 seconds, 403 wrong secret, 503 off."); ?></p>
                                    </details>

                                    <form method="post" action="setup.php" class="d-inline" onsubmit="return confirm(<?php echo attr_js(xl("Replace the secret? The old one keeps working for 10 minutes; pingers using it stop working after that until they get the new one.")); ?>);">
                                        <button type="submit" name="runUrlRegenerate" class="btn btn-outline-secondary btn-sm"<?php echo $runUrlHttpsOnly; ?>><?php echo xlt("Regenerate secret"); ?></button>
                                        <?php echo $runUrlHidden; ?>
                                    </form>
                                    <form method="post" action="setup.php" class="d-inline" onsubmit="return confirm(<?php echo attr_js(xl("Turn off the run URL? Its secret is deleted, and ClaimRev is asked to stop calling it.")); ?>);">
                                        <button type="submit" name="runUrlDisable" class="btn btn-outline-danger btn-sm"><?php echo xlt("Turn off"); ?></button>
                                        <?php echo $runUrlHidden; ?>
                                    </form>
                                <?php } ?>
                            <?php } ?>
                            </div>
                            </details>

                            <p class="mb-1 font-weight-bold"><?php echo xlt("Maintenance"); ?></p>
                            <p><?php echo xlt("If the ClaimRev background services look wrong, Set Defaults re-creates their records. Run Upgrade applies the module's database changes after an update."); ?></p>
                            <form method="post" action="setup.php" class="d-inline">
                                <button type="submit" name="backgroundService" class="btn btn-primary"><?php echo xlt("Set Defaults"); ?></button>
                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                            </form>
                            <form method="post" action="setup.php" class="d-inline ml-2">
                                <button type="submit" name="runMigrations" class="btn btn-secondary"><?php echo xlt("Run Upgrade"); ?></button>
                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                            </form>

                            <details class="mt-3">
                                <summary><?php echo xlt("Service list"); ?></summary>
                                <div class="table-responsive mt-2">
                    <table class="table table-sm table-striped mb-0">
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
                            </details>
                        </div>
                    <?php $claimrevSectionEnd(); ?>

                    <?php
                    $claimrevSectionStart(
                        SetupChecklist::SECTION_NPI,
                        xl("Payer NPI overrides"),
                        $npiOverridesUnavailable ? '' : '<span class="badge badge-light border mr-1">' . text((string) count($npiOverrides)) . '</span>'
                    );
                    ?>
                            <p class="small text-muted"><?php echo xlt("Eligibility checks normally send the facility NPI, or the provider NPI when Use Facility for Eligibility is off. Add a rule to send a different NPI to one payer. Rules apply to eligibility checks only, not claims."); ?></p>
                            <?php if ($npiOverridesUnavailable) { ?>
                                <p class="text-warning mb-0"><?php echo xlt("Payer NPI overrides could not be loaded. If you just upgraded the module, click Run Upgrade under Background services, Maintenance."); ?></p>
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
                    <?php $claimrevSectionEnd(); ?>
            </div>

            <script>
                (function () {
                    var KEY = 'claimrev.setup.open';
                    var saved = {};
                    try { saved = JSON.parse(window.localStorage.getItem(KEY) || '{}') || {}; } catch (e) { saved = {}; }
                    function store() {
                        try { window.localStorage.setItem(KEY, JSON.stringify(saved)); } catch (e) { /* private mode: just don't remember */ }
                    }
                    document.querySelectorAll('details.claimrev-section, #claimrev-run-url').forEach(function (d) {
                        if (!d.hasAttribute('data-claimrev-forced') && saved[d.id] === true) {
                            d.open = true;
                        }
                        var summary = d.querySelector(':scope > summary');
                        if (summary) {
                            // Only a user's click is remembered, not a section that opened itself.
                            summary.addEventListener('click', function () {
                                setTimeout(function () { saved[d.id] = d.open; store(); }, 0);
                            });
                        }
                    });
                    // Checklist links (#claimrev-...) open their section, and any fold around it.
                    function reveal(id) {
                        var el = document.getElementById(id);
                        if (!el) { return; }
                        for (var n = el; n; n = n.parentElement) {
                            if (n.tagName === 'DETAILS') { n.open = true; }
                        }
                        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                    document.querySelectorAll('a[href^="#claimrev-"]').forEach(function (a) {
                        a.addEventListener('click', function (e) {
                            e.preventDefault();
                            reveal(a.getAttribute('href').slice(1));
                        });
                    });
                    if (window.location.hash.indexOf('#claimrev-') === 0) {
                        reveal(window.location.hash.slice(1));
                    }
                })();
            </script>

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
