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
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException;
    use OpenEMR\Modules\ClaimRevConnector\ClaimRevModuleSetup;
    use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
    use OpenEMR\Modules\ClaimRevConnector\EligibilityNpiRepository;
    use OpenEMR\Modules\ClaimRevConnector\EligibilityNpiResolver;
    use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
    use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
    use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
    use OpenEMR\Modules\ClaimRevConnector\NpiValidator;
    use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;
    use OpenEMR\Modules\ClaimRevConnector\ZitadelEnvironmentCheck;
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
    if (ModuleInput::postExists('deactivateSftp')) {
        ClaimRevModuleSetup::deactivateSftpService();
        $actionMessage = xlt("SFTP service has been deactivated.");
    }
    if (ModuleInput::postExists('reactivateSftp')) {
        ClaimRevModuleSetup::reactivateSftpService();
        $actionMessage = xlt("SFTP service has been reactivated.");
    }
    if (ModuleInput::postExists('backgroundService')) {
        ClaimRevModuleSetup::createBackGroundServices();
        $actionMessage = xlt("Background services have been reset to defaults.");
    }
    if (ModuleInput::postExists('runMigrations')) {
        ClaimRevModuleSetup::runMigrations();
        $actionMessage = xlt("Upgrade complete. New tables and services have been applied.");
    }
    if (ModuleInput::postExists('saveZitadelKey')) {
        try {
            ZitadelKeyStore::saveKeyFile(ModuleInput::postString('zitadelKeyJson'));
            // Prove the key end to end: token from ZITADEL, then an authenticated API call.
            try {
                ClaimRevApi::makeFromGlobals()->getDefaultAccount();
                $actionMessage = xlt("ZITADEL key saved and the connection to ClaimRev was verified.");
            } catch (ClaimRevAuthenticationException $e) {
                /** @var array<string, mixed> $globalsForHint */
                $globalsForHint = $GLOBALS;
                $hint = ZitadelEnvironmentCheck::mismatchHint(new GlobalConfig($globalsForHint));
                $errorMessage = xlt("ZITADEL key saved, but signing in to ClaimRev with it failed.")
                    . ($hint !== null ? '<br><strong>' . text($hint) . '</strong>' : '')
                    . '<br><small>' . text($e->getMessage()) . '</small>';
            } catch (\RuntimeException $e) {
                $errorMessage = xlt("ZITADEL key saved, but the connection test failed. Check the Connectivity tab, or contact ClaimRev support.")
                    . '<br><small>' . text($e->getMessage()) . '</small>';
            }
        } catch (\InvalidArgumentException $e) {
            $errorMessage = xlt("The ZITADEL key was not saved.") . ' ' . text($e->getMessage());
        }
    }
    if (ModuleInput::postExists('removeZitadelKey')) {
        ZitadelKeyStore::removeKey();
        $actionMessage = xlt("ZITADEL key removed. The module now uses the Client ID and Client Secret from Globals.");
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

            <div class="row mt-3">
                <div class="col-lg-6">
                    <?php $zitadelKeyInfo = ZitadelKeyStore::getKeyInfo(); ?>
                    <div class="card mb-3">
                        <div class="card-header">
                            <h6 class="mb-0"><?php echo xlt("ClaimRev Sign-In Key (ZITADEL)"); ?></h6>
                        </div>
                        <div class="card-body">
                            <?php if ($zitadelKeyInfo !== null) { ?>
                                <p class="text-success mb-2"><i class="fa fa-check"></i> <?php echo xlt("A ZITADEL key is configured. The module signs in to ClaimRev with it, and the Client ID / Client Secret in Globals are not used."); ?></p>
                                <ul class="small">
                                    <li><?php echo xlt("Key ID"); ?>: <?php echo text($zitadelKeyInfo['keyId']); ?></li>
                                    <li><?php echo xlt("Service User ID"); ?>: <?php echo text($zitadelKeyInfo['userId']); ?></li>
                                    <li><?php echo xlt("Key Expires"); ?>: <?php echo text($zitadelKeyInfo['keyExpires'] !== '' ? $zitadelKeyInfo['keyExpires'] : xl('Never')); ?></li>
                                    <li><?php echo xlt("Saved"); ?>: <?php echo text($zitadelKeyInfo['updatedAt']); ?></li>
                                </ul>
                                <form method="post" action="setup.php" class="d-inline" onsubmit="return confirm(<?php echo attr_js(xl("Remove the ZITADEL key? The module will go back to the Client ID and Client Secret in Globals.")); ?>);">
                                    <button type="submit" name="removeZitadelKey" class="btn btn-outline-danger btn-sm"><?php echo xlt("Remove Key"); ?></button>
                                    <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                </form>
                                <hr>
                                <p class="small text-muted mb-2"><?php echo xlt("To replace the key (e.g. after rotating it in the ClaimRev Portal), load the new key file below."); ?></p>
                            <?php } else { ?>
                                <p><?php echo xlt("If ClaimRev gave you a key file (cr-…-key.json), load it here. Sites without one keep using the Client ID and Client Secret in Globals."); ?></p>
                            <?php } ?>
                            <form method="post" action="setup.php" autocomplete="off">
                                <div class="form-group">
                                    <input type="file" class="form-control-file mb-2" id="zitadelKeyFile" accept=".json,application/json" />
                                    <textarea class="form-control text-monospace small" id="zitadelKeyJson" name="zitadelKeyJson" rows="4" spellcheck="false" placeholder="<?php echo xla("Choose the key file above, or paste its contents here"); ?>"></textarea>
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

                    <div class="card mb-3">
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

                    <div class="card mb-3">
                        <div class="card-header">
                            <h6 class="mb-0"><?php echo xlt("SFTP Background Service"); ?></h6>
                        </div>
                        <div class="card-body">
                            <?php
                            if (ClaimRevModuleSetup::couldSftpServiceCauseIssues()) {
                                echo "<p>" . xlt("The SFTP service is still activated to send claims. We have noticed that this service can cause our service not to work correctly. If you would like to deactivate it, click the following button. Note: if you're sending claims elsewhere through SFTP, this would stop that.") . "</p>";
                                ?>
                                <form method="post" action="setup.php">
                                    <button type="submit" name="deactivateSftp" class="btn btn-warning"><?php echo xlt("Deactivate"); ?></button>
                                    <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                </form>
                                <?php
                            } else {
                                echo "<p>" . xlt("The SFTP Service has been disabled, this is good and will prevent the service from working against sending your claims. However if you would like to reactivate it then click this button.") . "</p>";
                                ?>
                                <form method="post" action="setup.php">
                                    <button type="submit" name="reactivateSftp" class="btn btn-outline-secondary"><?php echo xlt("Reactivate"); ?></button>
                                    <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken('ClaimRevModule')); ?>" />
                                </form>
                                <?php
                            }
                            ?>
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
