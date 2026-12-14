<?php

/**
 * The Settings tab: which module settings it shows, in which section, with
 * which control, limits and explanation, and how a posted section is
 * checked and turned into the values stored in Globals.
 *
 * Pure: no database, no globals. The page passes the user lists in.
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
 * @phpstan-type Field array{label: string, type: string, help: string, min?: int, max?: int, unit?: string}
 * @phpstan-type Section array{id: string, title: string, intro: string, fields: list<string>}
 */
final class SettingsSchema
{
    public const SECTION_CLAIMS = 'claimrev-settings-claims';
    public const SECTION_ERAS = 'claimrev-settings-eras';
    public const SECTION_ELIGIBILITY = 'claimrev-settings-eligibility';
    public const SECTION_NOTIFY = 'claimrev-settings-notify';

    public const TYPE_SWITCH = 'switch';
    public const TYPE_NUMBER = 'number';
    public const TYPE_USER = 'user';
    public const TYPE_USERS = 'users';
    public const TYPE_WEEKDAYS = 'weekdays';
    public const TYPE_CLASSIFICATIONS = 'classifications';
    public const TYPE_CODES = 'codes';

    public const WARN_NO_USER_BILL = 'noUserBill';
    public const WARN_AUTO_SEND_OFF = 'autoSendOff';
    public const WARN_NO_USER_POST = 'noUserPost';
    public const WARN_SWEEP_NOT_SENT = 'sweepNotSent';
    public const WARN_TEST_MODE = 'testMode';

    /** ClaimRev's ERA classifications, in display order, with their labels. */
    public const CLASSIFICATIONS = [
        'Paid' => 'Paid',
        'PartiallyPaid' => 'Partially paid',
        'PatientResponsibility' => 'Patient responsibility',
        'Capitation' => 'Capitation',
        'PartiallyDenied' => 'Partially denied',
        'Denied' => 'Denied',
        'Pending' => 'Pending',
    ];

    /** 0 = Sunday, as date('w') and the sweep use. Listed Monday first. */
    public const WEEKDAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'];

    /** @return list<Section> */
    public static function sections(): array
    {
        return [
            [
                'id' => self::SECTION_CLAIMS,
                'title' => 'Claims & auto-billing',
                'intro' => 'Claim files you generate in Billing Manager, or that auto-billing generates, are uploaded to ClaimRev by a background service. '
                    . 'Auto-billing also generates the claims: mark an encounter Ready to bill (on the encounter or the fee sheet) and it is billed and sent without anyone opening Billing Manager.',
                'fields' => [
                    GlobalConfig::CONFIG_AUTO_SEND_CLAIM_FILES,
                    GlobalConfig::CONFIG_ENABLE_AUTO_BILL,
                    GlobalConfig::CONFIG_AUTOMATION_USER,
                    GlobalConfig::CONFIG_AUTO_BILL_INTERVAL,
                    GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS,
                ],
            ],
            [
                'id' => self::SECTION_ERAS,
                'title' => 'ERAs & auto-post',
                'intro' => 'ClaimRev classifies each ERA (paid, partially paid, denied and so on). ERA auto-post posts the ones in the classes you tick and holds the rest on the dashboard for someone to review. '
                    . 'Postings are recorded under the Automation User set in Claims & auto-billing.',
                'fields' => [
                    GlobalConfig::CONFIG_ENABLE_AUTO_POST,
                    GlobalConfig::CONFIG_AUTO_POST_CLASSIFICATIONS,
                    GlobalConfig::CONFIG_AUTO_POST_INTERVAL,
                    GlobalConfig::CONFIG_AUTO_POST_MAX_PAGES,
                    GlobalConfig::CONFIG_AUTO_POST_LOOKBACK_DAYS,
                ],
            ],
            [
                'id' => self::SECTION_ELIGIBILITY,
                'title' => 'Eligibility',
                'intro' => "Eligibility checks go to ClaimRev from the patient's eligibility card (Check now), from the Appointments page, and from the sweep, which checks upcoming appointments automatically.",
                'fields' => [
                    GlobalConfig::CONFIG_ENABLE_AUTO_SEND_ELIGIBILITY,
                    GlobalConfig::CONFIG_ENABLE_ELIGIBILITY_CARD,
                    GlobalConfig::CONFIG_ENABLE_CALENDAR_INDICATORS,
                    GlobalConfig::CONFIG_ENABLE_RESULTS_ELIGIBILITY,
                    GlobalConfig::CONFIG_ENABLE_SWEEP,
                    GlobalConfig::CONFIG_SWEEP_DAYS,
                    GlobalConfig::CONFIG_SWEEP_LOOKAHEAD,
                    GlobalConfig::CONFIG_USE_FACILITY_FOR_ELIGIBILITY,
                    GlobalConfig::CONFIG_SERVICE_TYPE_CODES,
                    GlobalConfig::CONFIG_BENEFIT_CODE_FILTER,
                ],
            ],
            [
                'id' => self::SECTION_NOTIFY,
                'title' => 'Notifications & housekeeping',
                'intro' => 'Messages from ClaimRev, the safety net that restarts stuck background services, and the module menu item.',
                'fields' => [
                    GlobalConfig::CONFIG_ENABLE_NOTIFICATIONS,
                    GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT,
                    GlobalConfig::CONFIG_ENABLE_WATCHDOG,
                    GlobalConfig::CONFIG_ENABLE_MENU,
                    GlobalConfig::CONFIG_ENABLE_TEST_MODE,
                ],
            ],
        ];
    }

    /** @return array<string, Field> */
    public static function fields(): array
    {
        return [
            GlobalConfig::CONFIG_AUTO_SEND_CLAIM_FILES => ['label' => 'Send claim files to ClaimRev automatically', 'type' => self::TYPE_SWITCH,
                'help' => 'Off: claim files wait in the X12 Tracker until someone sends them.'],
            GlobalConfig::CONFIG_ENABLE_AUTO_BILL => ['label' => 'Auto-billing', 'type' => self::TYPE_SWITCH,
                'help' => 'Bills encounters that someone has marked Ready to bill (on the encounter page or the fee sheet), as long as their charges have not changed since. Nothing is billed until a person marks it.'],
            GlobalConfig::CONFIG_AUTOMATION_USER => ['label' => 'Automation User', 'type' => self::TYPE_USER,
                'help' => 'Claims and ERA postings made automatically are recorded under this user. Required for auto-billing and ERA auto-post.'],
            GlobalConfig::CONFIG_AUTO_BILL_INTERVAL => ['label' => 'Bill Ready encounters every', 'type' => self::TYPE_NUMBER, 'min' => 5, 'max' => 1440, 'unit' => 'minutes',
                'help' => 'Send now on the dashboard bills them straight away.'],
            GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS => ['label' => 'Warn about encounters not marked Ready after', 'type' => self::TYPE_NUMBER, 'min' => 1, 'max' => 365, 'unit' => 'days',
                'help' => 'Encounters with charges but no Ready flag after this long are listed on the dashboard.'],

            GlobalConfig::CONFIG_ENABLE_AUTO_POST => ['label' => 'ERA auto-post', 'type' => self::TYPE_SWITCH,
                'help' => 'Post ERAs automatically when their classification is ticked below.'],
            GlobalConfig::CONFIG_AUTO_POST_CLASSIFICATIONS => ['label' => 'Post automatically when ClaimRev classifies the ERA as', 'type' => self::TYPE_CLASSIFICATIONS,
                'help' => 'Anything not ticked is held for review. Denied posts the denial and its adjustments with no review.'],
            GlobalConfig::CONFIG_AUTO_POST_INTERVAL => ['label' => 'Check for ERAs every', 'type' => self::TYPE_NUMBER, 'min' => 5, 'max' => 1440, 'unit' => 'minutes',
                'help' => ''],
            GlobalConfig::CONFIG_AUTO_POST_MAX_PAGES => ['label' => 'Pages of 50 ERAs per run', 'type' => self::TYPE_NUMBER, 'min' => 1, 'max' => 20,
                'help' => 'More pages catch up faster after a long gap; each run takes longer.'],
            GlobalConfig::CONFIG_AUTO_POST_LOOKBACK_DAYS => ['label' => 'First run looks back', 'type' => self::TYPE_NUMBER, 'min' => 1, 'max' => 365, 'unit' => 'days',
                'help' => 'Only used the first time. Later runs continue from where the last one stopped.'],

            GlobalConfig::CONFIG_ENABLE_AUTO_SEND_ELIGIBILITY => ['label' => 'Send eligibility checks', 'type' => self::TYPE_SWITCH,
                'help' => 'Required: without it, checks queued by the sweep and the Appointments page never leave OpenEMR. Check now on the card works either way.'],
            GlobalConfig::CONFIG_ENABLE_ELIGIBILITY_CARD => ['label' => "Eligibility card on the patient's dashboard", 'type' => self::TYPE_SWITCH, 'help' => ''],
            GlobalConfig::CONFIG_ENABLE_CALENDAR_INDICATORS => ['label' => 'Eligibility colours on the calendar', 'type' => self::TYPE_SWITCH,
                'help' => 'Can slow the calendar on very busy schedules.'],
            GlobalConfig::CONFIG_ENABLE_RESULTS_ELIGIBILITY => ['label' => 'Eligibility results stay good for', 'type' => self::TYPE_NUMBER, 'min' => 1, 'max' => 365, 'unit' => 'days',
                'help' => 'Older results show as stale, and the sweep checks them again.'],
            GlobalConfig::CONFIG_ENABLE_SWEEP => ['label' => 'Eligibility sweep', 'type' => self::TYPE_SWITCH,
                'help' => 'Checks upcoming appointments that have no result, or a stale one.'],
            GlobalConfig::CONFIG_SWEEP_DAYS => ['label' => 'Sweep on', 'type' => self::TYPE_WEEKDAYS,
                'help' => 'Every weekday catches appointments booked at short notice. Each run only checks what is missing or stale.'],
            GlobalConfig::CONFIG_SWEEP_LOOKAHEAD => ['label' => 'Sweep looks ahead', 'type' => self::TYPE_NUMBER, 'min' => 1, 'max' => 30, 'unit' => 'days', 'help' => ''],
            GlobalConfig::CONFIG_USE_FACILITY_FOR_ELIGIBILITY => ['label' => 'Send the facility as the requester', 'type' => self::TYPE_SWITCH,
                'help' => 'Off: the provider is the requester. Payer NPI overrides, below, change this for one payer.'],
            GlobalConfig::CONFIG_SERVICE_TYPE_CODES => ['label' => 'Service type codes', 'type' => self::TYPE_CODES,
                'help' => 'Comma-separated X12 service type codes to ask about (e.g. 30,98). Empty asks for the payer default.'],
            GlobalConfig::CONFIG_BENEFIT_CODE_FILTER => ['label' => 'Show only these benefit codes', 'type' => self::TYPE_CODES,
                'help' => 'Comma-separated (e.g. 1,6,A,B,C). Only changes what the card shows; empty shows everything.'],

            GlobalConfig::CONFIG_ENABLE_NOTIFICATIONS => ['label' => 'ClaimRev notifications', 'type' => self::TYPE_SWITCH,
                'help' => 'Delivers account notices from ClaimRev as OpenEMR messages.'],
            GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT => ['label' => 'Send them to', 'type' => self::TYPE_USERS, 'help' => ''],
            GlobalConfig::CONFIG_ENABLE_WATCHDOG => ['label' => 'Service watchdog', 'type' => self::TYPE_SWITCH,
                'help' => 'Restarts a ClaimRev background service stuck for 10 minutes. Leave on.'],
            GlobalConfig::CONFIG_ENABLE_MENU => ['label' => 'ClaimRev Connect in the main menu', 'type' => self::TYPE_SWITCH,
                'help' => 'Reload OpenEMR to see a change.'],
            GlobalConfig::CONFIG_ENABLE_TEST_MODE => ['label' => 'Test mode', 'type' => self::TYPE_SWITCH,
                'help' => 'Adds simulated ERAs to Payment Advice for demos and training. Never on a live site.'],
        ];
    }

    /** @return list<string> every setting the page shows */
    public static function keys(): array
    {
        $keys = [];
        foreach (self::sections() as $section) {
            array_push($keys, ...$section['fields']);
        }
        return $keys;
    }

    /**
     * Check one posted section. Values are only returned for the section's
     * own fields; a switch that was not posted is off.
     *
     * @param array<array-key, mixed> $post
     * @param array<string, string> $users id => label, active users (Automation User)
     * @param list<string> $usernames active usernames (notification recipients)
     * @return array{values: array<string, string>, errors: array<string, string>}
     */
    public static function validate(string $sectionId, array $post, array $users, array $usernames): array
    {
        $section = null;
        foreach (self::sections() as $candidate) {
            if ($candidate['id'] === $sectionId) {
                $section = $candidate;
            }
        }
        if ($section === null) {
            return ['values' => [], 'errors' => []];
        }

        $fields = self::fields();
        $values = [];
        $errors = [];
        foreach ($section['fields'] as $key) {
            $field = $fields[$key];
            $raw = $post[$key] ?? null;
            switch ($field['type']) {
                case self::TYPE_SWITCH:
                    $values[$key] = is_string($raw) && $raw !== '' && $raw !== '0' ? '1' : '';
                    break;
                case self::TYPE_NUMBER:
                    $text = is_string($raw) ? trim($raw) : '';
                    $min = $field['min'] ?? 0;
                    $max = $field['max'] ?? PHP_INT_MAX;
                    if (preg_match('/^\d{1,6}$/', $text) !== 1 || (int) $text < $min || (int) $text > $max) {
                        $errors[$key] = "Enter a whole number from $min to $max.";
                    }
                    $values[$key] = $text;
                    break;
                case self::TYPE_USER:
                    $id = is_string($raw) ? trim($raw) : '';
                    if ($id !== '' && !array_key_exists($id, $users)) {
                        $errors[$key] = 'Choose an active user.';
                    }
                    $values[$key] = $id;
                    break;
                case self::TYPE_USERS:
                    $chosen = self::stringList($raw);
                    $unknown = array_diff($chosen, $usernames);
                    if ($unknown !== []) {
                        $errors[$key] = 'Not an active user: ' . implode(', ', $unknown) . '.';
                    }
                    $values[$key] = implode(';', array_values(array_unique($chosen)));
                    break;
                case self::TYPE_WEEKDAYS:
                    $days = [];
                    foreach (self::stringList($raw) as $day) {
                        if (preg_match('/^[0-6]$/', $day) === 1) {
                            $days[(int) $day] = true;
                        }
                    }
                    $days = array_keys($days);
                    sort($days);
                    $values[$key] = implode(',', $days);
                    break;
                case self::TYPE_CLASSIFICATIONS:
                    $chosen = array_values(array_unique(self::stringList($raw)));
                    $known = array_values(array_intersect(array_keys(self::CLASSIFICATIONS), $chosen));
                    $extra = array_values(array_diff($chosen, array_keys(self::CLASSIFICATIONS)));
                    $values[$key] = implode(',', array_merge($known, $extra));
                    break;
                case self::TYPE_CODES:
                    $text = is_string($raw) ? trim($raw) : '';
                    $codes = $text === '' ? [] : array_map(trim(...), explode(',', $text));
                    foreach ($codes as $code) {
                        if (preg_match('/^[A-Za-z0-9]{1,3}$/', $code) !== 1) {
                            $errors[$key] = 'Use codes of 1 to 3 letters or digits, separated by commas.';
                            break;
                        }
                    }
                    $values[$key] = strtoupper(implode(',', $codes));
                    break;
            }
        }

        if (($values[GlobalConfig::CONFIG_ENABLE_SWEEP] ?? '') === '1' && ($values[GlobalConfig::CONFIG_SWEEP_DAYS] ?? '') === '') {
            $errors[GlobalConfig::CONFIG_SWEEP_DAYS] = 'Tick at least one day, or turn the sweep off.';
        }
        if (($values[GlobalConfig::CONFIG_ENABLE_NOTIFICATIONS] ?? '') === '1' && ($values[GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT] ?? 'x') === '') {
            $errors[GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT] = 'Choose at least one user, or turn notifications off.';
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * Settings that contradict each other, by section.
     *
     * @param array<string, string> $values the current values of every setting
     * @return array<string, array<string, string>> section id => warning id => message
     */
    public static function warnings(array $values): array
    {
        $on = static fn (string $key): bool => ($values[$key] ?? '') !== '' && ($values[$key] ?? '') !== '0';
        $noUser = ($values[GlobalConfig::CONFIG_AUTOMATION_USER] ?? '') === '';
        $warnings = [];
        if ($on(GlobalConfig::CONFIG_ENABLE_AUTO_BILL) && $noUser) {
            $warnings[self::SECTION_CLAIMS][self::WARN_NO_USER_BILL] = 'Auto-billing is on but no Automation User is set, so it is not running.';
        }
        if ($on(GlobalConfig::CONFIG_ENABLE_AUTO_BILL) && !$on(GlobalConfig::CONFIG_AUTO_SEND_CLAIM_FILES)) {
            $warnings[self::SECTION_CLAIMS][self::WARN_AUTO_SEND_OFF] = 'Auto-billing is on but claim files are not sent automatically: claims are generated and then wait.';
        }
        if ($on(GlobalConfig::CONFIG_ENABLE_AUTO_POST) && $noUser) {
            $warnings[self::SECTION_ERAS][self::WARN_NO_USER_POST] = 'ERA auto-post is on but no Automation User is set (Claims & auto-billing), so it is not running.';
        }
        if ($on(GlobalConfig::CONFIG_ENABLE_SWEEP) && !$on(GlobalConfig::CONFIG_ENABLE_AUTO_SEND_ELIGIBILITY)) {
            $warnings[self::SECTION_ELIGIBILITY][self::WARN_SWEEP_NOT_SENT] = 'The sweep is on but Send eligibility checks is off: the checks it queues never go out.';
        }
        if ($on(GlobalConfig::CONFIG_ENABLE_TEST_MODE)) {
            $warnings[self::SECTION_NOTIFY][self::WARN_TEST_MODE] = 'Test mode is on. Turn it off on a live site.';
        }
        return $warnings;
    }

    /** @return list<int> the stored sweep days; empty means the default */
    public static function weekdays(string $stored): array
    {
        $stored = trim($stored) === '' ? GlobalConfig::DEFAULT_SWEEP_DAYS : $stored;
        $days = [];
        foreach (explode(',', $stored) as $day) {
            $day = trim($day);
            if (preg_match('/^[0-6]$/', $day) === 1) {
                $days[(int) $day] = true;
            }
        }
        $days = array_keys($days);
        sort($days);
        return $days;
    }

    /** @return list<string> */
    public static function classifications(string $stored): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $stored)), static fn (string $c): bool => $c !== ''));
    }

    /** @return list<string> */
    public static function recipients(string $stored): array
    {
        return array_values(array_filter(array_map(trim(...), explode(';', $stored)), static fn (string $u): bool => $u !== ''));
    }

    /**
     * When the sweep next does something: the service runs once a day at
     * $nextRun's time, and acts only on the chosen weekdays.
     *
     * @param list<int> $days
     */
    public static function nextSweep(string $nextRun, array $days): ?string
    {
        if ($days === []) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $nextRun);
        if ($at === false) {
            return null;
        }
        for ($i = 0; $i < 7; $i++) {
            $candidate = $at->modify('+' . $i . ' days');
            if (in_array((int) $candidate->format('w'), $days, true)) {
                return $candidate->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }
        return $out;
    }
}
