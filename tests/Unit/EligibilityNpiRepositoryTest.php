<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\EligibilityNpiRepository;
use PHPUnit\Framework\TestCase;

final class EligibilityNpiRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testFindForPayerReturnsTheRule(): void
    {
        \ClaimRevStubState::$queryResults = [['npi_source' => 'custom', 'npi' => '1234567893']];
        self::assertSame(
            ['npi_source' => 'custom', 'npi' => '1234567893'],
            EligibilityNpiRepository::findForPayer(42)
        );
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('FROM mod_claimrev_eligibility_npi', $q['sql']);
        self::assertStringContainsString('WHERE insurance_company_id = ?', $q['sql']);
        self::assertSame([42], $q['binds']);
    }

    public function testFindForPayerReturnsNullWhenThereIsNoRule(): void
    {
        self::assertNull(EligibilityNpiRepository::findForPayer(42));
    }

    public function testListAllJoinsThePayerName(): void
    {
        $rows = [['insurance_company_id' => 3, 'payer_name' => 'Aetna', 'npi_source' => 'custom', 'npi' => '1234567893']];
        \ClaimRevStubState::$queryResults = [$rows];
        self::assertSame($rows, EligibilityNpiRepository::listAll());
        $sql = \ClaimRevStubState::$queries[0]['sql'];
        self::assertStringContainsString('LEFT JOIN insurance_companies', $sql);
        self::assertStringContainsString('ORDER BY', $sql);
        self::assertSame([], \ClaimRevStubState::$queries[0]['binds']);
    }

    public function testSaveUpsertsByPayer(): void
    {
        EligibilityNpiRepository::save(7, 'custom', '1234567893', 5);
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('INSERT INTO mod_claimrev_eligibility_npi', $q['sql']);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $q['sql']);
        self::assertSame([7, 'custom', '1234567893', 5], $q['binds']);
    }

    public function testSaveBlanksTheNpiForANonCustomSource(): void
    {
        EligibilityNpiRepository::save(7, 'provider', '1234567893', 5);
        self::assertSame([7, 'provider', '', 5], \ClaimRevStubState::$queries[0]['binds']);
    }

    public function testSaveRejectsAnUnknownSource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EligibilityNpiRepository::save(7, 'bogus', '', 5);
    }

    public function testListPayersReturnsActiveInsuranceCompaniesByName(): void
    {
        \ClaimRevStubState::$queryResults = [[['id' => 3, 'name' => 'Aetna'], ['id' => '4', 'name' => null]]];
        self::assertSame([['id' => 3, 'name' => 'Aetna'], ['id' => 4, 'name' => '']], EligibilityNpiRepository::listPayers());
        $sql = \ClaimRevStubState::$queries[0]['sql'];
        self::assertStringContainsString('FROM insurance_companies', $sql);
        self::assertStringContainsString('inactive = 0', $sql);
        self::assertStringContainsString('ORDER BY name', $sql);
    }

    public function testDelete(): void
    {
        EligibilityNpiRepository::delete(7);
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('DELETE FROM mod_claimrev_eligibility_npi WHERE insurance_company_id = ?', $q['sql']);
        self::assertSame([7], $q['binds']);
    }
}
