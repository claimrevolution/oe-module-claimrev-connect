<?php

/**
 * JSON actions for the automation lists:
 *   action=clear_flag   pid, encounter      -> remove a Ready-to-bill flag
 *   action=dismiss_era  paymentAdviceId     -> drop a held ERA and mark it worked on ClaimRev
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once "../../../../globals.php";

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\EraExceptionRepository;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\PaymentAdvicePage;
use OpenEMR\Modules\ClaimRevConnector\PaymentAdvicePostingService;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillRepository;

header('Content-Type: application/json');

if (!AclMain::aclCheckCore('acct', 'bill')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
if (!ModuleInput::isPostRequest() || !CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token'), 'automation')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

try {
    $action = ModuleInput::postString('action');
    if ($action === 'clear_flag') {
        ReadyToBillRepository::clear(ModuleInput::postInt('pid'), ModuleInput::postInt('encounter'));
    } elseif ($action === 'dismiss_era') {
        $id = ModuleInput::postString('paymentAdviceId');
        $api = ClaimRevApi::makeFromGlobals();
        // 2000-01-01: without a start date ClaimRev searches only ~90 days back.
        $advice = (new PaymentAdvicePage($api))->fetchPaymentAdviceById($id, '2000-01-01');
        if ($advice === null) {
            // Can't mark it worked, so clearing the row would only bring it back
            // (or hide it with ClaimRev still unworked). Leave it held.
            echo json_encode(['success' => false, 'message' => 'Payment advice not found in ClaimRev']);
            exit;
        }
        if (PaymentAdvicePostingService::shouldNotifyClaimRevWorked($advice)) {
            // Throws on failure: the catch below answers 500 and the row stays.
            (new PaymentAdvicePostingService($api))->notifyClaimRevWorked($advice);
        }
        // Only after the worked toggle succeeded (or it was already worked).
        EraExceptionRepository::clear($id);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unknown action']);
        exit;
    }
    echo json_encode(['success' => true]);
} catch (\Throwable $e) {
    error_log('oe-module-claimrev-connect: automation action failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Action failed']);
}
