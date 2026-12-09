<?php

/**
 * Executes the background service for billing, which sends EDI claims
 * directly to claimRev if enabled
 *
 * @package OpenEMR
 * @link    http://www.claimrev.com
 *
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\ClaimRevConnector\ClaimUpload;
use OpenEMR\Modules\ClaimRevConnector\ReportDownload;

//require_once "ClaimUpload.php";
/**
 * Called by the ClaimRev_Send background service. Finds the batch files
 * billed to the ClaimRev X12 partner (core's claims table) and uploads the
 * waiting ones, tracked in mod_claimrev_uploads.
 *
 * @phpstan-ignore openemr.noGlobalNsFunctions
 */
function start_X12_Claimrev_send_files(): void
{
    $autoSend = OEGlobalsBag::getInstance()->get('oe_claimrev_config_auto_send_claim_files') ?? null;

    if ($autoSend) {
        ClaimUpload::sendWaitingFiles();
    }
}

/**
 * @phpstan-ignore openemr.noGlobalNsFunctions
 */
function start_X12_Claimrev_get_reports(): void
{
    $autoSend = OEGlobalsBag::getInstance()->get('oe_claimrev_config_auto_send_claim_files') ?? null;

    if ($autoSend) {
        ReportDownload::getWaitingFiles();
    }
}
