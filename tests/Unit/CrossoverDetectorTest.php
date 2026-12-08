<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\CrossoverDetector;
use PHPUnit\Framework\TestCase;

final class CrossoverDetectorTest extends TestCase
{
    public function testForwardedStatusCodesAreCrossovers(): void
    {
        foreach (['19', '20', '21'] as $csc) {
            self::assertTrue(CrossoverDetector::isCrossover(['claimStatusCode' => $csc]), $csc);
        }
    }

    public function testCrossoverCarrierIsACrossover(): void
    {
        self::assertTrue(CrossoverDetector::isCrossover(['claimStatusCode' => '1', 'crossoverCarrier' => ['name' => 'MEDIGAP PLAN', 'identifier' => '']]));
        self::assertTrue(CrossoverDetector::isCrossover(['claimStatusCode' => '1', 'crossoverCarrier' => ['name' => '', 'identifier' => '12345']]));
    }

    public function testPlainPaymentIsNotACrossover(): void
    {
        self::assertFalse(CrossoverDetector::isCrossover(['claimStatusCode' => '1']));
        self::assertFalse(CrossoverDetector::isCrossover(['claimStatusCode' => '1', 'crossoverCarrier' => null]));
        self::assertFalse(CrossoverDetector::isCrossover(['claimStatusCode' => '1', 'crossoverCarrier' => ['name' => ' ', 'identifier' => '']]));
    }

    public function testNextLevelToQueue(): void
    {
        self::assertSame(2, CrossoverDetector::nextLevelToQueue(1, false));
        self::assertSame(3, CrossoverDetector::nextLevelToQueue(2, false));
        self::assertNull(CrossoverDetector::nextLevelToQueue(3, false));
        self::assertNull(CrossoverDetector::nextLevelToQueue(1, true));
    }
}
