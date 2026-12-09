<?php

/**
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 *
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Background\BackgroundServiceDefinition;
use OpenEMR\Services\Background\BackgroundServiceRegistry;

class ClaimRevModuleSetup
{
    public function __construct()
    {
    }

    /**
     * The ClaimRev X12 partner's name: the X12 Partner Name global, or
     * 'ClaimRev' (its default) when that is empty. Every partner lookup goes
     * through here so the Setup card, the checklist, auto-bill and uploads
     * always agree on which partner is ClaimRev's.
     */
    public static function partnerName(): string
    {
        $name = OEGlobalsBag::getInstance()->getString(GlobalConfig::CONFIG_X12_PARTNER_NAME, 'ClaimRev');
        return $name === '' ? 'ClaimRev' : $name;
    }

    /** The ClaimRev X12 partner's id, or 0 when there is no partner with partnerName(). */
    public static function partnerId(): int
    {
        return TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            // Names are not unique: always the same (lowest id) row.
            'SELECT id FROM x12_partners WHERE name = ? ORDER BY id LIMIT 1',
            'id',
            [self::partnerName()]
        ));
    }

    public static function doesPartnerExists(): bool
    {
        return self::partnerId() > 0;
    }
    /**
     * Create the X12 partner record for ClaimRev.
     *
     * Populates the ISA/GS fields per the ClaimRev companion guide:
     * - ISA05/07: ZZ
     * - ISA08/GS03/x12_receiver_id: CLAIMREV
     * - ISA15: P (Production)
     * - Processing format: standard
     */
    public static function createPartnerRecord(string $idNumber = '', string $senderId = ''): void
    {
        $x12Name = self::partnerName();

        // Don't create if it already exists
        if (self::doesPartnerExists()) {
            return;
        }

        // Get the next available ID since x12_partners.id is not auto-increment
        $nextId = TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            "SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM x12_partners",
            'next_id',
            []
        ));

        $sql = "INSERT INTO x12_partners (
            id, name, id_number,
            x12_sender_id, x12_receiver_id,
            processing_format,
            x12_isa01, x12_isa02, x12_isa03, x12_isa04,
            x12_isa05, x12_isa07, x12_isa14, x12_isa15,
            x12_gs02, x12_gs03,
            x12_per06, x12_dtp03
        ) VALUES (
            ?, ?, ?,
            ?, 'CLAIMREV',
            'standard',
            '00', '          ', '00', '          ',
            'ZZ', 'ZZ', '0', 'P',
            ?, 'CLAIMREV',
            '', 'A'
        )";

        QueryUtils::sqlStatementThrowException($sql, [$nextId, $x12Name, $idNumber, $senderId, $senderId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getServiceRecord(string $name): ?array
    {
        $row = QueryUtils::querySingleRow(
            "SELECT * FROM background_services WHERE name = ? LIMIT 1",
            [$name]
        );
        if (!is_array($row) || $row === []) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $row;
    }
    /**
     * Reset any ClaimRev background services that are stuck in running state.
     * If running = 1 and next_run is more than 10 minutes in the past,
     * the service is stuck (PHP crash, OOM kill, etc.) and needs to be freed.
     *
     * Excludes ClaimRev_Watchdog itself: the watchdog calls this method, so a
     * watchdog run that exceeds 10 minutes would otherwise clear its own
     * running flag mid-execution and allow a second watchdog to start.
     */
    public static function resetStuckServices(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE background_services SET running = 0 WHERE running = 1 AND next_run < (NOW() - INTERVAL 10 MINUTE) AND name LIKE '%ClaimRev%' AND name != 'ClaimRev_Watchdog'",
            []
        );
    }

    /**
     * Turn on the named ClaimRev background services (the Setup checklist's
     * "Turn them on"). createBackGroundServices() keeps an admin's off toggle
     * on purpose, so it can't do this. Names not starting with ClaimRev_ are
     * ignored: this never touches core's services.
     *
     * @param list<string> $names
     */
    public static function activateServices(array $names): void
    {
        $names = array_values(array_unique(array_filter(
            $names,
            static fn (string $name): bool => str_starts_with($name, 'ClaimRev_')
        )));
        if ($names === []) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'UPDATE background_services SET active = 1 WHERE name IN (' . implode(', ', array_fill(0, count($names), '?')) . ')',
            $names
        );
    }

    /**
     * Run our module's table.sql directly without the core SQLUpgradeService,
     * which fires events that trigger unrelated core upgrade scripts.
     *
     * Supports: CREATE/INSERT/ALTER/UPDATE/DELETE statements,
     * #IfNotRow, #IfNotColumnType, #IfNotTable, #EndIf directives.
     * #IfNotColumnType runs its block only when the column exists with
     * another type (unlike core's, it skips a missing table or column).
     */
    public static function runMigrations(): void
    {
        $modulePath = dirname(__DIR__);
        $fullname = $modulePath . '/table.sql';
        $fd = fopen($fullname, 'r');
        if ($fd === false) {
            return;
        }

        $query = '';
        $skipping = false;

        while (!feof($fd)) {
            $line = fgets($fd, 2048);
            if ($line === false) {
                break;
            }
            $line = rtrim($line);

            if (preg_match('/^\s*--/', $line) || $line === '') {
                continue;
            }

            if (preg_match('/^#IfNotRow\s+(\S+)\s+(\S+)\s+(.+)/', $line, $matches)) {
                // Whitelist against actual schema; both helpers return the
                // identifier already wrapped in backticks and throw on miss.
                $tbl = QueryUtils::escapeTableName($matches[1]);
                $col = QueryUtils::escapeColumnName($matches[2], [$matches[1]]);
                $row = QueryUtils::fetchSingleValue(
                    "SELECT 1 AS x FROM $tbl WHERE $col = ?",
                    'x',
                    [trim($matches[3])]
                );
                $skipping = $row !== null;
                continue;
            } elseif (preg_match('/^#IfNotTable\s+(\S+)/', $line, $matches)) {
                $skipping = QueryUtils::existsTable($matches[1]);
                continue;
            } elseif (preg_match('/^#IfNotColumnType\s+(\S+)\s+(\S+)\s+(\S+)/', $line, $matches)) {
                $columnType = QueryUtils::fetchSingleValue(
                    "SELECT COLUMN_TYPE FROM information_schema.columns "
                    . "WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?",
                    'COLUMN_TYPE',
                    [$matches[1], $matches[2]]
                );
                // No such table or column: nothing to alter (CHANGE/MODIFY would fail), and a
                // table this run creates already has the right type from its CREATE TABLE.
                $skipping = $columnType === null || stripos(TypeCoerce::asString($columnType), $matches[3]) !== false;
                continue;
            } elseif (preg_match('/^#(EndIf|Endif)/i', $line)) {
                $skipping = false;
                continue;
            } elseif (preg_match('/^#/', $line)) {
                continue;
            }

            if ($skipping) {
                continue;
            }

            $query .= $line;
            if (preg_match('/;\s*$/', $query)) {
                $query = rtrim($query, "; \t\n\r");
                if (trim($query) !== '') {
                    QueryUtils::sqlStatementThrowException($query, []);
                }
                $query = '';
            }
        }

        fclose($fd);
        // A column type may just have changed (mod_claimrev_automation_state.value).
        AutomationState::resetMemo();

        // One-time data steps that need the tables above. Logged, not thrown:
        // ZitadelKeyStore calls this too, and ClaimUpload retries the seed on
        // its next run.
        try {
            ClaimUploadMigration::run();
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error('ClaimRev upload migration failed', ['exception' => $e]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function getBackgroundServices(): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT * FROM background_services WHERE name like '%ClaimRev%' OR name = 'X12_SFTP'"
        );
        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $out[] = $row;
        }
        return $out;
    }

    private const SERVICE_DIR = '/interface/modules/custom_modules/oe-module-claimrev-connect/src/';

    /**
     * Core's BackgroundServiceRegistry::register() SQL (8.1+): inserts a
     * missing row (active from the definition), and on an existing row
     * updates everything except `active`, so an admin's on/off toggle
     * survives. Used directly where the Registry doesn't exist (7.0.2 and
     * 8.0.x). `name` is background_services' primary key on every version.
     */
    public const UPSERT_SERVICE_SQL = 'INSERT INTO `background_services` '
        . '(`name`, `title`, `function`, `require_once`, `execute_interval`, `sort_order`, `active`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE `title` = VALUES(`title`), `function` = VALUES(`function`), '
        . '`require_once` = VALUES(`require_once`), `execute_interval` = VALUES(`execute_interval`), '
        . '`sort_order` = VALUES(`sort_order`)';

    /**
     * The module's background services, in registration order.
     *
     * @return list<array{name: string, title: string, function: string, requireOnce: string, executeInterval: int, sortOrder: int, active: bool}>
     */
    public static function backgroundServiceDefinitions(): array
    {
        $billing = self::SERVICE_DIR . 'Billing_Claimrev_Service.php';
        $service = static fn (string $name, string $title, string $function, string $requireOnce, int $interval, int $sortOrder = 100): array => [
            'name' => $name,
            'title' => $title,
            'function' => $function,
            'requireOnce' => $requireOnce,
            'executeInterval' => $interval,
            'sortOrder' => $sortOrder,
            'active' => true,
        ];
        return [
            $service('ClaimRev_Send', 'Send Claims To ClaimRev', 'start_X12_Claimrev_send_files', $billing, 1),
            $service('ClaimRev_Receive', 'Get Reports from ClaimRev', 'start_X12_Claimrev_get_reports', $billing, 240),
            $service(
                'ClaimRev_Elig_Send_Receive',
                'Send and Receive Eligibility from ClaimRev',
                'start_send_eligibility',
                self::SERVICE_DIR . 'Eligibility_ClaimRev_Service.php',
                1
            ),
            $service(
                'ClaimRev_Notifications',
                'ClaimRev Notification Check',
                'start_claimrev_notifications',
                self::SERVICE_DIR . 'ClaimRev_Notification_Service.php',
                60
            ),
            $service(
                'ClaimRev_Watchdog',
                'ClaimRev Stuck Service Watchdog',
                'start_claimrev_watchdog',
                self::SERVICE_DIR . 'ClaimRev_Watchdog_Service.php',
                20,
                50
            ),
            $service(
                'ClaimRev_Elig_Sweep',
                'ClaimRev Eligibility Sweep',
                'start_eligibility_sweep',
                self::SERVICE_DIR . 'Eligibility_Sweep_Service.php',
                1440
            ),
            // Same values as table.sql: both tick every 5 minutes and gate
            // themselves on their own on/off switch and interval setting.
            $service(
                'ClaimRev_Auto_Bill',
                'ClaimRev Auto-bill (Ready to bill)',
                'start_claimrev_auto_bill',
                self::SERVICE_DIR . 'ClaimRev_Auto_Bill_Service.php',
                5
            ),
            $service(
                'ClaimRev_Auto_Post',
                'ClaimRev ERA Auto-post',
                'start_claimrev_auto_post',
                self::SERVICE_DIR . 'ClaimRev_Auto_Post_Service.php',
                5
            ),
        ];
    }

    /**
     * Create or refresh the module's background service rows without
     * resetting an admin's enable/disable toggle ("first install wins" for
     * `active`). Uses core's BackgroundServiceRegistry where it exists
     * (8.1+); on 7.0.2 and 8.0.x, which don't have it, runs the same upsert
     * directly.
     *
     * @param bool|null $useRegistry test seam; null detects the Registry
     */
    public static function createBackGroundServices(?bool $useRegistry = null): void
    {
        $useRegistry ??= class_exists(BackgroundServiceRegistry::class);
        $registry = $useRegistry ? new BackgroundServiceRegistry() : null;
        foreach (self::backgroundServiceDefinitions() as $def) {
            if ($registry !== null) {
                $registry->register(new BackgroundServiceDefinition(
                    name: $def['name'],
                    title: $def['title'],
                    function: $def['function'],
                    requireOnce: $def['requireOnce'],
                    executeInterval: $def['executeInterval'],
                    sortOrder: $def['sortOrder'],
                    active: $def['active'],
                ));
                continue;
            }
            QueryUtils::sqlStatementThrowException(self::UPSERT_SERVICE_SQL, [
                $def['name'],
                $def['title'],
                $def['function'],
                $def['requireOnce'],
                $def['executeInterval'],
                $def['sortOrder'],
                $def['active'] ? 1 : 0,
            ]);
        }
    }
}
