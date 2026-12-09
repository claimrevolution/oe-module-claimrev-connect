<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Support;

use ClaimRevStubState;

/**
 * In-memory stand-ins for mod_claimrev_auth_keys (one row per environment),
 * the legacy singleton mod_claimrev_auth, core's globals table and the
 * AutomationState rows (mod_claimrev_automation_state), installed
 * as ClaimRevStubState's responder. Answers the queries ZitadelKeyStore and
 * ClaimRevEnvironment run by what they are; anything else falls through to
 * the FIFO queue.
 */
final class FakeAuthTables
{
    public const KEYS = 'mod_claimrev_auth_keys';
    public const LEGACY = 'mod_claimrev_auth';

    /**
     * environment => row. A row's `token_valid` says whether its cached token
     * is still outside the refresh margin.
     *
     * @var array<string, array{zitadel_key: ?string, zitadel_key_id: string, zitadel_user_id: string, zitadel_key_expires: string, access_token: ?string, token_valid: bool, updated_at: string}>
     */
    public array $keys = [];

    /** @var array{zitadel_key: ?string, zitadel_key_id: string, zitadel_user_id: string, zitadel_key_expires: string, access_token: ?string, token_valid: bool}|null */
    public ?array $legacy = null;

    /** @var array<string, string> core globals: gl_name => gl_value (gl_index 0) */
    public array $globals = [];

    /** @var array<string, int> gl_name => the gl_index the last upsert wrote */
    public array $globalIndexes = [];

    /** @var array<string, string> mod_claimrev_automation_state: name => value */
    public array $state = [];

    /** Make the copy into the new table fail, as a broken upgrade would. */
    public bool $failCopy = false;

    public function __construct()
    {
        ClaimRevStubState::$responder = fn (string $sql, array $binds): mixed => $this->answer($sql, $binds);
    }

    public function withoutKeysTable(): self
    {
        ClaimRevStubState::$missingTables[] = self::KEYS;
        return $this;
    }

    public function withoutLegacyTable(): self
    {
        ClaimRevStubState::$missingTables[] = self::LEGACY;
        return $this;
    }

    public function putKey(string $env, string $encryptedKey, string $keyId = '111', ?string $encryptedToken = null): void
    {
        $this->keys[$env] = [
            'zitadel_key' => $encryptedKey,
            'zitadel_key_id' => $keyId,
            'zitadel_user_id' => '222',
            'zitadel_key_expires' => '2028-10-08T22:08:45Z',
            'access_token' => $encryptedToken,
            'token_valid' => $encryptedToken !== null,
            'updated_at' => '2026-12-09 12:00:00',
        ];
    }

    public function putLegacyKey(string $encryptedKey, string $keyId = '111', ?string $encryptedToken = null): void
    {
        $this->legacy = [
            'zitadel_key' => $encryptedKey,
            'zitadel_key_id' => $keyId,
            'zitadel_user_id' => '222',
            'zitadel_key_expires' => '2028-10-08T22:08:45Z',
            'access_token' => $encryptedToken,
            'token_valid' => $encryptedToken !== null,
        ];
    }

    /** @return list<string> SQL of every query run against the given table. */
    public static function queriesOn(string $table): array
    {
        $out = [];
        foreach (ClaimRevStubState::$queries as $query) {
            if (str_contains($query['sql'], '`' . $table . '`')) {
                $out[] = $query['sql'];
            }
        }
        return $out;
    }

    /** @param array<int|string, mixed> $binds */
    private function answer(string $sql, array $binds): mixed
    {
        $keys = '`' . self::KEYS . '`';
        $legacy = '`' . self::LEGACY . '`';

        if (str_starts_with($sql, 'INSERT INTO globals')) {
            // Core reads a single-valued global from gl_index 0; a row under any other index is invisible to it.
            if (preg_match('/\(gl_name, gl_index, gl_value\) VALUES \(\?, (\d+), \?\)/', $sql, $m) !== 1) {
                throw new \LogicException('FakeAuthTables does not understand: ' . $sql);
            }
            $this->globalIndexes[(string) $binds[0]] = (int) $m[1];
            $this->globals[(string) $binds[0]] = (string) $binds[1];
            return true;
        }
        if (str_contains($sql, 'FROM mod_claimrev_automation_state')) {
            return $this->state[(string) $binds[0]] ?? null;
        }
        if (str_starts_with($sql, 'INSERT INTO mod_claimrev_automation_state')) {
            $this->state[(string) $binds[0]] = (string) $binds[1];
            return true;
        }
        if (str_starts_with($sql, 'CREATE TABLE `' . self::KEYS . '`')) {
            // Run Upgrade creating the new table.
            ClaimRevStubState::$missingTables = array_values(array_diff(ClaimRevStubState::$missingTables, [self::KEYS]));
            return true;
        }

        if (str_contains($sql, $keys)) {
            return $this->answerKeys($sql, $binds, str_contains($sql, $legacy));
        }
        if (str_contains($sql, $legacy)) {
            return $this->answerLegacy($sql, $binds);
        }
        return ClaimRevStubState::PASS;
    }

    /** @param array<int|string, mixed> $binds */
    private function answerKeys(string $sql, array $binds, bool $copiesFromLegacy): mixed
    {
        $env = isset($binds[0]) ? (string) $binds[0] : '';

        if ($copiesFromLegacy && str_starts_with($sql, 'INSERT IGNORE INTO')) {
            if ($this->failCopy) {
                throw new \RuntimeException('copy failed');
            }
            if ($this->legacy !== null && (string) $this->legacy['zitadel_key'] !== '' && !isset($this->keys[$env])) {
                $this->keys[$env] = $this->legacy + ['updated_at' => '2026-12-09 12:00:00'];
            }
            return true;
        }
        if (str_starts_with($sql, 'SELECT COUNT(*)')) {
            return count($this->keys);
        }
        if (str_starts_with($sql, 'INSERT INTO')) {
            $this->keys[$env] = [
                'zitadel_key' => (string) $binds[1],
                'zitadel_key_id' => (string) $binds[2],
                'zitadel_user_id' => (string) $binds[3],
                'zitadel_key_expires' => (string) $binds[4],
                'access_token' => null,
                'token_valid' => false,
                'updated_at' => '2026-12-09 12:00:00',
            ];
            return true;
        }
        if (str_starts_with($sql, 'DELETE FROM')) {
            unset($this->keys[$env]);
            return true;
        }
        if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'SET access_token = ?')) {
            $tokenEnv = (string) $binds[2];
            if (isset($this->keys[$tokenEnv])) {
                $this->keys[$tokenEnv]['access_token'] = (string) $binds[0];
                $this->keys[$tokenEnv]['token_valid'] = (int) $binds[1] > 600;
            }
            return true;
        }
        if (str_starts_with($sql, 'SELECT environment,')) {
            $rows = [];
            foreach ($this->keys as $rowEnv => $row) {
                if ((string) $row['zitadel_key'] !== '') {
                    $rows[] = ['environment' => $rowEnv] + $row;
                }
            }
            return $rows;
        }

        $row = $this->keys[$env] ?? null;
        $hasKey = $row !== null && (string) $row['zitadel_key'] !== '';
        if (str_starts_with($sql, 'SELECT access_token ')) {
            return $row !== null && $row['access_token'] !== null && $row['token_valid']
                ? ['access_token' => $row['access_token']]
                : false;
        }
        if (str_starts_with($sql, 'SELECT zitadel_key ')) {
            return $row['zitadel_key'] ?? null;
        }
        if (str_starts_with($sql, 'SELECT zitadel_key_id FROM')) {
            return $hasKey ? $row['zitadel_key_id'] : null;
        }
        if (str_starts_with($sql, 'SELECT zitadel_key_id, zitadel_user_id')) {
            return $hasKey ? $row : false;
        }
        throw new \LogicException('FakeAuthTables does not understand: ' . $sql);
    }

    /** @param array<int|string, mixed> $binds */
    private function answerLegacy(string $sql, array $binds): mixed
    {
        $row = $this->legacy;
        $hasKey = $row !== null && (string) $row['zitadel_key'] !== '';

        if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'SET zitadel_key = NULL')) {
            if ($this->legacy !== null) {
                $this->legacy = [
                    'zitadel_key' => null,
                    'zitadel_key_id' => '',
                    'zitadel_user_id' => '',
                    'zitadel_key_expires' => '',
                    'access_token' => null,
                    'token_valid' => false,
                ];
            }
            return true;
        }
        if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'SET access_token = ?')) {
            if ($this->legacy !== null) {
                $this->legacy['access_token'] = (string) $binds[0];
                $this->legacy['token_valid'] = (int) $binds[1] > 600;
            }
            return true;
        }
        if (str_starts_with($sql, 'INSERT INTO')) {
            $this->legacy = [
                'zitadel_key' => (string) $binds[0],
                'zitadel_key_id' => (string) $binds[1],
                'zitadel_user_id' => (string) $binds[2],
                'zitadel_key_expires' => (string) $binds[3],
                'access_token' => null,
                'token_valid' => false,
            ];
            return true;
        }
        if (str_starts_with($sql, 'SELECT access_token ')) {
            return $row !== null && $row['access_token'] !== null && $row['token_valid']
                ? ['access_token' => $row['access_token']]
                : false;
        }
        if (str_starts_with($sql, 'SELECT zitadel_key ')) {
            return $row['zitadel_key'] ?? null;
        }
        if (str_starts_with($sql, 'SELECT zitadel_key_id FROM')) {
            return $hasKey ? $row['zitadel_key_id'] : null;
        }
        if (str_starts_with($sql, 'SELECT zitadel_key_id, zitadel_user_id')) {
            return $hasKey ? $row + ['updated_at' => '2026-01-01 00:00:00'] : false;
        }
        throw new \LogicException('FakeAuthTables does not understand: ' . $sql);
    }
}
