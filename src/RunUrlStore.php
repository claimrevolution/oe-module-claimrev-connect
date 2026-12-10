<?php

/**
 * The run URL's stored state: on/off, the encrypted secret, the rate limit, the failed-auth counters,
 * the last call and the ClaimRev registration.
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

/**
 * Everything lives in mod_claimrev_automation_state (AutomationState::RUN_URL_*):
 * a handful of keys, no new table to create before the feature works. The
 * secret is encrypted with CryptoGen, not hashed, because verifying an HMAC
 * needs it. Failed-auth counters are one row per caller address, keyed by a
 * hash of the address, pruned an hour after their last change, and capped
 * at FAIL_ROWS_MAX rows.
 *
 * What run.php writes (counters, last call, last denied, rate limit, signed
 * timestamp) is bookkeeping for unauthenticated calls and is written with
 * noLog, so it never floods core's audit log. Setup's changes (turn on,
 * regenerate, turn off, register) are admin actions and stay audited.
 */
final class RunUrlStore implements RunEndpointState
{
    /** NamedLock name that keeps two run URL calls from running at once. */
    public const LOCK = 'openemr.claimrev_run_url';

    /** How long the secret Regenerate replaced keeps working. */
    public const GRACE_SECONDS = 600;

    /** No new failed-auth counter is written while more than this many exist. */
    public const FAIL_ROWS_MAX = 500;

    /** How long ClaimRev's Status answer is reused. */
    public const STATUS_CACHE_SECONDS = 90;

    private const FAIL_PRUNE_SQL = 'DELETE FROM mod_claimrev_automation_state WHERE `name` LIKE ? '
        . 'AND (updated_at IS NULL OR updated_at < (NOW() - INTERVAL 1 HOUR))';

    public const SAVE_SIGNED_SQL = 'INSERT INTO mod_claimrev_automation_state (name, value, updated_at) VALUES (?, ?, NOW()) '
        . 'ON DUPLICATE KEY UPDATE value = IF(CAST(value AS UNSIGNED) < CAST(VALUES(value) AS UNSIGNED), VALUES(value), value), updated_at = NOW()';

    private const FAIL_COUNT_SQL = 'SELECT COUNT(*) AS n FROM mod_claimrev_automation_state WHERE `name` LIKE ?';

    public function isEnabled(): bool
    {
        return AutomationState::get(AutomationState::RUN_URL_ENABLED) === '1';
    }

    public function secret(): ?string
    {
        $encrypted = AutomationState::get(AutomationState::RUN_URL_SECRET);
        if ($encrypted === null || $encrypted === '') {
            return null;
        }
        $secret = self::crypto()->decryptStandard($encrypted);
        if (!is_string($secret) || $secret === '') {
            ServiceContainer::getLogger()->error('ClaimRev run URL: the stored secret could not be decrypted; regenerate it in Setup');
            return null;
        }
        return $secret;
    }

    public function graceSecret(int $now): ?string
    {
        $data = self::decode(AutomationState::get(AutomationState::RUN_URL_PREV_SECRET));
        if ($data === null || TypeCoerce::asInt($data['until'] ?? 0) <= $now) {
            return null;
        }
        $encrypted = TypeCoerce::asString($data['secret'] ?? '');
        $secret = $encrypted === '' ? false : self::crypto()->decryptStandard($encrypted);
        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /** Unix time the previous secret stops working, or null when there is none in grace at $now. */
    public function graceUntil(int $now): ?int
    {
        $data = self::decode(AutomationState::get(AutomationState::RUN_URL_PREV_SECRET));
        $until = TypeCoerce::asInt($data['until'] ?? 0);
        return $until > $now ? $until : null;
    }

    /**
     * Turn the run URL on with a new secret. Returns the secret, to show once.
     *
     * @throws \LogicException when it is already on: Regenerate replaces a secret, never this
     */
    public function enable(): string
    {
        if ($this->isEnabled()) {
            throw new \LogicException('The run URL is already on; use Regenerate to replace its secret.');
        }
        $secret = $this->storeNewSecret();
        AutomationState::set(AutomationState::RUN_URL_ENABLED, '1');
        return $secret;
    }

    /**
     * Replace the secret. The old one keeps working for GRACE_SECONDS, so
     * calls already signed with it (and ClaimRev, until it is re-registered)
     * aren't refused. Returns the new one, to show once.
     */
    public function regenerate(int $now): string
    {
        $old = AutomationState::get(AutomationState::RUN_URL_SECRET);
        if ($old !== null && $old !== '') {
            AutomationState::set(
                AutomationState::RUN_URL_PREV_SECRET,
                json_encode(['secret' => $old, 'until' => $now + self::GRACE_SECONDS], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
            );
        }
        return $this->storeNewSecret();
    }

    public function disable(): void
    {
        AutomationState::set(AutomationState::RUN_URL_ENABLED, '0');
        AutomationState::delete(AutomationState::RUN_URL_SECRET);
        AutomationState::delete(AutomationState::RUN_URL_PREV_SECRET);
        AutomationState::delete(AutomationState::RUN_URL_STATUS_CACHE);
        $this->clearRegistration();
    }

    public function failures(string $address): ?array
    {
        $json = AutomationState::get(self::failureKey($address));
        $data = $json === null ? null : json_decode($json, true);
        if (!is_array($data) || !isset($data['n'], $data['since'], $data['until'])) {
            return null;
        }
        return [
            'n' => TypeCoerce::asInt($data['n']),
            'since' => TypeCoerce::asInt($data['since']),
            'until' => TypeCoerce::asInt($data['until']),
        ];
    }

    /**
     * Prunes old counters first. A new address's counter is not written
     * while more than FAIL_ROWS_MAX counters exist, so a flood from many
     * addresses can't grow the table without bound (those addresses are
     * then never blocked, which costs nothing: they still need the secret).
     */
    public function saveFailures(string $address, array $failures): void
    {
        $like = self::likePrefix(AutomationState::RUN_URL_FAIL_PREFIX);
        QueryUtils::sqlStatementThrowException(self::FAIL_PRUNE_SQL, [$like], true);
        $key = self::failureKey($address);
        if (
            AutomationState::get($key) === null
            && TypeCoerce::asInt(QueryUtils::fetchSingleValue(self::FAIL_COUNT_SQL, 'n', [$like]) ?? 0) > self::FAIL_ROWS_MAX
        ) {
            return;
        }
        AutomationState::set($key, json_encode($failures, JSON_THROW_ON_ERROR), true);
    }

    public function lastSignedTimestamp(): int
    {
        $value = AutomationState::get(AutomationState::RUN_URL_LAST_SIGNED);
        return $value !== null && is_numeric($value) ? (int) $value : 0;
    }

    public function saveSignedTimestamp(int $timestamp): void
    {
        // One statement, so concurrent calls can never store an older value over a newer one.
        QueryUtils::sqlStatementThrowException(self::SAVE_SIGNED_SQL, [AutomationState::RUN_URL_LAST_SIGNED, (string) $timestamp], true);
    }

    public function tryBeginRun(int $now, int $minGapSeconds): bool
    {
        if (!NamedLock::acquire(self::LOCK)) {
            return false;
        }
        $last = AutomationState::get(AutomationState::RUN_URL_LAST_RUN);
        if ($last !== null && is_numeric($last) && $now - (int) $last < $minGapSeconds) {
            NamedLock::release(self::LOCK);
            return false;
        }
        try {
            AutomationState::set(AutomationState::RUN_URL_LAST_RUN, (string) $now, true);
        } catch (\Throwable $e) {
            NamedLock::release(self::LOCK);
            throw $e;
        }
        return true;
    }

    public function endRun(): void
    {
        NamedLock::release(self::LOCK);
    }

    public function recordCall(int $now, string $address, string $result): void
    {
        AutomationState::set(
            AutomationState::RUN_URL_LAST_CALL,
            json_encode(['at' => $now, 'address' => $address, 'result' => $result], JSON_THROW_ON_ERROR),
            true
        );
    }

    public function recordDenied(int $now, string $address): void
    {
        AutomationState::set(
            AutomationState::RUN_URL_LAST_DENIED,
            json_encode(['at' => $now, 'address' => $address], JSON_THROW_ON_ERROR),
            true
        );
    }

    /** @return array{at: int, address: string, result: string}|null the last authorized call */
    public function lastCall(): ?array
    {
        $data = self::decode(AutomationState::get(AutomationState::RUN_URL_LAST_CALL));
        if ($data === null) {
            return null;
        }
        return [
            'at' => TypeCoerce::asInt($data['at'] ?? 0),
            'address' => TypeCoerce::asString($data['address'] ?? ''),
            'result' => TypeCoerce::asString($data['result'] ?? ''),
        ];
    }

    /** @return array{at: int, address: string}|null the last refused call */
    public function lastDenied(): ?array
    {
        $data = self::decode(AutomationState::get(AutomationState::RUN_URL_LAST_DENIED));
        if ($data === null) {
            return null;
        }
        return [
            'at' => TypeCoerce::asInt($data['at'] ?? 0),
            'address' => TypeCoerce::asString($data['address'] ?? ''),
        ];
    }

    public function registeredRunUrl(): ?string
    {
        return $this->registration()['runUrl'] ?? null;
    }

    /** @return array{runUrl: string, at: string}|null */
    public function registration(): ?array
    {
        $data = self::decode(AutomationState::get(AutomationState::RUN_URL_REGISTRATION));
        $runUrl = TypeCoerce::asString($data['runUrl'] ?? '');
        if ($runUrl === '') {
            return null;
        }
        return ['runUrl' => $runUrl, 'at' => TypeCoerce::asString($data['at'] ?? '')];
    }

    public function saveRegistration(string $runUrl, string $at): void
    {
        AutomationState::set(
            AutomationState::RUN_URL_REGISTRATION,
            json_encode(['runUrl' => $runUrl, 'at' => $at], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        );
        AutomationState::delete(AutomationState::RUN_URL_STATUS_CACHE, true);
    }

    public function clearRegistration(): void
    {
        AutomationState::delete(AutomationState::RUN_URL_REGISTRATION);
        AutomationState::delete(AutomationState::RUN_URL_STATUS_CACHE, true);
    }

    /**
     * ClaimRev's Status for $runUrl when it was cached less than
     * STATUS_CACHE_SECONDS before $now, else null.
     *
     * @return array<string, mixed>|null
     */
    public function cachedStatus(string $runUrl, int $now): ?array
    {
        $data = self::decode(AutomationState::get(AutomationState::RUN_URL_STATUS_CACHE));
        if (
            $data === null
            || TypeCoerce::asString($data['runUrl'] ?? '') !== $runUrl
            || $now - TypeCoerce::asInt($data['at'] ?? 0) >= self::STATUS_CACHE_SECONDS
            || !is_array($data['status'] ?? null)
        ) {
            return null;
        }
        /** @var array<string, mixed> */
        return $data['status'];
    }

    /** @param array<string, mixed> $status */
    public function saveStatus(string $runUrl, array $status, int $now): void
    {
        AutomationState::set(
            AutomationState::RUN_URL_STATUS_CACHE,
            json_encode(['at' => $now, 'runUrl' => $runUrl, 'status' => $status], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            true
        );
    }

    private function storeNewSecret(): string
    {
        $secret = RunUrlSignature::generateSecret();
        // The base64url text is what is encrypted, shown, registered and used as the HMAC key.
        AutomationState::set(AutomationState::RUN_URL_SECRET, self::crypto()->encryptStandard($secret));
        return $secret;
    }

    /** 'run_url_fail_' + 48 hex characters = 61, under the 64-character name column. */
    private static function failureKey(string $address): string
    {
        return AutomationState::RUN_URL_FAIL_PREFIX . substr(hash('sha256', $address), 0, 48);
    }

    private static function likePrefix(string $prefix): string
    {
        return addcslashes($prefix, '%_\\') . '%';
    }

    /** @return array<array-key, mixed>|null */
    private static function decode(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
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
