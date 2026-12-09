<?php

/**
 * The Setup checklist's on-demand "Test connection": signs in and makes one
 * authenticated call, then remembers the result.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use GuzzleHttp\Exception\RequestException;

/**
 * Runs only when someone clicks Test connection (never on page load), and
 * stores {ok, environment, at, message, network} as JSON in AutomationState so
 * the checklist can show the last result and when it was taken. The
 * environment is stored so a test of another environment is never shown as
 * this one's. `network` is what a network check found after a failure
 * (NetworkCheck::diagnosis()), '' when none ran.
 *
 * @phpstan-type Result array{ok: bool, environment: string, at: string, message: string, network: string}
 */
final class SetupConnectionCheck
{
    public const MESSAGE_MAX = 300;
    public const NETWORK_MAX = 1000;

    /**
     * @param callable(): mixed $probe e.g. fn () => ClaimRevApi::makeFromGlobals()->getDefaultAccount()
     * @param string $now PHP-clock timestamp (date('Y-m-d H:i:s'))
     * @param (callable(\Throwable): string)|null $diagnose after a failure, e.g. a network check of the
     *        environment's hosts; its text is kept as `network`. A diagnosis that throws is ignored.
     * @return Result
     */
    public static function run(callable $probe, string $environment, string $now, ?callable $diagnose = null): array
    {
        $env = ClaimRevEnvironment::normalize($environment);
        try {
            $probe();
            return ['ok' => true, 'environment' => $env, 'at' => $now, 'message' => '', 'network' => ''];
        } catch (ClaimRevAuthenticationException $e) {
            // "Refused" only when the sign-in service answered (4xx/5xx); a timeout or a
            // blocked connection is a failure the network check explains.
            $message = (self::wasAnswered($e) ? 'Sign-in was refused: ' : 'Sign-in failed: ') . $e->getMessage();
            $failure = $e;
        } catch (\Throwable $e) {
            $message = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
            $failure = $e;
        }
        $network = '';
        if ($diagnose !== null) {
            try {
                $network = self::oneLine($diagnose($failure), self::NETWORK_MAX);
            } catch (\Throwable) {
                $network = '';
            }
        }
        return ['ok' => false, 'environment' => $env, 'at' => $now, 'message' => self::oneLine($message), 'network' => $network];
    }

    /** @param Result $result */
    public static function save(array $result): void
    {
        AutomationState::set(AutomationState::SETUP_LAST_CONNECTION_TEST, (string) json_encode($result));
    }

    /**
     * The last stored result, or null when there is none. Throws when the
     * state table can't be read (SetupChecklistFacts reports that as unknown).
     *
     * @return Result|null
     */
    public static function load(): ?array
    {
        return self::parse(AutomationState::get(AutomationState::SETUP_LAST_CONNECTION_TEST));
    }

    /** @return Result|null */
    public static function parse(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !array_key_exists('ok', $data)) {
            return null;
        }
        return [
            'ok' => $data['ok'] === true,
            'environment' => ClaimRevEnvironment::normalize($data['environment'] ?? null),
            'at' => TypeCoerce::asString($data['at'] ?? ''),
            'message' => TypeCoerce::asString($data['message'] ?? ''),
            'network' => TypeCoerce::asString($data['network'] ?? ''),
        ];
    }

    /** Whether $e's chain holds an HTTP error response (the service answered). */
    private static function wasAnswered(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof RequestException && $x->getResponse() !== null) {
                return true;
            }
        }
        return false;
    }

    private static function oneLine(string $message, int $max = self::MESSAGE_MAX): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $message));
        return mb_strlen($flat) > $max ? mb_substr($flat, 0, $max - 1) . '…' : $flat;
    }
}
