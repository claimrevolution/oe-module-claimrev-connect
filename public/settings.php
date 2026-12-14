<?php

/**
 * Settings: how the module behaves. The values are the module's Globals
 * (Administration > Config > ClaimRev Connect); this page groups them,
 * explains them and checks them. See SettingsSchema.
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
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\Header;
use OpenEMR\Modules\ClaimRevConnector\AutomationUser;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\EligibilityNpiRepository;
use OpenEMR\Modules\ClaimRevConnector\EligibilityNpiResolver;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use OpenEMR\Modules\ClaimRevConnector\NpiValidator;
use OpenEMR\Modules\ClaimRevConnector\SettingsSchema;
use OpenEMR\Modules\ClaimRevConnector\SettingsStore;
use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;

$tab = "settings";

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill: ClaimRev Connect - Settings", xl("ClaimRev Connect - Settings"));
}

// Saving settings needs the same right core requires to edit Globals.
$canEdit = AclMain::aclCheckCore('admin', 'super');
$csrfScope = 'ClaimRevSettings';
$actionMessage = '';
$errorMessage = '';

// Active users: id => label for the Automation User, username => label for notification recipients.
$users = AutomationUser::userOptions();
unset($users['']);
$usersByName = [];
try {
    foreach (QueryUtils::fetchRecords("SELECT username, fname, lname FROM users WHERE active = 1 AND username <> '' ORDER BY lname, fname") as $userRow) {
        $username = TypeCoerce::asString($userRow['username'] ?? '');
        $name = trim(trim(TypeCoerce::asString($userRow['lname'] ?? '')) . ', ' . trim(TypeCoerce::asString($userRow['fname'] ?? '')), ', ');
        $usersByName[$username] = $name !== '' ? $name . ' (' . $username . ')' : $username;
    }
} catch (\Throwable $e) {
    error_log('ClaimRev Connect: listing users for Settings failed: ' . $e->getMessage());
}

$current = SettingsStore::current();
$fieldErrors = [];
$typed = [];
$openSection = null;

if (ModuleInput::isPostRequest()) {
    if (!CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token_form'), $csrfScope)) {
        CsrfUtils::csrfNotVerified();
    }
    if (ModuleInput::postExists('saveSettings')) {
        $section = ModuleInput::postString('section');
        $openSection = $section;
        if (!$canEdit) {
            $errorMessage = xlt("Only an administrator can change these settings.");
        } else {
            $result = SettingsSchema::validate($section, $_POST, $users, array_keys($usersByName));
            if ($result['errors'] !== []) {
                $fieldErrors = $result['errors'];
                $typed = $result['values'];
                $errorMessage = xlt("Nothing was saved. Fix the fields marked below.");
            } else {
                try {
                    $changed = SettingsStore::save(
                        $result['values'],
                        $current,
                        static function (string $key, string $old, string $new): void {
                            $logger = method_exists(EventAuditLogger::class, 'getInstance')
                                ? EventAuditLogger::getInstance()
                                : EventAuditLogger::instance();
                            $logger->newEvent(
                                'other',
                                TypeCoerce::asString(ModuleSession::get('authUser')),
                                TypeCoerce::asString(ModuleSession::get('authProvider')),
                                1,
                                'ClaimRev Connect setting ' . $key . " changed from '" . $old . "' to '" . $new . "'"
                            );
                        }
                    );
                    $actionMessage = $changed === [] ? xlt("No changes to save.") : xlt("Settings saved.");
                    $current = SettingsStore::current();
                } catch (\Throwable $e) {
                    error_log('ClaimRev Connect: saving settings failed: ' . $e->getMessage());
                    $errorMessage = xlt("The settings were not saved. Details are in the server error log.");
                }
            }
        }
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
                $errorMessage = xlt("The payer NPI override was not removed. If you just upgraded the module, click Run Upgrade on Setup and try again.");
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
                    $errorMessage = xlt("The payer NPI override was not saved. If you just upgraded the module, click Run Upgrade on Setup and try again.");
                }
            }
        }
    }
    if (ModuleInput::postExists('saveNpiOverride') || ModuleInput::postExists('deleteNpiOverride')) {
        $openSection = SettingsSchema::SECTION_ELIGIBILITY;
    }
}

// The rules table may not exist until the SQL upgrade runs; never let that blank the Settings page.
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

// What the fields show: what was just typed when a save failed, else the stored value.
$shown = array_merge($current, $typed);
$warnings = SettingsSchema::warnings($current);
$fields = SettingsSchema::fields();

// The sweep's next run, for the live hint.
$sweepNextRun = '';
try {
    $sweepRow = QueryUtils::fetchRecords("SELECT next_run FROM background_services WHERE name = 'ClaimRev_Elig_Sweep'");
    $sweepNextRun = TypeCoerce::asString($sweepRow[0]['next_run'] ?? '');
} catch (\Throwable $e) {
    error_log('ClaimRev Connect: reading the sweep schedule failed: ' . $e->getMessage());
}

/** A plain-words line under a field, from the current values. */
$liveHint = static function (string $key) use ($current, $sweepNextRun): string {
    $int = static fn (string $k, int $fallback): int => max(1, TypeCoerce::asInt($current[$k] ?? '', $fallback));
    switch ($key) {
        case GlobalConfig::CONFIG_AUTO_BILL_INTERVAL:
            return xl("Encounters marked Ready are billed within about") . ' ' . $int($key, 60) . ' ' . xl("minutes.");
        case GlobalConfig::CONFIG_AUTO_POST_MAX_PAGES:
            return xl("Up to") . ' ' . ($int($key, 5) * 50) . ' ' . xl("ERAs per run.");
        case GlobalConfig::CONFIG_ENABLE_RESULTS_ELIGIBILITY:
            return xl("A result checked today counts as current until") . ' ' . date('M j, Y', strtotime('+' . $int($key, 30) . ' days') ?: time()) . '.';
        case GlobalConfig::CONFIG_SWEEP_DAYS:
            if (($current[GlobalConfig::CONFIG_ENABLE_SWEEP] ?? '') === '') {
                return xl("The sweep is off.");
            }
            $next = SettingsSchema::nextSweep($sweepNextRun, SettingsSchema::weekdays($current[$key] ?? ''));
            $when = $next !== null ? date('D M j', strtotime($next) ?: time()) . ' ' . xl("around") . ' ' . date('H:i', strtotime($next) ?: time()) : xl("not scheduled");
            return xl("Next sweep") . ': ' . $when . '. ' . xl("It checks appointments in the next") . ' '
                . $int(GlobalConfig::CONFIG_SWEEP_LOOKAHEAD, 7) . ' ' . xl("days that have no result, or one older than") . ' '
                . $int(GlobalConfig::CONFIG_ENABLE_RESULTS_ELIGIBILITY, 30) . ' ' . xl("days.");
        default:
            return '';
    }
};

/** One field's control. */
$renderField = static function (string $key, array $field) use ($shown, $fieldErrors, $users, $usersByName, $liveHint): void {
    $value = $shown[$key] ?? '';
    $id = 'f_' . $key;
    $error = $fieldErrors[$key] ?? null;
    $invalid = $error !== null ? ' is-invalid' : '';
    echo '<div class="form-group mb-3">';
    switch ($field['type']) {
        case SettingsSchema::TYPE_SWITCH:
            echo '<div class="custom-control custom-switch">'
                . '<input type="checkbox" class="custom-control-input" id="' . attr($id) . '" name="' . attr($key) . '" value="1"' . ($value !== '' && $value !== '0' ? ' checked' : '') . '>'
                . '<label class="custom-control-label font-weight-bold" for="' . attr($id) . '">' . text(xl($field['label'])) . '</label></div>';
            break;
        case SettingsSchema::TYPE_NUMBER:
            echo '<label class="font-weight-bold mb-1" for="' . attr($id) . '">' . text(xl($field['label'])) . '</label>'
                . '<div class="input-group input-group-sm" style="max-width: 14rem;">'
                . '<input type="number" class="form-control' . $invalid . '" id="' . attr($id) . '" name="' . attr($key) . '" value="' . attr($value) . '"'
                . ' min="' . attr((string) ($field['min'] ?? 0)) . '" max="' . attr((string) ($field['max'] ?? 999999)) . '" step="1">'
                . (isset($field['unit']) ? '<div class="input-group-append"><span class="input-group-text">' . text(xl($field['unit'])) . '</span></div>' : '')
                . '</div>';
            break;
        case SettingsSchema::TYPE_USER:
            echo '<label class="font-weight-bold mb-1" for="' . attr($id) . '">' . text(xl($field['label'])) . '</label>'
                . '<select class="form-control form-control-sm' . $invalid . '" id="' . attr($id) . '" name="' . attr($key) . '" style="max-width: 24rem;">'
                . '<option value="">' . text(xl('(not set)')) . '</option>';
            if ($value !== '' && !array_key_exists($value, $users)) {
                echo '<option value="' . attr($value) . '" selected>' . text(xl('Inactive user') . ' #' . $value) . '</option>';
            }
            foreach ($users as $userId => $label) {
                echo '<option value="' . attr((string) $userId) . '"' . ((string) $userId === $value ? ' selected' : '') . '>' . text($label) . '</option>';
            }
            echo '</select>';
            break;
        case SettingsSchema::TYPE_USERS:
            $chosen = SettingsSchema::recipients($value);
            echo '<div class="font-weight-bold mb-1">' . text(xl($field['label'])) . '</div><div class="border rounded p-2' . ($error !== null ? ' border-danger' : '') . '" style="max-height: 10rem; overflow-y: auto; max-width: 24rem;">';
            foreach (array_diff($chosen, array_keys($usersByName)) as $missing) {
                echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="' . attr($key) . '[]" value="' . attr($missing) . '" checked id="' . attr($id . '_' . $missing) . '">'
                    . '<label class="form-check-label text-danger" for="' . attr($id . '_' . $missing) . '">' . text($missing) . ' (' . text(xl('not an active user')) . ')</label></div>';
            }
            foreach ($usersByName as $username => $label) {
                echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="' . attr($key) . '[]" value="' . attr($username) . '"' . (in_array($username, $chosen, true) ? ' checked' : '') . ' id="' . attr($id . '_' . $username) . '">'
                    . '<label class="form-check-label" for="' . attr($id . '_' . $username) . '">' . text($label) . '</label></div>';
            }
            echo '</div>';
            break;
        case SettingsSchema::TYPE_WEEKDAYS:
            $days = SettingsSchema::weekdays($value);
            echo '<div class="font-weight-bold mb-1">' . text(xl($field['label'])) . '</div><div>';
            foreach (SettingsSchema::WEEKDAYS as $dayNumber => $dayLabel) {
                $dayId = $id . '_' . $dayNumber;
                echo '<div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="' . attr($key) . '[]" value="' . attr((string) $dayNumber) . '"'
                    . (in_array($dayNumber, $days, true) ? ' checked' : '') . ' id="' . attr($dayId) . '"><label class="form-check-label" for="' . attr($dayId) . '">' . text(xl($dayLabel)) . '</label></div>';
            }
            echo '</div>';
            break;
        case SettingsSchema::TYPE_CLASSIFICATIONS:
            $chosen = SettingsSchema::classifications($value);
            echo '<div class="font-weight-bold mb-1">' . text(xl($field['label'])) . '</div><div>';
            $options = SettingsSchema::CLASSIFICATIONS;
            foreach (array_diff($chosen, array_keys($options)) as $extra) {
                $options[$extra] = $extra;
            }
            foreach ($options as $classValue => $classLabel) {
                $classId = $id . '_' . $classValue;
                echo '<div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="' . attr($key) . '[]" value="' . attr($classValue) . '"'
                    . (in_array($classValue, $chosen, true) ? ' checked' : '') . ' id="' . attr($classId) . '"><label class="form-check-label" for="' . attr($classId) . '">' . text(xl($classLabel)) . '</label></div>';
            }
            echo '</div>';
            break;
        case SettingsSchema::TYPE_CODES:
            echo '<label class="font-weight-bold mb-1" for="' . attr($id) . '">' . text(xl($field['label'])) . '</label>'
                . '<input type="text" class="form-control form-control-sm' . $invalid . '" id="' . attr($id) . '" name="' . attr($key) . '" value="' . attr($value) . '" style="max-width: 24rem;">';
            break;
    }
    if ($error !== null) {
        echo '<div class="invalid-feedback d-block">' . text(xl($error)) . '</div>';
    }
    if ($field['help'] !== '') {
        echo '<small class="form-text text-muted">' . text(xl($field['help'])) . '</small>';
    }
    $hint = $liveHint($key);
    if ($hint !== '') {
        echo '<small class="form-text text-info">' . text($hint) . '</small>';
    }
    echo '</div>';
};
?>
<html>
    <head>
        <title><?php echo xlt("ClaimRev Connect - Settings"); ?></title>
        <?php Header::setupHeader(); ?>
        <style>
            .claimrev-section > summary { list-style: none; }
            .claimrev-section > summary::-webkit-details-marker { display: none; }
            .claimrev-section > summary h6::before { content: "\25B8"; display: inline-block; width: 1.1em; transition: transform .15s; }
            .claimrev-section[open] > summary h6::before { transform: rotate(90deg); }
            .claimrev-section:not([open]) > summary { border-bottom: 0; }
        </style>
    </head>
    <body class="body_top">
        <div class="container-fluid">
            <?php require '../templates/navbar.php'; ?>

            <?php if ($actionMessage !== '') { ?>
                <div class="alert alert-success mt-3" role="alert"><?php echo $actionMessage; ?></div>
            <?php } ?>
            <?php if ($errorMessage !== '') { ?>
                <div class="alert alert-danger mt-3" role="alert"><?php echo $errorMessage; ?></div>
            <?php } ?>

            <h3 class="mt-3"><?php echo xlt("Settings"); ?></h3>
            <p class="text-muted small mb-3">
                <?php echo xlt("These are the module's settings from Administration > Config > ClaimRev Connect, grouped and explained. Changing them here or there changes the same values."); ?>
                <?php echo xlt("Connection settings (environment and sign-in keys) are on"); ?> <a href="setup.php"><?php echo xlt("Setup"); ?></a>.
                <?php if (!$canEdit) { ?>
                    <br><span class="text-warning"><?php echo xlt("You can view these settings. Ask an administrator to change them."); ?></span>
                <?php } ?>
            </p>

            <?php foreach (SettingsSchema::sections() as $section) {
                $sectionId = $section['id'];
                $sectionWarnings = $warnings[$sectionId] ?? [];
                $sectionErrors = array_intersect_key($fieldErrors, array_flip($section['fields']));
                $forced = $sectionWarnings !== [] || $sectionErrors !== [] || $openSection === $sectionId;
                ?>
                <details class="card mb-2 claimrev-section" id="<?php echo attr($sectionId); ?>"<?php echo $forced ? ' open data-claimrev-forced="1"' : ''; ?>>
                    <summary class="card-header d-flex justify-content-between align-items-center" style="cursor: pointer;">
                        <h6 class="mb-0 d-inline"><?php echo text(xl($section['title'])); ?></h6>
                        <span>
                            <?php if ($sectionWarnings !== []) { ?>
                                <span class="badge badge-warning"><?php echo xlt("Check"); ?></span>
                            <?php } ?>
                        </span>
                    </summary>
                    <div class="card-body">
                        <p class="small"><?php echo text(xl($section['intro'])); ?></p>
                        <?php foreach ($sectionWarnings as $warning) { ?>
                            <div class="alert alert-warning py-1 small"><?php echo text(xl($warning)); ?></div>
                        <?php } ?>
                        <form method="post" action="settings.php#<?php echo attr($sectionId); ?>" autocomplete="off">
                            <fieldset<?php echo $canEdit ? '' : ' disabled'; ?>>
                                <?php foreach ($section['fields'] as $key) {
                                    $renderField($key, $fields[$key]);
                                } ?>
                                <?php if ($canEdit) { ?>
                                    <button type="submit" name="saveSettings" value="1" class="btn btn-primary btn-sm"><?php echo xlt("Save"); ?></button>
                                <?php } ?>
                            </fieldset>
                            <input type="hidden" name="section" value="<?php echo attr($sectionId); ?>" />
                            <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken($csrfScope)); ?>" />
                        </form>

                        <?php if ($sectionId === SettingsSchema::SECTION_ELIGIBILITY) { ?>
                            <hr>
                            <h6 id="claimrev-npi"><?php echo xlt("Payer NPI overrides"); ?></h6>
                            <p class="small text-muted"><?php echo xlt("Eligibility checks normally send the facility NPI, or the provider NPI when Use Facility for Eligibility is off. Add a rule to send a different NPI to one payer. Rules apply to eligibility checks only, not claims."); ?></p>
                            <?php if ($npiOverridesUnavailable) { ?>
                                <p class="text-warning mb-0"><?php echo xlt("Payer NPI overrides could not be loaded. If you just upgraded the module, click Run Upgrade on Setup, under Background services, Maintenance."); ?></p>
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
                                                            <form method="post" action="settings.php#claimrev-npi" class="d-inline" onsubmit="return confirm(<?php echo attr_js(xl("Remove this payer NPI override? The payer will get the default NPI.")); ?>);">
                                                                <input type="hidden" name="npiInsuranceCompanyId" value="<?php echo attr((string) $npiRuleId); ?>" />
                                                                <button type="submit" name="deleteNpiOverride" class="btn btn-outline-danger btn-sm"><?php echo xlt("Delete"); ?></button>
                                                                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken($csrfScope)); ?>" />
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
                                    <form method="post" action="settings.php#claimrev-npi" autocomplete="off">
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
                                        <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfHelper::collectCsrfToken($csrfScope)); ?>" />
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
                        <?php } ?>
                    </div>
                </details>
            <?php } ?>
        </div>
        <script>
            (function () {
                var KEY = 'claimrev.settings.open';
                var saved = {};
                try { saved = JSON.parse(window.localStorage.getItem(KEY) || '{}') || {}; } catch (e) { saved = {}; }
                document.querySelectorAll('details.claimrev-section').forEach(function (d) {
                    if (!d.hasAttribute('data-claimrev-forced') && saved[d.id] === true) {
                        d.open = true;
                    }
                    var summary = d.querySelector(':scope > summary');
                    if (summary) {
                        summary.addEventListener('click', function () {
                            setTimeout(function () {
                                saved[d.id] = d.open;
                                try { window.localStorage.setItem(KEY, JSON.stringify(saved)); } catch (e) { /* not remembered */ }
                            }, 0);
                        });
                    }
                });
                var target = window.location.hash ? document.getElementById(window.location.hash.slice(1)) : null;
                if (target) {
                    for (var n = target; n; n = n.parentElement) {
                        if (n.tagName === 'DETAILS') { n.open = true; }
                    }
                    target.scrollIntoView({ block: 'start' });
                }
            })();
        </script>
    </body>
</html>
