<?php

/**
 * What happened to a key loaded on the Setup tab; see ZitadelKeyEnrollment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

final class ZitadelKeyEnrollmentResult
{
    public readonly bool $saved;

    /**
     * @param string      $outcome     one of the ZitadelKeyEnrollment outcome constants
     * @param string|null $environment where the key was saved, or the environment that refused it
     * @param string|null $worksIn     for REJECTED: the built-in environment that does accept the key
     * @param string      $network     for UNREACHABLE and SAVED_UNVERIFIED: what the network check found
     *                                 (NetworkCheck::diagnosis()), '' when it was not run
     * @param bool        $networkBlocked that network check found the sign-in host unreachable
     *                                 (NetworkCheck::signInBlocked()), so signing in again now would
     *                                 only wait out the same failure
     */
    public function __construct(
        public readonly string $outcome,
        public readonly ?string $environment = null,
        public readonly ?string $worksIn = null,
        public readonly string $network = '',
        public readonly bool $networkBlocked = false,
    ) {
        $this->saved = in_array($outcome, [ZitadelKeyEnrollment::SAVED, ZitadelKeyEnrollment::SAVED_UNVERIFIED], true);
    }
}
