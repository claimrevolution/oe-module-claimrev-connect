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
 * code reads the acting user's full identity from the session (authUserID,
 * authUser, authProvider, userauthorized), so a run gives core a session
 * where the configured user is logged in -- group and authorized flag
 * included, not just id/username -- and puts the original back after.
 * There is deliberately no fallback user: if the setting is empty or the user
 * is inactive, the services don't run.
 */
final class AutomationUser
{
    /**
     * Resolves the configured user along with the rest of core's login
     * identity (group / authorized flag) so runAs() can give core a session
     * that looks like this user actually logged in.
     *
     * @return array{id: int, username: string, authorized: int, group: string}|null
     */
    public static function resolve(): ?array
    {
        $id = TypeCoerce::asInt(OEGlobalsBag::getInstance()->get(GlobalConfig::CONFIG_AUTOMATION_USER) ?? 0);
        if ($id <= 0) {
            return null;
        }
        // `groups` is a reserved word in MySQL 8 and must be backtick-quoted.
        // Core sets authProvider from this same join (UserService::getAuthGroupForUser)
        // and userauthorized from users.authorized (AuthUtils::setUserSessionVariables).
        $row = QueryUtils::querySingleRow(
            "SELECT u.id, u.username, u.authorized, g.name AS group_name FROM users u "
            . "LEFT JOIN `groups` g ON g.user = u.username WHERE u.id = ? AND u.active = 1 AND u.username <> '' LIMIT 1",
            [$id]
        );
        if ($row === false) {
            return null;
        }
        $group = $row['group_name'] ?? null;
        return [
            'id' => TypeCoerce::asInt($row['id'] ?? 0),
            'username' => TypeCoerce::asString($row['username'] ?? ''),
            'authorized' => TypeCoerce::asInt($row['authorized'] ?? 0),
            'group' => $group === null ? 'Default' : TypeCoerce::asString($group, 'Default'),
        ];
    }

    /**
     * Options for the Automation User global (a select). Built only when the
     * Globals admin page or User Settings page loads (not every page), so it
     * must never throw.
     *
     * @return array<int|string, string>
     */
    public static function userOptions(): array
    {
        $options = ['' => '(not set)'];
        try {
            $rows = QueryUtils::fetchRecords(
                "SELECT id, username, fname, lname FROM users WHERE active = 1 AND username <> '' ORDER BY lname, fname"
            );
            foreach ($rows as $row) {
                $lname = trim(TypeCoerce::asString($row['lname'] ?? ''));
                $fname = trim(TypeCoerce::asString($row['fname'] ?? ''));
                $username = TypeCoerce::asString($row['username'] ?? '');
                $name = trim(trim($lname . ', ' . $fname), ', ');
                $label = $name !== '' ? $name . ' (' . $username . ')' : $username;
                $options[(string) TypeCoerce::asInt($row['id'] ?? 0)] = $label;
            }
        } catch (\Throwable) {
            return ['' => '(not set)'];
        }
        return $options;
    }

    /**
     * Runs $fn with core's full login identity swapped to $user: the id and
     * username core reads everywhere (authUserID/authUser), plus authProvider
     * (the user's group, read by e.g. library/pnotes.inc.php addPnote for the
     * pnotes.groupname column) and userauthorized (users.authorized, read by
     * billing/posting code such as library/FeeSheet.class.php and the clinical
     * forms' save.php files). Without these two, a browser-triggered run would
     * mix the automation user's id with the logged-in person's group and
     * authorization.
     *
     * @template T
     * @param array{id: int, username: string, authorized: int, group: string} $user
     * @param callable(): T $fn
     * @return T
     */
    public static function runAs(array $user, callable $fn): mixed
    {
        // ModuleSession::runWithOverrides never writes the automation user
        // into a real user's stored session (8.x write-through sessions save
        // on every set; see the Task 1-3 review, P1).
        $overrides = [
            'authUserID' => $user['id'],
            'authUser' => $user['username'],
            'authProvider' => $user['group'],
            'userauthorized' => $user['authorized'],
        ];
        if (!ModuleSession::has('csrf_private_key')) {
            // A pure cron/background run has no logged-in user, so the
            // active session has no CSRF key. Core's per-insurance X12
            // generator (GeneratorX12Direct::completeToFile) calls
            // CsrfUtils::collectCsrfToken(), which throws when the session
            // has none. A throwaway key, in the same random_bytes(32) format
            // core's own CsrfUtils::setupCsrfKey() generates, lets that
            // succeed. runWithOverrides never persists this into a real
            // session, so a browser-triggered run (where a real key already
            // exists) is unaffected -- the condition above is false and the
            // logged-in user's real key is copied over as-is.
            $overrides['csrf_private_key'] = random_bytes(32);
        }
        return ModuleSession::runWithOverrides($overrides, $fn);
    }
}
