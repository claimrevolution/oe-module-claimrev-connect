<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\NpiValidator;
use PHPUnit\Framework\TestCase;

final class NpiValidatorTest extends TestCase
{
    public function testAcceptsTheCmsExampleNpi(): void
    {
        self::assertTrue(NpiValidator::isValid('1234567893'));
    }

    public function testAcceptsAnotherValidNpi(): void
    {
        // 1245319599 is a published valid NPI (check digit 9).
        self::assertTrue(NpiValidator::isValid('1245319599'));
    }

    public function testRejectsABadCheckDigit(): void
    {
        self::assertFalse(NpiValidator::isValid('1234567890'));
        self::assertFalse(NpiValidator::isValid('1234567894'));
    }

    public function testRejectsTheWrongLength(): void
    {
        self::assertFalse(NpiValidator::isValid(''));
        self::assertFalse(NpiValidator::isValid('123456789'));
        self::assertFalse(NpiValidator::isValid('12345678930'));
    }

    public function testRejectsNonDigits(): void
    {
        self::assertFalse(NpiValidator::isValid('12345678a3'));
        self::assertFalse(NpiValidator::isValid(' 1234567893'));
        self::assertFalse(NpiValidator::isValid('1234-67893'));
    }
}
