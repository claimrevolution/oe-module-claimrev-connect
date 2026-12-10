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
 * Times are unix seconds from the endpoint's clock.
 */
interface RunEndpointState
{
    public function isEnabled(): bool;

    /** The secret (base64url text), or null when it is not set or can't be decrypted. */
    public function secret(): ?string;

    /** @return array{n: int, since: int, until: int}|null failed-auth counter for one address */
    public function failures(string $address): ?array;

    /** @param array{n: int, since: int, until: int} $failures */
    public function saveFailures(string $address, array $failures): void;

    /**
     * Start a run: false when another run holds the lock, or the last run
     * started less than $minGapSeconds ago. On true the caller must call
     * endRun().
     */
    public function tryBeginRun(int $now, int $minGapSeconds): bool;

    public function endRun(): void;

    public function recordCall(int $now, string $address, string $result): void;
}
