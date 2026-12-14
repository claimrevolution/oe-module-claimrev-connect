<?php

/**
 * Whether ClaimRev's background services are running: the last ClaimRev_Send run, the dashboard
 * banner, and the cron line that fixes it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Common\Database\QueryUtils;

/**
 * background_services has no "last ran" column, but every runner (core's
 * on every version, and the run URL) sets next_run = NOW() + interval when it
 * starts a service, so next_run - interval is when it last started. Both
 * sides of the comparison are on the database clock.
 */
final class BackgroundRunStatus
{
    public const SEND_SERVICE = 'ClaimRev_Send';

    /** The Setup checklist passes while ClaimRev_Send ran this recently. */
    public const CHECKLIST_MINUTES = 10;

    /** The dashboard warns once ClaimRev_Send hasn't run for this long. */
    public const BANNER_MINUTES = 30;

    /** table.sql seeds next_run with 2017-05-09; a start before this means it never ran. */
    private const NEVER_BEFORE = '2018-01-01';

    public const LAST_RUN_SQL = 'SELECT next_run - INTERVAL execute_interval MINUTE AS last_start, '
        . 'TIMESTAMPDIFF(MINUTE, next_run - INTERVAL execute_interval MINUTE, NOW()) AS minutes_ago '
        . 'FROM background_services WHERE name = ?';

    /** @return array{at: string, minutesAgo: int, never: bool}|null null when ClaimRev_Send has no row */
    public static function sendLastRun(): ?array
    {
        $row = QueryUtils::querySingleRow(self::LAST_RUN_SQL, [self::SEND_SERVICE]);
        if (!is_array($row)) {
            return null;
        }
        $at = TypeCoerce::asString($row['last_start'] ?? '');
        return [
            'at' => $at,
            'minutesAgo' => max(0, TypeCoerce::asInt($row['minutes_ago'] ?? 0)),
            'never' => $at === '' || $at < self::NEVER_BEFORE,
        ];
    }

    /**
     * The dashboard banner, or null when none is needed.
     *
     * @param array{at: string, minutesAgo: int, never: bool}|null $lastRun
     */
    public static function stalledBanner(?array $lastRun): ?string
    {
        if ($lastRun === null) {
            return null;
        }
        if ($lastRun['never']) {
            return "Claims haven't been sent: ClaimRev's background services have never run on this site.";
        }
        if ($lastRun['minutesAgo'] < self::BANNER_MINUTES) {
            return null;
        }
        return "Claims haven't been sent since " . $lastRun['at'] . ". ClaimRev's background services are not running.";
    }

    /**
     * The crontab line for this OpenEMR: bin/console background:services on
     * 8.1+ (it has BackgroundServicesCommand), core's cron script before.
     * Every minute, because ClaimRev_Send's interval is one minute.
     */
    public static function cronLine(bool $hasConsoleCommand, string $fileroot, string $site): string
    {
        return '* * * * * ' . self::command($hasConsoleCommand, $fileroot, $site);
    }

    /**
     * The same job for the official Docker image: it goes in the host's
     * crontab and runs inside the container as apache. <container> is left
     * for the reader; the container can't know its own name.
     */
    public static function dockerCronLine(bool $hasConsoleCommand, string $fileroot, string $site): string
    {
        return '* * * * * docker exec -u apache <container> ' . self::command($hasConsoleCommand, $fileroot, $site);
    }

    private static function command(bool $hasConsoleCommand, string $fileroot, string $site): string
    {
        $root = rtrim($fileroot, '/');
        return $hasConsoleCommand
            ? 'php ' . self::shellWord($root . '/bin/console') . ' background:services run --site=' . self::shellWord($site)
            : 'php ' . self::shellWord($root . '/library/ajax/execute_background_services.php') . ' ' . self::shellWord($site);
    }

    /** Whether this OpenEMR has `bin/console background:services` (8.1+). */
    public static function hasConsoleCommand(): bool
    {
        return class_exists('OpenEMR\\Common\\Command\\BackgroundServicesCommand');
    }

    private static function shellWord(string $word): string
    {
        return preg_match('/^[A-Za-z0-9_\/.\-]+$/', $word) === 1 ? $word : escapeshellarg($word);
    }
}
