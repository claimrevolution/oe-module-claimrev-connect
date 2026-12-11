<?php

/**
 * Registering the run URL with ClaimRev, and reading ClaimRev's status for it.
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
 * register(): the URL rules ClaimRev enforces (RunUrl::problems()), then
 * the self-check (RunUrlSelfCheck: certificate, and whether PHP sees the
 * call as HTTPS), then POST Register. Nothing is sent when the URL breaks a
 * rule, the certificate would be refused, or run.php would refuse every
 * call as not HTTPS. Never logs the secret or an exception object.
 *
 * status(): GET Status inside a fault boundary, so the Setup card shows
 * "status unavailable" instead of failing. cachedStatus() reuses an answer
 * for RunUrlStore::STATUS_CACHE_SECONDS.
 *
 * @phpstan-type Status array{state: string, registered: bool, lastPingAt: string, lastStatusCode: int|null, lastError: string, consecutiveFailures: int, paused: bool}
 */
final class RunUrlRegistration
{
    public const OUTCOME_REGISTERED = 'registered';
    public const OUTCOME_INVALID_URL = 'invalid_url';
    public const OUTCOME_CERTIFICATE = 'certificate';
    public const OUTCOME_NOT_HTTPS = 'not_https';
    public const OUTCOME_NOT_ENABLED = 'not_enabled';
    public const OUTCOME_REFUSED = 'refused';
    public const OUTCOME_FAILED = 'failed';

    public const STATUS_OK = 'ok';
    public const STATUS_NOT_ENABLED = 'not_enabled';
    public const STATUS_UNAVAILABLE = 'unavailable';

    public const CERTIFICATE_MESSAGE = "ClaimRev will refuse this site's certificate (self-signed or untrusted). "
        . "Use a publicly trusted certificate (e.g. Let's Encrypt), or set up cron / an external pinger instead.";
    public const NOT_HTTPS_MESSAGE = "PHP on this server doesn't see requests as HTTPS, so the run URL would refuse every call. "
        . "Behind a reverse proxy, forward X-Forwarded-Proto (or set HTTPS=on / fastcgi_param HTTPS on); see the README, Sites without cron.";
    public const NOT_ENABLED_MESSAGE = "ClaimRev hasn't enabled this yet — use an external pinger with the URL and secret.";
    public const FORBIDDEN_MESSAGE = "ClaimRev refused this login (403): the ZITADEL key's user needs a default ClaimRev account. "
        . "Ask ClaimRev support to set one, then register again.";
    public const UNREACHABLE_NOTE = "This server could not reach its own run URL to check its certificate, so it was registered anyway. ClaimRev's status is the authority.";

    /**
     * @param \Closure(string): string $selfCheck RunUrlSelfCheck::OK, CERTIFICATE, NOT_HTTPS or UNREACHABLE
     * @param \Closure(string, string): array{isError: bool, message: string} $register ClaimRevApi::registerRunner() with the other fields bound
     * @return array{outcome: string, message: string, problems: list<string>, note: string}
     */
    public static function register(string $runUrl, #[\SensitiveParameter] string $secret, \Closure $selfCheck, \Closure $register): array
    {
        $problems = RunUrl::problems($runUrl);
        if ($problems !== []) {
            return self::result(
                self::OUTCOME_INVALID_URL,
                implode(' ', array_map(static fn (string $p): string => RunUrl::reason($p), $problems)),
                $problems
            );
        }

        $note = '';
        $checked = $selfCheck($runUrl);
        if ($checked === RunUrlSelfCheck::CERTIFICATE) {
            return self::result(self::OUTCOME_CERTIFICATE, self::CERTIFICATE_MESSAGE);
        }
        if ($checked === RunUrlSelfCheck::NOT_HTTPS) {
            return self::result(self::OUTCOME_NOT_HTTPS, self::NOT_HTTPS_MESSAGE);
        }
        if ($checked !== RunUrlSelfCheck::OK) {
            $note = self::UNREACHABLE_NOTE;
        }

        try {
            $answer = $register($runUrl, $secret);
        } catch (ClaimRevApiException $e) {
            if ($e->httpStatusCode === 404) {
                return self::result(self::OUTCOME_NOT_ENABLED, self::NOT_ENABLED_MESSAGE);
            }
            ServiceContainer::getLogger()->error('ClaimRev run URL: Register failed', ['status' => $e->httpStatusCode, 'error' => $e->getMessage()]);
            if ($e->httpStatusCode === 403) {
                return self::result(self::OUTCOME_FAILED, self::FORBIDDEN_MESSAGE);
            }
            return self::result(self::OUTCOME_FAILED, 'ClaimRev did not register the run URL: ' . $e->getMessage());
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error('ClaimRev run URL: Register failed', ['error' => $e->getMessage()]);
            return self::result(self::OUTCOME_FAILED, 'ClaimRev did not register the run URL: ' . $e->getMessage());
        }
        if ($answer['isError']) {
            return self::result(
                self::OUTCOME_REFUSED,
                'ClaimRev refused the run URL' . ($answer['message'] !== '' ? ': ' . $answer['message'] : '.')
            );
        }
        return self::result(self::OUTCOME_REGISTERED, $answer['message'], [], $note);
    }

    /**
     * @param \Closure(string): array<string, mixed> $fetch ClaimRevApi::runnerStatus()
     * @return Status
     */
    public static function status(string $runUrl, \Closure $fetch): array
    {
        try {
            return self::normalizeStatus($fetch($runUrl));
        } catch (ClaimRevApiException $e) {
            if ($e->httpStatusCode === 404) {
                return self::emptyStatus(self::STATUS_NOT_ENABLED);
            }
            ServiceContainer::getLogger()->warning('ClaimRev run URL: Status unavailable', ['status' => $e->httpStatusCode, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->warning('ClaimRev run URL: Status unavailable', ['error' => $e->getMessage()]);
        }
        return self::emptyStatus(self::STATUS_UNAVAILABLE);
    }

    /**
     * status() through a cache: a cached answer younger than
     * RunUrlStore::STATUS_CACHE_SECONDS is reused unless $refresh. An
     * unavailable answer is not cached, so the next page load tries again.
     * A cache that can't be read or written is skipped.
     *
     * @param \Closure(string): array<string, mixed> $fetch ClaimRevApi::runnerStatus()
     * @param \Closure(string): (array<string, mixed>|null) $read RunUrlStore::cachedStatus() at now
     * @param \Closure(string, Status): void $write RunUrlStore::saveStatus() at now
     * @return Status
     */
    public static function cachedStatus(string $runUrl, \Closure $fetch, \Closure $read, \Closure $write, bool $refresh): array
    {
        if (!$refresh) {
            try {
                $cached = $read($runUrl);
                if ($cached !== null) {
                    return self::fromCache($cached);
                }
            } catch (\Throwable $e) {
                ServiceContainer::getLogger()->warning('ClaimRev run URL: Status cache unreadable', ['error' => $e->getMessage()]);
            }
        }
        $status = self::status($runUrl, $fetch);
        if ($status['state'] !== self::STATUS_UNAVAILABLE) {
            try {
                $write($runUrl, $status);
            } catch (\Throwable $e) {
                ServiceContainer::getLogger()->warning('ClaimRev run URL: Status not cached', ['error' => $e->getMessage()]);
            }
        }
        return $status;
    }

    /**
     * @param array<string, mixed> $cached
     * @return Status
     */
    private static function fromCache(array $cached): array
    {
        $state = TypeCoerce::asString($cached['state'] ?? '');
        if ($state === self::STATUS_NOT_ENABLED) {
            return self::emptyStatus(self::STATUS_NOT_ENABLED);
        }
        return self::normalizeStatus($cached);
    }

    /**
     * @param array<string, mixed> $raw
     * @return Status
     */
    public static function normalizeStatus(array $raw): array
    {
        return [
            'state' => self::STATUS_OK,
            'registered' => TypeCoerce::asBool($raw['registered'] ?? false),
            'lastPingAt' => TypeCoerce::asString($raw['lastPingAt'] ?? ''),
            'lastStatusCode' => TypeCoerce::asNullableInt($raw['lastStatusCode'] ?? null),
            'lastError' => TypeCoerce::asString($raw['lastError'] ?? ''),
            'consecutiveFailures' => TypeCoerce::asInt($raw['consecutiveFailures'] ?? 0),
            'paused' => TypeCoerce::asBool($raw['paused'] ?? false),
        ];
    }

    /** @return Status */
    private static function emptyStatus(string $state): array
    {
        return [
            'state' => $state,
            'registered' => false,
            'lastPingAt' => '',
            'lastStatusCode' => null,
            'lastError' => '',
            'consecutiveFailures' => 0,
            'paused' => false,
        ];
    }

    /**
     * @param list<string> $problems
     * @return array{outcome: string, message: string, problems: list<string>, note: string}
     */
    private static function result(string $outcome, string $message, array $problems = [], string $note = ''): array
    {
        return ['outcome' => $outcome, 'message' => $message, 'problems' => $problems, 'note' => $note];
    }
}
