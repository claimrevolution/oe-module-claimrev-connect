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
    /** No answer either way: network failure or a server error. */
    public const UNREACHABLE = 'unreachable';

    public function __construct(private readonly ClientInterface $client)
    {
    }

    public static function make(): self
    {
        // Short timeouts: a person is waiting on the Setup or Connectivity tab.
        return new self(new Client(['connect_timeout' => 10, 'timeout' => 15]));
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
        } catch (GuzzleException) {
            return self::UNREACHABLE;
        }
        $status = $response->getStatusCode();
        if ($status === 200) {
            return self::ACCEPTED;
        }
        return $status >= 500 ? self::UNREACHABLE : self::REJECTED;
    }

    /**
     * Try every built-in environment's instance in order (P, then S) and stop
     * at the first that accepts the key.
     *
     * @param array{keyId: string, key: string, userId: string} $keyFile
     * @return array{environment: ?string, statuses: array<string, string>}
     */
    public function detect(#[SensitiveParameter] array $keyFile): array
    {
        $statuses = [];
        foreach (GlobalConfig::builtInZitadelInstances() as $env => $instance) {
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
     */
    public function findEnvironment(#[SensitiveParameter] array $keyFile): ?string
    {
        return $this->detect($keyFile)['environment'];
    }

    /**
     * A user-facing explanation when the active environment's key belongs to
     * a different environment, else null. Never throws: it only decorates an
     * error that is already being shown.
     */
    public static function mismatchHint(GlobalConfig $config): ?string
    {
        try {
            $current = $config->getEnvironment();
            $found = self::make()->findEnvironment(ZitadelKeyStore::getKeyFile($current));
        } catch (\Throwable) {
            return null;
        }
        return $found === null || $found === $current ? null : self::describeMismatch($found, $current);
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
