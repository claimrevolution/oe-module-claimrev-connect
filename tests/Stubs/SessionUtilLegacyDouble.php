<?php

/**
 * A double of core's SessionUtil as it behaves on OpenEMR 7.x and
 * 8.0.0.x: every setSession/unsetSession/setUnsetSession call runs
 * session_start(), which replaces $_SESSION with the stored session, then
 * writes it back. $stored stands in for the session file.
 *
 * Declared only in a separate process (ModuleSessionLegacyPersistTest):
 * declaring it here would make ModuleSession persist overrides in every
 * other test.
 */

declare(strict_types=1);

namespace OpenEMR\Common\Session {
    class SessionUtil
    {
        /** @var array<string, mixed> The stored (on-disk) session. */
        public static array $stored = [];

        /** @var list<string> Calls, in order. */
        public static array $calls = [];

        private static function start(): void
        {
            $_SESSION = self::$stored;
        }

        private static function writeClose(): void
        {
            self::$stored = $_SESSION;
        }

        /** @param string|array<string, mixed> $session_key_or_array */
        public static function setSession($session_key_or_array, $session_value = null): void
        {
            self::$calls[] = 'setSession';
            self::start();
            if (is_array($session_key_or_array)) {
                foreach ($session_key_or_array as $key => $value) {
                    $_SESSION[$key] = $value;
                }
            } else {
                $_SESSION[$session_key_or_array] = $session_value;
            }
            self::writeClose();
        }

        /** @param string|list<string> $session_key_or_array */
        public static function unsetSession($session_key_or_array): void
        {
            self::$calls[] = 'unsetSession';
            self::start();
            foreach ((array) $session_key_or_array as $key) {
                unset($_SESSION[$key]);
            }
            self::writeClose();
        }

        /**
         * @param array<string, mixed> $setArray
         * @param list<string> $unsetArray
         */
        public static function setUnsetSession($setArray, $unsetArray): void
        {
            self::$calls[] = 'setUnsetSession';
            self::start();
            foreach ($setArray as $key => $value) {
                $_SESSION[$key] = $value;
            }
            foreach ($unsetArray as $key) {
                unset($_SESSION[$key]);
            }
            self::writeClose();
        }
    }
}
