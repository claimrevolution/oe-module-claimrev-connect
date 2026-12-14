<?php

/**
 * The Setup page's checklist: one pure check per item over gathered facts.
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
 * Each check reads only the facts array (SetupChecklistFacts::gather()) and
 * the links array (links()), and returns one item:
 * {key, status, title, detail, fix: {label, href}|{label, action}|null}.
 * A fact that could not be gathered is absent from the array, and any check
 * that needs it returns UNKNOWN ("couldn't check") instead of guessing.
 *
 * A fix with an `action` is a POST button on setup.php with that name; one
 * with an `href` is a link (an anchor on the Setup page, a module page, or a
 * webroot-prefixed core page).
 *
 * @phpstan-type Fix array{label: string, href?: string, action?: string}
 * @phpstan-type Item array{key: string, status: string, title: string, detail: string, fix: Fix|null}
 */
final class SetupChecklist
{
    public const PASS = 'pass';
    public const WARN = 'warn';
    public const FAIL = 'fail';
    public const INFO = 'info';
    public const UNKNOWN = 'unknown';

    /** setup.php POST button names a fix can use. */
    public const ACTION_TEST_CONNECTION = 'testConnection';
    public const ACTION_RUN_UPGRADE = 'runMigrations';
    public const ACTION_SET_DEFAULTS = 'backgroundService';
    public const ACTION_ACTIVATE_SERVICES = 'activateServices';
    public const ACTION_CHECK_NETWORK = 'checkNetwork';

    public const BASE_SERVICES = ['ClaimRev_Send', 'ClaimRev_Receive', 'ClaimRev_Elig_Send_Receive'];
    public const AUTO_BILL_SERVICE = 'ClaimRev_Auto_Bill';
    public const AUTO_POST_SERVICE = 'ClaimRev_Auto_Post';

    /** mod_claimrev_uploads statuses a person should look at. */
    public const UPLOAD_PROBLEM_STATUSES = [
        ClaimUpload::STATUS_UPLOAD_ERROR,
        ClaimUpload::STATUS_LOGIN_ERROR,
        ClaimUpload::STATUS_CLAIM_FILE_ERROR,
        ClaimUpload::STATUS_CHANGED_AFTER_UPLOAD,
    ];

    /** A waiting upload untouched for longer than this means nothing is sending. */
    public const WAITING_STUCK_MINUTES = 30;

    private const COULD_NOT_CHECK = "Couldn't check. Details are in the server error log.";

    /**
     * Every check, in display order.
     *
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return list<Item>
     */
    public static function evaluate(array $facts, array $links): array
    {
        return [
            self::signIn($facts, $links),
            self::network($facts, $links),
            self::environmentKey($facts, $links),
            self::partner($facts, $links),
            self::partnerSftp($facts, $links),
            self::payers($facts, $links),
            self::autoSend($facts, $links),
            self::services($facts, $links),
            self::backgroundRunning($facts, $links),
            self::database($facts, $links),
            self::automationUser($facts, $links),
            self::uploads($facts, $links),
        ];
    }

    /**
     * "N of M checks passing". INFO items are informational (or not
     * applicable) and are left out of M; UNKNOWN items count in M.
     *
     * @param list<Item> $items
     * @return array{passing: int, total: int}
     */
    public static function summary(array $items): array
    {
        $passing = 0;
        $total = 0;
        foreach ($items as $item) {
            if ($item['status'] === self::INFO) {
                continue;
            }
            $total++;
            if ($item['status'] === self::PASS) {
                $passing++;
            }
        }
        return ['passing' => $passing, 'total' => $total];
    }

    /**
     * Fix links. Core pages are webroot-prefixed (they exist on 7.0.2 and
     * later); module pages are relative to the module's public/ directory.
     *
     * @return array<string, string>
     */
    /** Setup page sections (the element ids the checklist links to). */
    public const SECTION_KEYS = 'claimrev-keys';
    public const SECTION_PARTNER = 'claimrev-partner';
    public const SECTION_SERVICES = 'claimrev-services';
    public const SECTION_NPI = 'claimrev-npi';
    /** The run URL, folded inside the services section. */
    public const ANCHOR_RUN_URL = 'claimrev-run-url';

    public const ANCHORS = [self::SECTION_KEYS, self::SECTION_PARTNER, self::SECTION_SERVICES, self::SECTION_NPI, self::ANCHOR_RUN_URL];

    /** Which checklist rows report on which Setup section. */
    private const SECTION_ROWS = [
        self::SECTION_KEYS => ['signIn', 'network', 'environmentKey'],
        self::SECTION_PARTNER => ['partner', 'partnerSftp'],
        self::SECTION_SERVICES => ['services', 'backgroundRunning', 'database'],
    ];

    /** Worst first; INFO says nothing about health. */
    private const SEVERITY = [self::FAIL => 4, self::WARN => 3, self::UNKNOWN => 2, self::PASS => 1];

    /**
     * Each Setup section's status: the worst of its checklist rows. A
     * section with no rows, or only INFO rows, is left out.
     *
     * @param list<array{key: string, status: string, title: string, detail: string, fix: array<string, string>|null}> $items
     * @return array<string, string> section id => PASS, UNKNOWN, WARN or FAIL
     */
    public static function sectionStatus(array $items): array
    {
        $byKey = array_column($items, 'status', 'key');
        $result = [];
        foreach (self::SECTION_ROWS as $section => $keys) {
            $worst = null;
            foreach ($keys as $key) {
                $status = $byKey[$key] ?? null;
                if ($status === null || !isset(self::SEVERITY[$status])) {
                    continue;
                }
                if ($worst === null || self::SEVERITY[$status] > self::SEVERITY[$worst]) {
                    $worst = $status;
                }
            }
            if ($worst !== null) {
                $result[$section] = $worst;
            }
        }
        return $result;
    }

    /** The section each Setup form button lives in. */
    private const POST_SECTIONS = [
        'saveZitadelKey' => self::SECTION_KEYS,
        'removeZitadelKey' => self::SECTION_KEYS,
        'useEnvironment' => self::SECTION_KEYS,
        'createPartner' => self::SECTION_PARTNER,
        'backgroundService' => self::SECTION_SERVICES,
        'runMigrations' => self::SECTION_SERVICES,
        'activateServices' => self::SECTION_SERVICES,
        'runUrlEnable' => self::SECTION_SERVICES,
        'runUrlRegenerate' => self::SECTION_SERVICES,
        'runUrlDisable' => self::SECTION_SERVICES,
        'runUrlRegister' => self::SECTION_SERVICES,
        'runUrlRefreshStatus' => self::SECTION_SERVICES,
        'runUrlUnregister' => self::SECTION_SERVICES,
        'saveNpiOverride' => self::SECTION_NPI,
        'deleteNpiOverride' => self::SECTION_NPI,
    ];

    /**
     * The section to open after a form post: the one whose button was used,
     * so its result (and a run URL secret, shown only once) is in view.
     *
     * @param array<array-key, mixed> $post
     */
    public static function sectionForPost(array $post): ?string
    {
        foreach (self::POST_SECTIONS as $name => $section) {
            if (array_key_exists($name, $post)) {
                return $section;
            }
        }
        return null;
    }

    public static function links(string $webroot): array
    {
        $root = rtrim($webroot, '/');
        return [
            'keys' => '#' . self::SECTION_KEYS,
            'partner' => '#' . self::SECTION_PARTNER,
            'globals' => $root . '/interface/super/edit_globals.php',
            'insurance' => $root . '/controller.php?practice_settings&insurance_company&action=list',
            'x12Partners' => $root . '/controller.php?practice_settings&x12_partner&action=list',
            'tracker' => 'x12Tracker.php',
            'runUrl' => '#' . self::ANCHOR_RUN_URL,
        ];
    }

    /** @return list<string> */
    public static function requiredServices(bool $autoBill, bool $autoPost): array
    {
        $names = self::BASE_SERVICES;
        if ($autoBill) {
            $names[] = self::AUTO_BILL_SERVICE;
        }
        if ($autoPost) {
            $names[] = self::AUTO_POST_SERVICE;
        }
        return $names;
    }

    /**
     * Table names created by table.sql, in file order, without duplicates.
     * Comment lines are skipped.
     *
     * @return list<string>
     */
    public static function tablesFromSql(string $sql): array
    {
        $tables = [];
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            if (preg_match('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $line, $m) === 1) {
                $tables[$m[1]] = true;
            }
        }
        return array_keys($tables);
    }

    // --- checks ----------------------------------------------------------

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function signIn(array $facts, array $links): array
    {
        $title = 'Sign-in';
        $key = 'signIn';
        if (!self::has($facts, 'environment', 'connectionTest')) {
            return self::unknown($key, $title);
        }
        $env = self::envLabel(TypeCoerce::asString($facts['environment']));
        $test = $facts['connectionTest'];
        $testButton = ['label' => 'Test connection', 'action' => self::ACTION_TEST_CONNECTION];
        if (!is_array($test)) {
            return self::item($key, self::UNKNOWN, $title, "Not tested yet. Click Test connection to sign in to $env now.", $testButton);
        }
        $testedEnv = ClaimRevEnvironment::normalize($test['environment'] ?? null);
        $at = TypeCoerce::asString($test['at'] ?? '');
        if ($testedEnv !== ClaimRevEnvironment::normalize($facts['environment'])) {
            return self::item(
                $key,
                self::UNKNOWN,
                $title,
                'The last test (' . $at . ') was for ' . self::envLabel($testedEnv) . ", not the active environment, $env. Click Test connection.",
                $testButton
            );
        }
        if (TypeCoerce::asBool($test['ok'] ?? false)) {
            return self::item($key, self::PASS, $title, "Signed in to $env. Last checked $at.", null);
        }
        $message = rtrim(trim(TypeCoerce::asString($test['message'] ?? '')), '.');
        $network = trim(TypeCoerce::asString($test['network'] ?? ''));
        return self::item(
            $key,
            self::FAIL,
            $title,
            "Signing in to $env failed" . ($message !== '' ? ": $message." : '.')
            . ($network !== '' ? " $network" : '') . " Last checked $at.",
            ['label' => 'Check the sign-in keys', 'href' => $links['keys'] ?? '#']
        );
    }

    /**
     * Whether this server can reach the active environment's hosts, from
     * the last on-demand network check (NetworkCheck). Judges only the
     * hosts the active environment uses, so an all-environments check
     * counts too.
     *
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function network(array $facts, array $links): array
    {
        $title = 'Network';
        $key = 'network';
        if (!self::has($facts, 'environment', 'networkCheck')) {
            return self::unknown($key, $title);
        }
        $active = ClaimRevEnvironment::normalize($facts['environment']);
        $env = self::envLabel($active);
        $button = ['label' => 'Check network', 'action' => self::ACTION_CHECK_NETWORK];
        $run = NetworkCheck::fromArray($facts['networkCheck']);
        if ($run === null) {
            return self::item(
                $key,
                self::UNKNOWN,
                $title,
                "Not checked yet. Click Check network to test whether this server can reach ClaimRev's hosts for $env.",
                $button
            );
        }
        $at = $run['at'];
        $results = NetworkCheck::resultsFor($run, $active);
        if ($results === []) {
            $scope = $run['scope'] === NetworkCheck::SCOPE_ALL ? 'other environments' : self::envLabel($run['scope']);
            return self::item(
                $key,
                self::UNKNOWN,
                $title,
                "The last network check ($at) was for $scope, not the active environment, $env. Click Check network.",
                $button
            );
        }
        $proxy = [];
        foreach ($run['proxy'] as $setting) {
            $proxy[] = $setting['name'] . '=' . $setting['value'];
        }
        $proxyNote = $proxy === [] ? '' : ' Proxy: ' . implode(', ', $proxy) . '.';
        $reachable = [];
        $failed = false;
        foreach ($results as $result) {
            if ($result['status'] === NetworkCheck::REACHABLE) {
                $reachable[] = $result['host'];
            } else {
                $failed = true;
            }
        }
        if (!$failed) {
            return self::item(
                $key,
                self::PASS,
                $title,
                'This server reaches ' . implode(', ', $reachable) . " for $env.$proxyNote Last checked $at.",
                $button
            );
        }
        return self::item(
            $key,
            self::FAIL,
            $title,
            NetworkCheck::diagnosis($results)
            . ($reachable === [] ? '' : ' Reachable: ' . implode(', ', $reachable) . '.')
            . $proxyNote . " Last checked $at.",
            $button
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function environmentKey(array $facts, array $links): array
    {
        $title = 'Environment has a key';
        $key = 'environmentKey';
        if (!self::has($facts, 'environment', 'activeHasKey', 'keyEnvironments', 'hasClientCredentials')) {
            return self::unknown($key, $title);
        }
        $active = ClaimRevEnvironment::normalize($facts['environment']);
        $env = self::envLabel($active);
        if (TypeCoerce::asBool($facts['activeHasKey'])) {
            return self::item($key, self::PASS, $title, "$env has a ZITADEL key.", null);
        }
        $others = [];
        foreach (is_array($facts['keyEnvironments']) ? $facts['keyEnvironments'] : [] as $other) {
            $code = ClaimRevEnvironment::canonical($other);
            if ($code !== null && $code !== $active) {
                $others[] = self::envLabel($code);
            }
        }
        $elsewhere = $others === [] ? '' : ' A key is stored for ' . implode(', ', $others)
            . ', which is not the active environment. Click Use this environment on its row if the module should use it.';
        $fix = ['label' => 'Load a key', 'href' => $links['keys'] ?? '#'];
        if (TypeCoerce::asBool($facts['hasClientCredentials'])) {
            $detail = "$env has no ZITADEL key and signs in with the Client ID and Client Secret from Globals.";
            return $others === []
                ? self::item($key, self::PASS, $title, $detail, null)
                : self::item($key, self::WARN, $title, $detail . $elsewhere, $fix);
        }
        return self::item(
            $key,
            self::FAIL,
            $title,
            "$env has no ZITADEL key and the Client ID and Client Secret in Globals are not set, so the module cannot sign in." . $elsewhere,
            $fix
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function partner(array $facts, array $links): array
    {
        $title = 'ClaimRev X12 partner';
        $key = 'partner';
        if (!self::has($facts, 'partnerExists')) {
            return self::unknown($key, $title);
        }
        if (TypeCoerce::asBool($facts['partnerExists'])) {
            return self::item($key, self::PASS, $title, 'The ClaimRev X12 partner record exists.', null);
        }
        return self::item(
            $key,
            self::FAIL,
            $title,
            'No X12 partner matches the X12 Partner Name setting, so claims cannot be billed to ClaimRev.',
            ['label' => 'Create partner record', 'href' => $links['partner'] ?? '#']
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function partnerSftp(array $facts, array $links): array
    {
        $title = 'Partner has no SFTP credentials';
        $key = 'partnerSftp';
        if (!self::has($facts, 'partnerSftp', 'repointBlocked')) {
            return self::unknown($key, $title);
        }
        $sftp = $facts['partnerSftp'];
        $hasCredentials = is_array($sftp)
            && (trim(TypeCoerce::asString($sftp['host'] ?? '')) !== '' || trim(TypeCoerce::asString($sftp['login'] ?? '')) !== '');
        $editPartner = ['label' => "Clear the partner's SFTP fields", 'href' => $links['x12Partners'] ?? '#'];
        $blocked = trim(TypeCoerce::asString($facts['repointBlocked'] ?? ''));
        if ($blocked !== '') {
            return self::item(
                $key,
                self::FAIL,
                $title,
                "Core's X12_SFTP service still points at the module's no-op file: $blocked"
                . ($hasCredentials ? ' Clear the SFTP host and login on the partner, then click Run Upgrade.' : ' Click Run Upgrade.'),
                $hasCredentials ? $editPartner : ['label' => 'Run Upgrade', 'action' => self::ACTION_RUN_UPGRADE]
            );
        }
        if ($hasCredentials) {
            return self::item(
                $key,
                self::WARN,
                $title,
                'The ClaimRev X12 partner has an SFTP host or login, so core would also SFTP claim files to it and ClaimRev would receive them twice. Clear the SFTP host and login on the partner.',
                $editPartner
            );
        }
        if (!is_array($sftp)) {
            return self::item($key, self::INFO, $title, 'Checked once the ClaimRev X12 partner exists.', null);
        }
        return self::item($key, self::PASS, $title, 'The ClaimRev X12 partner has no SFTP host or login.', null);
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function payers(array $facts, array $links): array
    {
        $title = 'Payers routed to ClaimRev';
        $key = 'payers';
        if (!self::has($facts, 'payers') || !is_array($facts['payers'])) {
            return self::unknown($key, $title);
        }
        $routed = TypeCoerce::asInt($facts['payers']['routed'] ?? 0);
        $total = TypeCoerce::asInt($facts['payers']['total'] ?? 0);
        $fix = ['label' => 'Insurance companies', 'href' => $links['insurance'] ?? '#'];
        if ($total === 0) {
            return self::item($key, self::WARN, $title, 'No active insurance companies are set up.', $fix);
        }
        if ($routed === 0) {
            return self::item(
                $key,
                self::WARN,
                $title,
                "None of the $total active insurance companies use the ClaimRev X12 partner as their default, so no claims go to ClaimRev.",
                $fix
            );
        }
        return self::item(
            $key,
            self::INFO,
            $title,
            "$routed of $total active insurance companies use the ClaimRev X12 partner as their default.",
            $fix
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function autoSend(array $facts, array $links): array
    {
        $title = 'Auto Send Claim Files';
        $key = 'autoSend';
        if (!self::has($facts, 'autoSend')) {
            return self::unknown($key, $title);
        }
        if (TypeCoerce::asBool($facts['autoSend'])) {
            return self::item($key, self::PASS, $title, 'Claim files are sent to ClaimRev automatically.', null);
        }
        return self::item(
            $key,
            self::WARN,
            $title,
            'Auto Send Claim Files is off, so claim files wait in the queue and are not sent. Turn it on under Globals > ClaimRev Connect.',
            ['label' => 'Open Globals', 'href' => $links['globals'] ?? '#']
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function services(array $facts, array $links): array
    {
        $title = 'Background services';
        $key = 'services';
        if (!self::has($facts, 'services', 'autoBill', 'autoPost') || !is_array($facts['services'])) {
            return self::unknown($key, $title);
        }
        $rows = $facts['services'];
        $missing = [];
        $inactive = [];
        foreach (self::requiredServices(TypeCoerce::asBool($facts['autoBill']), TypeCoerce::asBool($facts['autoPost'])) as $name) {
            if (!array_key_exists($name, $rows)) {
                $missing[] = $name;
            } elseif (!TypeCoerce::asBool($rows[$name])) {
                $inactive[] = $name;
            }
        }
        if ($missing === [] && $inactive === []) {
            return self::item($key, self::PASS, $title, 'All required ClaimRev background services are active.', null);
        }
        $parts = [];
        if ($missing !== []) {
            $parts[] = 'Missing: ' . implode(', ', $missing) . '.';
        }
        if ($inactive !== []) {
            $parts[] = 'Turned off: ' . implode(', ', $inactive) . '.';
        }
        return self::item(
            $key,
            self::WARN,
            $title,
            implode(' ', $parts),
            $inactive !== []
                ? ['label' => 'Turn them on', 'action' => self::ACTION_ACTIVATE_SERVICES]
                : ['label' => 'Set Defaults', 'action' => self::ACTION_SET_DEFAULTS]
        );
    }

    /**
     * ClaimRev_Send ran within BackgroundRunStatus::CHECKLIST_MINUTES.
     * OpenEMR runs background services only while someone is logged in,
     * unless cron (or the run URL) runs them.
     *
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function backgroundRunning(array $facts, array $links): array
    {
        $title = 'Background services are running';
        $key = 'backgroundRunning';
        if (!self::has($facts, 'sendLastRun')) {
            return self::unknown($key, $title);
        }
        $last = $facts['sendLastRun'];
        if (!is_array($last)) {
            return self::item(
                $key,
                self::WARN,
                $title,
                BackgroundRunStatus::SEND_SERVICE . ' is not set up, so claims are not sent.',
                ['label' => 'Set Defaults', 'action' => self::ACTION_SET_DEFAULTS]
            );
        }
        $at = TypeCoerce::asString($last['at'] ?? '');
        $minutes = TypeCoerce::asInt($last['minutesAgo'] ?? 0);
        $never = TypeCoerce::asBool($last['never'] ?? false);
        $runUrlOn = TypeCoerce::asBool($facts['runUrlEnabled'] ?? false);
        $runUrlLast = $facts['runUrlLastCall'] ?? null;
        $runUrlResult = is_array($runUrlLast) ? TypeCoerce::asString($runUrlLast['result'] ?? '') : '';
        if (!$never && $minutes <= BackgroundRunStatus::CHECKLIST_MINUTES) {
            if ($runUrlOn && in_array($runUrlResult, [RunEndpoint::RESULT_RAN_WITH_ERRORS, RunEndpoint::RESULT_ERROR], true)) {
                $callAt = is_array($runUrlLast) ? TypeCoerce::asInt($runUrlLast['at'] ?? 0) : 0;
                return self::item(
                    $key,
                    self::WARN,
                    $title,
                    BackgroundRunStatus::SEND_SERVICE . " last ran at $at, but the run URL's last call"
                        . ($callAt > 0 ? ' (' . date('Y-m-d H:i:s', $callAt) . ')' : '')
                        . ($runUrlResult === RunEndpoint::RESULT_ERROR ? ' failed' : ' ran with errors')
                        . '. Details are in the server error log.',
                    ['label' => 'Check the run URL', 'href' => $links['runUrl'] ?? '#claimrev-run-url']
                );
            }
            return self::item($key, self::PASS, $title, BackgroundRunStatus::SEND_SERVICE . " last ran at $at.", null);
        }
        $when = $never
            ? BackgroundRunStatus::SEND_SERVICE . ' has never run.'
            : BackgroundRunStatus::SEND_SERVICE . " last ran at $at, $minutes minutes ago.";
        $cron = TypeCoerce::asString($facts['cronLine'] ?? '');
        $fix = 'OpenEMR runs background services only while someone is logged in, unless cron runs them. '
            . ($cron !== ''
                ? 'Add this cron job for the web server user (e.g. apache or www-data): ' . $cron . ' '
                : "Add a cron job that runs OpenEMR's background services every minute. ")
            . ($runUrlOn
                ? 'The run URL is on, but nothing has called it recently: check the pinger and its last call below.'
                : "If you can't add cron, turn on the run URL below and have ClaimRev or an external pinger call it.");
        return self::item(
            $key,
            self::WARN,
            $title,
            $when . ' ' . $fix,
            ['label' => $runUrlOn ? 'Check the run URL' : 'Set up the run URL', 'href' => $links['runUrl'] ?? '#claimrev-run-url']
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function database(array $facts, array $links): array
    {
        $title = 'Database up to date';
        $key = 'database';
        if (!self::has($facts, 'missingTables', 'missingColumns', 'staleColumns')) {
            return self::unknown($key, $title);
        }
        $tables = self::stringList($facts['missingTables']);
        $columns = self::stringList($facts['missingColumns']);
        $stale = self::stringList($facts['staleColumns']);
        if ($tables === [] && $columns === [] && $stale === []) {
            return self::item($key, self::PASS, $title, 'All module tables and columns exist.', null);
        }
        $parts = [];
        if ($tables !== []) {
            $parts[] = 'Missing tables: ' . implode(', ', $tables) . '.';
        }
        if ($columns !== []) {
            $parts[] = 'Missing columns on ' . ClaimUploadRepository::TABLE . ': ' . implode(', ', $columns) . '.';
        }
        if ($stale !== []) {
            $parts[] = 'Columns not upgraded yet: ' . implode(', ', $stale) . '.';
        }
        return self::item(
            $key,
            self::FAIL,
            $title,
            implode(' ', $parts) . ' Click Run Upgrade.',
            ['label' => 'Run Upgrade', 'action' => self::ACTION_RUN_UPGRADE]
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function automationUser(array $facts, array $links): array
    {
        $title = 'Automation User';
        $key = 'automationUser';
        if (!self::has($facts, 'autoBill', 'autoPost')) {
            return self::unknown($key, $title);
        }
        $features = [];
        if (TypeCoerce::asBool($facts['autoBill'])) {
            $features[] = 'Auto-bill';
        }
        if (TypeCoerce::asBool($facts['autoPost'])) {
            $features[] = 'ERA auto-post';
        }
        if ($features === []) {
            return self::item($key, self::INFO, $title, 'Not needed: Auto-bill and ERA auto-post are off.', null);
        }
        if (!self::has($facts, 'automationUserId', 'automationUser')) {
            return self::unknown($key, $title);
        }
        $which = implode(' and ', $features);
        $user = $facts['automationUser'];
        if (is_string($user) && $user !== '') {
            return self::item($key, self::PASS, $title, "$which run as $user.", null);
        }
        $fix = ['label' => 'Open Globals', 'href' => $links['globals'] ?? '#'];
        $id = TypeCoerce::asInt($facts['automationUserId']);
        if ($id <= 0) {
            return self::item($key, self::FAIL, $title, "$which is on but the Automation User is not set, so it does not run.", $fix);
        }
        return self::item(
            $key,
            self::FAIL,
            $title,
            "The Automation User (user id $id) is not an active user, so $which does not run. Choose an active user under Globals > ClaimRev Connect.",
            $fix
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, string> $links
     * @return Item
     */
    public static function uploads(array $facts, array $links): array
    {
        $title = 'Uploads';
        $key = 'uploads';
        if (!self::has($facts, 'uploadErrors', 'uploadsWaitingStuck') || !is_array($facts['uploadErrors'])) {
            return self::unknown($key, $title);
        }
        $errorTotal = 0;
        $byStatus = [];
        foreach ($facts['uploadErrors'] as $status => $count) {
            $n = TypeCoerce::asInt($count);
            if ($n > 0) {
                $errorTotal += $n;
                $byStatus[] = $n . ' ' . $status;
            }
        }
        $stuck = TypeCoerce::asInt($facts['uploadsWaitingStuck']);
        if ($errorTotal === 0 && $stuck === 0) {
            return self::item($key, self::PASS, $title, 'No claim file uploads in error or stuck waiting.', null);
        }
        $parts = [];
        if ($errorTotal > 0) {
            $parts[] = $errorTotal . ' ' . ($errorTotal === 1 ? 'upload needs' : 'uploads need') . ' attention (' . implode(', ', $byStatus) . ').';
        }
        if ($stuck > 0) {
            $parts[] = $stuck . ' ' . ($stuck === 1 ? 'upload has' : 'uploads have') . ' been waiting for more than '
                . self::WAITING_STUCK_MINUTES . ' minutes.';
        }
        return self::item($key, self::WARN, $title, implode(' ', $parts), ['label' => 'Open X12 Tracker', 'href' => $links['tracker'] ?? '#']);
    }

    // --- helpers ---------------------------------------------------------

    /** @param array<string, mixed> $facts */
    private static function has(array $facts, string ...$keys): bool
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $facts)) {
                return false;
            }
        }
        return true;
    }

    private static function envLabel(string $env): string
    {
        $code = ClaimRevEnvironment::normalize($env);
        $name = ClaimRevEnvironment::name($code);
        // "Custom (D)" already carries its code.
        return str_ends_with($name, '(' . $code . ')') ? $name : $name . ' (' . $code . ')';
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $v) {
            $out[] = TypeCoerce::asString($v);
        }
        return $out;
    }

    /** @return Item */
    private static function unknown(string $key, string $title): array
    {
        return self::item($key, self::UNKNOWN, $title, self::COULD_NOT_CHECK, null);
    }

    /**
     * @param Fix|null $fix
     * @return Item
     */
    private static function item(string $key, string $status, string $title, string $detail, ?array $fix): array
    {
        return ['key' => $key, 'status' => $status, 'title' => $title, 'detail' => $detail, 'fix' => $fix];
    }
}
