<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\EligibilityNpiResolver;
use PHPUnit\Framework\TestCase;

final class EligibilityNpiResolverTest extends TestCase
{
    private const PROVIDER = '1234567893';
    private const FACILITY = '1245319599';
    private const CUSTOM = '1679576722';

    /** @return array{npi_source: string, npi: string} */
    private static function rule(string $source, string $npi = ''): array
    {
        return ['npi_source' => $source, 'npi' => $npi];
    }

    public function testNoRuleUsesTheFacilityWhenTheFacilityDefaultIsOn(): void
    {
        self::assertSame(self::FACILITY, EligibilityNpiResolver::resolve(null, self::PROVIDER, self::FACILITY, true));
    }

    public function testNoRuleUsesTheProviderWhenTheFacilityDefaultIsOff(): void
    {
        self::assertSame(self::PROVIDER, EligibilityNpiResolver::resolve(null, self::PROVIDER, self::FACILITY, false));
    }

    public function testNoRuleKeepsTodaysBehaviourWithoutFallback(): void
    {
        self::assertSame('', EligibilityNpiResolver::resolve(null, self::PROVIDER, '', true));
    }

    public function testProviderRule(): void
    {
        self::assertSame(self::PROVIDER, EligibilityNpiResolver::resolve(self::rule('provider'), self::PROVIDER, self::FACILITY, true));
    }

    public function testProviderRuleFallsBackToTheFacilityWhenTheProviderNpiIsBlank(): void
    {
        self::assertSame(self::FACILITY, EligibilityNpiResolver::resolve(self::rule('provider'), '', self::FACILITY, false));
    }

    public function testFacilityRule(): void
    {
        self::assertSame(self::FACILITY, EligibilityNpiResolver::resolve(self::rule('facility'), self::PROVIDER, self::FACILITY, false));
    }

    public function testFacilityRuleFallsBackToTheProviderWhenTheFacilityNpiIsBlank(): void
    {
        self::assertSame(self::PROVIDER, EligibilityNpiResolver::resolve(self::rule('facility'), self::PROVIDER, '  ', true));
    }

    public function testValidCustomRule(): void
    {
        $rule = self::rule('custom', self::CUSTOM);
        self::assertSame(self::CUSTOM, EligibilityNpiResolver::resolve($rule, self::PROVIDER, self::FACILITY, true));
        self::assertNull(EligibilityNpiResolver::problem($rule));
    }

    public function testInvalidCustomRuleFallsBackToTheDefault(): void
    {
        $rule = self::rule('custom', '1234567890');
        self::assertSame(self::FACILITY, EligibilityNpiResolver::resolve($rule, self::PROVIDER, self::FACILITY, true));
        self::assertSame(self::PROVIDER, EligibilityNpiResolver::resolve($rule, self::PROVIDER, self::FACILITY, false));
        self::assertNotNull(EligibilityNpiResolver::problem($rule));
    }

    public function testUnknownSourceUsesTheDefault(): void
    {
        $rule = self::rule('bogus');
        self::assertSame(self::FACILITY, EligibilityNpiResolver::resolve($rule, self::PROVIDER, self::FACILITY, true));
        self::assertNotNull(EligibilityNpiResolver::problem($rule));
    }

    public function testNoProblemForNoRuleOrANonCustomRule(): void
    {
        self::assertNull(EligibilityNpiResolver::problem(null));
        self::assertNull(EligibilityNpiResolver::problem(self::rule('provider')));
        self::assertNull(EligibilityNpiResolver::problem(self::rule('facility')));
    }
}
