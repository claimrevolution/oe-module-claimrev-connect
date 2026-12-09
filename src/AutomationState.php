<?php

/**
 * Key/value store for the auto-bill and ERA auto-post background services.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Common\Database\QueryUtils;

/**
 * Small key/value store for the automation services: last-run times, the
 * ERA auto-post day cursor, and the fetch-failure counter.
 */
final class AutomationState
{
    public const AUTO_BILL_LAST_RUN = 'auto_bill_last_run';
    /** Date (Y-m-d) the last auto-bill configuration-problem notice was sent. */
    public const AUTO_BILL_CONFIG_NOTICE = 'auto_bill_config_notice';
    public const AUTO_POST_LAST_RUN = 'auto_post_last_run';
    public const AUTO_POST_CURSOR = 'auto_post_cursor';
    public const AUTO_POST_FETCH_FAILURES = 'auto_post_fetch_failures';
    /** When mod_claimrev_uploads was seeded from core's x12_remote_tracker (ClaimUploadMigration). */
    public const UPLOADS_SEEDED = 'uploads_seeded';
    /**
     * When ClaimRev_Send last looked for new files in core's claims table,
     * on the database clock: the discovery throttle and the high-water mark
     * for its window.
     */
    public const UPLOADS_LAST_DISCOVERY = 'uploads_last_discovery';
    /** '1' when auto-bill generated a file and the next send run should discover now. */
    public const UPLOADS_DISCOVER_NOW = 'uploads_discover_now';
    /**
     * Why the upgrade left core's X12_SFTP service on the module's no-op mock
     * (the ClaimRev partner has SFTP credentials, or was not found); '' once
     * it was repointed. Read by the Setup checklist.
     */
    public const UPLOADS_REPOINT_BLOCKED = 'uploads_repoint_blocked';
    /** JSON {ok, environment, at, message} of the Setup checklist's last Test connection (SetupConnectionCheck). */
    public const SETUP_LAST_CONNECTION_TEST = 'setup_last_connection_test';
    /** JSON {scope, at, results, proxy} of the last network check (NetworkCheck). */
    public const SETUP_LAST_NETWORK_CHECK = 'setup_last_network_check';
    /**
     * Set once the 2.2 singleton ZITADEL key has been dealt with
     * (ZitadelKeyStore): the environment it was copied into, or '' when the
     * per-environment table already had keys. Present means never import again.
     */
    public const ZITADEL_KEYS_MIGRATED = 'zitadel_keys_migrated';

    public static function get(string $name): ?string
    {
        $value = QueryUtils::fetchSingleValue(
            'SELECT `value` FROM mod_claimrev_automation_state WHERE `name` = ?',
            'value',
            [$name]
        );
        return $value === null ? null : TypeCoerce::asString($value);
    }

    public static function set(string $name, string $value): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO mod_claimrev_automation_state (`name`, `value`, `updated_at`) VALUES (?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = NOW()',
            [$name, $value]
        );
    }

    /**
     * True when $name has never been set, or was set at least $minutes ago.
     *
     * Compares the caller-stored `value` (a PHP-clock timestamp string, set
     * via self::set() and expected to have been written with
     * date('Y-m-d H:i:s')) against $now, which the caller also derives from
     * the PHP clock. This deliberately does not look at the `updated_at`
     * column, which MySQL stamps with NOW() on its own clock: PHP and MySQL
     * can be in different timezones, and comparing a PHP-clock $now against
     * a MySQL-clock column would be comparing timestamps from two different
     * frames of reference.
     */
    public static function isDue(string $name, int $minutes, int $now): bool
    {
        $last = self::get($name);
        if ($last === null) {
            return true;
        }
        $lastTs = strtotime($last);
        if ($lastTs === false) {
            return true;
        }
        return $lastTs + ($minutes * 60) <= $now;
    }
}
