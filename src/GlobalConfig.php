<?php

/**
 * Bootstrap custom module skeleton.  This file is an example custom module that can be used
 * to create modules that can be utilized inside the OpenEMR system.  It is NOT intended for
 * production and is intended to serve as the barebone requirements you need to get started
 * writing modules that can be installed and used in OpenEMR.
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 *
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Services\Globals\GlobalSetting;

class GlobalConfig
{
    public const CONFIG_OPTION_ENVIRONMENT = 'oe_claimrev_config_environment';
    public const CONFIG_OPTION_CLIENTID = 'oe_claimrev_config_clientid';
    public const CONFIG_OPTION_CLIENTSECRET = 'oe_claimrev_config_clientsecret';
    public const CONFIG_OPTION_SCOPE = 'oe_claimrev_config_scope';
    public const CONFIG_OPTION_AUTHORITY = 'oe_claimrev_config_authority';

    public const CONFIG_AUTO_SEND_CLAIM_FILES = 'oe_claimrev_config_auto_send_claim_files';
    public const CONFIG_ENABLE_MENU = "oe_claimrev_config_add_menu_button";
    public const CONFIG_SERVICE_TYPE_CODES = "oe_claimrev_config_service_type_codes";
    public const CONFIG_ENABLE_ELIGIBILITY_CARD = "oe_claimrev_config_add_eligibility_card";
    public const CONFIG_USE_FACILITY_FOR_ELIGIBILITY = "oe_claimrev_config_use_facility_for_eligibility";
    public const CONFIG_ENABLE_RESULTS_ELIGIBILITY = "oe_claimrev_eligibility_results_age";
    public const CONFIG_ENABLE_AUTO_SEND_ELIGIBILITY = "oe_claimrev_send_eligibility";
    public const CONFIG_X12_PARTNER_NAME = "oe_claimrev_x12_partner_name";
    public const CONFIG_ENABLE_WATCHDOG = "oe_claimrev_enable_watchdog";
    public const CONFIG_ENABLE_NOTIFICATIONS = "oe_claimrev_enable_notifications";
    public const CONFIG_NOTIFICATION_RECIPIENT = "oe_claimrev_notification_recipient";
    public const CONFIG_BENEFIT_CODE_FILTER = "oe_claimrev_benefit_code_filter";
    public const CONFIG_OPTION_PORTAL_URL = "oe_claimrev_config_portal_url";
    public const CONFIG_OPTION_DEV_API_URL = 'oe_claimrev_config_dev_api_url';
    public const CONFIG_OPTION_DEV_SCOPE = 'oe_claimrev_config_dev_scope';
    public const CONFIG_OPTION_DEV_AUTHORITY = 'oe_claimrev_config_dev_authority';
    public const CONFIG_OPTION_DEV_ZITADEL_AUTHORITY = 'oe_claimrev_config_dev_zitadel_authority';
    public const CONFIG_OPTION_DEV_ZITADEL_PROJECT = 'oe_claimrev_config_dev_zitadel_project';
    public const CONFIG_ENABLE_TEST_MODE = 'oe_claimrev_enable_test_mode';
    public const CONFIG_ENABLE_SWEEP = 'oe_claimrev_enable_sweep';
    public const CONFIG_SWEEP_DAYS = 'oe_claimrev_sweep_days';
    /** Every weekday, so a short-notice booking is checked before the visit. */
    public const DEFAULT_SWEEP_DAYS = '1,2,3,4,5';
    public const CONFIG_SWEEP_LOOKAHEAD = 'oe_claimrev_sweep_lookahead';
    public const CONFIG_ENABLE_CALENDAR_INDICATORS = 'oe_claimrev_enable_calendar_indicators';

    public const CONFIG_ENABLE_AUTO_BILL = 'oe_claimrev_enable_auto_bill';
    public const CONFIG_AUTO_BILL_INTERVAL = 'oe_claimrev_auto_bill_interval';
    public const CONFIG_AUTO_BILL_UNFLAGGED_DAYS = 'oe_claimrev_auto_bill_unflagged_days';
    public const CONFIG_ENABLE_AUTO_POST = 'oe_claimrev_enable_auto_post';
    public const CONFIG_AUTO_POST_INTERVAL = 'oe_claimrev_auto_post_interval';
    public const CONFIG_AUTO_POST_CLASSIFICATIONS = 'oe_claimrev_auto_post_classifications';
    public const CONFIG_AUTO_POST_MAX_PAGES = 'oe_claimrev_auto_post_max_pages';
    public const CONFIG_AUTO_POST_LOOKBACK_DAYS = 'oe_claimrev_auto_post_lookback_days';
    public const CONFIG_AUTOMATION_USER = 'oe_claimrev_automation_user';

    private readonly CryptoGen $cryptoGen;

    /**
     * @param array<string, mixed> $globalsArray
     */
    public function __construct(private array $globalsArray)
    {
        $crypto = ServiceContainer::getCrypto();
        if (!$crypto instanceof CryptoGen) {
            throw new \RuntimeException('ServiceContainer::getCrypto() did not return a CryptoGen instance');
        }
        $this->cryptoGen = $crypto;
    }

    /**
     * Returns true if all of the settings have been configured.  Otherwise it returns false.
     *
     * Credentials are either a ZITADEL key (Setup tab) or the B2C client ID + secret.
     */
    public function isConfigured(): bool
    {
        $environment = $this->getGlobalSetting(self::CONFIG_OPTION_ENVIRONMENT);
        if ($environment === null || $environment === '') {
            return false;
        }
        return $this->usesZitadel() || $this->hasClientCredentials();
    }

    /** True when the B2C Client ID and Client Secret globals are both set (not that they are right). */
    public function hasClientCredentials(): bool
    {
        foreach ([self::CONFIG_OPTION_CLIENTID, self::CONFIG_OPTION_CLIENTSECRET] as $key) {
            $value = $this->getGlobalSetting($key);
            if ($value === null || $value === '') {
                return false;
            }
        }
        return true;
    }

    /** This configuration as if $environment were the active environment; this one is unchanged. */
    public function withEnvironment(string $environment): self
    {
        $config = clone $this;
        $config->globalsArray[self::CONFIG_OPTION_ENVIRONMENT] = $environment;
        return $config;
    }

    /**
     * True when a ZITADEL key is stored for this environment. A stored key
     * takes precedence over the B2C client ID / secret, so a site switches by
     * adding the key and switches back by removing it. Keys are per
     * environment: an environment without one uses the client ID / secret.
     */
    public function usesZitadel(): bool
    {
        return ZitadelKeyStore::hasKey(ClaimRevEnvironment::normalize($this->getEnvironment()));
    }

    public function getClientId(): mixed
    {
        return $this->getGlobalSetting(self::CONFIG_OPTION_CLIENTID);
    }

    public function getClientSecret(): string|false
    {
        $encryptedValue = $this->getGlobalSetting(self::CONFIG_OPTION_CLIENTSECRET);
        return $this->cryptoGen->decryptStandard(is_string($encryptedValue) ? $encryptedValue : null);
    }

    private const URL_CONFIGS = [
        'scope' => [
            'P' => 'https://portalclaimrev.onmicrosoft.com/portal/api/.default',
            'S' => 'https://stagingclaimrevcom.onmicrosoft.com/portal/api/.default',
        ],
        'authority' => [
            'P' => 'https://portalclaimrev.b2clogin.com/portalclaimrev.onmicrosoft.com/B2C_1_sign-in-service/oauth2/v2.0/token',
            'S' => 'https://stagingclaimrevcom.b2clogin.com/stagingclaimrevcom.onmicrosoft.com/B2C_1_sign-in-service/oauth2/v2.0/token',
        ],
        // ZITADEL instance (issuer) and the ClaimRev API project whose id is the token audience.
        'zitadel_authority' => [
            'P' => 'https://auth.claimrev.com',
            'S' => 'https://auth-staging.claimrev.com',
        ],
        'zitadel_project' => [
            'P' => '394259562464542723',
            'S' => '394262572515196931',
        ],
        'api_server' => [
            'P' => 'https://api.claimrev.com',
            'S' => 'https://testapi.claimrev.com',
        ],
        'portal' => [
            'P' => 'https://portal.claimrev.com',
            'S' => 'https://testportal.claimrev.com',
        ],
    ];

    private const DEV_URL_CONFIG_KEYS = [
        'scope' => self::CONFIG_OPTION_DEV_SCOPE,
        'authority' => self::CONFIG_OPTION_DEV_AUTHORITY,
        'zitadel_authority' => self::CONFIG_OPTION_DEV_ZITADEL_AUTHORITY,
        'zitadel_project' => self::CONFIG_OPTION_DEV_ZITADEL_PROJECT,
        'api_server' => self::CONFIG_OPTION_DEV_API_URL,
    ];

    /**
     * @param 'scope'|'authority'|'zitadel_authority'|'zitadel_project'|'api_server'|'portal' $urlType
     * @return non-empty-string
     * @throws ModuleNotConfiguredException if URL is not configured for the current environment
     */
    private function getEnvironmentUrl(string $urlType): string
    {
        $env = $this->getEnvironment();

        $url = ($env === 'D' && isset(self::DEV_URL_CONFIG_KEYS[$urlType]))
            ? $this->getGlobalSetting(self::DEV_URL_CONFIG_KEYS[$urlType])
            : (self::URL_CONFIGS[$urlType][$env] ?? null);

        if (!is_string($url) || $url === '') {
            throw new ModuleNotConfiguredException("ClaimRev {$urlType} URL not configured for environment '{$env}'");
        }

        return $url;
    }

    /** @return non-empty-string */
    public function getClientScope(): string
    {
        return $this->getEnvironmentUrl('scope');
    }

    /** @return non-empty-string */
    public function getClientAuthority(): string
    {
        return $this->getEnvironmentUrl('authority');
    }

    /** The ClaimRev Environment setting: P (production, the default), S (staging) or D (custom URLs). */
    public function getEnvironment(): string
    {
        $env = $this->getGlobalSetting(self::CONFIG_OPTION_ENVIRONMENT);
        // Case and stray spaces never pick a different environment's URLs.
        return is_string($env) ? strtoupper(trim($env)) : 'P';
    }

    /**
     * The built-in environments' ZITADEL instances, for working out which one
     * issued a key (the key file itself does not say).
     *
     * @return array<string, array{authority: string, projectId: string}>
     */
    public static function builtInZitadelInstances(): array
    {
        $instances = [];
        foreach (self::URL_CONFIGS['zitadel_authority'] as $env => $authority) {
            $instances[$env] = [
                'authority' => $authority,
                'projectId' => self::URL_CONFIGS['zitadel_project'][$env],
            ];
        }
        return $instances;
    }

    /**
     * The ZITADEL instance and API project for any environment, not only this
     * one; D comes from the D override globals.
     *
     * @return array{authority: non-empty-string, projectId: non-empty-string}
     * @throws ModuleNotConfiguredException when D's overrides are not set
     */
    public function zitadelInstanceFor(string $environment): array
    {
        $config = $this->withEnvironment($environment);
        return ['authority' => $config->getZitadelAuthority(), 'projectId' => $config->getZitadelProjectId()];
    }

    /** @return non-empty-string ZITADEL instance URL, e.g. https://auth.claimrev.com */
    public function getZitadelAuthority(): string
    {
        return $this->getEnvironmentUrl('zitadel_authority');
    }

    /** @return non-empty-string ClaimRev API project id in ZITADEL */
    public function getZitadelProjectId(): string
    {
        return $this->getEnvironmentUrl('zitadel_project');
    }

    /** @return non-empty-string */
    public function getApiServer(): string
    {
        return $this->getEnvironmentUrl('api_server');
    }

    /**
     * Get the ClaimRev portal URL for claim editor links.
     */
    public function getPortalUrl(): string
    {
        $override = $this->getGlobalSetting(self::CONFIG_OPTION_PORTAL_URL);
        if (is_string($override) && $override !== '') {
            return rtrim($override, '/');
        }

        try {
            return $this->getEnvironmentUrl('portal');
        } catch (ModuleNotConfiguredException) {
            return 'https://portal.claimrev.com';
        }
    }



    public function isTestModeEnabled(): bool
    {
        return self::isTestModeValue($this->getGlobalSetting(self::CONFIG_ENABLE_TEST_MODE));
    }

    /**
     * Whether a raw CONFIG_ENABLE_TEST_MODE value means test mode is on. For
     * callers that read the global without a GlobalConfig (the background
     * auto-post run).
     */
    public static function isTestModeValue(mixed $value): bool
    {
        return $value !== null && $value !== '' && $value !== '0' && $value !== false;
    }

    public function getAutoSendFiles(): mixed
    {
        return $this->getGlobalSetting(self::CONFIG_AUTO_SEND_CLAIM_FILES);
    }

    /**
     * The menu item shows unless an admin switched it off. A fresh install
     * has never saved the setting (null), so the menu is there as soon as the
     * module is enabled; unticking it in Globals saves '' (or '0').
     */
    public static function menuEnabled(mixed $value): bool
    {
        return $value === null || ($value !== '' && $value !== '0' && $value !== 0 && $value !== false);
    }

    public function getGlobalSetting(string $settingKey): mixed
    {
        return $this->globalsArray[$settingKey] ?? null;
    }

    /**
     * @return array<string, array{title: string, description: string, type: string|array<int|string, string>, default: string, user_setting?: bool}>
     */
    public function getGlobalSettingSectionConfiguration(): array
    {
        $settings = [
            self::CONFIG_OPTION_ENVIRONMENT => [
                'title' => 'ClaimRev Environment',
                'description' => 'Leave as P for production. Only change to D if directed by ClaimRev support.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => 'P',
            ],
            self::CONFIG_OPTION_CLIENTID => [
                'title' => 'Client ID',
                'description' => 'Available in the ClaimRev Portal under Client Connect',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_OPTION_CLIENTSECRET => [
                'title' => 'ClaimRev Client Secret',
                'description' => 'Contact ClaimRev for this value. Not needed when a ZITADEL key file is configured on the module Setup tab.',
                'type' => GlobalSetting::DATA_TYPE_ENCRYPTED,
                'default' => '',
            ],
            self::CONFIG_X12_PARTNER_NAME => [
                'title' => 'X12 Partner Name',
                'description' => 'Name of the X12 Partner Record',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => 'ClaimRev',
            ],
            self::CONFIG_SERVICE_TYPE_CODES => [
                'title' => 'Eligibility Service Type Codes',
                'description' => 'Comma Separated List of Service Type Codes',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_BENEFIT_CODE_FILTER => [
                'title' => 'Benefit Code Filter',
                'description' => 'Comma separated benefit information codes to display (e.g. 1,6,A,B,C). Leave blank to show all. Filtered locally only - does not affect what is sent to ClaimRev.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_AUTO_SEND_CLAIM_FILES => [
                'title' => 'Auto Send Claim Files',
                'description' => 'Send Claim Files to ClaimRev automatically',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CONFIG_ENABLE_MENU => [
                'title' => 'Add module menu item',
                'description' => 'Show ClaimRev Connect in the main menu (Modules). On by default; after changing it, reload OpenEMR to see the menu change.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '1',
            ],
            self::CONFIG_ENABLE_ELIGIBILITY_CARD => [
                'title' => 'Add ClaimRev Eligibility Card To Patient Dashboard',
                'description' => 'Adds the ClaimRev Eligibility Card To Patient Dashboard',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CONFIG_USE_FACILITY_FOR_ELIGIBILITY => [
                'title' => 'Use Facility for Eligibility',
                'description' => 'Information requester will be facility rather than provider',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CONFIG_ENABLE_RESULTS_ELIGIBILITY => [
                'title' => 'Eligibility Age To Stale',
                'description' => 'Days an eligibility result stays good. Older results show as stale on the calendar and the appointments page, and the eligibility sweep checks them again. Empty means 30.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '30',
            ],
            self::CONFIG_ENABLE_AUTO_SEND_ELIGIBILITY => [
                'title' => 'Turn on Eligibility Send Service',
                'description' => 'Enables the sending of eligibility json to ClaimRev',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CONFIG_ENABLE_NOTIFICATIONS => [
                'title' => 'Enable ClaimRev Notifications',
                'description' => 'Poll ClaimRev for account notifications and deliver them to OpenEMR user messages',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '1',
            ],
            self::CONFIG_NOTIFICATION_RECIPIENT => [
                'title' => 'Notification Recipient Username(s)',
                'description' => 'OpenEMR username(s) to receive ClaimRev notifications. Separate multiple with semicolons (e.g. admin;biller1;biller2).',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => 'admin',
            ],
            self::CONFIG_ENABLE_WATCHDOG => [
                'title' => 'Enable Service Watchdog',
                'description' => 'Automatically resets ClaimRev background services that get stuck. Recommended to leave enabled.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '1',
            ],
            self::CONFIG_ENABLE_TEST_MODE => [
                'title' => 'Enable Test Mode',
                'description' => 'Shows a Test Mode option on the Payment Advice screen that generates simulated ERA data from OpenEMR billing records. For demonstration and training only.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            // --- Eligibility Sweep settings ---
            self::CONFIG_ENABLE_SWEEP => [
                'title' => 'Enable Eligibility Sweep',
                'description' => 'Automatically queue eligibility checks for upcoming appointments on scheduled days',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CONFIG_SWEEP_DAYS => [
                'title' => 'Sweep Days',
                'description' => 'Comma-separated day numbers (0=Sun, 1=Mon, 2=Tue, 3=Wed, 4=Thu, 5=Fri, 6=Sat). Default 1,2,3,4,5 (every weekday). Each run checks only appointments with no result or a stale one, so running daily is cheap.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => self::DEFAULT_SWEEP_DAYS,
            ],
            self::CONFIG_SWEEP_LOOKAHEAD => [
                'title' => 'Sweep Lookahead Days',
                'description' => 'Number of days ahead to check appointments for eligibility',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '7',
            ],
            self::CONFIG_ENABLE_CALENDAR_INDICATORS => [
                'title' => 'Enable Calendar Eligibility Indicators',
                'description' => 'Show color indicators on the main OpenEMR calendar based on eligibility status. May impact calendar performance.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            // --- Automation (auto-bill and ERA auto-post) ---
            self::CONFIG_AUTOMATION_USER => [
                'title' => 'Automation User',
                'description' => 'OpenEMR user that automatic claim generation and ERA posting are recorded under. Required for auto-bill and auto-post to run.',
                // An array type renders as a select in Administration > Globals.
                'type' => $this->automationUserOptionsWithCurrent(),
                'default' => '',
                // Global-only: a browser-triggered automation run must use the
                // configured identity, not whatever the logged-in user's User
                // Settings override says.
                'user_setting' => false,
            ],
            self::CONFIG_ENABLE_AUTO_BILL => [
                'title' => 'Enable Auto-bill',
                'description' => 'Generate claims automatically for encounters marked Ready to bill. Claim files are uploaded only when Auto Send Claim Files is also on.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
                'user_setting' => false,
            ],
            self::CONFIG_AUTO_BILL_INTERVAL => [
                'title' => 'Auto-bill Interval (minutes)',
                'description' => 'Minutes between auto-bill runs. Minimum 5.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '60',
                'user_setting' => false,
            ],
            self::CONFIG_AUTO_BILL_UNFLAGGED_DAYS => [
                'title' => 'Not-flagged Warning (days)',
                'description' => 'Encounters with unbilled charges and no Ready flag older than this many days are listed on the dashboard.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '3',
                'user_setting' => false,
            ],
            self::CONFIG_ENABLE_AUTO_POST => [
                'title' => 'Enable ERA Auto-post',
                'description' => 'Post ERAs to OpenEMR automatically when their ClaimRev ERA classification is in the list below.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
                'user_setting' => false,
            ],
            self::CONFIG_AUTO_POST_INTERVAL => [
                'title' => 'ERA Auto-post Interval (minutes)',
                'description' => 'Minutes between auto-post runs. Minimum 5.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '60',
                'user_setting' => false,
            ],
            self::CONFIG_AUTO_POST_CLASSIFICATIONS => [
                'title' => 'ERA Classifications to Auto-post',
                'description' => 'Comma-separated. Standard values: Paid, PartiallyPaid, PatientResponsibility, Capitation, PartiallyDenied, Denied, Pending. Anything not listed is held for review.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => 'Paid,PartiallyPaid,PatientResponsibility,Capitation',
                'user_setting' => false,
            ],
            self::CONFIG_AUTO_POST_MAX_PAGES => [
                'title' => 'ERA Auto-post Pages per Run',
                'description' => 'Pages of 50 ERAs read per run.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '5',
                'user_setting' => false,
            ],
            self::CONFIG_AUTO_POST_LOOKBACK_DAYS => [
                'title' => 'ERA Auto-post First-run Lookback (days)',
                'description' => 'How far back the first auto-post run starts. Later runs continue from where the last one stopped.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '30',
                'user_setting' => false,
            ],
            // --- Override settings (auto-configured for production, configurable for alternate identity providers) ---
            self::CONFIG_OPTION_PORTAL_URL => [
                'title' => 'Portal URL Override',
                'description' => 'Auto-configured for production. Override only if using a custom portal URL.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_OPTION_DEV_API_URL => [
                'title' => 'API Server URL Override',
                'description' => 'Auto-configured for production. Override to use a different API server or identity provider.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_OPTION_DEV_SCOPE => [
                'title' => 'OAuth Scope Override',
                'description' => 'Auto-configured for production. Override when switching identity providers (e.g. Entra ID External, Zitadel).',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_OPTION_DEV_AUTHORITY => [
                'title' => 'OAuth Authority URL Override',
                'description' => 'Auto-configured for production. Override when switching identity providers (e.g. Entra ID External, Zitadel).',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_OPTION_DEV_ZITADEL_AUTHORITY => [
                'title' => 'ZITADEL Instance URL Override',
                'description' => 'Environment D only. ZITADEL instance URL (issuer), e.g. https://auth-staging.claimrev.com. Used when a ZITADEL key is configured on the Setup tab.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_OPTION_DEV_ZITADEL_PROJECT => [
                'title' => 'ZITADEL API Project ID Override',
                'description' => 'Environment D only. ZITADEL project id of the ClaimRev API (the token audience).',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
        ];
        // One value per site (2.3.0): a background service has no logged-in
        // user, so a per-user override only made users see different values.
        $onSettingsTab = SettingsSchema::keys();
        foreach ($settings as $key => $config) {
            $settings[$key]['user_setting'] = false;
            if (in_array($key, $onSettingsTab, true)) {
                $settings[$key]['description'] = rtrim($config['description']) . ' More under ClaimRev Connect > Settings.';
            }
        }
        return $settings;
    }

    /**
     * AutomationUser::userOptions() plus the currently saved value, if it's
     * non-empty and no longer in that list (e.g. the user was deactivated
     * since the setting was saved). Without this, re-saving the Globals page
     * would silently clear the setting back to "(not set)" because the
     * select has no option matching the stored value.
     *
     * @return array<int|string, string>
     */
    private function automationUserOptionsWithCurrent(): array
    {
        $options = AutomationUser::userOptions();
        $current = TypeCoerce::asString($this->getGlobalSetting(self::CONFIG_AUTOMATION_USER));
        if ($current !== '' && !array_key_exists($current, $options)) {
            $options[$current] = "(inactive user #$current)";
        }
        return $options;
    }
}
