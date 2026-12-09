<?php

/**
 * The active ClaimRev environment: the oe_claimrev_config_environment global.
 *
 * P is production (the default), S is staging, D is custom URLs from the D
 * override globals. Each environment can hold its own ZITADEL key
 * (ZitadelKeyStore), and the Setup tab's "Use this environment" button
 * switches between them with switchTo().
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

final class ClaimRevEnvironment
{
    /** Every environment, in display order. */
    public const CODES = ['P', 'S', 'D'];

    /** The environment code for $env (case and surrounding spaces ignored), or null when it is not one. */
    public static function canonical(mixed $env): ?string
    {
        if (!is_string($env)) {
            return null;
        }
        $code = strtoupper(trim($env));
        return in_array($code, self::CODES, true) ? $code : null;
    }

    public static function isValid(mixed $env): bool
    {
        return self::canonical($env) !== null;
    }

    /** A valid environment code, or P for anything else (unset, blank, unknown). */
    public static function normalize(mixed $env): string
    {
        return self::canonical($env) ?? 'P';
    }

    /** The environment this request runs against. */
    public static function active(): string
    {
        return self::normalize(OEGlobalsBag::getInstance()->get(GlobalConfig::CONFIG_OPTION_ENVIRONMENT));
    }

    public static function name(string $env): string
    {
        return ZitadelEnvironmentCheck::ENVIRONMENT_NAMES[self::canonical($env) ?? $env] ?? $env;
    }

    /**
     * Make $env the active environment: core's globals table for later
     * requests, and $GLOBALS / OEGlobalsBag for the rest of this one.
     *
     * @throws \InvalidArgumentException for an unknown environment
     */
    public static function switchTo(string $env): void
    {
        $code = self::canonical($env);
        if ($code === null) {
            throw new \InvalidArgumentException("Unknown ClaimRev environment '{$env}'.");
        }
        $env = $code;
        // Upsert: the row only exists once someone has saved the Globals page.
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO globals (gl_name, gl_index, gl_value) VALUES (?, 0, ?) "
            . "ON DUPLICATE KEY UPDATE gl_value = VALUES(gl_value)",
            [GlobalConfig::CONFIG_OPTION_ENVIRONMENT, $env]
        );
        $GLOBALS[GlobalConfig::CONFIG_OPTION_ENVIRONMENT] = $env;
        OEGlobalsBag::getInstance()->set(GlobalConfig::CONFIG_OPTION_ENVIRONMENT, $env);
        // The memoised key answer was for the old environment.
        ZitadelKeyStore::resetMemo();
    }
}
