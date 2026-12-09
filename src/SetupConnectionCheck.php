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

/**
 * Runs only when someone clicks Test connection (never on page load), and
 * stores {ok, environment, at, message} as JSON in AutomationState so the
 * checklist can show the last result and when it was taken. The environment
 * is stored so a test of another environment is never shown as this one's.
 *
 * @phpstan-type Result array{ok: bool, environment: string, at: string, message: string}
 */
final class SetupConnectionCheck
{
    public const MESSAGE_MAX = 300;

    /**
     * @param callable(): mixed $probe e.g. fn () => ClaimRevApi::makeFromGlobals()->getDefaultAccount()
     * @param string $now PHP-clock timestamp (date('Y-m-d H:i:s'))
     * @return Result
     */
    public static function run(callable $probe, string $environment, string $now): array
    {
        $env = ClaimRevEnvironment::normalize($environment);
        try {
            $probe();
            return ['ok' => true, 'environment' => $env, 'at' => $now, 'message' => ''];
        } catch (ClaimRevAuthenticationException $e) {
            $message = 'Sign-in was refused: ' . $e->getMessage();
        } catch (\Throwable $e) {
            $message = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
        }
        return ['ok' => false, 'environment' => $env, 'at' => $now, 'message' => self::oneLine($message)];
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
        ];
    }

    private static function oneLine(string $message): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $message));
        return mb_strlen($flat) > self::MESSAGE_MAX ? mb_substr($flat, 0, self::MESSAGE_MAX - 1) . '…' : $flat;
    }
}
