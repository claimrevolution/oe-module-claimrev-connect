<?php

/**
 * The run URL's decisions: who may call it, how often, and what it answers.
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

/**
 * public/run.php is a thin shell over this class. It runs without an
 * OpenEMR login, so:
 *
 * - precheck() runs before OpenEMR is loaded (no database, nothing written):
 *   HTTPS only (isHttps(), checked before any auth header is read), POST
 *   only, no query-string parameter except `site`, `site` must name an
 *   existing site directory, and the auth headers must be well formed
 *   (wellFormedAuth(): a signature pair with a timestamp inside the window,
 *   or a bearer token shaped like a secret). A secret in the query string is
 *   never accepted: it would land in web server and proxy logs. Junk is
 *   refused here without touching the database or the audit log.
 * - handle() runs after: the on/off switch (503 with X-ClaimRev-Run:
 *   disabled), then auth (HMAC or bearer, current secret or the previous one
 *   during its grace window). A caller that proves the secret always goes
 *   on, whatever its address's failed-auth counter says. A caller that
 *   doesn't is refused; the failed-auth block only decides whether that
 *   refusal is counted and recorded (not while blocked). Then the 60-second
 *   rate limit, then the answer (202, sent and the connection closed by the
 *   accept closure), then the due ClaimRev services.
 *
 * Responses: 202 accepted and running (the run's outcome is recorded as the
 * last call, not answered), 429 too soon, 403 not HTTPS (empty body) or bad
 * or missing auth, 503 off or not set up (empty body, X-ClaimRev-Run:
 * disabled), 405 not POST. The body is empty or one word; details go to the
 * server log only, and the secret is never logged.
 *
 * @phpstan-type Response array{status: int, body: string, headers: array<string, string>, sent: bool}
 */
final class RunEndpoint
{
    public const HEADER_TIMESTAMP = 'X-ClaimRev-Timestamp';
    public const HEADER_SIGNATURE = 'X-ClaimRev-Signature';
    public const HEADER_AUTHORIZATION = 'Authorization';
    /** Sent only on the 503 for "the run URL is off or has no secret": ClaimRev pauses the registration on it. */
    public const HEADER_RUN = 'X-ClaimRev-Run';
    public const HEADER_RUN_DISABLED = 'disabled';

    public const RATE_LIMIT_SECONDS = 60;
    public const FAIL_LIMIT = 10;
    public const FAIL_WINDOW_SECONDS = 600;
    public const BLOCK_SECONDS = 900;
    /** Accepted clock difference for X-ClaimRev-Timestamp (RunUrlSignature::MAX_SKEW_SECONDS). */
    public const MAX_SKEW_SECONDS = 300;

    /** No new service starts after this once the answer is sent and the connection detached (PHP-FPM, LiteSpeed). */
    public const RUN_DEADLINE_SECONDS = 90;
    /** The same when the connection could not be detached (mod_php): the caller may still be waiting. */
    public const ATTACHED_DEADLINE_SECONDS = 25;

    /** The only query-string parameter accepted. */
    public const ALLOWED_QUERY_KEYS = ['site'];

    public const RESULT_RAN = 'ran';
    /** The run finished but at least one service reported an error. */
    public const RESULT_RAN_WITH_ERRORS = 'ran-with-errors';
    public const RESULT_RATE_LIMITED = 'rate-limited';
    public const RESULT_DENIED = 'denied';
    public const RESULT_ERROR = 'error';

    private const ADDRESS_MAX = 100;

    /**
     * @param \Closure(int): list<array{name: string, status: string}> $runServices runs the due services, starting none after the given seconds
     * @param \Closure(): int $clock unix seconds
     * @param \Closure(): bool $accept sends 202 and closes the connection before the run; true when the
     *        connection was detached (the run may use RUN_DEADLINE_SECONDS), false when not
     */
    public function __construct(
        private readonly RunEndpointState $state,
        private readonly \Closure $runServices,
        private readonly \Closure $clock,
        private readonly \Closure $accept,
    ) {
    }

    /**
     * Checks that need no database. Returns the status to answer with, or
     * null to go on and load OpenEMR.
     *
     * @param bool $https isHttps($_SERVER)
     * @param array<array-key, mixed> $query $_GET
     * @param array<string, string> $headers headersFrom($_SERVER)
     * @param int $now time()
     */
    public static function precheck(bool $https, string $method, array $query, string $sitesBase, array $headers, int $now): ?int
    {
        // HTTPS only, decided before any auth header is read.
        if (!$https) {
            return 403;
        }
        if (strtoupper($method) !== 'POST') {
            return 405;
        }
        foreach ($query as $key => $value) {
            if (!in_array((string) $key, self::ALLOWED_QUERY_KEYS, true)) {
                return 403;
            }
        }
        if (array_key_exists('site', $query) && (!is_string($query['site']) || !self::validSite($query['site'], $sitesBase))) {
            return 403;
        }
        if (!self::wellFormedAuth($headers, $now)) {
            return 403;
        }
        return null;
    }

    /**
     * Whether the auth headers could possibly be right, without the secret:
     * X-ClaimRev-Timestamp (1-12 digits, within MAX_SKEW_SECONDS of $now) and
     * X-ClaimRev-Signature (64 hex) together, or, when neither signature
     * header is sent, Authorization: Bearer with a 43-character base64url
     * token (RunUrlSignature::generateSecret()'s shape).
     *
     * @param array<string, string> $headers
     */
    public static function wellFormedAuth(array $headers, int $now): bool
    {
        $timestamp = $headers[self::HEADER_TIMESTAMP] ?? '';
        $signature = $headers[self::HEADER_SIGNATURE] ?? '';
        if ($timestamp !== '' || $signature !== '') {
            return preg_match('/^\d{1,12}$/', $timestamp) === 1
                && abs($now - (int) $timestamp) <= self::MAX_SKEW_SECONDS
                && preg_match('/^[0-9a-fA-F]{64}$/', $signature) === 1;
        }
        return preg_match('/^Bearer\s+[A-Za-z0-9_-]{43}\s*$/i', $headers[self::HEADER_AUTHORIZATION] ?? '') === 1;
    }

    /**
     * Whether the request arrived over HTTPS. Used by run.php, the Setup
     * page's gating and the registration self-check, so all three agree.
     *
     * 1. The web server says so: $_SERVER['HTTPS'] set and not "off", or
     *    REQUEST_SCHEME=https (as core decides it).
     * 2. Otherwise, only when the direct peer (REMOTE_ADDR) is loopback or a
     *    private address (isPrivateAddress()), i.e. a TLS-terminating reverse
     *    proxy on the same host or network: the first value of
     *    X-Forwarded-Proto is "https", or X-Forwarded-Ssl is "on". From a
     *    public peer those headers are the caller's own and are ignored.
     * 3. Otherwise not HTTPS.
     *
     * Behind a proxy whose address is public (PHP directly behind Cloudflare),
     * the web server must set HTTPS=on (fastcgi_param HTTPS on).
     *
     * Runs before OpenEMR is loaded: no autoloaded module classes.
     *
     * @param array<array-key, mixed> $server
     */
    public static function isHttps(array $server): bool
    {
        $https = $server['HTTPS'] ?? '';
        if ($https === true || (is_string($https) && $https !== '' && strtolower($https) !== 'off')) {
            return true;
        }
        $scheme = $server['REQUEST_SCHEME'] ?? '';
        if (is_string($scheme) && strtolower($scheme) === 'https') {
            return true;
        }
        $peer = $server['REMOTE_ADDR'] ?? '';
        if (!is_string($peer) || !self::isPrivateAddress($peer)) {
            return false;
        }
        $proto = $server['HTTP_X_FORWARDED_PROTO'] ?? '';
        if (is_string($proto) && strtolower(trim(explode(',', $proto)[0])) === 'https') {
            return true;
        }
        $ssl = $server['HTTP_X_FORWARDED_SSL'] ?? '';
        return is_string($ssl) && strtolower(trim($ssl)) === 'on';
    }

    /**
     * Loopback or private: 127/8, ::1, 10/8, 172.16/12, 192.168/16,
     * 100.64/10 (carrier-grade NAT, which FILTER_FLAG_NO_PRIV_RANGE does not
     * cover), fc00::/7, fe80::/10, and IPv4-mapped IPv6 forms of the IPv4
     * ranges. Checked by hand, not with filter flags.
     */
    public static function isPrivateAddress(string $address): bool
    {
        $packed = @inet_pton(trim($address));
        if (!is_string($packed)) {
            return false;
        }
        if (strlen($packed) === 16) {
            if ($packed === str_repeat("\0", 15) . "\1") {
                return true;
            }
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
                $packed = substr($packed, 12);
            } else {
                $b0 = ord($packed[0]);
                $b1 = ord($packed[1]);
                return ($b0 & 0xFE) === 0xFC || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80);
            }
        }
        if (strlen($packed) !== 4) {
            return false;
        }
        $a = ord($packed[0]);
        $b = ord($packed[1]);
        return $a === 127
            || $a === 10
            || ($a === 172 && ($b & 0xF0) === 16)
            || ($a === 192 && $b === 168)
            || ($a === 100 && ($b & 0xC0) === 64);
    }

    /**
     * A site name core would accept (letters, digits, '-' and inner '.'),
     * naming a directory under sites/ that holds a sqlconf.php.
     */
    public static function validSite(string $site, string $sitesBase): bool
    {
        if (strlen($site) > 64 || preg_match('/^[A-Za-z0-9][A-Za-z0-9-]*(?:\.[A-Za-z0-9-]+)*$/', $site) !== 1) {
            return false;
        }
        $dir = rtrim($sitesBase, '/\\') . '/' . $site;
        return is_dir($dir) && is_file($dir . '/sqlconf.php');
    }

    /**
     * The site to load. Always explicit, so core never picks a site from the
     * Host header. Call only after precheck() passed.
     *
     * @param array<array-key, mixed> $query
     */
    public static function siteFrom(array $query): string
    {
        $site = $query['site'] ?? null;
        return is_string($site) && $site !== '' ? $site : 'default';
    }

    /**
     * The auth headers from $_SERVER. Apache under CGI/FPM may only pass
     * Authorization as REDIRECT_HTTP_AUTHORIZATION.
     *
     * @param array<array-key, mixed> $server
     * @param array<array-key, mixed> $requestHeaders getallheaders(), when available
     * @return array<string, string>
     */
    public static function headersFrom(array $server, array $requestHeaders = []): array
    {
        $headers = [];
        // Raw request headers (getallheaders()), matched case-insensitively. Used
        // only when $server lacks the value: Apache strips Authorization from
        // $_SERVER unless configured to pass it through.
        $raw = [];
        foreach ($requestHeaders as $name => $value) {
            if (is_string($name) && is_string($value) && $value !== '') {
                $raw[strtolower($name)] = $value;
            }
        }
        $map = [
            self::HEADER_TIMESTAMP => ['HTTP_X_CLAIMREV_TIMESTAMP'],
            self::HEADER_SIGNATURE => ['HTTP_X_CLAIMREV_SIGNATURE'],
            self::HEADER_AUTHORIZATION => ['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'],
        ];
        foreach ($map as $header => $keys) {
            foreach ($keys as $key) {
                if (isset($server[$key]) && is_string($server[$key]) && $server[$key] !== '') {
                    $headers[$header] = $server[$key];
                    break;
                }
            }
            if (!isset($headers[$header]) && isset($raw[strtolower($header)])) {
                $headers[$header] = $raw[strtolower($header)];
            }
        }
        return $headers;
    }

    /**
     * The caller's address for display (the last call, the log): REMOTE_ADDR,
     * plus X-Forwarded-For in brackets the way core's collectIpAddresses()
     * builds its ip_string. Capped at 100 characters. Never used as the
     * failed-auth key: X-Forwarded-For is the caller's to choose (peerFrom()).
     *
     * @param array<array-key, mixed> $server
     */
    public static function addressFrom(array $server): string
    {
        $address = TypeCoerce::asString($server['REMOTE_ADDR'] ?? '');
        $forwarded = TypeCoerce::asString($server['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($forwarded !== '') {
            $address .= ' (' . $forwarded . ')';
        }
        return substr($address, 0, self::ADDRESS_MAX);
    }

    /**
     * The failed-auth key: REMOTE_ADDR only. Behind a reverse proxy every
     * caller shares the proxy's address, which is acceptable because a
     * caller with the secret is never refused (handle()).
     *
     * @param array<array-key, mixed> $server
     */
    public static function peerFrom(array $server): string
    {
        return substr(TypeCoerce::asString($server['REMOTE_ADDR'] ?? ''), 0, self::ADDRESS_MAX);
    }

    /**
     * @param string $path the request path including any query string (REQUEST_URI)
     * @param array<string, string> $headers headersFrom()
     * @param string $address addressFrom(), recorded and logged
     * @param string|null $peer peerFrom(), the failed-auth key; $address when null
     * @return Response
     */
    public function handle(string $method, string $path, array $headers, string $address, ?string $peer = null): array
    {
        if (strtoupper($method) !== 'POST') {
            return self::respond(405, 'method');
        }
        $now = ($this->clock)();
        $peer ??= $address;

        $secrets = [];
        if ($this->state->isEnabled()) {
            $secrets = array_values(array_filter(
                [$this->state->secret(), $this->state->graceSecret($now)],
                static fn (?string $s): bool => $s !== null && $s !== ''
            ));
        }
        if ($secrets === []) {
            return self::respond(503, '', [self::HEADER_RUN => self::HEADER_RUN_DISABLED]);
        }

        $signedAt = $this->authorized($secrets, $this->signedPaths($path), $headers, $now);
        if ($signedAt === null || ($signedAt > 0 && $signedAt <= $this->state->lastSignedTimestamp())) {
            // Refused. The failed-auth block only decides whether this is counted and recorded.
            $failures = $this->state->failures($peer);
            if ($failures !== null && $failures['until'] > $now) {
                return self::respond(403, 'forbidden');
            }
            $this->countFailure($peer, $failures, $now);
            $this->state->recordDenied($now, $address);
            ServiceContainer::getLogger()->warning(
                $signedAt === null
                    ? 'ClaimRev run URL: refused a call with missing or wrong auth'
                    : 'ClaimRev run URL: refused a signed call whose timestamp was not newer than the last one (replay)',
                ['address' => $address]
            );
            return self::respond(403, 'forbidden');
        }
        if ($signedAt > 0) {
            $this->state->saveSignedTimestamp($signedAt);
        }

        if (!$this->state->tryBeginRun($now, self::RATE_LIMIT_SECONDS)) {
            $this->state->recordCall($now, $address, self::RESULT_RATE_LIMITED);
            return self::respond(429, 'wait');
        }
        $sent = false;
        try {
            // Answer first: the caller learns the run started, not how it went.
            $detached = ($this->accept)();
            $sent = true;
            $results = ($this->runServices)($detached ? self::RUN_DEADLINE_SECONDS : self::ATTACHED_DEADLINE_SECONDS);
            $result = self::RESULT_RAN;
            foreach ($results as $one) {
                if (($one['status'] ?? '') === 'error') {
                    $result = self::RESULT_RAN_WITH_ERRORS;
                    break;
                }
            }
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error('ClaimRev run URL: running the background services failed', ['exception' => $e]);
            $result = self::RESULT_ERROR;
        } finally {
            $this->state->endRun();
        }
        try {
            $this->state->recordCall($now, $address, $result);
        } catch (\Throwable $e) {
            if (!$sent) {
                throw $e;
            }
            ServiceContainer::getLogger()->error('ClaimRev run URL: could not record the call', ['error' => $e->getMessage()]);
        }
        return $sent ? ['status' => 202, 'body' => '', 'headers' => [], 'sent' => true] : self::respond(503, 'unavailable');
    }

    /**
     * The paths a signature may cover: the path the web server received
     * (REQUEST_URI) and the path with query of the run URL registered with
     * ClaimRev, which signs Uri.PathAndQuery of that URL verbatim. Both are
     * site-controlled; the second keeps signatures working behind a proxy
     * that rewrites the path.
     *
     * @return list<string>
     */
    private function signedPaths(string $requestUri): array
    {
        $paths = [$requestUri];
        $registered = $this->state->registeredRunUrl();
        if ($registered !== null && $registered !== '') {
            $parts = parse_url($registered);
            if (is_array($parts) && isset($parts['path'])) {
                $pathAndQuery = $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
                if ($pathAndQuery !== $requestUri) {
                    $paths[] = $pathAndQuery;
                }
            }
        }
        return $paths;
    }

    /**
     * Null when not authorized; the signed timestamp for a good signature;
     * 0 for a good bearer token.
     *
     * @param list<string> $secrets the current secret, then the grace secret
     * @param list<string> $paths
     * @param array<string, string> $headers
     */
    private function authorized(#[\SensitiveParameter] array $secrets, array $paths, array $headers, int $now): ?int
    {
        $timestamp = $headers[self::HEADER_TIMESTAMP] ?? '';
        $signature = $headers[self::HEADER_SIGNATURE] ?? '';
        foreach ($secrets as $secret) {
            if ($timestamp !== '' || $signature !== '') {
                foreach ($paths as $path) {
                    if (RunUrlSignature::verify($secret, $timestamp, $signature, $path, $now)) {
                        return (int) $timestamp;
                    }
                }
            } elseif (RunUrlSignature::bearerMatches($secret, $headers[self::HEADER_AUTHORIZATION] ?? '')) {
                return 0;
            }
        }
        return null;
    }

    /**
     * Fixed 10-minute window from the first failure; the 10th failure in it
     * blocks the address for 15 minutes and starts a new window.
     *
     * @param array{n: int, since: int, until: int}|null $failures
     */
    private function countFailure(string $peer, ?array $failures, int $now): void
    {
        if ($failures === null || $now - $failures['since'] >= self::FAIL_WINDOW_SECONDS) {
            $failures = ['n' => 0, 'since' => $now, 'until' => 0];
        }
        $failures['n']++;
        if ($failures['n'] >= self::FAIL_LIMIT) {
            $failures = ['n' => 0, 'since' => $now, 'until' => $now + self::BLOCK_SECONDS];
            ServiceContainer::getLogger()->warning('ClaimRev run URL: blocking an address after repeated failed auth', ['address' => $peer]);
        }
        $this->state->saveFailures($peer, $failures);
    }

    /**
     * @param array<string, string> $headers
     * @return Response
     */
    private static function respond(int $status, string $body, array $headers = []): array
    {
        return ['status' => $status, 'body' => $body, 'headers' => $headers, 'sent' => false];
    }
}
