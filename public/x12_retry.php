<?php

/**
 *
 * @package OpenEMR
 * @link    http://www.open-emr.org
 *
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once "../../../../globals.php";

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\X12TrackerPage;

header('Content-Type: application/json');

if (!CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token'))) {
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

if (!AclMain::aclCheckCore('acct', 'bill')) {
    echo json_encode(['success' => false, 'message' => 'Access denied']);
    exit;
}

$id = ModuleInput::postInt('id');
if ($id === 0) {
    echo json_encode(['success' => false, 'message' => 'Missing tracker ID']);
    exit;
}

// Back to waiting with a fresh set of upload attempts (mod_claimrev_uploads),
// only from an error status: a file already sent or being sent is refused.
try {
    $result = X12TrackerPage::retry($id);
} catch (\Throwable $e) {
    error_log('ClaimRev Connect: retrying a claim file upload failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Could not retry the file. If you just upgraded the module, click Run Upgrade on the Setup page.']);
    exit;
}

echo json_encode($result);
