<?php

/**
 * MySQL named-lock helper (GET_LOCK / RELEASE_LOCK).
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

/**
 * MySQL named locks, so two runs of the same background service (two cron
 * ticks, or a cron tick plus a browser-triggered run) never overlap.
 *
 * MySQL's GET_LOCK/RELEASE_LOCK namespace is server-wide, not
 * per-database: on a multi-site OpenEMR install sharing one MySQL server,
 * two sites both calling acquire('openemr.claimrev_send') would contend for
 * the exact same lock and silently block each other's run. Every lock name
 * is therefore scoped to the connection's current database with
 * SHA1(DATABASE() . '/' . $name), so each site gets its own lock regardless
 * of what name a caller passes in. The scoped name is always
 * 'claimrev.' (9 chars) + a 40-character hex SHA1 digest = 49 chars, safely
 * under MySQL's 64-character lock-name limit.
 */
final class NamedLock
{
    /** The SQL expression that scopes a lock name (bound as `?`) to the current database. */
    private const SCOPE_EXPR = "CONCAT('claimrev.', SHA1(CONCAT(DATABASE(), '/', ?)))";

    /**
     * Try to acquire the lock, waiting up to $timeoutSeconds (0 = try once,
     * no waiting). True only when this connection now holds the lock.
     *
     * GET_LOCK returns NULL only on an error (not a busy lock), which is
     * unusual enough to be worth a warning rather than silently treating it
     * the same as "someone else holds it".
     */
    public static function acquire(string $name, int $timeoutSeconds = 0): bool
    {
        $result = QueryUtils::fetchSingleValue(
            'SELECT GET_LOCK(' . self::SCOPE_EXPR . ', ?) AS l',
            'l',
            [$name, $timeoutSeconds]
        );
        if ($result === null) {
            ServiceContainer::getLogger()->warning(
                'ClaimRev GET_LOCK returned NULL (error), not 0 (busy), acquiring a named lock',
                ['name' => $name]
            );
            return false;
        }
        return TypeCoerce::asInt($result) === 1;
    }

    /**
     * Never throws: this is called from finally blocks, where a throw here
     * would hide the real exception, and MySQL releases the lock when the
     * connection closes anyway, so a failed RELEASE_LOCK is not fatal.
     */
    public static function release(string $name): void
    {
        try {
            QueryUtils::sqlStatementThrowException('DO RELEASE_LOCK(' . self::SCOPE_EXPR . ')', [$name]);
        } catch (\Throwable $e) {
            error_log('oe-module-claimrev-connect: RELEASE_LOCK failed for ' . $name . ': ' . $e->getMessage());
        }
    }
}
