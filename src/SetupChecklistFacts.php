<?php

/**
 * Gathers the facts the Setup checklist evaluates.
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
 * Reads only: no network call, no writes. Each fact is gathered in its own
 * try/catch; a fact that fails is logged and left out of the result, and the
 * checks that need it show "couldn't check" (SetupChecklist::UNKNOWN). So a
 * missing table (files deployed before Run Upgrade) or a core schema
 * difference never breaks the Setup page.
 */
final class SetupChecklistFacts
{
    /**
     * @param string|null $tableSqlPath defaults to the module's table.sql
     * @return array<string, mixed>
     */
    public static function gather(GlobalConfig $config, ?string $tableSqlPath = null): array
    {
        $facts = [];
        $globals = OEGlobalsBag::getInstance();

        self::fact($facts, 'environment', static fn (): string => ClaimRevEnvironment::active());
        self::fact($facts, 'activeHasKey', static fn (): bool => ZitadelKeyStore::hasKey());
        self::fact($facts, 'keyEnvironments', static fn (): array => array_keys(array_filter(
            ZitadelKeyStore::listKeys(),
            static fn (?array $info): bool => $info !== null
        )));
        self::fact($facts, 'hasClientCredentials', static fn (): bool => $config->hasClientCredentials());
        self::fact($facts, 'connectionTest', static fn (): ?array => SetupConnectionCheck::load());
        // The last on-demand network check, stored; never a network call here.
        self::fact($facts, 'networkCheck', static fn (): ?array => NetworkCheck::load());

        // One lookup for every partner fact (ClaimRevModuleSetup::partnerId(),
        // the same one auto-bill and uploads use), so they can never disagree.
        $partner = [];
        self::fact($partner, 'id', static fn (): int => ClaimRevModuleSetup::partnerId());
        if (array_key_exists('id', $partner)) {
            $partnerId = TypeCoerce::asInt($partner['id']);
            $facts['partnerExists'] = $partnerId > 0;
            self::fact($facts, 'partnerSftp', static fn (): ?array => self::partnerSftp($partnerId));
            self::fact($facts, 'payers', static fn (): array => self::payers($partnerId));
        }
        self::fact(
            $facts,
            'repointBlocked',
            static fn (): ?string => AutomationState::get(AutomationState::UPLOADS_REPOINT_BLOCKED)
        );

        self::fact($facts, 'autoSend', static fn (): bool => TypeCoerce::asBool($config->getAutoSendFiles()));
        self::fact($facts, 'autoBill', static fn (): bool => TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_ENABLE_AUTO_BILL)));
        self::fact($facts, 'autoPost', static fn (): bool => TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_ENABLE_AUTO_POST)));
        self::fact($facts, 'services', static fn (): array => self::services());
        self::fact($facts, 'sendLastRun', static fn (): ?array => BackgroundRunStatus::sendLastRun());
        self::fact($facts, 'cronLine', static fn (): string => BackgroundRunStatus::cronLine(
            BackgroundRunStatus::hasConsoleCommand(),
            $globals->getString('fileroot'),
            self::siteId($globals->getString('OE_SITE_DIR'))
        ));
        self::fact($facts, 'runUrlEnabled', static fn (): bool => (new RunUrlStore())->isEnabled());
        self::fact($facts, 'runUrlLastCall', static fn (): ?array => (new RunUrlStore())->lastCall());

        self::fact($facts, 'missingTables', static fn (): array => self::missingTables(
            $tableSqlPath ?? dirname(__DIR__) . '/table.sql'
        ));
        self::fact($facts, 'missingColumns', static fn (): array => self::missingUploadColumns());
        self::fact($facts, 'staleColumns', static fn (): array => self::staleColumns());

        self::fact(
            $facts,
            'automationUserId',
            static fn (): int => TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTOMATION_USER) ?? 0)
        );
        self::fact($facts, 'automationUser', static fn (): ?string => AutomationUser::resolve()['username'] ?? null);

        self::fact($facts, 'uploadErrors', static fn (): array => self::uploadErrors());
        self::fact($facts, 'uploadsWaitingStuck', static fn (): int => self::uploadsWaitingStuck());

        return $facts;
    }

    /**
     * @param array<string, mixed> $facts
     * @param callable(): mixed $read
     */
    private static function fact(array &$facts, string $name, callable $read): void
    {
        try {
            $facts[$name] = $read();
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->warning(
                'ClaimRev Setup checklist could not check ' . $name,
                ['exception' => $e]
            );
        }
    }

    /** The site id from OE_SITE_DIR (".../sites/<id>"), "default" when unknown. */
    public static function siteId(string $siteDir): string
    {
        $id = basename(rtrim(str_replace('\\', '/', $siteDir), '/'));
        return $id !== '' && $id !== '.' ? $id : 'default';
    }

    /** @return array{host: string, login: string}|null null when the ClaimRev partner is not found */
    private static function partnerSftp(int $partnerId): ?array
    {
        if ($partnerId <= 0) {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT x12_sftp_host, x12_sftp_login FROM x12_partners WHERE id = ?',
            [$partnerId]
        );
        if (!is_array($row)) {
            return null;
        }
        return [
            'host' => TypeCoerce::asString($row['x12_sftp_host'] ?? ''),
            'login' => TypeCoerce::asString($row['x12_sftp_login'] ?? ''),
        ];
    }

    /** @return array{routed: int, total: int} active insurance companies, and those defaulting to the partner */
    private static function payers(int $partnerId): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT COUNT(*) AS total, COALESCE(SUM(x12_default_partner_id = ?), 0) AS routed '
            . 'FROM insurance_companies WHERE inactive = 0',
            [$partnerId]
        );
        if (!is_array($row)) {
            throw new \RuntimeException('insurance_companies count returned no row');
        }
        return [
            'routed' => $partnerId > 0 ? TypeCoerce::asInt($row['routed'] ?? 0) : 0,
            'total' => TypeCoerce::asInt($row['total'] ?? 0),
        ];
    }

    /** @return array<string, bool> ClaimRev background service name => active */
    private static function services(): array
    {
        $out = [];
        foreach (ClaimRevModuleSetup::getBackgroundServices() as $row) {
            $name = TypeCoerce::asString($row['name'] ?? '');
            if ($name !== '') {
                $out[$name] = TypeCoerce::asInt($row['active'] ?? 0) === 1;
            }
        }
        return $out;
    }

    /** @return list<string> tables table.sql creates that do not exist */
    private static function missingTables(string $tableSqlPath): array
    {
        $sql = is_readable($tableSqlPath) ? file_get_contents($tableSqlPath) : false;
        if ($sql === false) {
            throw new \RuntimeException('Cannot read ' . $tableSqlPath);
        }
        $tables = SetupChecklist::tablesFromSql($sql);
        if ($tables === []) {
            throw new \RuntimeException('No CREATE TABLE statements found in ' . $tableSqlPath);
        }
        $missing = [];
        foreach ($tables as $table) {
            if (!QueryUtils::existsTable($table)) {
                $missing[] = $table;
            }
        }
        return $missing;
    }

    /**
     * ClaimUploadMigration::ADDED_COLUMNS missing from mod_claimrev_uploads.
     * Empty when the table itself is missing (missingTables reports that).
     *
     * @return list<string>
     */
    private static function missingUploadColumns(): array
    {
        if (!QueryUtils::existsTable(ClaimUploadRepository::TABLE)) {
            return [];
        }
        $present = [];
        foreach (
            QueryUtils::fetchRecords(
                'SELECT COLUMN_NAME AS column_name FROM information_schema.columns '
                . 'WHERE table_schema = DATABASE() AND table_name = ?',
                [ClaimUploadRepository::TABLE]
            ) as $row
        ) {
            $present[strtolower(TypeCoerce::asString($row['column_name'] ?? ''))] = true;
        }
        $missing = [];
        foreach (array_keys(ClaimUploadMigration::ADDED_COLUMNS) as $column) {
            if (!isset($present[$column])) {
                $missing[] = $column;
            }
        }
        return $missing;
    }

    /**
     * Columns table.sql changes the type of that still have their old type,
     * described for the checklist. Today: mod_claimrev_automation_state.value
     * must be TEXT (it was VARCHAR(255) before 2.3.0, too short for the
     * checklist's stored results). Empty when the table is missing
     * (missingTables reports that).
     *
     * @return list<string>
     */
    private static function staleColumns(): array
    {
        if (!QueryUtils::existsTable(AutomationState::TABLE)) {
            return [];
        }
        $type = AutomationState::valueColumnType();
        if ($type === null || str_contains($type, 'text')) {
            return [];
        }
        return [AutomationState::TABLE . '.value (' . $type . ', needs TEXT)'];
    }

    /** @return array<string, int> problem status => row count (statuses with rows only) */
    private static function uploadErrors(): array
    {
        $statuses = SetupChecklist::UPLOAD_PROBLEM_STATUSES;
        $rows = QueryUtils::fetchRecords(
            'SELECT status, COUNT(*) AS n FROM ' . ClaimUploadRepository::TABLE . ' WHERE status IN ('
            . implode(', ', array_fill(0, count($statuses), '?')) . ') GROUP BY status',
            $statuses
        );
        $out = [];
        foreach ($rows as $row) {
            $out[TypeCoerce::asString($row['status'] ?? '')] = TypeCoerce::asInt($row['n'] ?? 0);
        }
        return $out;
    }

    /** Waiting rows nothing has touched for WAITING_STUCK_MINUTES (database clock). */
    private static function uploadsWaitingStuck(): int
    {
        return TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM ' . ClaimUploadRepository::TABLE . ' WHERE status = ? '
            . 'AND COALESCE(updated_at, first_seen_at) < (NOW() - INTERVAL ' . SetupChecklist::WAITING_STUCK_MINUTES . ' MINUTE)',
            'n',
            [ClaimUpload::STATUS_WAITING]
        ));
    }
}
