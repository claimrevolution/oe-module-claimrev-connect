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
 * - precheck() runs before OpenEMR is loaded (no database): HTTPS only
 *   (isHttps(), checked before any auth header is read), POST only, no
 *   query-string parameter except `site`, and `site` must name an existing
 *   site directory. A secret in the query string is never accepted: it
 *   would land in web server and proxy logs.
 * - handle() runs after: the failed-auth throttle, then the on/off switch,
 *   then auth (HMAC or bearer), then the 60-second rate limit, then the due
 *   ClaimRev services.
 *
 * Responses: 204 ran, 429 too soon, 403 not HTTPS (empty body) or bad or
 * missing auth (or blocked),
 * 503 off or not set up, 405 not POST, 500 the run itself failed. The body
 * is empty or one word; details go to the server log only, and the secret
 * is never logged.
 */
final class RunEndpoint
{
    public const HEADER_TIMESTAMP = 'X-ClaimRev-Timestamp';
    public const HEADER_SIGNATURE = 'X-ClaimRev-Signature';
    public const HEADER_AUTHORIZATION = 'Authorization';

    public const RATE_LIMIT_SECONDS = 60;
    public const FAIL_LIMIT = 10;
    public const FAIL_WINDOW_SECONDS = 600;
    public const BLOCK_SECONDS = 900;

    /** The only query-string parameter accepted. */
    public const ALLOWED_QUERY_KEYS = ['site'];

    public const RESULT_RAN = 'ran';
    public const RESULT_RATE_LIMITED = 'rate-limited';
    public const RESULT_DENIED = 'denied';
    public const RESULT_ERROR = 'error';

    private const ADDRESS_MAX = 100;

    /**
     * @param \Closure(): list<array{name: string, status: string}> $runServices
     * @param \Closure(): int $clock unix seconds
     */
    public function __construct(
        private readonly RunEndpointState $state,
        private readonly \Closure $runServices,
        private readonly \Closure $clock,
    ) {
    }

    /**
     * Checks that need no database. Returns the status to answer with, or
     * null to go on and load OpenEMR.
     *
     * @param bool $https isHttps($_SERVER)
     * @param array<array-key, mixed> $query $_GET
     */
    public static function precheck(bool $https, string $method, array $query, string $sitesBase): ?int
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
        return null;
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
     * @return array<string, string>
     */
    public static function headersFrom(array $server): array
    {
        $headers = [];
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
        }
        return $headers;
    }

    /**
     * The caller's address the way core's collectIpAddresses() builds its
     * ip_string for the login throttle: REMOTE_ADDR, plus X-Forwarded-For
     * in brackets. Behind a reverse proxy that keeps one caller's failures
     * from blocking every other caller. Capped at 100 characters.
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
     * @param string $path the request path including any query string (REQUEST_URI)
     * @param array<string, string> $headers headersFrom()
     * @return array{status: int, body: string}
     */
    public function handle(string $method, string $path, array $headers, string $address): array
    {
        if (strtoupper($method) !== 'POST') {
            return self::respond(405, 'method');
        }
        $now = ($this->clock)();

        $failures = $this->state->failures($address);
        if ($failures !== null && $failures['until'] > $now) {
            return self::respond(403, 'forbidden');
        }

        $secret = $this->state->isEnabled() ? $this->state->secret() : null;
        if ($secret === null || $secret === '') {
            return self::respond(503, 'disabled');
        }

        if (!$this->authorized($secret, $path, $headers, $now)) {
            $this->countFailure($address, $failures, $now);
            $this->state->recordCall($now, $address, self::RESULT_DENIED);
            ServiceContainer::getLogger()->warning('ClaimRev run URL: refused a call with missing or wrong auth', ['address' => $address]);
            return self::respond(403, 'forbidden');
        }

        if (!$this->state->tryBeginRun($now, self::RATE_LIMIT_SECONDS)) {
            $this->state->recordCall($now, $address, self::RESULT_RATE_LIMITED);
            return self::respond(429, 'wait');
        }
        try {
            ($this->runServices)();
            $result = self::RESULT_RAN;
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error('ClaimRev run URL: running the background services failed', ['exception' => $e]);
            $result = self::RESULT_ERROR;
        } finally {
            $this->state->endRun();
        }
        $this->state->recordCall($now, $address, $result);
        return $result === self::RESULT_RAN ? self::respond(204, '') : self::respond(500, 'error');
    }

    /** @param array<string, string> $headers */
    private function authorized(string $secret, string $path, array $headers, int $now): bool
    {
        $timestamp = $headers[self::HEADER_TIMESTAMP] ?? '';
        $signature = $headers[self::HEADER_SIGNATURE] ?? '';
        if ($timestamp !== '' || $signature !== '') {
            return RunUrlSignature::verify($secret, $timestamp, $signature, $path, $now);
        }
        return RunUrlSignature::bearerMatches($secret, $headers[self::HEADER_AUTHORIZATION] ?? '');
    }

    /**
     * Fixed 10-minute window from the first failure; the 10th failure in it
     * blocks the address for 15 minutes and starts a new window.
     *
     * @param array{n: int, since: int, until: int}|null $failures
     */
    private function countFailure(string $address, ?array $failures, int $now): void
    {
        if ($failures === null || $now - $failures['since'] >= self::FAIL_WINDOW_SECONDS) {
            $failures = ['n' => 0, 'since' => $now, 'until' => 0];
        }
        $failures['n']++;
        if ($failures['n'] >= self::FAIL_LIMIT) {
            $failures = ['n' => 0, 'since' => $now, 'until' => $now + self::BLOCK_SECONDS];
            ServiceContainer::getLogger()->warning('ClaimRev run URL: blocking an address after repeated failed auth', ['address' => $address]);
        }
        $this->state->saveFailures($address, $failures);
    }

    /** @return array{status: int, body: string} */
    private static function respond(int $status, string $body): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
