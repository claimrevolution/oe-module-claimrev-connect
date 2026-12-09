<?php

/**
 * Connectivity information for the ClaimRev module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Modules\ClaimRevConnector\Compat\KernelCompat;

class ConnectivityInfo
{
    /** Short labels for the Connectivity tab's network table. */
    public const NETWORK_STATUS_LABELS = [
        NetworkCheck::REACHABLE => 'Reachable',
        NetworkCheck::DNS_FAILED => 'DNS lookup failed',
        NetworkCheck::BLOCKED => 'Blocked',
        NetworkCheck::TLS_FAILED => 'TLS failed',
        NetworkCheck::INTERCEPTED => 'Intercepted',
        NetworkCheck::DNS_FILTERED => 'DNS filtered',
        NetworkCheck::ERROR => 'Error',
    ];

    /**
     * One display row per host of a network check, all strings (the page
     * escapes them). Pure: never runs a check.
     *
     * @param array{scope: string, at: string, results: list<array<string, mixed>>, proxy: list<array{name: string, value: string}>} $run
     * @return list<array{host: string, purpose: string, environments: string, status: string, statusLabel: string, ips: string, httpStatus: string, message: string, fix: string}>
     */
    public static function networkRows(array $run): array
    {
        $typed = NetworkCheck::fromArray($run);
        $rows = [];
        foreach ($typed['results'] ?? [] as $result) {
            $described = NetworkCheck::describe($result);
            $environments = array_map(
                static function (string $code): string {
                    $name = ClaimRevEnvironment::name($code);
                    return str_ends_with($name, '(' . $code . ')') ? $name : $name . ' (' . $code . ')';
                },
                $result['environments']
            );
            $rows[] = [
                'host' => $result['host'],
                'purpose' => NetworkCheck::PURPOSE_LABELS[$result['purpose']] ?? $result['purpose'],
                'environments' => implode(', ', $environments),
                'status' => $result['status'],
                'statusLabel' => self::NETWORK_STATUS_LABELS[$result['status']] ?? $result['status'],
                'ips' => implode(', ', $result['ips']),
                'httpStatus' => $result['httpStatus'] === null ? '' : (string) $result['httpStatus'],
                'message' => $described['message'],
                'fix' => $described['fix'],
            ];
        }
        return $rows;
    }

    /** How long a stored network run that found the sign-in host blocked skips the sign-in. */
    public const BLOCKED_SKIP_SECONDS = 600;

    public const SKIP_SIGN_IN_BLOCKED = 'skipped: sign-in host unreachable (see Network)';
    public const SKIP_SIGN_IN_NETWORK_CHECK = 'skipped while checking the network; reload the tab to sign in';

    /**
     * Why the Connectivity tab should not sign in on this load, or '' to
     * sign in. A sign-in to a blocked host only waits out the same timeout:
     * so never on the Check network POST (the person asked about the
     * network), and not while the last stored run (under
     * BLOCKED_SKIP_SECONDS old) found this environment's sign-in host
     * unreachable. Pure: reads only its arguments.
     *
     * @param array<string, mixed>|null $run the last stored (or just-run) network check
     * @param string $environment the active environment
     * @param bool $usesKey the active environment signs in with a ZITADEL key
     * @param int $now PHP-clock Unix time
     * @param bool $networkCheckPost this load is the Check network POST
     */
    public static function signInSkipReason(?array $run, string $environment, bool $usesKey, int $now, bool $networkCheckPost): string
    {
        $typed = $run === null ? null : NetworkCheck::fromArray($run);
        if ($typed !== null) {
            $at = strtotime($typed['at']);
            $purpose = $usesKey ? NetworkCheck::PURPOSE_ZITADEL : NetworkCheck::PURPOSE_B2C;
            $signIn = array_values(array_filter(
                NetworkCheck::resultsFor($typed, $environment),
                static fn (array $result): bool => $result['purpose'] === $purpose
            ));
            $fresh = $at !== false && $now - $at >= 0 && $now - $at < self::BLOCKED_SKIP_SECONDS;
            if (($fresh || $networkCheckPost) && NetworkCheck::signInBlocked($signIn)) {
                return self::SKIP_SIGN_IN_BLOCKED;
            }
        }
        return $networkCheckPost ? self::SKIP_SIGN_IN_NETWORK_CHECK : '';
    }

    public string $identityProvider;
    /** The active ClaimRev environment, e.g. "Staging (S)"; keys are per environment. */
    public string $environment;
    public string $client_authority;
    public string $clientId;
    public string $client_scope;
    public string $client_secret;
    public string $api_server;
    public bool $hasToken;
    public string $defaultAccount;
    /** Why sign-in or the account lookup failed, for display; '' when it worked. */
    public string $authError = '';
    /** Set when the ZITADEL key belongs to a different environment than the configured one. */
    public string $environmentHint = '';
    /** Why sign-in was not attempted on this load (signInSkipReason()); '' when it was. */
    public string $signInSkipped = '';

    /**
     * @param string $skipSignIn signInSkipReason()'s answer: when not '', no token is requested
     */
    public function __construct(string $skipSignIn = '')
    {
        $bootstrap = new Bootstrap(KernelCompat::resolve()->getEventDispatcher());
        $globalsConfig = $bootstrap->getGlobalConfig();

        $environmentCode = ClaimRevEnvironment::normalize($globalsConfig->getEnvironment());
        $this->environment = ClaimRevEnvironment::name($environmentCode) . ' (' . $environmentCode . ')';

        $usesZitadel = $globalsConfig->usesZitadel();
        $this->identityProvider = $usesZitadel ? 'ZITADEL' : 'Azure B2C';

        $clientIdRaw = $globalsConfig->getClientId();
        $this->clientId = is_string($clientIdRaw) ? $clientIdRaw : '';
        if ($usesZitadel) {
            // The key file carries the service user's id, not its cr-… client name.
            $keyInfo = ZitadelKeyStore::getKeyInfo($environmentCode);
            $this->clientId = $keyInfo !== null ? 'service user ' . $keyInfo['userId'] . ', key ' . $keyInfo['keyId'] : '';
        }

        try {
            if ($usesZitadel) {
                $this->client_authority = $globalsConfig->getZitadelAuthority();
                $this->client_scope = 'urn:zitadel:iam:org:project:id:' . $globalsConfig->getZitadelProjectId() . ':aud';
            } else {
                $this->client_authority = $globalsConfig->getClientAuthority();
                $this->client_scope = $globalsConfig->getClientScope();
            }
            $this->api_server = $globalsConfig->getApiServer();
        } catch (ModuleNotConfiguredException $e) {
            $this->authError = $e->getMessage();
            $this->client_authority = '';
            $this->client_scope = '';
            $this->api_server = '';
            $this->client_secret = '';
            $this->hasToken = false;
            $this->defaultAccount = '';
            return;
        }

        $clientSecret = $usesZitadel ? '' : $globalsConfig->getClientSecret();
        $this->client_secret = is_string($clientSecret) ? $clientSecret : '';

        if ($skipSignIn !== '') {
            $this->signInSkipped = $skipSignIn;
            $this->hasToken = false;
            $this->defaultAccount = '';
            return;
        }

        try {
            // A person is waiting on this tab: connect within a few seconds.
            $api = ClaimRevApi::makeFromGlobals(true);
            $this->hasToken = $api->canConnect();
            $account = $api->getDefaultAccount();
            $accountValue = $account['value'] ?? null;
            $this->defaultAccount = is_string($accountValue)
                ? $accountValue
                : json_encode($account, JSON_THROW_ON_ERROR);
        } catch (ClaimRevAuthenticationException $e) {
            $this->hasToken = false;
            $this->defaultAccount = '';
            $this->authError = $e->getMessage();
            if ($usesZitadel) {
                $this->environmentHint = ZitadelEnvironmentCheck::mismatchHint($globalsConfig) ?? '';
            }
        } catch (ClaimRevApiException $e) {
            $this->hasToken = true;
            $this->defaultAccount = '';
            $this->authError = $e->getMessage();
        } catch (ModuleNotConfiguredException $e) {
            $this->hasToken = false;
            $this->defaultAccount = '';
            $this->authError = $e->getMessage();
        }
    }
}
