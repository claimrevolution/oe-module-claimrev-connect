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
 * hash of the address, and pruned an hour after their last change.
 */
final class RunUrlStore implements RunEndpointState
{
    /** NamedLock name that keeps two run URL calls from running at once. */
    public const LOCK = 'openemr.claimrev_run_url';

    private const FAIL_PRUNE_SQL = 'DELETE FROM mod_claimrev_automation_state WHERE `name` LIKE ? '
        . 'AND (updated_at IS NULL OR updated_at < (NOW() - INTERVAL 1 HOUR))';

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

    /** Turn the run URL on with a new secret. Returns the secret, to show once. */
    public function enable(): string
    {
        $secret = $this->storeNewSecret();
        AutomationState::set(AutomationState::RUN_URL_ENABLED, '1');
        return $secret;
    }

    /** Replace the secret. Returns the new one, to show once. */
    public function regenerate(): string
    {
        return $this->storeNewSecret();
    }

    public function disable(): void
    {
        AutomationState::set(AutomationState::RUN_URL_ENABLED, '0');
        AutomationState::delete(AutomationState::RUN_URL_SECRET);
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

    public function saveFailures(string $address, array $failures): void
    {
        AutomationState::set(self::failureKey($address), json_encode($failures, JSON_THROW_ON_ERROR));
        QueryUtils::sqlStatementThrowException(self::FAIL_PRUNE_SQL, [self::likePrefix(AutomationState::RUN_URL_FAIL_PREFIX)]);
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
            AutomationState::set(AutomationState::RUN_URL_LAST_RUN, (string) $now);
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
            json_encode(['at' => $now, 'address' => $address, 'result' => $result], JSON_THROW_ON_ERROR)
        );
    }

    /** @return array{at: int, address: string, result: string}|null */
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
    }

    public function clearRegistration(): void
    {
        AutomationState::delete(AutomationState::RUN_URL_REGISTRATION);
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
