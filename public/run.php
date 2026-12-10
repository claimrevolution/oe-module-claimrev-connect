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
 * A call that gets as far as running is answered 202 (empty body) first and
 * the connection closed; the services then run, and their outcome is
 * recorded as the last call on the Setup card.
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

// Headers every answer carries, and never a session cookie: this endpoint has no session to offer.
$claimrevRunHeaders = static function (int $status): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (function_exists('header_remove')) {
        header_remove('Set-Cookie');
    }
    http_response_code($status);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
};

// Drop the session core started for this request (it was only ever used to carry site_id).
$claimrevRunEndSession = static function (): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_destroy();
    }
};

/** @param array<string, string> $extraHeaders */
$claimrevRunAnswer = static function (int $status, string $body = '', array $extraHeaders = []) use ($claimrevRunHeaders, $claimrevRunEndSession): never {
    // End the session first: destroying it can queue a cookie-deletion header,
    // which $claimrevRunHeaders() then removes.
    $claimrevRunEndSession();
    $claimrevRunHeaders($status);
    if ($status === 405) {
        header('Allow: POST');
    }
    foreach ($extraHeaders as $name => $value) {
        header($name . ': ' . $value);
    }
    if ($body !== '') {
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
    }
    exit;
};

// RunEndpoint is not autoloaded until OpenEMR has loaded the module; its
// precheck needs nothing else and touches no database. HTTPS is checked
// first, before any auth header is read: a plain-HTTP call gets 403 with an
// empty body. Then POST only, the query string, the site, and the shape of
// the auth headers, so junk never loads OpenEMR.
require_once __DIR__ . '/../src/RunEndpoint.php';
$claimrevMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
$claimrevHttps = RunEndpoint::isHttps($_SERVER);
$claimrevSitesBase = dirname(__DIR__, 5) . '/sites';
// Apache drops "Authorization: Bearer" from $_SERVER unless it is told to pass
// it through, so also read the raw request headers where PHP offers them.
$claimrevHeaders = RunEndpoint::headersFrom(
    $_SERVER,
    function_exists('getallheaders') ? (getallheaders() ?: []) : []
);
$claimrevPrecheck = RunEndpoint::precheck($claimrevHttps, $claimrevMethod, $_GET, $claimrevSitesBase, $claimrevHeaders, time());
if ($claimrevPrecheck !== null) {
    $claimrevRunAnswer($claimrevPrecheck, match (true) {
        !$claimrevHttps => '',
        $claimrevPrecheck === 405 => 'method',
        default => 'forbidden',
    });
}

// Only these reach OpenEMR: the auth headers and the validated site. No
// cookie, so no existing session is resumed; no upload.
$_GET = ['site' => RunEndpoint::siteFrom($_GET)];
$_POST = [];
$_REQUEST = $_GET;
$_COOKIE = [];
$_FILES = [];
$ignoreAuth = 1;
// Core's cron entry does the same: the session must store site_id.
$sessionAllowWrite = true;

// If the database is down, core's sql.inc.php echoes an HTML "Check that you can
// ping the server ..." message (with the DB host) and dies inside globals.php,
// before any try block here. This shutdown function swaps that for a bare 503.
// It is transient, so no X-ClaimRev-Run: disabled header (that tells ClaimRev to pause).
$claimrevBootstrapped = false;
register_shutdown_function(static function () use (&$claimrevBootstrapped): void {
    if ($claimrevBootstrapped || headers_sent()) {
        return;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(503);
    header('Cache-Control: no-store');
});

ob_start();
require_once __DIR__ . '/../../../../globals.php';
$claimrevBootstrapped = true;

if (!class_exists(RunUrlStore::class)) {
    // The module is not enabled in OpenEMR, so the run URL is off.
    $claimrevRunAnswer(503, '', [RunEndpoint::HEADER_RUN => RunEndpoint::HEADER_RUN_DISABLED]);
}

ignore_user_abort(true);
set_time_limit(120);

// Sends 202 with an empty body and ends the caller's request before the run.
// True when the connection is detached (PHP-FPM, LiteSpeed); under mod_php
// the response is complete (Content-Length: 0, Connection: close) but the
// caller may still be held, so the run gets a shorter budget.
$claimrevSent = false;
$claimrevAccept = static function () use ($claimrevRunHeaders, &$claimrevSent): bool {
    $claimrevRunHeaders(202);
    header('Content-Length: 0');
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        $claimrevSent = true;
        ob_start();
        return true;
    }
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
        $claimrevSent = true;
        ob_start();
        return true;
    }
    header('Connection: close');
    flush();
    $claimrevSent = true;
    // Nothing the services print may follow the empty answer.
    ob_start();
    return false;
};

try {
    $claimrevServer = $_SERVER;
    $claimrevResult = (new RunEndpoint(
        new RunUrlStore(),
        static fn (int $deadline): array => RunUrlServiceRunner::make()->runDue($deadline),
        static fn (): int => time(),
        $claimrevAccept
    ))->handle(
        $claimrevMethod,
        (string) ($_SERVER['REQUEST_URI'] ?? ''),
        $claimrevHeaders,
        RunEndpoint::addressFrom($claimrevServer),
        RunEndpoint::peerFrom($claimrevServer)
    );
} catch (\Throwable $e) {
    // Before Run Upgrade, or the database is down. Never logs the secret.
    error_log('ClaimRev Connect run URL: ' . get_class($e) . ': ' . $e->getMessage());
    $claimrevResult = ['status' => 503, 'body' => 'unavailable', 'headers' => [], 'sent' => false];
}
if ($claimrevSent || $claimrevResult['sent']) {
    // Already answered 202; the run is over.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $claimrevRunEndSession();
    exit;
}
$claimrevRunAnswer($claimrevResult['status'], $claimrevResult['body'], $claimrevResult['headers']);
