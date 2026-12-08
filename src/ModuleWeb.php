<?php

/**
 * Builds browser URLs for the module's own files.
 *
 * Core's Header::createElement() does not prefix the webroot, so a module
 * asset path must already include it or the file 404s on any install not
 * served from the domain root (for example https://host/openemr).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\Core\OEGlobalsBag;

final class ModuleWeb
{
    /**
     * URL of the module's folder, e.g. "/openemr/interface/modules/custom_modules/oe-module-claimrev-connect".
     * $webroot is "" for a root install or "/openemr" style otherwise.
     */
    public static function baseUrl(string $webroot, string $moduleDir): string
    {
        return rtrim($webroot, '/') . '/interface/modules/custom_modules/' . rawurlencode($moduleDir);
    }

    /** The install's webroot at runtime ("" for a root install). */
    public static function webroot(): string
    {
        $bag = OEGlobalsBag::getInstance();
        if (method_exists($bag, 'getWebRoot')) {
            return TypeCoerce::asString($bag->getWebRoot());
        }
        return TypeCoerce::asString($GLOBALS['webroot'] ?? '');
    }

    /** The folder the module is installed in (normally oe-module-claimrev-connect). */
    public static function moduleDir(): string
    {
        return basename(dirname(__DIR__));
    }
}
