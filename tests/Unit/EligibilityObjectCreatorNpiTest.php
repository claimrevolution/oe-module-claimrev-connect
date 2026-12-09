<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\EligibilityObjectCreator;
use PHPUnit\Framework\TestCase;

/**
 * The payer NPI override wiring in EligibilityObjectCreator::buildObject.
 *
 * Query order per subscriber row: subscriber rows, then patient, facility,
 * provider, then the payer's NPI rule.
 */
final class EligibilityObjectCreatorNpiTest extends TestCase
{
    private const PROVIDER = '1234567893';
    private const FACILITY = '1245319599';
    private const CUSTOM = '1679576722';

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        \ClaimRevStubState::$globals['oe_claimrev_config_use_facility_for_eligibility'] = '1';
    }

    /** @return list<array<string, mixed>> */
    private static function subscriber(?int $insuranceCompanyId = 9): array
    {
        $row = [
            'payer_name' => 'Aetna',
            'payerId' => '60054',
            'subscriber_fname' => 'Pat',
            'subscriber_lname' => 'Doe',
            'subscriber_dob' => '1980-01-01',
            'policy_number' => 'W123',
            'type' => 'primary',
        ];
        if ($insuranceCompanyId !== null) {
            $row['insurance_company_id'] = $insuranceCompanyId;
        }
        return [$row];
    }

    /** Patient, facility and provider rows, in the order buildRevenueToolsRequest reads them. */
    private static function queuePatientFacilityProvider(): void
    {
        \ClaimRevStubState::$queryResults[] = [['fname' => 'Pat', 'lname' => 'Doe', 'facility_id' => 1, 'providerID' => 2]];
        \ClaimRevStubState::$queryResults[] = [['facility_name' => 'Clinic', 'facility_state' => 'OK', 'facility_npi' => self::FACILITY]];
        \ClaimRevStubState::$queryResults[] = [['provider_npi' => self::PROVIDER, 'provider_pin' => '']];
    }

    /** @return list<array{sql: string, binds: array<int|string, mixed>}> */
    private static function ruleQueries(): array
    {
        return array_values(array_filter(
            \ClaimRevStubState::$queries,
            static fn (array $q): bool => str_contains($q['sql'], 'mod_claimrev_eligibility_npi'),
        ));
    }

    public function testSubscriberQuerySelectsTheInsuranceCompanyId(): void
    {
        EligibilityObjectCreator::buildObject(1, 'primary');
        self::assertStringContainsString('i.provider AS insurance_company_id', \ClaimRevStubState::$queries[0]['sql']);
    }

    public function testACustomRuleForThePayerReplacesTheNpi(): void
    {
        \ClaimRevStubState::$queryResults[] = self::subscriber(9);
        self::queuePatientFacilityProvider();
        \ClaimRevStubState::$queryResults[] = ['npi_source' => 'custom', 'npi' => self::CUSTOM];

        $requests = EligibilityObjectCreator::buildObject(1, 'primary');

        self::assertCount(1, $requests);
        self::assertSame(self::CUSTOM, $requests[0]->npi);
        $rule = self::ruleQueries();
        self::assertCount(1, $rule);
        self::assertSame([9], $rule[0]['binds']);
    }

    public function testAProviderRuleOverridesTheFacilityDefault(): void
    {
        \ClaimRevStubState::$queryResults[] = self::subscriber(9);
        self::queuePatientFacilityProvider();
        \ClaimRevStubState::$queryResults[] = ['npi_source' => 'provider', 'npi' => ''];

        self::assertSame(self::PROVIDER, EligibilityObjectCreator::buildObject(1, 'primary')[0]->npi);
    }

    public function testNoRuleKeepsTheDefault(): void
    {
        \ClaimRevStubState::$queryResults[] = self::subscriber(9);
        self::queuePatientFacilityProvider();

        self::assertSame(self::FACILITY, EligibilityObjectCreator::buildObject(1, 'primary')[0]->npi);
    }

    public function testNoRuleWithTheFacilityDefaultOffUsesTheProvider(): void
    {
        \ClaimRevStubState::$globals['oe_claimrev_config_use_facility_for_eligibility'] = '0';
        \ClaimRevStubState::$queryResults[] = self::subscriber(9);
        self::queuePatientFacilityProvider();

        self::assertSame(self::PROVIDER, EligibilityObjectCreator::buildObject(1, 'primary')[0]->npi);
    }

    public function testAFailedRuleLookupKeepsTheDefault(): void
    {
        \ClaimRevStubState::$queryResults[] = self::subscriber(9);
        self::queuePatientFacilityProvider();
        \ClaimRevStubState::$queryResults[] = new \RuntimeException("Table 'mod_claimrev_eligibility_npi' doesn't exist");

        $prior = ini_set('error_log', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
        try {
            $requests = EligibilityObjectCreator::buildObject(1, 'primary');
        } finally {
            ini_set('error_log', $prior === false ? '' : $prior);
        }

        self::assertSame(self::FACILITY, $requests[0]->npi);
    }

    public function testARowWithoutAnInsuranceCompanySkipsTheLookup(): void
    {
        \ClaimRevStubState::$queryResults[] = self::subscriber(null);
        self::queuePatientFacilityProvider();

        self::assertSame(self::FACILITY, EligibilityObjectCreator::buildObject(1, 'primary')[0]->npi);
        self::assertSame([], self::ruleQueries());
    }

    public function testTheDemographicsOnlyRequestKeepsTheDefaultWithoutALookup(): void
    {
        \ClaimRevStubState::$queryResults[] = [];
        self::queuePatientFacilityProvider();

        $requests = EligibilityObjectCreator::buildObject(1, 'primary', null, null, null, [2]);

        self::assertCount(1, $requests);
        self::assertSame(self::FACILITY, $requests[0]->npi);
        self::assertSame([], self::ruleQueries());
    }

    /** A Coverage Discovery-only request must not apply the payer's NPI rule, even when a subscriber row exists. */
    public function testCoverageDiscoveryKeepsTheDefaultEvenWithARuleForThePayer(): void
    {
        \ClaimRevStubState::$queryResults[] = self::subscriber(9);
        self::queuePatientFacilityProvider();

        $requests = EligibilityObjectCreator::buildObject(1, 'primary', null, null, null, [2]);

        self::assertCount(1, $requests);
        self::assertSame(self::FACILITY, $requests[0]->npi);
        self::assertSame([], self::ruleQueries());
    }

    /** Two subscriber rows for different payers: only the one with a rule gets the custom NPI. */
    public function testTwoPayersOnlyTheOneWithARuleGetsTheCustomNpi(): void
    {
        \ClaimRevStubState::$queryResults[] = [self::subscriber(9)[0], self::subscriber(10)[0]];
        self::queuePatientFacilityProvider();
        \ClaimRevStubState::$queryResults[] = ['npi_source' => 'custom', 'npi' => self::CUSTOM];
        self::queuePatientFacilityProvider();
        // No rule queued for the second payer — the queue runs dry and falls back to null.

        $requests = EligibilityObjectCreator::buildObject(1, 'primary');

        self::assertCount(2, $requests);
        self::assertSame(self::CUSTOM, $requests[0]->npi);
        self::assertSame(self::FACILITY, $requests[1]->npi);
        $rule = self::ruleQueries();
        self::assertCount(2, $rule);
        self::assertSame([9], $rule[0]['binds']);
        self::assertSame([10], $rule[1]['binds']);
    }
}
