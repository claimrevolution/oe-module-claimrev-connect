<?php

/**
 * Picks the NPI sent on an eligibility request from the payer's override rule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

/** Pure. The caller loads the rule and logs problem(). */
final class EligibilityNpiResolver
{
    public const SOURCE_PROVIDER = 'provider';
    public const SOURCE_FACILITY = 'facility';
    public const SOURCE_CUSTOM = 'custom';

    /** @var list<string> */
    public const SOURCES = [self::SOURCE_PROVIDER, self::SOURCE_FACILITY, self::SOURCE_CUSTOM];

    /**
     * @param array<string, mixed>|null $rule A mod_claimrev_eligibility_npi row (npi_source, npi), or null for none.
     */
    public static function resolve(?array $rule, string $providerNpi, string $facilityNpi, bool $useFacilityDefault): string
    {
        // No rule: today's behaviour, unchanged (no fallback when the chosen NPI is blank).
        $default = $useFacilityDefault ? $facilityNpi : $providerNpi;
        if ($rule === null) {
            return $default;
        }

        return match (self::source($rule)) {
            self::SOURCE_PROVIDER => trim($providerNpi) !== '' ? $providerNpi : $facilityNpi,
            self::SOURCE_FACILITY => trim($facilityNpi) !== '' ? $facilityNpi : $providerNpi,
            self::SOURCE_CUSTOM => NpiValidator::isValid(self::customNpi($rule)) ? self::customNpi($rule) : $default,
            default => $default,
        };
    }

    /**
     * Why resolve() ignored the rule and used the default, or null when it did not.
     *
     * @param array<string, mixed>|null $rule
     */
    public static function problem(?array $rule): ?string
    {
        if ($rule === null) {
            return null;
        }
        $source = self::source($rule);
        if (!in_array($source, self::SOURCES, true)) {
            return 'unknown NPI source "' . $source . '"';
        }
        if ($source === self::SOURCE_CUSTOM && !NpiValidator::isValid(self::customNpi($rule))) {
            return 'custom NPI "' . self::customNpi($rule) . '" is not a valid NPI';
        }
        return null;
    }

    /** @param array<string, mixed> $rule */
    private static function source(array $rule): string
    {
        return TypeCoerce::asString($rule['npi_source'] ?? '');
    }

    /** @param array<string, mixed> $rule */
    private static function customNpi(array $rule): string
    {
        return trim(TypeCoerce::asString($rule['npi'] ?? ''));
    }
}
