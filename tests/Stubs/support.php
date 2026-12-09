<?php

/**
 * Test-only helpers that double nothing in OpenEMR core: the shared state
 * holder, the recording logger, and the handful of global functions the
 * module calls. Classes that double a real core class live under
 * tests/Stubs/OpenEMR/, mirroring the real path.
 */

declare(strict_types=1);

/** Shared mutable state for every stub. Reset it in setUp(). */
final class ClaimRevStubState
{
    /** @var array<string, mixed> Backing store for OEGlobalsBag. */
    public static array $globals = [];

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public static array $logs = [];

    /**
     * FIFO queue of values QueryUtils hands back, one per call, in order.
     * Empty queue means each method falls back to its own empty default.
     *
     * @var list<mixed>
     */
    public static array $queryResults = [];

    /**
     * Optional SQL-aware responder, consulted before the FIFO queue:
     * fn(string $sql, array $binds): mixed. Return ClaimRevStubState::PASS
     * to fall through to the queue. Lets a test answer a query by what it
     * is rather than by its position in the call order.
     *
     * @var (\Closure(string, array<int|string, mixed>): mixed)|null
     */
    public static ?\Closure $responder = null;

    /** Returned by a responder to fall through to the FIFO queue. */
    public const PASS = "__claimrev_stub_pass__";

    /** @var list<array{sql: string, binds: array<int|string, mixed>}> Every query attempted. */
    public static array $queries = [];

    /** @var list<array<string, mixed>> Notes addPnote() was asked to create. */
    public static array $pnotes = [];

    /** @var list<string> Tables QueryUtils::existsTable() reports as missing. */
    public static array $missingTables = [];

    /**
     * Calls the SLEOB stub recorded, in order, each stamped with
     * nextSequence() — the same counter QueryUtils stamps its own $queries
     * entries with, so a test can order a QueryUtils write against a SLEOB
     * call.
     *
     * @var list<array{method: string, args: list<mixed>, seq: int}>
     */
    public static array $sleobCalls = [];

    /** Configurable return value for the SLEOB::arGetPayerID stub. */
    public static int $sleobPayerId = 0;

    /** Shared ordering counter for $queries and $sleobCalls entries. */
    private static int $sequence = 0;

    public static function reset(): void
    {
        self::$globals = [];
        self::$logs = [];
        self::$queryResults = [];
        self::$responder = null;
        self::$queries = [];
        self::$pnotes = [];
        self::$missingTables = [];
        self::$sleobCalls = [];
        self::$sleobPayerId = 0;
        self::$sequence = 0;
        // Request-scoped memos in module code start fresh with each test.
        \OpenEMR\Modules\ClaimRevConnector\AutomationState::resetMemo();
    }

    /** The next value in the shared ordering counter. */
    public static function nextSequence(): int
    {
        return self::$sequence++;
    }

    /**
     * The responder's answer for this query, else the next queued result.
     *
     * @param array<int|string, mixed> $binds
     */
    public static function resultFor(string $sql, array $binds, mixed $default): mixed
    {
        if (self::$responder !== null) {
            $answer = (self::$responder)($sql, $binds);
            if ($answer !== self::PASS) {
                return $answer;
            }
        }
        return self::nextQueryResult($default);
    }

    /** Take the next queued query result, or the given default when the queue is dry. */
    public static function nextQueryResult(mixed $default): mixed
    {
        if (self::$queryResults === []) {
            return $default;
        }
        return array_shift(self::$queryResults);
    }
}

/** Records log calls so tests can assert on error reporting. */
final class ClaimRevStubLogger extends \Psr\Log\AbstractLogger
{
    /** @param array<string, mixed> $context */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        ClaimRevStubState::$logs[] = [
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

// --- OpenEMR global functions -------------------------------------------
// The module calls these unqualified. Real OpenEMR defines them in
// library/; here they are the simplest behaviour-compatible versions.

if (!function_exists('text')) {
    function text(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('attr')) {
    function attr(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('xl')) {
    function xl(string $s): string
    {
        return $s;
    }
}

if (!function_exists('xlt')) {
    function xlt(string $s): string
    {
        return $s;
    }
}

if (!function_exists('convert_safe_file_dir_name')) {
    function convert_safe_file_dir_name(string $s): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', $s);
    }
}

if (!function_exists('addPnote')) {
    /** Records the note and returns a stable fake id. */
    function addPnote(
        int|string $pid,
        string $newtext,
        int $authorized = 0,
        int $activity = 1,
        string $title = 'Unassigned',
        string $assigned_to = '',
        string $datetime = '',
        string $message_status = 'New',
        string $background_user = ''
    ): int {
        ClaimRevStubState::$pnotes[] = [
            'pid' => $pid,
            'text' => $newtext,
            'title' => $title,
            'assigned_to' => $assigned_to,
            'message_status' => $message_status,
            'background_user' => $background_user,
        ];
        return count(ClaimRevStubState::$pnotes);
    }
}
