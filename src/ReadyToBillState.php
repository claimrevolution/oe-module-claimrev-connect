<?php

/**
 * States of a mod_claimrev_ready_to_bill row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

final class ReadyToBillState
{
    public const WAITING = 'waiting';
    public const HELD_CHANGED = 'held_changed';
    public const SKIPPED = 'skipped';
    public const ERROR = 'error';
    /** Set on a batch just before generation; never picked up again if left behind. */
    public const GENERATING = 'generating';
    public const SENT = 'sent';
    public const FORWARDED = 'forwarded';
    public const REJECTED = 'rejected';

    /** Generation attempts before an errored row stops retrying until re-flagged. */
    public const MAX_ATTEMPTS = 3;

    /** state_reason of a generating row: what stays visible if the run dies mid-generation. */
    public const GENERATING_REASON = 'Claim generation in progress, or interrupted — check Billing Manager if this persists';
}
