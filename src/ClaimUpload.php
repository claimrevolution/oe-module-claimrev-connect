<?php

/**
 * Claim file upload service for ClaimRev.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2022 Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;

/**
 * Uploads ClaimRev batch files to ClaimRev.
 *
 * The list of files comes from core's claims table (claims billed to the
 * ClaimRev X12 partner), and upload state lives in mod_claimrev_uploads.
 * Core's x12_remote_tracker is not needed, so core's "Automatically SFTP
 * Claims To X12 Partner" setting can be on or off. When core did queue a
 * file, its tracker row is kept in step with ours.
 *
 * Re-sending identical content is harmless: ClaimRev hashes every uploaded
 * file and marks one whose content it already has as a duplicate without
 * processing it. A file whose content changed after it was sent (core
 * appended another batch under the same name) is not deduplicated, so it is
 * never re-sent automatically (STATUS_CHANGED_AFTER_UPLOAD).
 *
 * Does not extend BaseService: its constructor queries the database and
 * calls OEGlobalsBag::getKernel(), which does not exist on OpenEMR 8.0.x.
 */
class ClaimUpload
{
    public const STATUS_WAITING = 'waiting';
    public const STATUS_CLAIM_FILE_ERROR = 'claim-file-error';
    public const STATUS_LOGIN_ERROR = 'login-error';
    public const STATUS_IN_PROGRESS = 'in-progress';
    public const STATUS_UPLOAD_ERROR = 'upload-error';
    public const STATUS_SUCCESS = 'success';
    /** Core added claims to the file after it was sent. Only a person sends it again. */
    public const STATUS_CHANGED_AFTER_UPLOAD = 'changed-after-upload';

    public const TABLE_NAME = ClaimUploadRepository::TABLE;

    /** MySQL named lock: one send run at a time across cron and browser-triggered runs. */
    public const LOCK = 'openemr.claimrev_send';

    /** Upload attempts before an upload-error stays put until a person retries it. */
    public const MAX_ATTEMPTS = 5;

    /** Retry backoff: after attempt n fails, wait this * 2^(n-1) minutes. */
    public const BACKOFF_BASE_MINUTES = 5;

    /** Files uploaded per run; the rest wait for the next run. */
    public const MAX_FILES_PER_RUN = 25;

    /** An in-progress row this old, seen while holding the lock, was left by a run that died. */
    public const STUCK_MINUTES = 15;

    /** Discovery scans core's unindexed claims table, so it runs at most this often unless asked. */
    public const DISCOVERY_INTERVAL_MINUTES = 5;

    /** How long after upload a file is watched for core appending to it. */
    public const CHANGED_CHECK_HOURS = 24;

    /**
     * Core marks claims billed before it writes the batch file, so a file
     * can be discovered before it is on disk. A missing or incomplete file
     * stays waiting this long before it becomes a claim-file-error.
     */
    public const FILE_GRACE_MINUTES = 60;

    public const MESSAGE_INTERRUPTED = 'Previous upload attempt was interrupted';

    public const MESSAGE_MAY_HAVE_REACHED = 'Upload may have reached ClaimRev; resending is safe (ClaimRev ignores identical files)';

    public const MESSAGE_CHANGED_AFTER_UPLOAD = 'More claims were appended to this file after it was sent. '
        . 'Retry sends the whole file; ClaimRev will process it as a new file, so claims already sent '
        . 'may be submitted twice — review before retrying.';

    private readonly string $claimToken;

    public function __construct(
        private readonly ClaimRevApi $api,
        private readonly int $claimRevPartnerId = 0,
        private readonly string $partnerLocalDir = '',
        string $claimToken = '',
    ) {
        $this->claimToken = $claimToken !== '' ? $claimToken : bin2hex(random_bytes(16));
    }

    /** Background service entry point (ClaimRev_Send). */
    public static function sendWaitingFiles(): void
    {
        // Best-effort version check on the 24h throttle. ClaimRev may flag
        // this version as must-not-run for a security or compliance reason.
        $check = ModuleVersionCheckService::check();
        if ($check !== null && $check->disabled) {
            ServiceContainer::getLogger()->warning(
                'ClaimRev disabled module-driven claim send by remote flag',
                ['version' => Bootstrap::MODULE_VERSION, 'reason' => $check->disableReason]
            );
            return;
        }

        self::run(ClaimRevApi::makeFromGlobals(...));
    }

    /**
     * Ask the next send run to look for new files now instead of waiting out
     * the discovery throttle. Auto-bill calls this after it generates a
     * file. Never throws: a missed request only delays discovery a few
     * minutes.
     */
    public static function requestDiscovery(): void
    {
        try {
            AutomationState::set(AutomationState::UPLOADS_DISCOVER_NOW, '1');
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->warning('ClaimRev could not request claim file discovery', ['exception' => $e]);
        }
    }

    /**
     * One send run, holding LOCK so runs never overlap: reset rows a dead
     * run left in-progress, requeue retryable rows, discover new files (at
     * most every DISCOVERY_INTERVAL_MINUTES unless requested), flag sent
     * files core has since appended to, then upload up to MAX_FILES_PER_RUN
     * waiting files.
     *
     * The client is made only when something is waiting, and after the
     * waiting rows are read, because a sign-in failure marks those rows
     * login-error. Only ClaimRevAuthenticationException is caught there; a
     * ModuleNotConfiguredException still propagates.
     *
     * @param callable(): ClaimRevApi $makeApi
     */
    public static function run(callable $makeApi): void
    {
        $acquired = false;
        try {
            try {
                if (!NamedLock::acquire(self::LOCK)) {
                    return;
                }
                $acquired = true;
                $seeded = ClaimUploadMigration::prepare();
                ClaimUploadRepository::resetInterrupted();
                ClaimUploadRepository::requeueRetryable();
                $partnerId = AutoBillFacts::claimRevPartnerId();
                // Until the upgrade has seeded the table from core's tracker,
                // discovery could re-send files that already went out.
                if ($seeded) {
                    self::discoverIfDue($partnerId);
                }
                $recent = ClaimUploadRepository::fetchRecentlyUploaded();
                $rows = ClaimUploadRepository::fetchWaiting();
                $localDir = ($rows === [] && $recent === []) ? '' : ClaimUploadRepository::partnerLocalDir($partnerId);
            } catch (\Throwable $e) {
                ServiceContainer::getLogger()->error(
                    'ClaimRev claim upload could not read its queue. If the module was just upgraded, click Run Upgrade on the Setup page.',
                    ['exception' => $e]
                );
                return;
            }

            self::flagChangedFiles($recent, $localDir);
            if ($rows === []) {
                return;
            }

            try {
                $api = $makeApi();
            } catch (ClaimRevAuthenticationException) {
                // Not an upload attempt: nothing reached ClaimRev, so these go
                // back to waiting next run without using up their attempts.
                foreach ($rows as $row) {
                    $id = TypeCoerce::asInt($row['id'] ?? 0);
                    $file = TypeCoerce::asString($row['x12_filename'] ?? '');
                    $message = 'Invalid Username or Password.';
                    ClaimUploadRepository::markError($id, self::STATUS_LOGIN_ERROR, $message);
                    ClaimUploadRepository::mirrorToCoreTracker($file, $partnerId, self::STATUS_LOGIN_ERROR, $message);
                }
                return;
            }

            (new self($api, $partnerId, $localDir))->uploadWaitingFiles($rows);
        } finally {
            if ($acquired) {
                NamedLock::release(self::LOCK);
            }
        }
    }

    /**
     * Discovery scans core's claims table, which has no index on the
     * columns it filters on, so it runs at most every
     * DISCOVERY_INTERVAL_MINUTES unless requestDiscovery() asked for it.
     * The previous discovery time is the high-water mark for its window.
     */
    private static function discoverIfDue(int $partnerId): void
    {
        if ($partnerId <= 0) {
            // Never advance the high-water mark without looking.
            return;
        }
        $requested = AutomationState::get(AutomationState::UPLOADS_DISCOVER_NOW) === '1';
        $last = AutomationState::get(AutomationState::UPLOADS_LAST_DISCOVERY);
        $now = AutoBillFacts::dbNow();
        if (!$requested && !self::discoveryDue($last, $now)) {
            return;
        }
        if ($requested) {
            // Cleared first, so a request made while this runs is kept.
            AutomationState::set(AutomationState::UPLOADS_DISCOVER_NOW, '0');
        }
        ClaimUploadRepository::discover($partnerId, ($last === null || $last === '') ? null : $last);
        AutomationState::set(AutomationState::UPLOADS_LAST_DISCOVERY, $now);
    }

    /** Both times are from the database clock. */
    public static function discoveryDue(?string $lastDiscovery, string $now): bool
    {
        if ($lastDiscovery === null || $lastDiscovery === '') {
            return true;
        }
        $last = strtotime($lastDiscovery);
        $current = strtotime($now);
        if ($last === false || $current === false) {
            return true;
        }
        // A mark in the future (clock moved back) must not stop discovery.
        return $current - $last >= self::DISCOVERY_INTERVAL_MINUTES * 60 || $current < $last;
    }

    /**
     * Mark files sent in the last CHANGED_CHECK_HOURS whose content has
     * changed since (core appended another batch under the same name).
     * ClaimRev would not deduplicate the new content, so these wait for a
     * person. Never stops the run.
     *
     * @param list<array<string, mixed>> $recent ClaimUploadRepository::fetchRecentlyUploaded()
     */
    public static function flagChangedFiles(array $recent, string $localDir): void
    {
        foreach ($recent as $row) {
            $id = TypeCoerce::asInt($row['id'] ?? 0);
            $filename = TypeCoerce::asString($row['x12_filename'] ?? '');
            try {
                if (!self::hasChangedSinceUpload(
                    $localDir,
                    $filename,
                    TypeCoerce::asInt($row['uploaded_bytes'] ?? 0),
                    TypeCoerce::asString($row['uploaded_sha256'] ?? '')
                )) {
                    continue;
                }
                ClaimUploadRepository::markChangedAfterUpload($id, self::MESSAGE_CHANGED_AFTER_UPLOAD);
                ServiceContainer::getLogger()->warning(
                    'ClaimRev claim file changed after it was uploaded; it will not be re-sent automatically',
                    ['file' => $filename]
                );
            } catch (\Throwable $e) {
                ServiceContainer::getLogger()->warning(
                    'ClaimRev could not check an uploaded claim file for changes',
                    ['file' => $filename, 'exception' => $e]
                );
            }
        }
    }

    /**
     * True when the file is on disk and no copy of it matches what was
     * sent. A missing file is not a change. Size is compared first, so the
     * hash is only computed when the size still matches.
     */
    private static function hasChangedSinceUpload(string $localDir, string $filename, int $bytes, string $sha256): bool
    {
        $found = false;
        foreach (self::candidatePaths($localDir, $filename) as $path) {
            clearstatcache(true, $path);
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $found = true;
            if (filesize($path) === $bytes && hash_file('sha256', $path) === $sha256) {
                return false;
            }
        }
        return $found;
    }

    /**
     * Upload each waiting claim file and record its outcome.
     *
     * @param list<array<string, mixed>> $rows ClaimUploadRepository::fetchWaiting()
     */
    public function uploadWaitingFiles(array $rows): void
    {
        foreach ($rows as $row) {
            $id = TypeCoerce::asInt($row['id'] ?? 0);
            $filename = TypeCoerce::asString($row['x12_filename'] ?? '');
            $ageMinutes = TypeCoerce::asInt($row['age_minutes'] ?? 0);

            $contents = self::readClaimFile($this->partnerLocalDir, $filename);
            if ($contents === null) {
                if ($ageMinutes < self::FILE_GRACE_MINUTES) {
                    ClaimUploadRepository::noteWaiting($id, "Waiting for the claim file `$filename` to be written.");
                    continue;
                }
                $this->record($id, $filename, self::STATUS_CLAIM_FILE_ERROR, "Could not open a complete local claim file: `$filename`");
                continue;
            }

            // Another run, or a person, changed the row since it was read.
            if (!ClaimUploadRepository::claim($id, $this->claimToken)) {
                continue;
            }
            ClaimUploadRepository::mirrorToCoreTracker($filename, $this->claimRevPartnerId, self::STATUS_IN_PROGRESS, null);

            try {
                $this->api->uploadClaimFile($contents, $filename);
            } catch (\Throwable $e) {
                $this->record($id, $filename, self::STATUS_UPLOAD_ERROR, self::uploadFailureMessage($e));
                continue;
            }

            ClaimUploadRepository::markSuccess($id, strlen($contents), hash('sha256', $contents));
            ClaimUploadRepository::mirrorToCoreTracker($filename, $this->claimRevPartnerId, self::STATUS_SUCCESS, null);
        }
    }

    /**
     * The message for a failed upload. Both kinds are retried the same way;
     * the message tells a person whether ClaimRev may already have the file.
     * Only a definite answer from ClaimRev (an error flag in a 200 reply, or
     * a 4xx) means it was not received. A JSON parse failure after HTTP 200,
     * a 5xx, a transport failure (the request may have been sent before the
     * connection dropped) or anything unexpected may have reached it.
     */
    public static function uploadFailureMessage(\Throwable $e): string
    {
        if ($e instanceof ClaimRevApiException) {
            $code = $e->httpStatusCode;
            if ($code === 200 || ($code >= 400 && $code < 500)) {
                return 'Could not upload file: ' . $e->getMessage();
            }
        }
        return self::MESSAGE_MAY_HAVE_REACHED . '. Detail: ' . $e->getMessage();
    }

    private function record(int $id, string $filename, string $status, string $message): void
    {
        ClaimUploadRepository::markError($id, $status, $message);
        ClaimUploadRepository::mirrorToCoreTracker($filename, $this->claimRevPartnerId, $status, $message);
    }

    /**
     * Where core may have written the file: the partner's local directory,
     * then OE_SITE_DIR/documents/edi (the same lookup core uses).
     *
     * @return list<string>
     */
    private static function candidatePaths(string $localDir, string $filename): array
    {
        $name = basename($filename);
        if ($name === '') {
            return [];
        }
        $paths = [];
        if ($localDir !== '') {
            $paths[] = rtrim($localDir, '/\\') . '/' . $name;
        }
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir !== '') {
            $paths[] = $siteDir . '/documents/edi/' . $name;
        }
        return $paths;
    }

    /**
     * The first complete copy of the file, or null when none is readable and
     * complete yet (core may still be writing it). An incomplete copy in the
     * partner directory does not stop the edi directory being tried.
     */
    private static function readClaimFile(string $localDir, string $filename): ?string
    {
        foreach (self::candidatePaths($localDir, $filename) as $path) {
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $contents = file_get_contents($path);
            if ($contents !== false && self::isCompleteX12($contents)) {
                return $contents;
            }
        }
        return null;
    }

    /**
     * A complete interchange file: it ends with an IEA segment, and every
     * ISA segment has its IEA. Core writes '~' segment terminators,
     * optionally followed by a line break.
     */
    public static function isCompleteX12(string $contents): bool
    {
        if (preg_match('/(^|~)\s*IEA\*\d+\*\d{9}\s*~?\s*$/', $contents) !== 1) {
            return false;
        }
        $isa = preg_match_all('/(?:^|~)\s*ISA\*/', $contents);
        $iea = preg_match_all('/(?:^|~)\s*IEA\*/', $contents);
        return $isa > 0 && $isa === $iea;
    }
}
