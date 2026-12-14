<?php

/**
 * Reads and saves the Settings tab's values. They are the module's existing
 * Globals rows, so Administration > Config always shows the same values.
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

final class SettingsStore
{
    /** Upsert: a row exists only once someone has saved the Globals page. */
    public const UPSERT_SQL = 'INSERT INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?) '
        . 'ON DUPLICATE KEY UPDATE gl_value = VALUES(gl_value)';

    /** @return array<string, string> every Settings value: the saved one, else the default */
    public static function current(): array
    {
        $globals = OEGlobalsBag::getInstance();
        $defaults = (new GlobalConfig([]))->getGlobalSettingSectionConfiguration();
        $values = [];
        foreach (SettingsSchema::keys() as $key) {
            $values[$key] = TypeCoerce::asString($globals->get($key) ?? ($defaults[$key]['default'] ?? ''));
        }
        return $values;
    }

    /**
     * Write the values that differ from $current, and audit each one.
     *
     * @param array<string, string> $values
     * @param array<string, string> $current
     * @param \Closure(string, string, string): void $audit setting, old value, new value
     * @return list<string> the settings that changed
     */
    public static function save(array $values, array $current, \Closure $audit): array
    {
        $changed = [];
        foreach ($values as $key => $value) {
            $old = $current[$key] ?? '';
            if ($old === $value) {
                continue;
            }
            QueryUtils::sqlStatementThrowException(self::UPSERT_SQL, [$key, $value]);
            $GLOBALS[$key] = $value;
            OEGlobalsBag::getInstance()->set($key, $value);
            $changed[] = $key;
            try {
                $audit($key, $old, $value);
            } catch (\Throwable $e) {
                ServiceContainer::getLogger()->warning('ClaimRev setting change not audited', ['setting' => $key, 'exception' => $e]);
            }
        }
        return $changed;
    }
}
