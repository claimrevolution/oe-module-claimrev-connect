<?php

/**
 * The run URL's secret and its two ways of proving it: an HMAC signature or a bearer header.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use SensitiveParameter;

/**
 * signature = lowercase hex HMAC-SHA256(secret, timestamp + "\n" + "POST" + "\n" + path)
 *
 * IMPORTANT: the HMAC key is the secret's base64url TEXT (the 43 characters
 * Setup shows, stores encrypted and registers with ClaimRev), used as a raw
 * string. It is NOT the 32 decoded bytes. Bearer auth compares the same
 * text. This was agreed with the ClaimRev server (OpenEmrRunner pinger);
 * changing it breaks every registered site.
 */
final class RunUrlSignature
{
    /** Accepted clock difference between the caller and this server, in seconds. */
    public const MAX_SKEW_SECONDS = 300;

    public const SECRET_BYTES = 32;

    /** A new secret: 32 random bytes as base64url text without padding (43 characters). */
    public static function generateSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
    }

    /**
     * @param string $timestamp unix seconds, exactly as sent in X-ClaimRev-Timestamp
     * @param string $path the request path including any query string
     */
    public static function compute(#[SensitiveParameter] string $secret, string $timestamp, string $path): string
    {
        // The key is the base64url text itself, not its decoded bytes (see the class comment).
        return hash_hmac('sha256', $timestamp . "\n" . 'POST' . "\n" . $path, $secret);
    }

    public static function verify(
        #[SensitiveParameter] string $secret,
        string $timestamp,
        string $signature,
        string $path,
        int $now
    ): bool {
        if ($secret === '' || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return false;
        }
        if (abs($now - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return false;
        }
        if (preg_match('/^[0-9a-fA-F]{64}$/', $signature) !== 1) {
            return false;
        }
        return hash_equals(self::compute($secret, $timestamp, $path), strtolower($signature));
    }

    /** Whether an Authorization header is "Bearer <secret>". */
    public static function bearerMatches(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $authorization): bool
    {
        if ($secret === '' || preg_match('/^Bearer\s+(\S+)\s*$/i', $authorization, $m) !== 1) {
            return false;
        }
        return hash_equals($secret, $m[1]);
    }
}
