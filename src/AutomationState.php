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
    public const TABLE = 'mod_claimrev_automation_state';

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

    /** '1' when the run URL (public/run.php) is turned on in Setup. */
    public const RUN_URL_ENABLED = 'run_url_enabled';
    /** The run URL secret (base64url text), encrypted with CryptoGen. */
    public const RUN_URL_SECRET = 'run_url_secret';
    /** Unix time the run URL last started a run: its 60-second rate limit. */
    public const RUN_URL_LAST_RUN = 'run_url_last_run';
    /** JSON {at, address, result} of the run URL's last authorized call. */
    public const RUN_URL_LAST_CALL = 'run_url_last_call';
    /** JSON {at, address} of the run URL's last refused (counted) call. */
    public const RUN_URL_LAST_DENIED = 'run_url_last_denied';
    /** The last accepted X-ClaimRev-Timestamp: signed calls must be strictly newer. */
    public const RUN_URL_LAST_SIGNED = 'run_url_last_signed';
    /** JSON {secret (CryptoGen), until (unix)}: the secret Regenerate replaced, accepted until `until`. */
    public const RUN_URL_PREV_SECRET = 'run_url_prev_secret';
    /** JSON {at, runUrl, status} of ClaimRev's last Status answer, reused for 90 seconds. */
    public const RUN_URL_STATUS_CACHE = 'run_url_status_cache';
    /** JSON {runUrl, at} once the run URL is registered with ClaimRev. */
    public const RUN_URL_REGISTRATION = 'run_url_registration';
    /** Prefix of the per-address failed-auth counters (JSON {n, since, until}). */
    public const RUN_URL_FAIL_PREFIX = 'run_url_fail_';

    public static function get(string $name): ?string
    {
        $value = QueryUtils::fetchSingleValue(
            'SELECT `value` FROM mod_claimrev_automation_state WHERE `name` = ?',
            'value',
            [$name]
        );
        return $value === null ? null : TypeCoerce::asString($value);
    }

    /**
     * Before 2.3.0 `value` was VARCHAR(255); the Setup checklist's JSON
     * results are longer. Run Upgrade (table.sql) makes it TEXT.
     */
    public const LEGACY_VALUE_MAX = 255;

    /** null: not looked up yet this request. */
    private static ?bool $valueIsText = null;

    /**
     * The `value` column's COLUMN_TYPE (e.g. "text", "varchar(255)"), or
     * null when the table or column doesn't exist. Throws when
     * information_schema can't be read.
     */
    public static function valueColumnType(): ?string
    {
        $type = QueryUtils::fetchSingleValue(
            'SELECT COLUMN_TYPE AS column_type FROM information_schema.columns '
            . 'WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            'column_type',
            [self::TABLE, 'value']
        );
        return is_string($type) && $type !== '' ? strtolower($type) : null;
    }

    /** Forget the memoized column type (after Run Upgrade, and between tests). */
    public static function resetMemo(): void
    {
        self::$valueIsText = null;
    }

    /**
     * @param bool $noLog true for high-frequency bookkeeping (the run URL's
     *        counters and last call): skips core's audit log, like core's own
     *        background-service bookkeeping (sqlStatementNoLog)
     * @throws \RuntimeException when $value is longer than the column still
     *         allows before Run Upgrade (it would be cut off, or refused), or
     *         the write fails
     */
    public static function set(string $name, string $value, bool $noLog = false): void
    {
        if (mb_strlen($value) > self::LEGACY_VALUE_MAX && !self::valueColumnIsText()) {
            throw new \RuntimeException(
                'The module database is not up to date: ' . self::TABLE . '.value is still VARCHAR(' . self::LEGACY_VALUE_MAX
                . ') and this ' . mb_strlen($value) . '-character value would not fit. Click Run Upgrade on the ClaimRev Connect Setup tab.'
            );
        }
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO mod_claimrev_automation_state (`name`, `value`, `updated_at`) VALUES (?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = NOW()',
            [$name, $value],
            $noLog
        );
    }

    /** @param bool $noLog see set() */
    public static function delete(string $name, bool $noLog = false): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM mod_claimrev_automation_state WHERE `name` = ?', [$name], $noLog);
    }

    /**
     * Whether `value` holds more than LEGACY_VALUE_MAX characters, looked up
     * once per request. Unknown (no table yet, or information_schema not
     * readable) counts as yes, so the write itself reports the real problem;
     * a failed lookup is not remembered.
     */
    private static function valueColumnIsText(): bool
    {
        if (self::$valueIsText !== null) {
            return self::$valueIsText;
        }
        try {
            $type = self::valueColumnType();
        } catch (\Throwable) {
            return true;
        }
        return self::$valueIsText = $type === null || str_contains($type, 'text');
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
