<?php

/**
 * Can this server reach ClaimRev? Tells "the network is blocking ClaimRev"
 * apart from "ClaimRev answered and refused".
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
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use OpenEMR\BC\ServiceContainer;

/**
 * For each host an environment needs (its sign-in authority and its API
 * server), in order, stopping that host at its first failure:
 *
 * 1. DNS: the host's IPv4 (else IPv6) addresses. No address means
 *    `dns_failed`, unless a proxy is configured (the proxy resolves names
 *    for a server that may not be able to).
 * 2. HTTPS: one GET of a harmless URL (the authority's OpenID discovery
 *    document, the API's base URL) with short timeouts and http_errors off.
 *    Any HTTP response at all is `reachable`; a transport failure is
 *    classified by its cURL errno as `dns_failed`, `blocked` (refused or
 *    timed out: most likely an outbound firewall), `tls_failed` (HTTPS
 *    inspection or an outdated CA bundle) or `error`.
 *
 * Never sends a key, a secret or a token. Runs only when someone asks for
 * it (a button, or a sign-in that just failed), never on page load.
 *
 * Stored runs (AutomationState `setup_last_network_check`) keep only the
 * facts; messages are rebuilt by describe() when shown.
 *
 * @phpstan-type Target array{host: string, port: int, purpose: string, environments: list<string>, url: string}
 * @phpstan-type Result array{host: string, port: int, purpose: string, environments: list<string>, url: string, status: string, ips: list<string>, httpStatus: int|null, errno: int|null, error: string}
 * @phpstan-type Proxy array{name: string, value: string}
 * @phpstan-type Run array{scope: string, at: string, results: list<Result>, proxy: list<Proxy>}
 */
final class NetworkCheck
{
    public const REACHABLE = 'reachable';
    public const DNS_FAILED = 'dns_failed';
    public const BLOCKED = 'blocked';
    public const TLS_FAILED = 'tls_failed';
    public const ERROR = 'error';

    public const PURPOSE_ZITADEL = 'zitadel';
    public const PURPOSE_B2C = 'b2c';
    public const PURPOSE_API = 'api';

    public const PURPOSE_LABELS = [
        self::PURPOSE_ZITADEL => 'Sign-in (ZITADEL key)',
        self::PURPOSE_B2C => 'Sign-in (Client ID / Secret)',
        self::PURPOSE_API => 'ClaimRev API',
    ];

    /** run() scope covering every built-in environment's hosts. */
    public const SCOPE_ALL = 'all';

    /** No credentials, no redirects, never throw on an HTTP error status. */
    public const HTTP_OPTIONS = [
        'connect_timeout' => 5,
        'timeout' => 8,
        'http_errors' => false,
        'allow_redirects' => false,
    ];

    /** Proxy variables PHP (Guzzle and libcurl) may use, in display order. */
    public const PROXY_VARIABLES = [
        'HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy', 'ALL_PROXY', 'all_proxy', 'NO_PROXY', 'no_proxy',
    ];

    private const ERROR_MAX = 200;

    /** cURL errnos, by what they mean for reaching a host. */
    private const DNS_ERRNOS = [5, 6];
    private const BLOCKED_ERRNOS = [7, 28];
    private const TLS_ERRNOS = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    /** @var callable(string): list<string> */
    private $resolver;
    /** @var callable(string): (string|false) */
    private $getenv;

    /**
     * @param (callable(string): list<string>)|null $resolver a host's IP addresses, [] when it doesn't resolve
     * @param (callable(string): (string|false))|null $getenv environment lookup (getenv)
     */
    public function __construct(
        private readonly ClientInterface $client,
        ?callable $resolver = null,
        ?callable $getenv = null,
    ) {
        $this->resolver = $resolver ?? self::resolve(...);
        $this->getenv = $getenv ?? static fn (string $name): string|false => getenv($name);
    }

    public static function make(): self
    {
        // Guzzle picks up HTTPS_PROXY / NO_PROXY itself, as the module's API calls do.
        return new self(new Client());
    }

    /**
     * The hosts one environment needs: its sign-in authority (ZITADEL when it
     * signs in with a key, else Azure B2C) and its API server. A URL that is
     * not configured (Custom (D) without its overrides) is left out.
     *
     * @return list<Target>
     */
    public static function targetsFor(GlobalConfig $config, string $environment, bool $usesKey): array
    {
        $env = ClaimRevEnvironment::normalize($environment);
        $envConfig = $config->withEnvironment($env);
        $targets = [];
        if ($usesKey) {
            self::addTarget($targets, $env, self::PURPOSE_ZITADEL, static fn (): string => self::discoveryUrl($envConfig->getZitadelAuthority()));
        } else {
            self::addTarget($targets, $env, self::PURPOSE_B2C, static fn (): string => self::b2cDiscoveryUrl($envConfig->getClientAuthority()));
        }
        self::addTarget($targets, $env, self::PURPOSE_API, static fn (): string => rtrim($envConfig->getApiServer(), '/') . '/');
        return $targets;
    }

    /**
     * Every built-in environment's hosts, both sign-in kinds (for the
     * Connectivity tab's "all environments" check).
     *
     * @return list<Target>
     */
    public static function allTargets(GlobalConfig $config): array
    {
        $targets = [];
        foreach (array_keys(GlobalConfig::builtInZitadelInstances()) as $env) {
            $envConfig = $config->withEnvironment($env);
            self::addTarget($targets, $env, self::PURPOSE_ZITADEL, static fn (): string => self::discoveryUrl($envConfig->getZitadelAuthority()));
            self::addTarget($targets, $env, self::PURPOSE_B2C, static fn (): string => self::b2cDiscoveryUrl($envConfig->getClientAuthority()));
            self::addTarget($targets, $env, self::PURPOSE_API, static fn (): string => rtrim($envConfig->getApiServer(), '/') . '/');
        }
        return $targets;
    }

    /**
     * Check each target in order.
     *
     * $knownFailures are exceptions from requests that just failed (a
     * sign-in, a key probe). A target whose host one of them already
     * answers for is not asked again: a transport failure is classified as
     * it is, and an HTTP error response means the host was reached. This
     * saves another 5-second wait per blocked host while a person waits.
     *
     * @param list<Target> $targets
     * @param string $scope the environment code checked, or SCOPE_ALL
     * @param string $now PHP-clock timestamp (date('Y-m-d H:i:s'))
     * @param list<\Throwable> $knownFailures
     * @return Run
     */
    public function run(array $targets, string $scope, string $now, array $knownFailures = []): array
    {
        $results = [];
        foreach ($targets as $target) {
            $results[] = $this->fromKnownFailure($target, $knownFailures) ?? $this->checkTarget($target);
        }
        return ['scope' => $scope, 'at' => $now, 'results' => $results, 'proxy' => $this->proxySettings()];
    }

    /**
     * After a sign-in or API call for $environment failed with $failure:
     * check that environment's hosts, reusing what $failure already says.
     *
     * @return Run
     */
    public function checkEnvironmentAfter(\Throwable $failure, GlobalConfig $config, string $environment, bool $usesKey, string $now): array
    {
        return $this->run(
            self::targetsFor($config, $environment, $usesKey),
            ClaimRevEnvironment::normalize($environment),
            $now,
            [$failure]
        );
    }

    /**
     * For an error message after a sign-in or API call for $environment
     * failed: check that environment's hosts (checkEnvironmentAfter), store
     * the run for the Setup checklist, and return diagnosis(). '' when the
     * failure is not one the network could explain (worthChecking()). Never
     * throws: it only adds detail to an error that is already being shown.
     */
    public function diagnoseFailure(\Throwable $failure, GlobalConfig $config, string $environment, bool $usesKey, string $now): string
    {
        if (!self::worthChecking($failure)) {
            return '';
        }
        try {
            $run = $this->checkEnvironmentAfter($failure, $config, $environment, $usesKey, $now);
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->warning('ClaimRev network check failed', ['exception' => $e]);
            return '';
        }
        try {
            self::save($run);
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->warning('ClaimRev network check could not be saved', ['exception' => $e]);
        }
        return self::diagnosis($run['results']);
    }

    /**
     * Whether a failure could be the network's fault, so a network check
     * would say something: a sign-in failure, an API failure, or a
     * transport error anywhere in the chain. Not for missing settings or a
     * bad key file.
     */
    public static function worthChecking(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof ClaimRevAuthenticationException || $x instanceof ClaimRevApiException || $x instanceof GuzzleException) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Target $target
     * @return Result
     */
    public function checkTarget(array $target): array
    {
        $ips = ($this->resolver)($target['host']);
        if ($ips === [] && !$this->hasProxy()) {
            return self::result($target, self::DNS_FAILED, [], null, null, 'DNS lookup returned no addresses');
        }
        try {
            $response = $this->client->request('GET', $target['url'], self::HTTP_OPTIONS);
        } catch (GuzzleException $e) {
            [$status, $errno, $error] = self::classify($e);
            return self::result($target, $status, $ips, null, $errno, $error);
        }
        return self::result($target, self::REACHABLE, $ips, $response->getStatusCode(), null, '');
    }

    /**
     * The result $failures already give for $target's host, or null.
     *
     * @param Target $target
     * @param list<\Throwable> $failures
     * @return Result|null
     */
    private function fromKnownFailure(array $target, array $failures): ?array
    {
        foreach ($failures as $failure) {
            for ($x = $failure; $x !== null; $x = $x->getPrevious()) {
                if (!$x instanceof RequestException && !$x instanceof ConnectException) {
                    continue;
                }
                if (strtolower($x->getRequest()->getUri()->getHost()) !== $target['host']) {
                    continue;
                }
                $ips = ($this->resolver)($target['host']);
                $response = $x instanceof RequestException ? $x->getResponse() : null;
                if ($response !== null) {
                    return self::result($target, self::REACHABLE, $ips, $response->getStatusCode(), null, '');
                }
                [$status, $errno, $error] = self::classify($x);
                return self::result($target, $status, $ips, null, $errno, $error);
            }
        }
        return null;
    }

    /**
     * A transport failure's status, cURL errno (null when unknown) and error text.
     *
     * @return array{0: string, 1: int|null, 2: string}
     */
    public static function classify(\Throwable $e): array
    {
        $context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];
        $context = is_array($context) ? $context : [];
        $errno = isset($context['errno']) && is_numeric($context['errno']) ? (int) $context['errno'] : null;
        if ($errno === null && preg_match('/cURL error (\d+)/', $e->getMessage(), $m) === 1) {
            $errno = (int) $m[1];
        }
        $error = isset($context['error']) && is_string($context['error']) && $context['error'] !== ''
            ? $context['error']
            : (string) preg_replace('/^cURL error \d+: | \(see https?:\/\/curl\.[^)]*\)$/', '', $e->getMessage());
        $error = self::oneLine($error);

        if ($errno !== null) {
            return [self::statusForErrno($errno), $errno, $error];
        }
        // No errno (another handler): only a ConnectException says the connection itself failed.
        if ($e instanceof ConnectException) {
            if (preg_match('/resolve|getaddrinfo|name or service not known|no such host/i', $error) === 1) {
                return [self::DNS_FAILED, null, $error];
            }
            if (preg_match('/ssl|tls|certificate/i', $error) === 1) {
                return [self::TLS_FAILED, null, $error];
            }
            if (preg_match('/refused|timed out|timeout|no route/i', $error) === 1) {
                return [self::BLOCKED, null, $error];
            }
        }
        return [self::ERROR, null, $error];
    }

    public static function statusForErrno(int $errno): string
    {
        return match (true) {
            in_array($errno, self::DNS_ERRNOS, true) => self::DNS_FAILED,
            in_array($errno, self::BLOCKED_ERRNOS, true) => self::BLOCKED,
            in_array($errno, self::TLS_ERRNOS, true) => self::TLS_FAILED,
            default => self::ERROR,
        };
    }

    /**
     * Plain-English message and fix for one result.
     *
     * @param Result $result
     * @return array{message: string, fix: string}
     */
    public static function describe(array $result): array
    {
        $host = $result['host'];
        $port = $result['port'];
        $error = $result['error'];
        return match ($result['status']) {
            self::REACHABLE => [
                'message' => "Reached {$host} (HTTP " . ($result['httpStatus'] ?? '?') . ').',
                'fix' => '',
            ],
            self::DNS_FAILED => [
                'message' => $result['errno'] === 5
                    ? "This server can't look up its proxy server, so it can't reach {$host} ({$error})."
                    : "This server can't look up {$host} (DNS lookup failed).",
                'fix' => self::dnsFix(),
            ],
            self::BLOCKED => [
                'message' => "This server can't connect to {$host} on port {$port} (" . self::blockedReason($result) . '). '
                    . 'Its outbound firewall is probably blocking it.',
                'fix' => "Allow outbound HTTPS ({$port}) from this server to the hosts listed below. "
                    . 'Allowlist by hostname; the IP addresses can change.',
            ],
            self::TLS_FAILED => [
                'message' => "This server reached {$host} on port {$port}, but the secure (TLS) connection failed ({$error}).",
                'fix' => self::tlsFix(),
            ],
            default => [
                'message' => "This server couldn't reach {$host}" . ($error !== '' ? ": {$error}." : '.'),
                'fix' => "Check the server's network and proxy settings. If it keeps happening, send these results to ClaimRev support.",
            ],
        };
    }

    /**
     * One paragraph for an error message: what could not be reached and why,
     * then each distinct fix once; or, when every host answered, that the
     * network is not the problem. '' for no results.
     *
     * @param list<Result> $results
     */
    public static function diagnosis(array $results): string
    {
        if ($results === []) {
            return '';
        }
        $sentences = [];
        $blockedPorts = [];
        $fixes = [];
        foreach ($results as $result) {
            $host = $result['host'];
            switch ($result['status']) {
                case self::REACHABLE:
                    continue 2;
                case self::DNS_FAILED:
                    $sentences[] = "Couldn't reach {$host}: DNS lookup failed.";
                    $fixes['dns'] = self::dnsFix();
                    break;
                case self::BLOCKED:
                    $sentences[] = "Couldn't reach {$host}: " . self::blockedReason($result) . ' — likely an outbound firewall.';
                    $blockedPorts[$result['port']][] = $host;
                    $fixes['blocked'] = '';
                    break;
                case self::TLS_FAILED:
                    $sentences[] = "Couldn't reach {$host}: the secure (TLS) connection failed — likely HTTPS inspection or an outdated CA bundle.";
                    $fixes['tls'] = self::tlsFix();
                    break;
                default:
                    $sentences[] = "Couldn't reach {$host}" . ($result['error'] !== '' ? ": {$result['error']}." : '.');
                    $fixes['error'] = "Check the server's network and proxy settings.";
            }
        }
        if ($sentences === []) {
            $hosts = array_column($results, 'host');
            $last = array_pop($hosts);
            $list = $hosts === [] ? $last : implode(', ', $hosts) . ' and ' . $last;
            return "This server reached {$list}, so the network is not blocking ClaimRev; "
                . "the problem is in the request itself (the key or the Client ID / Secret) or on ClaimRev's side.";
        }
        if (isset($fixes['blocked'])) {
            $allow = [];
            foreach ($blockedPorts as $port => $hosts) {
                $allow[] = "Allow outbound HTTPS ({$port}) from this server to " . implode(', ', $hosts) . '.';
            }
            $fixes['blocked'] = implode(' ', $allow) . ' Allowlist by hostname; the IP addresses can change.';
        }
        return implode(' ', array_merge($sentences, array_values($fixes)));
    }

    /** $failure followed by $diagnosis, when there is one. */
    public static function explain(string $failure, string $diagnosis): string
    {
        return $diagnosis === '' ? $failure : $failure . ' ' . $diagnosis;
    }

    /**
     * Proxy variables visible to PHP, credentials masked. A lowercase
     * variant with the same value as its uppercase one (getenv is
     * case-insensitive on Windows) is listed once.
     *
     * @return list<Proxy>
     */
    public function proxySettings(): array
    {
        $out = [];
        $seen = [];
        foreach (self::PROXY_VARIABLES as $name) {
            $value = ($this->getenv)($name);
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $key = strtoupper($name) . "\0" . $value;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['name' => $name, 'value' => self::maskCredentials(trim($value))];
        }
        return $out;
    }

    /** "scheme://user:pass@host:port" with the user:pass part replaced by ***. */
    public static function maskCredentials(string $value): string
    {
        return (string) preg_replace('#^((?:[a-z][a-z0-9+.\-]*://)?)[^/]*@#i', '$1***@', $value);
    }

    /**
     * The results for the hosts $environment uses.
     *
     * @param Run $run
     * @return list<Result>
     */
    public static function resultsFor(array $run, string $environment): array
    {
        $env = ClaimRevEnvironment::normalize($environment);
        return array_values(array_filter(
            $run['results'],
            static fn (array $result): bool => in_array($env, $result['environments'], true)
        ));
    }

    /** @param Run $run */
    public static function save(array $run): void
    {
        AutomationState::set(AutomationState::SETUP_LAST_NETWORK_CHECK, (string) json_encode($run, JSON_UNESCAPED_SLASHES));
    }

    /**
     * The last stored run, or null when there is none. Throws when the state
     * table can't be read (SetupChecklistFacts reports that as unknown).
     *
     * @return Run|null
     */
    public static function load(): ?array
    {
        return self::parse(AutomationState::get(AutomationState::SETUP_LAST_NETWORK_CHECK));
    }

    /** @return Run|null */
    public static function parse(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        return self::fromArray(json_decode($json, true));
    }

    /**
     * A run from decoded JSON (or a facts array), every field typed; null
     * when it is not a run.
     *
     * @return Run|null
     */
    public static function fromArray(mixed $data): ?array
    {
        if (!is_array($data) || !isset($data['scope'], $data['results']) || !is_array($data['results'])) {
            return null;
        }
        $results = [];
        foreach ($data['results'] as $row) {
            if (!is_array($row) || !isset($row['host'], $row['status'])) {
                continue;
            }
            $results[] = [
                'host' => TypeCoerce::asString($row['host']),
                'port' => TypeCoerce::asInt($row['port'] ?? 443),
                'purpose' => TypeCoerce::asString($row['purpose'] ?? ''),
                'environments' => self::stringList($row['environments'] ?? []),
                'url' => TypeCoerce::asString($row['url'] ?? ''),
                'status' => TypeCoerce::asString($row['status']),
                'ips' => self::stringList($row['ips'] ?? []),
                'httpStatus' => isset($row['httpStatus']) ? TypeCoerce::asInt($row['httpStatus']) : null,
                'errno' => isset($row['errno']) ? TypeCoerce::asInt($row['errno']) : null,
                'error' => TypeCoerce::asString($row['error'] ?? ''),
            ];
        }
        $proxy = [];
        foreach (is_array($data['proxy'] ?? null) ? $data['proxy'] : [] as $row) {
            if (is_array($row) && isset($row['name'], $row['value'])) {
                $proxy[] = ['name' => TypeCoerce::asString($row['name']), 'value' => TypeCoerce::asString($row['value'])];
            }
        }
        return [
            'scope' => TypeCoerce::asString($data['scope']),
            'at' => TypeCoerce::asString($data['at'] ?? ''),
            'results' => $results,
            'proxy' => $proxy,
        ];
    }

    // --- helpers ---------------------------------------------------------

    /**
     * Add the target $url() names, merging environments when its host is
     * already listed. A URL that isn't configured is skipped.
     *
     * @param list<Target> $targets
     * @param callable(): string $url
     */
    private static function addTarget(array &$targets, string $env, string $purpose, callable $url): void
    {
        try {
            $resolved = $url();
        } catch (ModuleNotConfiguredException) {
            return;
        }
        $parts = parse_url($resolved);
        $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';
        if ($host === '') {
            return;
        }
        foreach ($targets as $i => $existing) {
            if ($existing['host'] === $host) {
                if (!in_array($env, $existing['environments'], true)) {
                    $targets[$i]['environments'][] = $env;
                }
                return;
            }
        }
        $scheme = strtolower($parts['scheme'] ?? 'https');
        $targets[] = [
            'host' => $host,
            'port' => isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'http' ? 80 : 443),
            'purpose' => $purpose,
            'environments' => [$env],
            'url' => $resolved,
        ];
    }

    private static function discoveryUrl(string $authority): string
    {
        return rtrim($authority, '/') . '/.well-known/openid-configuration';
    }

    /** The B2C policy's discovery document; never the token endpoint itself. */
    private static function b2cDiscoveryUrl(string $tokenUrl): string
    {
        $discovery = preg_replace('#/oauth2/v2\.0/token/?$#i', '/v2.0/.well-known/openid-configuration', $tokenUrl, 1, $count);
        if ($count === 1 && is_string($discovery)) {
            return $discovery;
        }
        $parts = parse_url($tokenUrl);
        $origin = is_array($parts) && isset($parts['host'])
            ? ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : $tokenUrl;
        return $origin . '/';
    }

    /**
     * @param Target $target
     * @param list<string> $ips
     * @return Result
     */
    private static function result(array $target, string $status, array $ips, ?int $httpStatus, ?int $errno, string $error): array
    {
        return [
            'host' => $target['host'],
            'port' => $target['port'],
            'purpose' => $target['purpose'],
            'environments' => $target['environments'],
            'url' => $target['url'],
            'status' => $status,
            'ips' => $ips,
            'httpStatus' => $httpStatus,
            'errno' => $errno,
            'error' => $error,
        ];
    }

    private function hasProxy(): bool
    {
        foreach (['HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy'] as $name) {
            $value = ($this->getenv)($name);
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }
        return false;
    }

    /** @param Result $result */
    private static function blockedReason(array $result): string
    {
        $error = $result['error'];
        return match (true) {
            preg_match('/refused/i', $error) === 1 => 'connection refused',
            $result['errno'] === 28, preg_match('/timed out|timeout/i', $error) === 1 => 'connection timed out',
            preg_match('/no route/i', $error) === 1 => 'no route to host',
            default => 'could not connect',
        };
    }

    private static function dnsFix(): string
    {
        return "Check the server's DNS settings (for example /etc/resolv.conf) and that it can reach its DNS server. "
            . 'If the server has no direct internet access, set HTTPS_PROXY for the web server.';
    }

    private static function tlsFix(): string
    {
        return 'A proxy or firewall that inspects HTTPS traffic may be replacing ClaimRev\'s certificate, or this '
            . "server's CA certificate bundle is out of date. Exempt the ClaimRev hosts from HTTPS inspection, "
            . 'or update the CA bundle (the ca-certificates package).';
    }

    /**
     * A host's addresses: IPv4 first, IPv6 when it has none.
     *
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        $v4 = @gethostbynamel($host);
        if (is_array($v4) && $v4 !== []) {
            return array_values($v4);
        }
        $v6 = @dns_get_record($host, DNS_AAAA);
        $ips = [];
        foreach (is_array($v6) ? $v6 : [] as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        return $ips;
    }

    private static function oneLine(string $text): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($flat) > self::ERROR_MAX ? mb_substr($flat, 0, self::ERROR_MAX - 1) . '…' : $flat;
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
}
