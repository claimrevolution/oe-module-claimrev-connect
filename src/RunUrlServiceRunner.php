<?php

/**
 * Runs the ClaimRev background services that are due, for the run URL.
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

/**
 * Only services named ClaimRev_* that this module defines
 * (ClaimRevModuleSetup::backgroundServiceDefinitions()), are active, and are
 * due. Each runs in this process, one at a time, under the same lock core
 * uses, so core's own runner (cron, or the logged-in browser poll) never
 * runs it a second time:
 *
 * - 8.1+: core's BackgroundServiceRunner::run($name) for each one. A named
 *   service runs inline there (its lease in lock_expires_at, next_run
 *   moved on). Run-all-due is not used: on 8.4+ it spawns a PHP process per
 *   service, which a web request should not do.
 * - 7.0.2 / 8.0: core's execute_background_services.php claim, copied:
 *   UPDATE ... SET running = 1, next_run = NOW() + interval WHERE running < 1
 *   AND NOW() > next_run, run only when that changed a row, then running = 0.
 *
 * Each service bounds its own run (ClaimRev_Send 25 files, ERA auto-post 5
 * pages by default). No new service is started after the deadline
 * (DEADLINE_SECONDS once run.php has answered and detached; less when the
 * connection could not be detached, RunEndpoint::ATTACHED_DEADLINE_SECONDS),
 * so the request ends inside run.php's 120-second limit; the rest are due
 * on the next call.
 *
 * @phpstan-type Definition array{name: string, title: string, function: string, requireOnce: string, executeInterval: int, sortOrder: int, active: bool}
 */
final class RunUrlServiceRunner
{
    public const DEADLINE_SECONDS = 90;

    public const DUE_SQL = "SELECT name, execute_interval FROM background_services "
        . "WHERE name LIKE 'ClaimRev\\_%' AND active = 1 AND execute_interval > 0 AND NOW() > next_run "
        . "ORDER BY sort_order, name";

    public const LEGACY_CLAIM_SQL = 'UPDATE background_services SET running = 1, next_run = NOW() + INTERVAL ? MINUTE '
        . 'WHERE name = ? AND running < 1 AND NOW() > next_run';

    public const LEGACY_RELEASE_SQL = 'UPDATE background_services SET running = 0 WHERE name = ?';

    private const CORE_RUNNER = 'OpenEMR\\Services\\Background\\BackgroundServiceRunner';

    /** Service being run on the legacy path, released by the shutdown handler if PHP dies mid-run. */
    private ?string $current = null;

    private bool $shutdownRegistered = false;

    /**
     * @param (\Closure(string): string)|null $coreRun runs one named service through core's runner, returning its status; null on 7.0.2 / 8.0
     * @param \Closure(): int $affectedRows rows the last statement changed (legacy claim)
     * @param \Closure(Definition): void $invoke loads and calls one service's function (legacy path)
     * @param \Closure(): int $clock unix seconds
     */
    public function __construct(
        private readonly ?\Closure $coreRun,
        private readonly \Closure $affectedRows,
        private readonly \Closure $invoke,
        private readonly \Closure $clock,
    ) {
    }

    public static function make(): self
    {
        $coreRun = null;
        if (class_exists(self::CORE_RUNNER)) {
            $runner = null;
            $coreRun = static function (string $name) use (&$runner): string {
                $class = self::CORE_RUNNER;
                $runner ??= new $class();
                /** @var list<array{name: string, status: string}> $results */
                $results = $runner->run($name, false);
                return TypeCoerce::asString($results[0]['status'] ?? 'error');
            };
        }
        return new self(
            $coreRun,
            // Core's own helper on every supported version (library/sql.inc.php).
            static fn (): int => function_exists('generic_sql_affected_rows') ? TypeCoerce::asInt(generic_sql_affected_rows()) : 0,
            static function (array $definition): void {
                $fileroot = rtrim(OEGlobalsBag::getInstance()->getString('fileroot'), '/');
                require_once $fileroot . $definition['requireOnce'];
                $function = $definition['function'];
                if (!function_exists($function)) {
                    throw new \RuntimeException('Background service function ' . $function . ' does not exist');
                }
                $function();
            },
            static fn (): int => time()
        );
    }

    /** @return list<array{name: string, status: string}> */
    public function runDue(int $deadlineSeconds = self::DEADLINE_SECONDS): array
    {
        $definitions = [];
        foreach (ClaimRevModuleSetup::backgroundServiceDefinitions() as $definition) {
            if (str_starts_with($definition['name'], 'ClaimRev_')) {
                $definitions[$definition['name']] = $definition;
            }
        }

        $start = ($this->clock)();
        $results = [];
        foreach (QueryUtils::fetchRecords(self::DUE_SQL, [], true) as $row) {
            $name = TypeCoerce::asString($row['name'] ?? '');
            if (!isset($definitions[$name])) {
                continue;
            }
            if (($this->clock)() - $start > $deadlineSeconds) {
                $results[] = ['name' => $name, 'status' => 'deferred'];
                continue;
            }
            $interval = max(1, TypeCoerce::asInt($row['execute_interval'] ?? 1));
            $results[] = ['name' => $name, 'status' => $this->runOne($definitions[$name], $interval)];
        }
        return $results;
    }

    /** @param Definition $definition */
    private function runOne(array $definition, int $interval): string
    {
        $name = $definition['name'];
        if ($this->coreRun !== null) {
            try {
                return ($this->coreRun)($name);
            } catch (\Throwable $e) {
                ServiceContainer::getLogger()->error('ClaimRev run URL: service failed', ['service' => $name, 'exception' => $e]);
                return 'error';
            }
        }

        QueryUtils::sqlStatementThrowException(self::LEGACY_CLAIM_SQL, [$interval, $name], true);
        if (($this->affectedRows)() < 1) {
            return 'not_due';
        }
        $this->registerShutdownRelease();
        $this->current = $name;
        try {
            ($this->invoke)($definition);
            return 'executed';
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error('ClaimRev run URL: service failed', ['service' => $name, 'exception' => $e]);
            return 'error';
        } finally {
            $this->release($name);
            $this->current = null;
        }
    }

    private function release(string $name): void
    {
        try {
            QueryUtils::sqlStatementThrowException(self::LEGACY_RELEASE_SQL, [$name], true);
        } catch (\Throwable $e) {
            // ClaimRev_Watchdog frees a service left running for 10 minutes.
            ServiceContainer::getLogger()->error('ClaimRev run URL: could not clear the running flag', ['service' => $name, 'exception' => $e]);
        }
    }

    /** Like core's background_shutdown(): a die() or fatal inside a service must not leave it marked running. */
    private function registerShutdownRelease(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }
        $this->shutdownRegistered = true;
        register_shutdown_function(function (): void {
            if ($this->current !== null) {
                $this->release($this->current);
                $this->current = null;
            }
        });
    }
}
