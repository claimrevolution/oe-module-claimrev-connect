<?php

/**
 * Read/write the OpenEMR session on both 7.x and 8.x.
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
 * The OpenEMR session, on every version the module supports. 8.x exposes a
 * Symfony session through SessionWrapperFactory; 7.x and the unit tests use
 * $_SESSION. Same fallback CsrfHelper uses.
 */
final class ModuleSession
{
    private static function wrapper(): ?object
    {
        if (class_exists(\OpenEMR\Common\Session\SessionWrapperFactory::class)) {
            return \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
        }
        return null;
    }

    public static function get(string $key): mixed
    {
        $session = self::wrapper();
        if ($session !== null) {
            return $session->get($key);
        }
        return $_SESSION[$key] ?? null;
    }

    public static function has(string $key): bool
    {
        $session = self::wrapper();
        if ($session !== null) {
            return (bool) $session->has($key);
        }
        return isset($_SESSION) && array_key_exists($key, $_SESSION);
    }

    public static function set(string $key, mixed $value): void
    {
        $session = self::wrapper();
        if ($session !== null) {
            $session->set($key, $value);
            return;
        }
        $_SESSION[$key] = $value;
    }

    public static function remove(string $key): void
    {
        $session = self::wrapper();
        if ($session !== null) {
            $session->remove($key);
            return;
        }
        unset($_SESSION[$key]);
    }
}
