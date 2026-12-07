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
     * Implementations may throw. The caller verifies each claim afterwards
     * (AutoBillFacts::generatedFile) rather than trusting a return value.
     *
     * @param list<array{pid: int, encounter: int, partnerId: int, payerId: int, level: int}> $claims
     */
    public function generate(array $claims): void;
}
