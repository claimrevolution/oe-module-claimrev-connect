<?php

/**
 * JSON endpoint behind the Ready-to-bill panel (encounter page and fee sheet).
 *
 * GET               -> current state for the session's encounter, plus a CSRF token
 * POST action=mark  -> mark Ready (stores the billing-line fingerprint)
 * POST action=clear -> remove the flag
 *
 * Always acts on the session's pid/encounter; a GET or POST encounter that
 * doesn't match (another tab switched encounters, review mode, a fee sheet
 * opened for another encounter) is refused with 409.
 *
 * Viewing needs the fee sheet's form ACL (or acct/bill); changing needs acct/bill.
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
use OpenEMR\Modules\ClaimRevConnector\BillingFingerprint;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillRepository;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillView;
use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;

header('Content-Type: application/json');

/** @param array<string, mixed> $body */
function claimrev_ready_respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $pid = TypeCoerce::asInt(ModuleSession::get('pid'));
    $encounter = TypeCoerce::asInt(ModuleSession::get('encounter'));
    if ($pid <= 0 || $encounter <= 0) {
        claimrev_ready_respond(400, ['success' => false, 'message' => xl('No active encounter')]);
    }
    $canEdit = (bool) AclMain::aclCheckCore('acct', 'bill');
    if (!$canEdit && !AclMain::aclCheckForm('fee_sheet')) {
        claimrev_ready_respond(403, ['success' => false, 'message' => xl('Not authorized')]);
    }

    if (!ModuleInput::isPostRequest() && ModuleInput::getExists('encounter') && ModuleInput::getInt('encounter') !== $encounter) {
        claimrev_ready_respond(409, ['success' => false, 'message' => xl('The open encounter changed. Reload the page.')]);
    }

    if (ModuleInput::isPostRequest()) {
        if (!$canEdit) {
            claimrev_ready_respond(403, ['success' => false, 'message' => xl('Not authorized')]);
        }
        if (!CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token'), 'ready_to_bill')) {
            claimrev_ready_respond(403, ['success' => false, 'message' => xl('Invalid CSRF token')]);
        }
        if (ModuleInput::postInt('encounter') !== $encounter) {
            claimrev_ready_respond(409, ['success' => false, 'message' => xl('The open encounter changed. Reload the page.')]);
        }
        $action = ModuleInput::postString('action');
        if (in_array($action, ['mark', 'clear'], true)) {
            $existing = ReadyToBillRepository::find($pid, $encounter);
            if (is_array($existing) && TypeCoerce::asString($existing['state'] ?? '') === ReadyToBillState::GENERATING) {
                claimrev_ready_respond(409, ['success' => false, 'message' => xl('A claim file is being generated for this encounter. Try again in a few minutes.')]);
            }
        }
        if ($action === 'mark') {
            ReadyToBillRepository::mark(
                $pid,
                $encounter,
                TypeCoerce::asInt(ModuleSession::get('authUserID')),
                BillingFingerprint::forEncounter($pid, $encounter)
            );
        } elseif ($action === 'clear') {
            ReadyToBillRepository::clear($pid, $encounter);
        } else {
            claimrev_ready_respond(400, ['success' => false, 'message' => xl('Unknown action')]);
        }
    }

    $view = ReadyToBillView::describe(
        ReadyToBillRepository::find($pid, $encounter),
        BillingFingerprint::forEncounter($pid, $encounter)
    );
    claimrev_ready_respond(200, $view + [
        'success' => true,
        'pid' => $pid,
        'encounter' => $encounter,
        'canEdit' => $canEdit,
        'csrf' => CsrfHelper::collectCsrfToken('ready_to_bill'),
        'labels' => [
            'mark' => xl('Ready to bill'),
            'saveAndMark' => xl('Save & mark ready'),
            'clear' => xl('Clear Ready'),
        ],
    ]);
} catch (\Throwable $e) {
    error_log('oe-module-claimrev-connect: ready_to_bill failed: ' . $e->getMessage());
    claimrev_ready_respond(500, ['success' => false, 'message' => xl('Ready to bill is unavailable')]);
}
