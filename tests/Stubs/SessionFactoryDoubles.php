<?php

/**
 * Minimal doubles of core's SessionWrapperFactory and the Symfony session
 * classes ModuleSession uses. NOT loaded by load.php: declaring them makes
 * ModuleSession take its 8.x factory path, so only tests that run in a
 * separate process require this file (ModuleSessionFactoryTest).
 *
 * SessionWrapperFactory mirrors core's setActiveSession() quirk: a null
 * storage argument leaves the current storage in place.
 */

declare(strict_types=1);

namespace Symfony\Component\HttpFoundation\Session\Storage {
    interface SessionStorageInterface
    {
    }

    final class MockArraySessionStorage implements SessionStorageInterface
    {
    }
}

namespace Symfony\Component\HttpFoundation\Session {
    use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

    interface SessionInterface
    {
        public function get(string $name, mixed $default = null): mixed;

        public function set(string $name, mixed $value): void;

        public function has(string $name): bool;

        public function remove(string $name): mixed;

        /** @return array<string, mixed> */
        public function all(): array;
    }

    final class Session implements SessionInterface
    {
        /** @var array<string, mixed> */
        private array $values = [];

        public function __construct(public readonly SessionStorageInterface $storage)
        {
        }

        public function get(string $name, mixed $default = null): mixed
        {
            return $this->values[$name] ?? $default;
        }

        public function set(string $name, mixed $value): void
        {
            $this->values[$name] = $value;
        }

        public function has(string $name): bool
        {
            return array_key_exists($name, $this->values);
        }

        public function remove(string $name): mixed
        {
            $old = $this->values[$name] ?? null;
            unset($this->values[$name]);
            return $old;
        }

        public function all(): array
        {
            return $this->values;
        }
    }
}

namespace OpenEMR\Common\Session {
    use Symfony\Component\HttpFoundation\Session\SessionInterface;
    use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

    class SessionWrapperFactory
    {
        private static ?self $instance = null;

        private ?SessionInterface $activeSession = null;

        private ?SessionStorageInterface $activeStorage = null;

        public static function getInstance(): self
        {
            return self::$instance ??= new self();
        }

        public function setActiveSession(SessionInterface $session, ?SessionStorageInterface $storage = null): void
        {
            $this->activeSession = $session;
            if ($storage !== null) {
                $this->activeStorage = $storage;
            }
        }

        public function getActiveStorage(): ?SessionStorageInterface
        {
            return $this->activeStorage;
        }

        public function getActiveSession(): SessionInterface
        {
            if ($this->activeSession === null) {
                throw new \LogicException('No active session in the test double');
            }
            return $this->activeSession;
        }
    }
}
