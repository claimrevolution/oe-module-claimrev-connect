<?php

/**
 * Interface: generate an 837 for a list of claims.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

/** Generates one 837 batch for the given claims. */
interface ClaimGenerator
{
    /**
     * Implementations may throw, and may fail part-way (core marks each claim
     * billed before the batch file is written). The caller verifies each
     * claim afterwards (AutoBillFacts::generatedFile) rather than trusting
     * the return value or the absence of an exception.
     *
     * @param list<array{pid: int, encounter: int, partnerId: int, payerId: int, level: int}> $claims
     * @return list<string> Status messages from the generator (core's bill_info lines), for error reasons.
     */
    public function generate(array $claims): array;
}
