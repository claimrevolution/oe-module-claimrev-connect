<?php

/**
 * What the run URL endpoint reads and writes (RunUrlStore in production).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

/**
 * Times are unix seconds from the endpoint's clock. Every write here is
 * bookkeeping for unauthenticated calls, so implementations keep it out of
 * core's audit log.
 */
interface RunEndpointState
{
    public function isEnabled(): bool;

    /** The secret (base64url text), or null when it is not set or can't be decrypted. */
    public function secret(): ?string;

    /** The secret replaced by Regenerate, while its grace window lasts at $now; else null. */
    public function graceSecret(int $now): ?string;

    /** The run URL recorded as registered with ClaimRev, or null. */
    public function registeredRunUrl(): ?string;

    /** @return array{n: int, since: int, until: int}|null failed-auth counter for one address */
    public function failures(string $address): ?array;

    /**
     * May skip the write when too many addresses already have counters.
     *
     * @param array{n: int, since: int, until: int} $failures
     */
    public function saveFailures(string $address, array $failures): void;

    /** The last accepted X-ClaimRev-Timestamp, 0 when none. */
    public function lastSignedTimestamp(): int;

    public function saveSignedTimestamp(int $timestamp): void;

    /**
     * Start a run: false when another run holds the lock, or the last run
     * started less than $minGapSeconds ago. On true the caller must call
     * endRun().
     */
    public function tryBeginRun(int $now, int $minGapSeconds): bool;

    public function endRun(): void;

    /** An authorized call and its result (RunEndpoint::RESULT_*). */
    public function recordCall(int $now, string $address, string $result): void;

    /** A refused (counted) call. */
    public function recordDenied(int $now, string $address): void;
}
