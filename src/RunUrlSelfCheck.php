<?php

/**
 * Before registering, this server calls its own run URL to see whether a
 * certificate-verifying client (like ClaimRev's pinger) would accept it.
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

/**
 * A GET with no auth and certificate verification on. run.php's precheck
 * answers it before OpenEMR loads, so it counts no failure and records no
 * call: HTTPS first (403, empty body, when PHP doesn't see the request as
 * HTTPS), then the method (405). So:
 *
 * - 403 with an empty body: TLS verified, but PHP on this server doesn't see
 *   the request as HTTPS (a TLS-terminating proxy without X-Forwarded-Proto,
 *   or HTTPS=on missing): NOT_HTTPS, ClaimRev's calls would all be refused.
 * - any other HTTP answer (normally 405): TLS verified: OK.
 * - a TLS or certificate failure (NetworkCheck::classify() says TLS_FAILED:
 *   cURL 60, 51, 77, or 35 with certificate text, ...): ClaimRev would
 *   refuse it too: CERTIFICATE.
 * - anything else (the server can't reach its own public address, common
 *   behind NAT) proves nothing either way: UNREACHABLE.
 */
final class RunUrlSelfCheck
{
    public const OK = 'ok';
    public const CERTIFICATE = 'certificate';
    public const NOT_HTTPS = 'not_https';
    public const UNREACHABLE = 'unreachable';

    public const CONNECT_TIMEOUT = 5;
    public const TIMEOUT = 10;

    public function __construct(private readonly ClientInterface $client)
    {
    }

    public static function make(): self
    {
        return new self(new Client());
    }

    public function check(string $runUrl): string
    {
        try {
            $response = $this->client->request('GET', $runUrl, [
                'verify' => true,
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'timeout' => self::TIMEOUT,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (\Throwable $e) {
            [$status] = NetworkCheck::classify($e);
            return $status === NetworkCheck::TLS_FAILED ? self::CERTIFICATE : self::UNREACHABLE;
        }
        if ($response->getStatusCode() === 403 && trim((string) $response->getBody()) === '') {
            return self::NOT_HTTPS;
        }
        return self::OK;
    }
}
