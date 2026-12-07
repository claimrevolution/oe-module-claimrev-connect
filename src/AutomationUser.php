<?php

/**
 * The OpenEMR user the auto-bill and ERA auto-post background services act
 * as: resolves the configured user, lists users for the setting, and runs a
 * callable with the session swapped to that user.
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
use OpenEMR\Core\OEGlobalsBag;

/**
 * The OpenEMR user the automation services act as. Core billing and posting
 * code reads the acting user from the session (authUserID), so a run gives
 * core a session where the configured user is logged in, and puts the
 * original back after.
 * There is deliberately no fallback user: if the setting is empty or the user
 * is inactive, the services don't run.
 */
final class AutomationUser
{
    /** @return array{id: int, username: string}|null */
    public static function resolve(): ?array
    {
        $id = TypeCoerce::asInt(OEGlobalsBag::getInstance()->get(GlobalConfig::CONFIG_AUTOMATION_USER) ?? 0);
        if ($id <= 0) {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            "SELECT id, username FROM users WHERE id = ? AND active = 1 AND username <> ''",
            [$id]
        );
        if ($row === false) {
            return null;
        }
        return ['id' => TypeCoerce::asInt($row['id'] ?? 0), 'username' => TypeCoerce::asString($row['username'] ?? '')];
    }

    /**
     * Options for the Automation User global (a select). Built while globals
     * load on every page, so it must never throw.
     *
     * @return array<string, string>
     */
    public static function userOptions(): array
    {
        $options = ['' => '(not set)'];
        try {
            $rows = QueryUtils::fetchRecords(
                "SELECT id, username, fname, lname FROM users WHERE active = 1 AND username <> '' ORDER BY lname, fname"
            );
            foreach ($rows as $row) {
                $options[(string) TypeCoerce::asInt($row['id'] ?? 0)] = TypeCoerce::asString($row['lname'] ?? '')
                    . ', ' . TypeCoerce::asString($row['fname'] ?? '')
                    . ' (' . TypeCoerce::asString($row['username'] ?? '') . ')';
            }
        } catch (\Throwable) {
            return ['' => '(not set)'];
        }
        return $options;
    }

    /**
     * @template T
     * @param array{id: int, username: string} $user
     * @param callable(): T $fn
     * @return T
     */
    public static function runAs(array $user, callable $fn): mixed
    {
        // ModuleSession::runWithOverrides never writes the automation user
        // into a real user's stored session (8.x write-through sessions save
        // on every set; see the Task 1-3 review, P1).
        return ModuleSession::runWithOverrides(
            ['authUserID' => $user['id'], 'authUser' => $user['username']],
            $fn
        );
    }
}
