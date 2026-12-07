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

use OpenEMR\Common\Database\QueryUtils;

/**
 * MySQL named locks, so two runs of the same background service (two cron
 * ticks, or a cron tick plus a browser-triggered run) never overlap.
 */
final class NamedLock
{
    /** Try once, no waiting. True only when this connection now holds the lock. */
    public static function acquire(string $name): bool
    {
        return TypeCoerce::asInt(QueryUtils::fetchSingleValue('SELECT GET_LOCK(?, 0) AS l', 'l', [$name])) === 1;
    }

    public static function release(string $name): void
    {
        QueryUtils::sqlStatementThrowException('DO RELEASE_LOCK(?)', [$name]);
    }
}
