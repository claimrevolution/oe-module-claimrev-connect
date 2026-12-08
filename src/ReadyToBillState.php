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
    /** Set on a batch just before generation; a later run reaps a left-behind one to error. */
    public const GENERATING = 'generating';
    public const SENT = 'sent';
    public const FORWARDED = 'forwarded';
    public const REJECTED = 'rejected';

    /** Generation attempts before an errored row stops retrying until re-flagged. */
    public const MAX_ATTEMPTS = 3;

    /** state_reason of a generating row: what stays visible if the run dies mid-generation. */
    public const GENERATING_REASON = 'Claim generation in progress, or interrupted — check Billing Manager if this persists';

    /**
     * state_reason of a row the next run found still generating: the run that
     * set it died (ReadyToBillRepository::reapGenerating()). Core may or may
     * not have billed it, so it is never retried automatically.
     */
    public const INTERRUPTED_REASON = 'Claim generation was interrupted — check Billing Manager; '
        . 'if the claim was not sent, mark the encounter ready again';
}
