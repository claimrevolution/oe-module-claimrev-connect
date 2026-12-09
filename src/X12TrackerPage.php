<?php

/**
 * X12 tracker search page for ClaimRev integration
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

class X12TrackerPage
{
    /**
     * Claim file uploads (mod_claimrev_uploads) first seen in the date range.
     *
     * @param  array<string, mixed> $postData
     * @return list<array<string, mixed>>
     */
    public static function searchX12Tracker(array $postData): array
    {
        $startDate = TypeCoerce::asString($postData['startDate'] ?? '') . ' 00:00:00';
        $endDate = TypeCoerce::asString($postData['endDate'] ?? '') . ' 23:59:59';
        return ClaimUploadRepository::search($startDate, $endDate);
    }

    /** True when the tracker page offers Retry for this status. */
    public static function canRetry(string $status): bool
    {
        return in_array($status, ClaimUploadRepository::RETRYABLE_BY_HAND, true);
    }

    /**
     * The Retry button (x12_retry.php): read the row, refuse unless it is in
     * an error status, then reset it with an UPDATE guarded on that status.
     *
     * @return array{success: bool, message?: string}
     */
    public static function retry(int $id): array
    {
        $row = ClaimUploadRepository::find($id);
        if ($row === null) {
            return ['success' => false, 'message' => 'This upload was not found.'];
        }
        $status = TypeCoerce::asString($row['status'] ?? '');
        if (!self::canRetry($status)) {
            return ['success' => false, 'message' => match ($status) {
                ClaimUpload::STATUS_SUCCESS => 'This file was already sent to ClaimRev.',
                ClaimUpload::STATUS_IN_PROGRESS => 'This file is being sent to ClaimRev right now (in progress).',
                ClaimUpload::STATUS_WAITING => 'This file is already waiting to be sent.',
                default => 'This file cannot be retried (status: ' . $status . ').',
            }];
        }
        ClaimUploadRepository::resetForRetry($id);
        return ['success' => true];
    }
}
