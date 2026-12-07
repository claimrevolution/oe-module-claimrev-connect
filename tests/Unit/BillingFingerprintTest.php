<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\BillingFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BillingFingerprintTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function lines(): array
    {
        return [
            ['code_type' => 'CPT4', 'code' => '99213', 'modifier' => '25', 'units' => 1, 'fee' => '120.00', 'justify' => 'ICD10|J20.9:'],
            ['code_type' => 'ICD10', 'code' => 'J20.9', 'modifier' => '', 'units' => 1, 'fee' => '0', 'justify' => ''],
        ];
    }

    public function testIsA64CharHexHash(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', BillingFingerprint::compute(self::lines()));
    }

    public function testRowOrderDoesNotMatter(): void
    {
        self::assertSame(
            BillingFingerprint::compute(self::lines()),
            BillingFingerprint::compute(array_reverse(self::lines()))
        );
    }

    public function testFormattingNoiseDoesNotMatter(): void
    {
        $noisy = self::lines();
        $noisy[0]['fee'] = 120;
        $noisy[0]['code'] = ' 99213 ';
        $noisy[0]['code_type'] = 'cpt4';
        self::assertSame(BillingFingerprint::compute(self::lines()), BillingFingerprint::compute($noisy));
    }

    /** @return array<string, array{string, mixed}> */
    public static function changes(): array
    {
        return [
            'code' => ['code', '99214'],
            'modifier' => ['modifier', '59'],
            'units' => ['units', 2],
            'fee' => ['fee', '125.00'],
            'justify' => ['justify', 'ICD10|R05.9:'],
        ];
    }

    #[DataProvider('changes')]
    public function testEachBillingFieldChangesTheHash(string $field, mixed $value): void
    {
        $changed = self::lines();
        $changed[0][$field] = $value;
        self::assertNotSame(BillingFingerprint::compute(self::lines()), BillingFingerprint::compute($changed));
    }

    public function testAddingALineChangesTheHash(): void
    {
        $more = self::lines();
        $more[] = ['code_type' => 'CPT4', 'code' => '87880', 'modifier' => '', 'units' => 1, 'fee' => '30', 'justify' => ''];
        self::assertNotSame(BillingFingerprint::compute(self::lines()), BillingFingerprint::compute($more));
    }

    public function testLoadRowsExcludesInactiveAndCopayLines(): void
    {
        \ClaimRevStubState::reset();
        BillingFingerprint::loadRows(3, 9);
        $sql = \ClaimRevStubState::$queries[0]['sql'];
        self::assertStringContainsString('activity = 1', $sql);
        self::assertStringContainsString("code_type <> 'COPAY'", $sql);
        self::assertSame([3, 9], \ClaimRevStubState::$queries[0]['binds']);
    }
}
