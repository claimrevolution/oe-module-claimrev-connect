<?php

/**
 * Cron-registered entry point for auto-billing. Background service tables
 * identify cron targets by global function name, so this thin wrapper just
 * delegates to the namespaced AutoBillService.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Modules\ClaimRevConnector\AutoBillService;

/**
 * @phpstan-ignore openemr.noGlobalNsFunctions
 */
function start_claimrev_auto_bill(): void
{
    AutoBillService::run();
}
