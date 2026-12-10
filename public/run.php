<?php

/**
 * Run URL for sites without cron: a signed POST runs the ClaimRev background
 * services that are due. Nothing else.
 *
 * Runs without an OpenEMR login, like core's cron entry
 * (library/ajax/execute_background_services.php). Off until it is turned on
 * in ClaimRev Connect > Setup, which generates the secret. All decisions are
 * in RunEndpoint; this file only bootstraps OpenEMR and sends the answer.
 *
 * Auth: X-ClaimRev-Timestamp + X-ClaimRev-Signature (HMAC-SHA256 over
 * "<timestamp>\nPOST\n<path with query>"), or Authorization: Bearer <secret>.
 * Never a query-string key. HTTPS only (RunEndpoint::isHttps()).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Modules\ClaimRevConnector\RunEndpoint;
use OpenEMR\Modules\ClaimRevConnector\RunUrlServiceRunner;
use OpenEMR\Modules\ClaimRevConnector\RunUrlStore;

$claimrevRunAnswer = static function (int $status, string $body = ''): never {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($status === 405) {
        header('Allow: POST');
    }
    if ($status !== 204 && $body !== '') {
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
    }
    exit;
};

// RunEndpoint is not autoloaded until OpenEMR has loaded the module; its
// precheck needs nothing else. HTTPS is checked first, before any auth
// header is read: a plain-HTTP call gets 403 with an empty body.
require_once __DIR__ . '/../src/RunEndpoint.php';
$claimrevMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
$claimrevHttps = RunEndpoint::isHttps($_SERVER);
$claimrevSitesBase = dirname(__DIR__, 5) . '/sites';
$claimrevPrecheck = RunEndpoint::precheck($claimrevHttps, $claimrevMethod, $_GET, $claimrevSitesBase);
if ($claimrevPrecheck !== null) {
    $claimrevRunAnswer($claimrevPrecheck, match (true) {
        !$claimrevHttps => '',
        $claimrevPrecheck === 405 => 'method',
        default => 'forbidden',
    });
}

// Only these reach OpenEMR: the auth headers and the validated site.
$_GET = ['site' => RunEndpoint::siteFrom($_GET)];
$_POST = [];
$_REQUEST = $_GET;
$ignoreAuth = 1;
// Core's cron entry does the same: the session must store site_id.
$sessionAllowWrite = true;

ob_start();
require_once __DIR__ . '/../../../../globals.php';

if (!class_exists(RunUrlStore::class)) {
    // The module is not enabled, so its classes are not loaded.
    $claimrevRunAnswer(503, 'disabled');
}

ignore_user_abort(true);
set_time_limit(120);

try {
    $claimrevServer = $_SERVER;
    $claimrevResult = (new RunEndpoint(
        new RunUrlStore(),
        static fn (): array => RunUrlServiceRunner::make()->runDue(),
        static fn (): int => time()
    ))->handle(
        $claimrevMethod,
        (string) ($_SERVER['REQUEST_URI'] ?? ''),
        RunEndpoint::headersFrom($claimrevServer),
        RunEndpoint::addressFrom($claimrevServer)
    );
} catch (\Throwable $e) {
    // Before Run Upgrade, or the database is down. Never logs the secret.
    error_log('ClaimRev Connect run URL: ' . get_class($e) . ': ' . $e->getMessage());
    $claimrevResult = ['status' => 503, 'body' => 'unavailable'];
}
$claimrevRunAnswer($claimrevResult['status'], $claimrevResult['body']);
