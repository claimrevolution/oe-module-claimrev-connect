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
 * the certificate self-check (RunUrlSelfCheck), then POST Register. Nothing
 * is sent when the URL breaks a rule or the certificate would be refused.
 *
 * status(): GET Status inside a fault boundary, so the Setup card shows
 * "status unavailable" instead of failing.
 *
 * @phpstan-type Status array{state: string, registered: bool, lastPingAt: string, lastStatusCode: int|null, lastError: string, consecutiveFailures: int, paused: bool}
 */
final class RunUrlRegistration
{
    public const OUTCOME_REGISTERED = 'registered';
    public const OUTCOME_INVALID_URL = 'invalid_url';
    public const OUTCOME_CERTIFICATE = 'certificate';
    public const OUTCOME_NOT_ENABLED = 'not_enabled';
    public const OUTCOME_REFUSED = 'refused';
    public const OUTCOME_FAILED = 'failed';

    public const STATUS_OK = 'ok';
    public const STATUS_NOT_ENABLED = 'not_enabled';
    public const STATUS_UNAVAILABLE = 'unavailable';

    public const CERTIFICATE_MESSAGE = "ClaimRev will refuse this site's certificate (self-signed or untrusted). "
        . "Use a publicly trusted certificate (e.g. Let's Encrypt), or set up cron / an external pinger instead.";
    public const NOT_ENABLED_MESSAGE = "ClaimRev hasn't enabled this yet — use an external pinger with the URL and secret.";
    public const UNREACHABLE_NOTE = "This server could not reach its own run URL to check its certificate, so it was registered anyway. ClaimRev's status is the authority.";

    /**
     * @param \Closure(string): string $selfCheck RunUrlSelfCheck::OK, CERTIFICATE or UNREACHABLE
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
