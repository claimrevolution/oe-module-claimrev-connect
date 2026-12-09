<?php

/**
 * Saves a ZITADEL key from the Setup tab under the environment it belongs to.
 *
 * "Detect automatically" asks each built-in environment's instance (P, then S)
 * for a token with the key and stores it where one is issued. A chosen
 * environment (required for D, which has no fixed instance) is verified
 * against that environment's instance first. A key no instance accepts is
 * not saved.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use SensitiveParameter;

final class ZitadelKeyEnrollment
{
    /** The environment select's default. */
    public const DETECT = 'detect';

    /** Saved; the environment's instance issued a token for it. */
    public const SAVED = 'saved';
    /** Saved for the chosen environment, but its instance could not be reached to check. */
    public const SAVED_UNVERIFIED = 'saved_unverified';
    /** Not saved: no built-in instance accepts the key. */
    public const NOT_ACCEPTED = 'not_accepted';
    /** Not saved: no instance accepted it and at least one could not be reached. */
    public const UNREACHABLE = 'unreachable';
    /** Not saved: the chosen environment refused the key (worksIn says where it does work, if anywhere). */
    public const REJECTED = 'rejected';

    public function __construct(private readonly ZitadelEnvironmentCheck $check)
    {
    }

    public static function make(): self
    {
        return new self(ZitadelEnvironmentCheck::make());
    }

    /**
     * @param string $choice self::DETECT, or an environment code (P, S, D)
     * @throws \InvalidArgumentException when the key file is unusable or the choice unknown
     * @throws ModuleNotConfiguredException when D is chosen without its ZITADEL overrides
     */
    public function enroll(#[SensitiveParameter] string $json, string $choice, GlobalConfig $config): ZitadelKeyEnrollmentResult
    {
        $keyFile = ZitadelAuth::parseKeyFile($json);

        if ($choice === self::DETECT) {
            $found = $this->check->detect($keyFile);
            if ($found['environment'] === null) {
                $outcome = in_array(ZitadelEnvironmentCheck::UNREACHABLE, $found['statuses'], true)
                    ? self::UNREACHABLE
                    : self::NOT_ACCEPTED;
                return new ZitadelKeyEnrollmentResult($outcome);
            }
            ZitadelKeyStore::saveKeyFile($json, $found['environment']);
            return new ZitadelKeyEnrollmentResult(self::SAVED, $found['environment']);
        }

        $code = ClaimRevEnvironment::canonical($choice);
        if ($code === null) {
            throw new \InvalidArgumentException("Unknown ClaimRev environment '{$choice}'.");
        }
        $choice = $code;
        $instance = $config->zitadelInstanceFor($choice);
        $status = $this->check->probe($keyFile, $instance['authority'], $instance['projectId']);
        if ($status === ZitadelEnvironmentCheck::REJECTED) {
            // $choice has just refused it; ask only the other built-in instance(s).
            return new ZitadelKeyEnrollmentResult(self::REJECTED, $choice, $this->check->findEnvironment($keyFile, $choice));
        }
        ZitadelKeyStore::saveKeyFile($json, $choice);
        return new ZitadelKeyEnrollmentResult(
            $status === ZitadelEnvironmentCheck::ACCEPTED ? self::SAVED : self::SAVED_UNVERIFIED,
            $choice
        );
    }
}
