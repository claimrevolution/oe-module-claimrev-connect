<?php

/**
 * Works out which ClaimRev environment a ZITADEL key belongs to.
 *
 * The key file does not name its instance, but only the instance that issued a
 * key will accept it. So each built-in environment's instance is asked for a
 * token; the one that answers is the key's home. Saving a key with "Detect
 * automatically" uses this to store it under the right environment, and a
 * stored key that fails to sign in is checked the same way, turning
 * "Token: No" into an instruction.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use SensitiveParameter;

final class ZitadelEnvironmentCheck
{
    public const ENVIRONMENT_NAMES = ['P' => 'Production', 'S' => 'Staging', 'D' => 'Custom (D)'];

    /** The instance issued a token for the key. */
    public const ACCEPTED = 'accepted';
    /** The instance answered and refused the key. */
    public const REJECTED = 'rejected';
    /** No answer either way: network failure, a timeout, rate limiting or a server error. */
    public const UNREACHABLE = 'unreachable';

    /**
     * Short timeouts: a person is waiting on the Setup or Connectivity tab,
     * and Detect automatically may ask two instances in a row.
     */
    public const HTTP_OPTIONS = ['connect_timeout' => 5, 'timeout' => 8];

    /** @var list<GuzzleException> transport failures of this instance's probes, for NetworkCheck */
    private array $failures = [];

    public function __construct(private readonly ClientInterface $client)
    {
    }

    /**
     * The transport failures probe() has seen (oldest first), so a network
     * check can say why an instance was UNREACHABLE without asking again.
     *
     * @return list<GuzzleException>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    public static function make(): self
    {
        return new self(new Client(self::HTTP_OPTIONS));
    }

    /**
     * Ask one ZITADEL instance for a token with this key.
     *
     * @param array{keyId: string, key: string, userId: string} $keyFile
     * @return self::ACCEPTED|self::REJECTED|self::UNREACHABLE
     */
    public function probe(#[SensitiveParameter] array $keyFile, string $authority, string $projectId): string
    {
        try {
            $response = $this->client->request('POST', ZitadelAuth::tokenEndpoint($authority), [
                'form_params' => ZitadelAuth::tokenRequestForm($keyFile, $authority, $projectId, time()),
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            $this->failures[] = $e;
            return self::UNREACHABLE;
        }
        $status = $response->getStatusCode();
        if ($status === 200) {
            return self::ACCEPTED;
        }
        // 408 Request Timeout and 429 Too Many Requests say nothing about the key.
        return $status >= 500 || $status === 408 || $status === 429 ? self::UNREACHABLE : self::REJECTED;
    }

    /**
     * Try every built-in environment's instance in order (P, then S) and stop
     * at the first that accepts the key.
     *
     * @param array{keyId: string, key: string, userId: string} $keyFile
     * @param ?string $skip an environment already asked (and refused), not asked again
     * @return array{environment: ?string, statuses: array<string, string>}
     */
    public function detect(#[SensitiveParameter] array $keyFile, ?string $skip = null): array
    {
        $statuses = [];
        foreach (GlobalConfig::builtInZitadelInstances() as $env => $instance) {
            if ($env === $skip) {
                continue;
            }
            $statuses[$env] = $this->probe($keyFile, $instance['authority'], $instance['projectId']);
            if ($statuses[$env] === self::ACCEPTED) {
                return ['environment' => $env, 'statuses' => $statuses];
            }
        }
        return ['environment' => null, 'statuses' => $statuses];
    }

    /**
     * The built-in environment whose ZITADEL instance accepts this key, or null if none does.
     *
     * @param array{keyId: string, key: string, userId: string} $keyFile
     * @param ?string $skip an environment already asked (and refused), not asked again
     */
    public function findEnvironment(#[SensitiveParameter] array $keyFile, ?string $skip = null): ?string
    {
        return $this->detect($keyFile, $skip)['environment'];
    }

    /**
     * A user-facing explanation when the active environment's key belongs to
     * a different environment, else null. Never throws: it only decorates an
     * error that is already being shown.
     */
    public static function mismatchHint(GlobalConfig $config): ?string
    {
        try {
            return self::make()->mismatchFor($config);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * mismatchHint() with this instance's client. The active environment
     * just failed to sign in, so only the other built-in one is asked. Null
     * for Custom (D): a D key is for an instance of its own, and finding it
     * on P or S would not mean it was stored in the wrong place.
     */
    public function mismatchFor(GlobalConfig $config): ?string
    {
        try {
            $current = ClaimRevEnvironment::normalize($config->getEnvironment());
            if ($current === 'D') {
                return null;
            }
            $found = $this->findEnvironment(ZitadelKeyStore::getKeyFile($current), $current);
        } catch (\Throwable) {
            return null;
        }
        return $found === null ? null : self::describeMismatch($found, $current);
    }

    public static function describeMismatch(string $keyEnvironment, string $storedEnvironment): string
    {
        $keyName = self::ENVIRONMENT_NAMES[$keyEnvironment] ?? $keyEnvironment;
        $storedName = self::ENVIRONMENT_NAMES[$storedEnvironment] ?? $storedEnvironment;
        return "The key stored for {$storedName} ({$storedEnvironment}) belongs to the ClaimRev {$keyName} environment ({$keyEnvironment}). "
            . "On the Setup tab, remove it from {$storedName} and load it again with Detect automatically, "
            . "so it is stored for {$keyName}.";
    }
}
