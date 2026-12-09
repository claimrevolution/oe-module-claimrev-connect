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
use GuzzleHttp\Psr7\Utils;
use OpenEMR\BC\ServiceContainer;
use Psr\Http\Message\ResponseInterface;

/**
 * For each host an environment needs (its sign-in authority and its API
 * server), in order, stopping that host at its first failure:
 *
 * 1. DNS: the host's IPv4 (else IPv6) addresses. No address means
 *    `dns_failed`; an address no public host has (0.0.0.0, loopback,
 *    RFC 1918, link-local) means `dns_filtered` (a DNS filter's sinkhole).
 *    Neither applies when a proxy is configured (the proxy resolves names
 *    for a server that may not be able to).
 * 2. HTTPS: one GET of a harmless URL (the authority's OpenID discovery
 *    document, the API's base URL) with short timeouts and http_errors off.
 *    A sign-in host is `reachable` only when it serves its own discovery
 *    document (HTTP 200, JSON, `issuer` on that host); the API host is
 *    `reachable` on any HTTP answer except 403/407/451 or an HTML block
 *    page. Anything else is `intercepted` (a web filter or proxy answered
 *    instead). A transport failure is classified by its cURL errno and
 *    text as `dns_failed`, `blocked` (refused, timed out, cut off during
 *    the TLS handshake by a hostname-filtering firewall, or refused by the
 *    proxy), `tls_failed` (HTTPS inspection or an outdated CA bundle) or
 *    `error`. A blocked result also keeps a `reason` code (REASON_*).
 *
 * Never sends a key, a secret or a token. Runs only when someone asks for
 * it (a button, or a sign-in that just failed), never on page load.
 *
 * Stored runs (AutomationState `setup_last_network_check`) keep only the
 * facts; messages are rebuilt by describe() when shown.
 *
 * @phpstan-type Target array{host: string, port: int, purpose: string, environments: list<string>, url: string}
 * @phpstan-type Result array{host: string, port: int, purpose: string, environments: list<string>, url: string, status: string, ips: list<string>, httpStatus: int|null, errno: int|null, error: string, reason: string}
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
    /** Something answered, but not ClaimRev: a web filter's block page, a proxy's denial. */
    public const INTERCEPTED = 'intercepted';
    /** The host resolves to an address no public host has: a DNS filter's sinkhole. */
    public const DNS_FILTERED = 'dns_filtered';

    /** Why a host is BLOCKED (Result `reason`). */
    public const REASON_REFUSED = 'refused';
    public const REASON_TIMEOUT = 'timeout';
    /** Connected, then nothing came back before the overall timeout. */
    public const REASON_NO_RESPONSE = 'no_response';
    public const REASON_NO_ROUTE = 'no_route';
    public const REASON_NET_UNREACHABLE = 'net_unreachable';
    /** Reset or closed during the TLS handshake: a firewall that filters by hostname (SNI). */
    public const REASON_HANDSHAKE_CUT = 'handshake_cut';
    /** The proxy answered CONNECT with an error (403, 407). */
    public const REASON_PROXY_REFUSED = 'proxy_refused';
    /** The proxy server itself could not be reached. */
    public const REASON_PROXY_UNREACHABLE = 'proxy_unreachable';
    public const REASON_CONNECT = 'connect';

    public const PURPOSE_ZITADEL = 'zitadel';
    public const PURPOSE_B2C = 'b2c';
    public const PURPOSE_API = 'api';

    /** Purposes whose host is a sign-in service (an OpenID provider). */
    public const SIGN_IN_PURPOSES = [self::PURPOSE_ZITADEL, self::PURPOSE_B2C];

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

    /** How much of a response body is read to judge it. */
    private const BODY_MAX = 65536;

    /** cURL errnos, by what they mean for reaching a host. */
    private const DNS_ERRNOS = [5, 6];
    private const BLOCKED_ERRNOS = [7, 28];
    private const TLS_ERRNOS = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    /**
     * SSL connect, empty reply, send and receive errors: when their text says
     * the connection was reset or closed, something cut it off mid-handshake.
     */
    private const CUT_OFF_ERRNOS = [35, 52, 55, 56];
    private const CUT_OFF_TEXT = '/reset by peer|SSL_ERROR_SYSCALL|unexpected eof|connection was reset|failed to receive handshake|connection closed/i';
    /** An errno 35 with this text is a real TLS failure (certificate, alert, a non-TLS answer). */
    private const TLS_TEXT = '/certificate|alert|wrong version number/i';
    private const PROXY_REFUSED_TEXT = '/from proxy after CONNECT/i';

    /** HTTP statuses a filter or proxy answers with; ClaimRev's API never does at its root. */
    private const DENIAL_STATUSES = [403, 407, 451];

    /** Words on typical web-filter block pages (FortiGuard, Zscaler, Umbrella, Sophos, ...). */
    private const BLOCK_PAGE_TEXT = '/web\s*page\s*blocked|site\s*(?:has\s*been\s*|is\s*)?blocked|blocked\s*(?:by|page|site)|access\s*to\s*this\s*(?:site|page|web\s*site)\s*(?:is|has\s*been)\s*(?:blocked|denied)|'
        . 'web\s*filter|url\s*filter|content\s*filter|fortiguard|fortinet|zscaler|websense|forcepoint|barracuda|sophos|palo\s*alto|'
        . 'untangle|cisco\s*umbrella|opendns|blue\s*coat|netsweeper|lightspeed|smoothwall|securly|watchguard|sonicwall/i';

    /** @var callable(string): list<string> */
    private $resolver;
    /** @var callable(string): (string|false) */
    private $getenv;
    /** @var array<string, mixed> */
    private array $server;
    private string $sapi;

    /**
     * @param (callable(string): list<string>)|null $resolver a host's IP addresses, [] when it doesn't resolve
     * @param (callable(string): (string|false))|null $getenv environment lookup (getenv)
     * @param array<string, mixed>|null $server server variables ($_SERVER), read before the environment as Guzzle does
     * @param string|null $sapi PHP_SAPI; under a web server HTTP_PROXY is never used (httpoxy)
     */
    public function __construct(
        private readonly ClientInterface $client,
        ?callable $resolver = null,
        ?callable $getenv = null,
        ?array $server = null,
        ?string $sapi = null,
    ) {
        $this->resolver = $resolver ?? self::resolve(...);
        $this->getenv = $getenv ?? static fn (string $name): string|false => getenv($name);
        $this->server = $server ?? $_SERVER;
        $this->sapi = $sapi ?? PHP_SAPI;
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
        $viaProxy = $this->hasProxy();
        if (!$viaProxy) {
            if ($ips === []) {
                return self::result($target, self::DNS_FAILED, [], null, null, 'DNS lookup returned no addresses');
            }
            $filtered = self::filteredAddresses($ips);
            if ($filtered !== []) {
                return self::result($target, self::DNS_FILTERED, $ips, null, null, 'resolves to ' . implode(', ', $filtered));
            }
        }
        try {
            $response = $this->client->request('GET', $target['url'], self::HTTP_OPTIONS);
        } catch (GuzzleException $e) {
            [$status, $errno, $error, $reason] = self::classify($e, $viaProxy, $target['host']);
            return self::result($target, $status, $ips, null, $errno, $error, $reason);
        }
        [$status, $note] = self::judge($target, $response, true);
        return self::result($target, $status, $ips, $response->getStatusCode(), null, $note);
    }

    /**
     * Whether an HTTP answer came from the host itself: [status, note]. With
     * $strict a sign-in host must serve its own discovery document (an HTTP
     * 200 JSON whose `issuer` is on that host). Otherwise (the API host, or
     * an answer to some other request) only a denial status or an HTML block
     * page counts as intercepted. The note is for support: the status and,
     * for HTML, the page title.
     *
     * @param Target $target
     * @return array{0: string, 1: string}
     */
    private static function judge(array $target, ResponseInterface $response, bool $strict): array
    {
        $code = $response->getStatusCode();
        $type = strtolower($response->getHeaderLine('Content-Type'));
        $body = self::bodyPrefix($response);
        $isHtml = str_contains($type, 'html') || preg_match('/^\s*<(?:!doctype|html|head|body|title)/i', $body) === 1;
        $note = static function () use ($code, $type, $body, $isHtml): string {
            $parts = ["HTTP {$code}"];
            if ($type !== '') {
                $parts[] = $type;
            }
            if ($isHtml && preg_match('#<title[^>]*>(.*?)</title>#is', $body, $m) === 1) {
                $parts[] = 'title "' . self::oneLine(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '"';
            }
            return self::oneLine(implode('; ', $parts));
        };
        if ($strict && in_array($target['purpose'], self::SIGN_IN_PURPOSES, true)) {
            if ($code === 200) {
                $data = json_decode($body, true);
                $issuer = is_array($data) ? ($data['issuer'] ?? null) : null;
                $issuerHost = is_string($issuer) ? parse_url($issuer, PHP_URL_HOST) : null;
                if (is_string($issuerHost) && strtolower($issuerHost) === $target['host']) {
                    return [self::REACHABLE, ''];
                }
            }
            return [self::INTERCEPTED, $note()];
        }
        if (in_array($code, self::DENIAL_STATUSES, true) || ($isHtml && preg_match(self::BLOCK_PAGE_TEXT, $body) === 1)) {
            return [self::INTERCEPTED, $note()];
        }
        return [self::REACHABLE, ''];
    }

    /** Up to BODY_MAX bytes of the body, from its start; '' when it can't be read. */
    private static function bodyPrefix(ResponseInterface $response): string
    {
        try {
            $stream = $response->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $text = Utils::copyToString($stream, self::BODY_MAX);
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            return $text;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * The addresses no public host has: unspecified, loopback, private
     * (RFC 1918, IPv6 ULA) and link-local. A DNS filter answers with one of
     * these for a name it blocks.
     *
     * @param list<string> $ips
     * @return list<string>
     */
    public static function filteredAddresses(array $ips): array
    {
        $out = [];
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            $linkLocal = str_starts_with($ip, '169.254.') || preg_match('/^fe[89ab][0-9a-f]:/i', $ip) === 1;
            if ($public === false || $linkLocal) {
                $out[] = $ip;
            }
        }
        return $out;
    }

    /**
     * Whether any sign-in host in $results is not reachable: a sign-in
     * would only wait out the same failure.
     *
     * @param list<Result> $results
     */
    public static function signInBlocked(array $results): bool
    {
        foreach ($results as $result) {
            if (in_array($result['purpose'], self::SIGN_IN_PURPOSES, true) && $result['status'] !== self::REACHABLE) {
                return true;
            }
        }
        return false;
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
                $viaProxy = $this->hasProxy();
                $filtered = $viaProxy ? [] : self::filteredAddresses($ips);
                if ($filtered !== []) {
                    return self::result($target, self::DNS_FILTERED, $ips, null, null, 'resolves to ' . implode(', ', $filtered));
                }
                $response = $x instanceof RequestException ? $x->getResponse() : null;
                if ($response !== null) {
                    // An answer to another request (a token POST): not held to the discovery-document test.
                    [$status, $note] = self::judge($target, $response, false);
                    return self::result($target, $status, $ips, $response->getStatusCode(), null, $note);
                }
                [$status, $errno, $error, $reason] = self::classify($x, $viaProxy, $target['host']);
                return self::result($target, $status, $ips, null, $errno, $error, $reason);
            }
        }
        return null;
    }

    /**
     * A transport failure's status, cURL errno (null when unknown), error
     * text and, for BLOCKED, the reason code (REASON_*; '' otherwise).
     *
     * @param bool $viaProxy whether a proxy is configured for HTTPS
     * @param string $host the host the request was for ('' when unknown)
     * @return array{0: string, 1: int|null, 2: string, 3: string}
     */
    public static function classify(\Throwable $e, bool $viaProxy = false, string $host = ''): array
    {
        $context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];
        $context = is_array($context) ? $context : [];
        $errno = isset($context['errno']) && is_numeric($context['errno']) ? (int) $context['errno'] : null;
        if ($errno === null && preg_match('/cURL error (\d+)/', $e->getMessage(), $m) === 1) {
            $errno = (int) $m[1];
        }
        // Guzzle 7 appends " for <url>" after cURL's "(see ...)" pointer.
        $error = isset($context['error']) && is_string($context['error']) && $context['error'] !== ''
            ? $context['error']
            : (string) preg_replace('/^cURL error \d+: | \(see https?:\/\/curl\.[^)]*\)(?: for \S+)?$/', '', $e->getMessage());
        $error = self::oneLine($error);

        if ($errno !== null) {
            $status = self::statusFor($errno, $error);
        } elseif ($e instanceof ConnectException) {
            // No errno (another handler): only a ConnectException says the connection itself failed.
            $status = match (true) {
                preg_match('/resolve|getaddrinfo|name or service not known|no such host/i', $error) === 1 => self::DNS_FAILED,
                preg_match(self::CUT_OFF_TEXT, $error) === 1 => self::BLOCKED,
                preg_match('/ssl|tls|certificate/i', $error) === 1 => self::TLS_FAILED,
                preg_match('/refused|timed out|timeout|no route|unreachable/i', $error) === 1 => self::BLOCKED,
                default => self::ERROR,
            };
        } else {
            $status = self::ERROR;
        }
        $reason = $status === self::BLOCKED ? self::blockedReasonCode($errno, $error, $viaProxy, $host) : '';
        return [$status, $errno, $error, $reason];
    }

    /**
     * A cURL failure's status from its errno and text. Hostname-filtering
     * firewalls let the TCP connection through and then reset or close it
     * once they see the TLS SNI, so a reset during the handshake is BLOCKED,
     * not a TLS problem; a certificate or alert error stays TLS_FAILED.
     */
    public static function statusFor(int $errno, string $error): string
    {
        if (in_array($errno, self::CUT_OFF_ERRNOS, true)) {
            if ($errno === 56 && preg_match(self::PROXY_REFUSED_TEXT, $error) === 1) {
                return self::BLOCKED;
            }
            if ($errno === 35 && preg_match(self::TLS_TEXT, $error) === 1) {
                return self::TLS_FAILED;
            }
            if (preg_match(self::CUT_OFF_TEXT, $error) === 1) {
                return self::BLOCKED;
            }
        }
        return self::statusForErrno($errno);
    }

    /** Why a BLOCKED failure failed (REASON_*), from its errno and text. */
    private static function blockedReasonCode(?int $errno, string $error, bool $viaProxy, string $host): string
    {
        $connectFailed = $errno === 7 || $errno === null;
        return match (true) {
            preg_match(self::PROXY_REFUSED_TEXT, $error) === 1 => self::REASON_PROXY_REFUSED,
            ($errno === null || in_array($errno, self::CUT_OFF_ERRNOS, true)) && preg_match(self::CUT_OFF_TEXT, $error) === 1 => self::REASON_HANDSHAKE_CUT,
            // A failed connect through a proxy is to the proxy, unless it names the host itself (NO_PROXY).
            $connectFailed && (preg_match('/\bto proxy\b/i', $error) === 1
                || ($viaProxy && ($host === '' || stripos($error, $host) === false))) => self::REASON_PROXY_UNREACHABLE,
            preg_match('/network is unreachable/i', $error) === 1 => self::REASON_NET_UNREACHABLE,
            preg_match('/refused/i', $error) === 1 => self::REASON_REFUSED,
            preg_match('/no route/i', $error) === 1 => self::REASON_NO_ROUTE,
            preg_match('/operation timed out after \d+ milliseconds with 0 (?:out of -?\d+ )?bytes received/i', $error) === 1 => self::REASON_NO_RESPONSE,
            $errno === 28, preg_match('/timed out|timeout/i', $error) === 1 => self::REASON_TIMEOUT,
            default => self::REASON_CONNECT,
        };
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
            self::DNS_FILTERED => [
                'message' => "This server looks up {$host} as " . self::sinkholeList($result)
                    . ', which means it resolves to a blocked/sinkhole address — a DNS filter may be blocking it.',
                'fix' => self::dnsFilterFix(),
            ],
            self::INTERCEPTED => [
                'message' => "{$host} answered, but not by ClaimRev — a web filter or proxy may be blocking it"
                    . ($error !== '' ? " ({$error})." : ($result['httpStatus'] !== null ? " (HTTP {$result['httpStatus']})." : '.')),
                'fix' => self::interceptFix(),
            ],
            self::BLOCKED => match ($result['reason']) {
                self::REASON_PROXY_REFUSED => [
                    'message' => "This server can't reach {$host}: the proxy refused this host ({$error}).",
                    'fix' => 'Ask your proxy administrator to allow these hosts (the ones listed below) for HTTPS (CONNECT to port ' . $port . ').',
                ],
                self::REASON_PROXY_UNREACHABLE => [
                    'message' => "This server can't reach {$host}: it can't connect to the proxy server ({$error}).",
                    'fix' => self::proxyUnreachableFix(),
                ],
                default => [
                    'message' => "This server can't connect to {$host} on port {$port} (" . self::blockedReason($result) . ').'
                        . (self::reasonNamesItsCause($result['reason']) ? '' : ' Its outbound firewall is probably blocking it.'),
                    'fix' => "Allow outbound HTTPS ({$port}) from this server to the hosts listed below. "
                        . 'Allowlist by hostname; the IP addresses can change.'
                        . ($result['reason'] === self::REASON_HANDSHAKE_CUT ? ' ' . self::sniFix() : ''),
                ],
            },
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
        $proxyRefused = [];
        $filteredHosts = [];
        $interceptedHosts = [];
        $sni = false;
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
                case self::DNS_FILTERED:
                    $sentences[] = "Couldn't reach {$host}: it resolves to a blocked/sinkhole address — a DNS filter may be blocking it ("
                        . self::sinkholeList($result) . ').';
                    $filteredHosts[] = $host;
                    $fixes['dns_filtered'] = '';
                    break;
                case self::INTERCEPTED:
                    $sentences[] = "Couldn't reach {$host}: it answered, but not by ClaimRev — a web filter or proxy may be blocking it"
                        . ($result['httpStatus'] !== null ? " (HTTP {$result['httpStatus']})." : '.');
                    $interceptedHosts[] = $host;
                    $fixes['intercepted'] = '';
                    break;
                case self::BLOCKED:
                    if ($result['reason'] === self::REASON_PROXY_REFUSED) {
                        $sentences[] = "Couldn't reach {$host}: the proxy refused this host.";
                        $proxyRefused[] = $host;
                        $fixes['proxy_refused'] = '';
                        break;
                    }
                    if ($result['reason'] === self::REASON_PROXY_UNREACHABLE) {
                        $sentences[] = "Couldn't reach {$host}: this server can't connect to the proxy server.";
                        $fixes['proxy_unreachable'] = self::proxyUnreachableFix();
                        break;
                    }
                    $sentences[] = "Couldn't reach {$host}: " . self::blockedReason($result)
                        . (self::reasonNamesItsCause($result['reason']) ? '.' : ' — likely an outbound firewall.');
                    $blockedPorts[$result['port']][] = $host;
                    $fixes['blocked'] = '';
                    if ($result['reason'] === self::REASON_HANDSHAKE_CUT) {
                        $sni = true;
                    }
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
            $fixes['blocked'] = implode(' ', $allow) . ' Allowlist by hostname; the IP addresses can change.'
                . ($sni ? ' ' . self::sniFix() : '');
        }
        if (isset($fixes['dns_filtered'])) {
            $fixes['dns_filtered'] = self::dnsFilterFix(implode(', ', $filteredHosts));
        }
        if (isset($fixes['intercepted'])) {
            $fixes['intercepted'] = self::interceptFix(implode(', ', $interceptedHosts));
        }
        if (isset($fixes['proxy_refused'])) {
            $fixes['proxy_refused'] = 'Ask your proxy administrator to allow these hosts: ' . implode(', ', $proxyRefused) . '.';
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
     * case-insensitive on Windows) is listed once. Under a web server
     * HTTP_PROXY / http_proxy are left out: they can come from a request's
     * Proxy header (httpoxy), Guzzle ignores them there, and they never
     * apply to HTTPS anyway.
     *
     * @return list<Proxy>
     */
    public function proxySettings(): array
    {
        $out = [];
        $seen = [];
        foreach (self::PROXY_VARIABLES as $name) {
            $value = $this->variable($name);
            if ($value === null) {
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

    /**
     * "scheme://user:pass@host:port" with the user:pass part replaced by
     * ***. Masks up to the last @, so a password with an unencoded @ or /
     * never shows.
     */
    public static function maskCredentials(string $value): string
    {
        return (string) preg_replace('#^((?:[a-z][a-z0-9+.\-]*://)?).*@#i', '$1***@', $value);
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
            $status = TypeCoerce::asString($row['status']);
            $errno = isset($row['errno']) ? TypeCoerce::asInt($row['errno']) : null;
            $error = TypeCoerce::asString($row['error'] ?? '');
            $host = TypeCoerce::asString($row['host']);
            $reason = TypeCoerce::asString($row['reason'] ?? '');
            if ($reason === '' && $status === self::BLOCKED) {
                // A run stored before reasons were kept.
                $reason = self::blockedReasonCode($errno, $error, false, $host);
            }
            $results[] = [
                'host' => $host,
                'port' => TypeCoerce::asInt($row['port'] ?? 443),
                'purpose' => TypeCoerce::asString($row['purpose'] ?? ''),
                'environments' => self::stringList($row['environments'] ?? []),
                'url' => TypeCoerce::asString($row['url'] ?? ''),
                'status' => $status,
                'ips' => self::stringList($row['ips'] ?? []),
                'httpStatus' => isset($row['httpStatus']) ? TypeCoerce::asInt($row['httpStatus']) : null,
                'errno' => $errno,
                'error' => $error,
                'reason' => $reason,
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
    private static function result(array $target, string $status, array $ips, ?int $httpStatus, ?int $errno, string $error, string $reason = ''): array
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
            'reason' => $reason,
        ];
    }

    private function hasProxy(): bool
    {
        foreach (['HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy'] as $name) {
            if ($this->variable($name) !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * A proxy variable's value: the server variables first, then the
     * environment (as Guzzle reads them); null when unset or empty. Under a
     * web server HTTP_PROXY / http_proxy are never read (httpoxy).
     */
    private function variable(string $name): ?string
    {
        if (strtoupper($name) === 'HTTP_PROXY' && !in_array($this->sapi, ['cli', 'phpdbg'], true)) {
            return null;
        }
        $value = $this->server[$name] ?? null;
        if (!is_string($value) || trim($value) === '') {
            $value = ($this->getenv)($name);
        }
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** @param Result $result */
    private static function blockedReason(array $result): string
    {
        return match ($result['reason']) {
            self::REASON_REFUSED => 'connection refused',
            self::REASON_TIMEOUT => 'connection timed out',
            self::REASON_NO_RESPONSE => 'connected but got no response — a firewall or proxy may be holding the connection',
            self::REASON_NO_ROUTE => 'no route to host',
            self::REASON_NET_UNREACHABLE => 'network is unreachable',
            self::REASON_HANDSHAKE_CUT => 'the connection was cut off during the secure handshake — typically a firewall that filters by hostname',
            self::REASON_PROXY_REFUSED => 'the proxy refused this host',
            self::REASON_PROXY_UNREACHABLE => "can't connect to the proxy server",
            default => 'could not connect',
        };
    }

    /** Whether blockedReason() already says what is probably blocking it. */
    private static function reasonNamesItsCause(string $reason): bool
    {
        return in_array($reason, [self::REASON_HANDSHAKE_CUT, self::REASON_NO_RESPONSE, self::REASON_PROXY_REFUSED, self::REASON_PROXY_UNREACHABLE], true);
    }

    /** @param Result $result */
    private static function sinkholeList(array $result): string
    {
        $filtered = self::filteredAddresses($result['ips']);
        return implode(', ', $filtered !== [] ? $filtered : $result['ips']);
    }

    private static function dnsFilterFix(string $hosts = 'the ClaimRev hosts listed below'): string
    {
        return "Ask whoever manages this server's DNS or DNS filter to allow {$hosts}, "
            . 'and check the hosts file (/etc/hosts) for an entry that overrides them.';
    }

    private static function interceptFix(string $hosts = 'the ClaimRev hosts listed below'): string
    {
        return "Ask whoever manages this server's web filter or proxy to allow {$hosts} "
            . 'and to exempt them from HTTPS inspection.';
    }

    private static function proxyUnreachableFix(): string
    {
        return 'Check that the proxy server in HTTPS_PROXY (shown below) is right and running, and that this server can reach it.';
    }

    private static function sniFix(): string
    {
        return 'A firewall that filters by hostname must allow these exact names: they are the TLS SNI names this server sends.';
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
