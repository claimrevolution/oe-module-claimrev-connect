<?php

/**
 * Deprecated no-op stand-in for core's X12_SFTP service.
 *
 * Before 2.3.0 the module pointed core's X12_SFTP background service at this
 * file. 2.3.0 no longer does, and its upgrade (ClaimUploadMigration) points
 * the row back at /library/billing_sftp_service.php. This file is kept so a
 * site that deployed the new files but has not run the upgrade yet does not
 * have core require_once a missing file. Remove in 2.4.
 *
 * @package OpenEMR
 * @link    http://www.claimrev.com
 *
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

/**
 * @phpstan-ignore openemr.noGlobalNsFunctions
 */
function start_X12_SFTP(): void
{
}
