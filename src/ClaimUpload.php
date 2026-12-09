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

    public const TABLE_NAME = ClaimUploadRepository::TABLE;

    /** Upload attempts before an upload-error stays put until a person retries it. */
    public const MAX_ATTEMPTS = 5;

    /**
     * Core marks claims billed before it writes the batch file, so a file
     * can be discovered before it is on disk. A missing or incomplete file
     * stays waiting this long before it becomes a claim-file-error.
     */
    public const FILE_GRACE_MINUTES = 60;

    public function __construct(
        private readonly ClaimRevApi $api,
        private readonly int $claimRevPartnerId = 0,
        private readonly string $partnerLocalDir = '',
    ) {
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
     * One send run: requeue retryable rows, discover new files, upload
     * everything waiting.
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
        try {
            $seeded = ClaimUploadMigration::prepare();
            ClaimUploadRepository::requeueRetryable();
            $partnerId = AutoBillFacts::claimRevPartnerId();
            // Until the upgrade has seeded the table from core's tracker,
            // discovery could re-send files that already went out.
            if ($seeded) {
                ClaimUploadRepository::discover($partnerId);
            }
            $rows = ClaimUploadRepository::fetchWaiting();
            $localDir = $rows === [] ? '' : ClaimUploadRepository::partnerLocalDir($partnerId);
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error(
                'ClaimRev claim upload could not read its queue. If the module was just upgraded, click Run Upgrade on the ClaimRev Setup page.',
                ['exception' => $e]
            );
            return;
        }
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

            $contents = $this->readClaimFile($filename);
            if ($contents === null) {
                if ($ageMinutes < self::FILE_GRACE_MINUTES) {
                    ClaimUploadRepository::noteWaiting($id, "Waiting for the claim file `$filename` to be written.");
                    continue;
                }
                $this->record($id, $filename, self::STATUS_CLAIM_FILE_ERROR, "Could not open a complete local claim file: `$filename`");
                continue;
            }

            ClaimUploadRepository::markInProgress($id);
            ClaimUploadRepository::mirrorToCoreTracker($filename, $this->claimRevPartnerId, self::STATUS_IN_PROGRESS, null);

            try {
                $this->api->uploadClaimFile($contents, $filename);
            } catch (\Throwable $e) {
                $this->record($id, $filename, self::STATUS_UPLOAD_ERROR, 'Could not upload file: ' . $e->getMessage());
                continue;
            }

            ClaimUploadRepository::markSuccess($id);
            ClaimUploadRepository::mirrorToCoreTracker($filename, $this->claimRevPartnerId, self::STATUS_SUCCESS, null);
        }
    }

    private function record(int $id, string $filename, string $status, string $message): void
    {
        ClaimUploadRepository::markError($id, $status, $message);
        ClaimUploadRepository::mirrorToCoreTracker($filename, $this->claimRevPartnerId, $status, $message);
    }

    /**
     * The file's contents from the partner's local directory, else
     * OE_SITE_DIR/documents/edi (the same lookup core uses). Null when it is
     * missing, unreadable, or has no IEA trailer yet (still being written).
     */
    private function readClaimFile(string $filename): ?string
    {
        $name = basename($filename);
        if ($name === '') {
            return null;
        }
        $dirs = [];
        if ($this->partnerLocalDir !== '') {
            $dirs[] = rtrim($this->partnerLocalDir, '/\\');
        }
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir !== '') {
            $dirs[] = $siteDir . '/documents/edi';
        }
        foreach ($dirs as $dir) {
            $path = $dir . '/' . $name;
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $contents = file_get_contents($path);
            if ($contents === false || !str_contains($contents, 'IEA')) {
                return null;
            }
            return $contents;
        }
        return null;
    }
}
