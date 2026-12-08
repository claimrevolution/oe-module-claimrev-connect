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
    /**
     * True only when the active SessionWrapperFactory exposes the methods
     * this class (and CsrfHelper/PatientContext) call on it.
     *
     * OpenEMR 8.0.0 through 8.0.0.3 define SessionWrapperFactory with only
     * getWrapper() -- no getInstance(), getActiveSession(), getActiveStorage()
     * or setActiveSession(). A plain class_exists() check lets those calls
     * through and fatals on that range, so every factory use is gated on
     * this check instead and falls back to the legacy $_SESSION path.
     */
    public static function hasModernFactory(): bool
    {
        return class_exists(\OpenEMR\Common\Session\SessionWrapperFactory::class)
            && method_exists(\OpenEMR\Common\Session\SessionWrapperFactory::class, 'getInstance')
            && method_exists(\OpenEMR\Common\Session\SessionWrapperFactory::class, 'getActiveStorage');
    }

    private static function wrapper(): ?\Symfony\Component\HttpFoundation\Session\SessionInterface
    {
        if (self::hasModernFactory()) {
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

    /**
     * Run $fn while core sees a session with $values overridden (e.g.
     * authUserID, authUser for a background-run identity), without ever
     * writing those values into a real user's persisted session.
     *
     * On 8.x the active session is a write-through session that saves to
     * storage on every set(), and background services can run inside a
     * logged-in user's browser request (e.g. a page load that also ticks a
     * due automation run). A plain set()/restore() would, for the duration
     * of the override, make that write-through session persist the
     * automation identity into that person's login. Instead this swaps in a
     * throwaway in-memory session (Symfony MockArraySessionStorage) seeded
     * from the real session's values, runs $fn against that, and restores
     * the real session as the active one — the real session in storage is
     * never touched.
     *
     * @param array<string, mixed> $values
     */
    public static function runWithOverrides(array $values, callable $fn): mixed
    {
        if (self::hasModernFactory()) {
            return self::runWithOverridesOnFactory($values, $fn);
        }
        return self::runWithOverridesLegacy($values, $fn);
    }

    /** @param array<string, mixed> $values */
    private static function runWithOverridesOnFactory(array $values, callable $fn): mixed
    {
        $factory = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance();
        $previous = $factory->getActiveSession();
        $previousStorage = $factory->getActiveStorage();

        $storage = new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage();
        $temp = new \Symfony\Component\HttpFoundation\Session\Session($storage);
        foreach ($previous->all() as $key => $value) {
            $temp->set($key, $value);
        }
        foreach ($values as $key => $value) {
            $temp->set($key, $value);
        }

        // The storage must be swapped too: core's SessionUtil::withWritableSession
        // looks at the factory's active storage, and with the real
        // read-and-close storage still in place it would reopen (and lock)
        // the logged-in user's PHP session for the length of the run.
        $factory->setActiveSession($temp, $storage);
        try {
            return $fn();
        } finally {
            if ($previousStorage !== null) {
                $factory->setActiveSession($previous, $previousStorage);
            } else {
                $factory->setActiveSession($previous);
                self::resetFactoryStorage($factory);
            }
        }
    }

    /**
     * setActiveSession() ignores a null storage, so it cannot put back a
     * factory that had no storage before the override. Leaving the mock
     * storage behind would make later code treat a throwaway in-memory
     * session as the real one, so clear the private property directly.
     */
    private static function resetFactoryStorage(object $factory): void
    {
        if (!property_exists($factory, 'activeStorage')) {
            return;
        }
        $property = new \ReflectionProperty($factory, 'activeStorage');
        $property->setValue($factory, null);
    }

    /**
     * Legacy ($_SESSION) path for 7.x and unit tests.
     *
     * Note: a fatal error mid-run here could leave the override values in
     * $_SESSION, because PHP writes the session back out at shutdown even
     * though the finally block below never got to run its restore. That is
     * an accepted limitation on this path (7.x has no equivalent of the 8.x
     * in-memory swap).
     *
     * @param array<string, mixed> $values
     */
    private static function runWithOverridesLegacy(array $values, callable $fn): mixed
    {
        $previous = [];
        $existed = [];
        foreach ($values as $key => $value) {
            $existed[$key] = isset($_SESSION) && array_key_exists($key, $_SESSION);
            $previous[$key] = $existed[$key] ? $_SESSION[$key] : null;
            $_SESSION[$key] = $value;
        }

        try {
            return $fn();
        } finally {
            foreach ($values as $key => $value) {
                if ($existed[$key]) {
                    $_SESSION[$key] = $previous[$key];
                } else {
                    unset($_SESSION[$key]);
                }
            }
        }
    }
}
