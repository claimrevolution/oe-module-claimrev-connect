<?php

/**
 * JSON actions for the automation lists:
 *   action=clear_flag   pid, encounter      -> remove a Ready-to-bill flag
 *   action=dismiss_era  paymentAdviceId     -> drop a held ERA and mark it worked on ClaimRev
 *   action=send_now                         -> run auto-billing and the claim upload now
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
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use OpenEMR\Modules\ClaimRevConnector\SendNow;
use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;

header('Content-Type: application/json');

if (!AclMain::aclCheckCore('acct', 'bill')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => xl('Unauthorized')]);
    exit;
}
if (!ModuleInput::isPostRequest() || !CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token'), 'automation')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => xl('Invalid CSRF token')]);
    exit;
}

try {
    $action = ModuleInput::postString('action');
    if ($action === 'clear_flag') {
        $pid = ModuleInput::postInt('pid');
        $encounter = ModuleInput::postInt('encounter');
        $existing = ReadyToBillRepository::find($pid, $encounter);
        if (is_array($existing) && TypeCoerce::asString($existing['state'] ?? '') === ReadyToBillState::GENERATING) {
            // A batch run is reading this row right now; clear() leaves it
            // alone rather than racing the run (see ReadyToBillRepository::clear).
            echo json_encode([
                'success' => false,
                'message' => xl('Claim generation is in progress or was interrupted — check Billing Manager, then mark the encounter ready again.'),
            ]);
            exit;
        }
        ReadyToBillRepository::clear($pid, $encounter);
    } elseif ($action === 'dismiss_era') {
        $id = ModuleInput::postString('paymentAdviceId');
        $api = ClaimRevApi::makeFromGlobals();
        // 2000-01-01: without a start date ClaimRev searches only ~90 days back.
        $advice = (new PaymentAdvicePage($api))->fetchPaymentAdviceById($id, '2000-01-01');
        if ($advice === null) {
            // Can't mark it worked, so clearing the row would only bring it back
            // (or hide it with ClaimRev still unworked). Leave it held.
            echo json_encode(['success' => false, 'message' => xl('Payment advice not found in ClaimRev')]);
            exit;
        }
        if (PaymentAdvicePostingService::shouldNotifyClaimRevWorked($advice)) {
            // Throws on failure: the catch below answers 500 and the row stays.
            (new PaymentAdvicePostingService($api))->notifyClaimRevWorked($advice);
        }
        // Only after the worked toggle succeeded (or it was already worked).
        EraExceptionRepository::clear($id);
    } elseif ($action === 'send_now') {
        // Billing and uploading can take a while; finish even if the user
        // closes the page (the services' own locks make a rerun safe).
        ignore_user_abort(true);
        set_time_limit(300);
        $outcome = SendNow::outcome(SendNow::run());
        echo json_encode(['success' => $outcome['success'], 'message' => xl($outcome['message'])]);
        exit;
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => xl('Unknown action')]);
        exit;
    }
    echo json_encode(['success' => true]);
} catch (\Throwable $e) {
    error_log('oe-module-claimrev-connect: automation action failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => xl('Action failed')]);
}
