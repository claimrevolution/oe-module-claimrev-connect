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
 * A POST with no auth and certificate verification on. Any HTTP answer
 * (normally 403) means TLS verified. A TLS or certificate failure
 * (NetworkCheck::classify() says TLS_FAILED: cURL 60, 51, 77, or 35 with
 * certificate text, ...) means ClaimRev would refuse it too. Anything else
 * (the server can't reach its own public address, common behind NAT) proves
 * nothing either way.
 */
final class RunUrlSelfCheck
{
    public const OK = 'ok';
    public const CERTIFICATE = 'certificate';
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
            $this->client->request('POST', $runUrl, [
                'verify' => true,
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'timeout' => self::TIMEOUT,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
            return self::OK;
        } catch (\Throwable $e) {
            [$status] = NetworkCheck::classify($e);
            return $status === NetworkCheck::TLS_FAILED ? self::CERTIFICATE : self::UNREACHABLE;
        }
    }
}
