<?php

/**
 * Stores the ZITADEL service-user keys and their cached access tokens, one per
 * ClaimRev environment (P, S, D).
 *
 * Each key lives encrypted in its environment's row of mod_claimrev_auth_keys.
 * A key file is ~2 KB, too big for an OpenEMR global (globals.gl_value is
 * varchar(255)), which is why it has its own table instead of a setting.
 *
 * Every method takes an environment and defaults to the active one, so the
 * key in use is always the active environment's. A stored key for the active
 * environment is also what switches the module from B2C client credentials to
 * ZITADEL; see ClaimRevApi::makeFromGlobals().
 *
 * Up to 2.2 there was a single key in the singleton row of mod_claimrev_auth.
 * On first use that key moves to the active environment's row (no network
 * call). Until the new table exists (files deployed, Run Upgrade not yet
 * clicked) the old row keeps serving as the active environment's key, so
 * sign-in never breaks across the upgrade.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Common\Database\QueryUtils;
use SensitiveParameter;

final class ZitadelKeyStore
{
    private const TABLE = 'mod_claimrev_auth_keys';
    /** The 2.2 singleton table; row 1 only. */
    private const LEGACY_TABLE = 'mod_claimrev_auth';

    /** Refresh the cached token this long before it expires. */
    private const TOKEN_REFRESH_MARGIN_SECONDS = 600;

    private const MODE_KEYS = 'keys';
    private const MODE_LEGACY = 'legacy';
    private const MODE_NONE = 'none';

    private const HAS_KEY = "zitadel_key IS NOT NULL AND zitadel_key <> ''";

    /** Which table serves this request; decided (and the migration run) once per request. */
    private static ?string $mode = null;

    /** @var array<string, bool> Per-request memo for hasKey(); Bootstrap asks on every page load. */
    private static array $hasKeyMemo = [];

    /**
     * True when a ZITADEL key is stored for the environment. Never throws: it
     * runs on every request via GlobalConfig::isConfigured(), and the tables
     * do not exist until the module's migrations have run, so any failure
     * means "no key".
     */
    public static function hasKey(?string $environment = null): bool
    {
        $env = self::env($environment);
        if (isset(self::$hasKeyMemo[$env])) {
            return self::$hasKeyMemo[$env];
        }
        try {
            $value = match (self::mode()) {
                self::MODE_KEYS => QueryUtils::fetchSingleValue(
                    "SELECT zitadel_key_id FROM `" . self::TABLE . "` WHERE environment = ? AND " . self::HAS_KEY,
                    'zitadel_key_id',
                    [$env]
                ),
                self::MODE_LEGACY => self::servesLegacy($env) ? QueryUtils::fetchSingleValue(
                    "SELECT zitadel_key_id FROM `" . self::LEGACY_TABLE . "` WHERE id = 1 AND " . self::HAS_KEY,
                    'zitadel_key_id'
                ) : null,
                default => null,
            };
            $has = is_string($value) && $value !== '';
        } catch (\Throwable) {
            $has = false;
        }
        return self::$hasKeyMemo[$env] = $has;
    }

    /** @internal Forget this request's answers (key lookups, table choice); for tests and environment switches. */
    public static function resetMemo(): void
    {
        self::$hasKeyMemo = [];
        self::$mode = null;
    }

    /**
     * Non-secret details of the environment's key, for display.
     *
     * @return array{keyId: string, userId: string, keyExpires: string, updatedAt: string}|null
     */
    public static function getKeyInfo(?string $environment = null): ?array
    {
        $env = self::env($environment);
        if (!self::hasKey($env)) {
            return null;
        }
        try {
            $row = self::mode() === self::MODE_KEYS
                ? QueryUtils::querySingleRow(
                    "SELECT zitadel_key_id, zitadel_user_id, zitadel_key_expires, updated_at FROM `" . self::TABLE . "` "
                    . "WHERE environment = ? AND " . self::HAS_KEY,
                    [$env]
                )
                : QueryUtils::querySingleRow(
                    "SELECT zitadel_key_id, zitadel_user_id, zitadel_key_expires, updated_at FROM `" . self::LEGACY_TABLE . "` "
                    . "WHERE id = 1 AND " . self::HAS_KEY,
                    []
                );
        } catch (\Throwable) {
            return null;
        }
        return is_array($row) ? self::info($row) : null;
    }

    /**
     * Every environment's key details, null where there is no key. Never throws.
     *
     * @return array<string, array{keyId: string, userId: string, keyExpires: string, updatedAt: string}|null>
     */
    public static function listKeys(): array
    {
        $list = array_fill_keys(ClaimRevEnvironment::CODES, null);
        try {
            $mode = self::mode();
            if ($mode === self::MODE_LEGACY) {
                $active = ClaimRevEnvironment::active();
                $list[$active] = self::getKeyInfo($active);
            } elseif ($mode === self::MODE_KEYS) {
                $rows = QueryUtils::fetchRecords(
                    "SELECT environment, zitadel_key_id, zitadel_user_id, zitadel_key_expires, updated_at FROM `" . self::TABLE . "` "
                    . "WHERE " . self::HAS_KEY,
                    []
                );
                foreach ($rows as $row) {
                    $env = $row['environment'] ?? null;
                    if (ClaimRevEnvironment::isValid($env)) {
                        /** @var string $env */
                        $list[$env] = self::info($row);
                    }
                }
            }
        } catch (\Throwable) {
            // Shown as "No key"; the card still renders.
        }
        return $list;
    }

    /**
     * The environment's decrypted, validated key file.
     *
     * @return array{keyId: string, key: string, userId: string, expirationDate: string}
     * @throws ClaimRevAuthenticationException when no usable key is stored
     */
    public static function getKeyFile(?string $environment = null): array
    {
        $env = self::env($environment);
        $encrypted = match (self::mode()) {
            self::MODE_KEYS => QueryUtils::fetchSingleValue(
                "SELECT zitadel_key FROM `" . self::TABLE . "` WHERE environment = ?",
                'zitadel_key',
                [$env]
            ),
            self::MODE_LEGACY => self::servesLegacy($env) ? QueryUtils::fetchSingleValue(
                "SELECT zitadel_key FROM `" . self::LEGACY_TABLE . "` WHERE id = 1",
                'zitadel_key'
            ) : null,
            default => null,
        };
        if (!is_string($encrypted) || $encrypted === '') {
            throw new ClaimRevAuthenticationException('No ZITADEL key is configured for the ' . ClaimRevEnvironment::name($env) . ' environment.');
        }
        $json = self::crypto()->decryptStandard($encrypted);
        if (!is_string($json) || $json === '') {
            throw new ClaimRevAuthenticationException('The stored ZITADEL key could not be decrypted.');
        }
        try {
            return ZitadelAuth::parseKeyFile($json);
        } catch (\InvalidArgumentException $e) {
            throw new ClaimRevAuthenticationException('The stored ZITADEL key is invalid: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Validate and store a key file for the environment, replacing that
     * environment's previous key and cached token. Other environments' keys
     * are untouched.
     *
     * @throws \InvalidArgumentException when the content is not a usable key file, or the environment is unknown
     */
    public static function saveKeyFile(#[SensitiveParameter] string $json, ?string $environment = null): void
    {
        $key = ZitadelAuth::parseKeyFile($json);
        if ($environment !== null && !ClaimRevEnvironment::isValid($environment)) {
            throw new \InvalidArgumentException("Unknown ClaimRev environment '{$environment}'.");
        }
        $env = self::env($environment);

        if (!QueryUtils::existsTable(self::TABLE)) {
            // Creates the table on installs that upgraded without running "Run Upgrade".
            ClaimRevModuleSetup::runMigrations();
            self::resetMemo();
        }
        if (self::mode() !== self::MODE_KEYS) {
            throw new \RuntimeException('The ZITADEL key table could not be created. Click Run Upgrade on the Setup tab and try again.');
        }

        $encrypted = self::crypto()->encryptStandard(trim($json));
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `" . self::TABLE . "` (environment, zitadel_key, zitadel_key_id, zitadel_user_id, zitadel_key_expires, access_token, access_token_expires_at, updated_at) "
            . "VALUES (?, ?, ?, ?, ?, NULL, NULL, NOW()) "
            . "ON DUPLICATE KEY UPDATE zitadel_key = VALUES(zitadel_key), zitadel_key_id = VALUES(zitadel_key_id), "
            . "zitadel_user_id = VALUES(zitadel_user_id), zitadel_key_expires = VALUES(zitadel_key_expires), "
            . "access_token = NULL, access_token_expires_at = NULL, updated_at = NOW()",
            [$env, $encrypted, $key['keyId'], $key['userId'], $key['expirationDate']]
        );
        self::$hasKeyMemo[$env] = true;
    }

    /** Remove the environment's key and cached token; that environment falls back to B2C client credentials. */
    public static function removeKey(?string $environment = null): void
    {
        $env = self::env($environment);
        $mode = self::mode();
        if ($mode === self::MODE_KEYS) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM `" . self::TABLE . "` WHERE environment = ?",
                [$env]
            );
        } elseif ($mode === self::MODE_LEGACY && self::servesLegacy($env)) {
            self::clearLegacyRow();
        }
        self::$hasKeyMemo[$env] = false;
    }

    /** The environment's cached access token, or null when absent or close to expiry. */
    public static function getCachedToken(?string $environment = null): ?string
    {
        $env = self::env($environment);
        $fresh = "access_token IS NOT NULL AND access_token_expires_at > DATE_ADD(NOW(), INTERVAL "
            . self::TOKEN_REFRESH_MARGIN_SECONDS . " SECOND)";
        try {
            $row = match (self::mode()) {
                self::MODE_KEYS => QueryUtils::querySingleRow(
                    "SELECT access_token FROM `" . self::TABLE . "` WHERE environment = ? AND " . $fresh,
                    [$env]
                ),
                self::MODE_LEGACY => self::servesLegacy($env) ? QueryUtils::querySingleRow(
                    "SELECT access_token FROM `" . self::LEGACY_TABLE . "` WHERE id = 1 AND " . $fresh,
                    []
                ) : false,
                default => false,
            };
            if (!is_array($row) || !is_string($row['access_token'] ?? null) || $row['access_token'] === '') {
                return null;
            }
            $token = self::crypto()->decryptStandard($row['access_token']);
            return is_string($token) && $token !== '' ? $token : null;
        } catch (\Throwable) {
            // A cache miss only costs a token request.
            return null;
        }
    }

    public static function saveToken(#[SensitiveParameter] string $token, int $expiresInSeconds, ?string $environment = null): void
    {
        $env = self::env($environment);
        try {
            $mode = self::mode();
            if ($mode === self::MODE_KEYS) {
                QueryUtils::sqlStatementThrowException(
                    "UPDATE `" . self::TABLE . "` SET access_token = ?, access_token_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE environment = ?",
                    [self::crypto()->encryptStandard($token), max(0, $expiresInSeconds), $env]
                );
            } elseif ($mode === self::MODE_LEGACY && self::servesLegacy($env)) {
                QueryUtils::sqlStatementThrowException(
                    "UPDATE `" . self::LEGACY_TABLE . "` SET access_token = ?, access_token_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = 1",
                    [self::crypto()->encryptStandard($token), max(0, $expiresInSeconds)]
                );
            }
        } catch (\Throwable) {
            // Caching is an optimisation; the token in hand is still good.
        }
    }

    private static function env(?string $environment): string
    {
        return $environment === null ? ClaimRevEnvironment::active() : ClaimRevEnvironment::normalize($environment);
    }

    /** The old singleton row only ever stood for the active environment. */
    private static function servesLegacy(string $env): bool
    {
        return $env === ClaimRevEnvironment::active();
    }

    /**
     * Which table serves this request. The first call also moves a 2.2 key
     * into the new table. Never throws.
     */
    private static function mode(): string
    {
        if (self::$mode !== null) {
            return self::$mode;
        }
        try {
            // existsTable() probes without logging, so an install that has not run
            // "Run Upgrade" yet doesn't write an SQL error on every page load.
            if (QueryUtils::existsTable(self::TABLE)) {
                self::$mode = self::migrateLegacyKey() ? self::MODE_KEYS : self::MODE_LEGACY;
            } elseif (QueryUtils::existsTable(self::LEGACY_TABLE)) {
                self::$mode = self::MODE_LEGACY;
            } else {
                self::$mode = self::MODE_NONE;
            }
        } catch (\Throwable) {
            self::$mode = self::MODE_NONE;
        }
        return self::$mode;
    }

    /**
     * Move the 2.2 singleton key (and its cached token) into the active
     * environment's row, when the new table is still empty, then clear the
     * old row. Idempotent: once cleared there is nothing left to move.
     *
     * @return bool false when an old key is still the only key (the copy
     *              failed), so this request keeps signing in from the old row
     */
    private static function migrateLegacyKey(): bool
    {
        $copied = false;
        try {
            if (!QueryUtils::existsTable(self::LEGACY_TABLE)) {
                return true;
            }
            $legacyKeyId = QueryUtils::fetchSingleValue(
                "SELECT zitadel_key_id FROM `" . self::LEGACY_TABLE . "` WHERE id = 1 AND " . self::HAS_KEY,
                'zitadel_key_id'
            );
            if (!is_string($legacyKeyId) || $legacyKeyId === '') {
                return true;
            }
            $existing = QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM `" . self::TABLE . "`", 'n');
            if (TypeCoerce::asInt($existing) > 0) {
                // Keys were loaded per environment already; leave the old row alone.
                return true;
            }

            $env = ClaimRevEnvironment::active();
            // IGNORE: a concurrent request may have copied it first.
            QueryUtils::sqlStatementThrowException(
                "INSERT IGNORE INTO `" . self::TABLE . "` (environment, zitadel_key, zitadel_key_id, zitadel_user_id, zitadel_key_expires, access_token, access_token_expires_at, updated_at) "
                . "SELECT ?, zitadel_key, zitadel_key_id, zitadel_user_id, zitadel_key_expires, access_token, access_token_expires_at, NOW() "
                . "FROM `" . self::LEGACY_TABLE . "` WHERE id = 1 AND " . self::HAS_KEY,
                [$env]
            );
            $newKeyId = QueryUtils::fetchSingleValue(
                "SELECT zitadel_key_id FROM `" . self::TABLE . "` WHERE environment = ? AND " . self::HAS_KEY,
                'zitadel_key_id',
                [$env]
            );
            $copied = is_string($newKeyId) && $newKeyId !== '';
            if (!$copied) {
                return false;
            }
            self::clearLegacyRow();
            return true;
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error('ClaimRev: moving the ZITADEL key to the per-environment table failed', ['exception' => $e]);
            return $copied;
        }
    }

    private static function clearLegacyRow(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE `" . self::LEGACY_TABLE . "` SET zitadel_key = NULL, zitadel_key_id = '', zitadel_user_id = '', "
            . "zitadel_key_expires = '', access_token = NULL, access_token_expires_at = NULL, updated_at = NOW() WHERE id = 1",
            []
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{keyId: string, userId: string, keyExpires: string, updatedAt: string}
     */
    private static function info(array $row): array
    {
        return [
            'keyId' => TypeCoerce::asString($row['zitadel_key_id'] ?? ''),
            'userId' => TypeCoerce::asString($row['zitadel_user_id'] ?? ''),
            'keyExpires' => TypeCoerce::asString($row['zitadel_key_expires'] ?? ''),
            'updatedAt' => TypeCoerce::asString($row['updated_at'] ?? ''),
        ];
    }

    private static function crypto(): CryptoGen
    {
        $crypto = ServiceContainer::getCrypto();
        if (!$crypto instanceof CryptoGen) {
            throw new \RuntimeException('ServiceContainer::getCrypto() did not return a CryptoGen instance');
        }
        return $crypto;
    }
}
