<?php

declare(strict_types=1);

namespace OpenEMR\Common\Database;

/**
 * Doubles OpenEMR\Common\Database\QueryUtils.
 *
 * Every method records its SQL and binds to ClaimRevStubState::$queries and
 * returns ClaimRevStubState::$responder's answer when one is set and does
 * not PASS, else the next value from ClaimRevStubState::$queryResults, falling back
 * to an empty default when the queue is dry. A queued \Throwable is thrown
 * instead of returned (except by sqlInsert and the table helpers). Tests seed the queue in call
 * order; a test that does not care about a read can leave the queue empty.
 *
 * Signatures follow the strictest supported core (v7_0_2): querySingleRow()
 * and sqlStatementThrowException() have no default for their binds there, so
 * a module call that omits them fails here too instead of in production.
 */
class QueryUtils
{
    /** @param array<int|string, mixed> $binds */
    private static function record(string $sql, array $binds, bool $noLog = false): void
    {
        \ClaimRevStubState::$queries[] = [
            'sql' => $sql,
            'binds' => $binds,
            'seq' => \ClaimRevStubState::nextSequence(),
            'noLog' => $noLog,
        ];
    }

    /**
     * @param array<int|string, mixed> $binds
     * @return array<string, mixed>|false
     */
    public static function querySingleRow(string $sql, array $binds): array|false
    {
        self::record($sql, $binds);
        $next = \ClaimRevStubState::resultFor($sql, $binds, false);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        /** @var array<string, mixed>|false */
        return $next;
    }

    /**
     * @param array<int|string, mixed> $binds
     * @return list<array<string, mixed>>
     */
    public static function fetchRecords(string $sql, array $binds = [], bool $noLog = false): array
    {
        self::record($sql, $binds, $noLog);
        $next = \ClaimRevStubState::resultFor($sql, $binds, []);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        /** @var list<array<string, mixed>> */
        return $next;
    }

    /** @param array<int|string, mixed> $binds */
    public static function fetchSingleValue(string $sql, string $column, array $binds = []): mixed
    {
        self::record($sql, $binds);
        $next = \ClaimRevStubState::resultFor($sql, $binds, null);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return $next;
    }

    /** @param array<int|string, mixed> $binds */
    public static function sqlInsert(string $sql, array $binds = []): int
    {
        self::record($sql, $binds);
        $next = \ClaimRevStubState::resultFor($sql, $binds, 1);
        return is_int($next) ? $next : 1;
    }

    /** @param array<int|string, mixed> $binds */
    public static function sqlStatementThrowException(string $sql, array $binds, bool $noLog = false): mixed
    {
        self::record($sql, $binds, $noLog);
        $next = \ClaimRevStubState::resultFor($sql, $binds, true);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return $next;
    }


    /**
     * @return list<string>
     */
    public static function listTableFields(string $table): array
    {
        self::record('LIST FIELDS ' . $table, []);
        /** @var list<string> */
        return \ClaimRevStubState::resultFor('LIST FIELDS ' . $table, [], []);
    }

    /** Core whitelists against the schema; the double trusts the name and only quotes it. */
    public static function escapeTableName(string $table): string
    {
        return '`' . $table . '`';
    }

    /**
     * @param string $columnName
     * @param list<string> $tables
     */
    public static function escapeColumnName($columnName, $tables = []): string
    {
        return '`' . $columnName . '`';
    }

    /** Tables listed in ClaimRevStubState::$missingTables do not exist; every other table does. */
    public static function existsTable(string $tableName): bool
    {
        self::record('EXISTS TABLE ' . $tableName, []);
        return !in_array($tableName, \ClaimRevStubState::$missingTables, true);
    }
}
