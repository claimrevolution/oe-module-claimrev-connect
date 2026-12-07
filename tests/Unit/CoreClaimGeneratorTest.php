<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\CoreClaimGenerator;
use PHPUnit\Framework\TestCase;

final class CoreClaimGeneratorTest extends TestCase
{
    public function testBuildPostMatchesBillingManagerGenerateX12(): void
    {
        $post = CoreClaimGenerator::buildPost([
            ['pid' => 1, 'encounter' => 5, 'partnerId' => 4, 'payerId' => 12, 'level' => 1],
            ['pid' => 2, 'encounter' => 6, 'partnerId' => 4, 'payerId' => 13, 'level' => 2],
            ['pid' => 3, 'encounter' => 7, 'partnerId' => 4, 'payerId' => 14, 'level' => 3],
        ]);
        self::assertSame('1', $post['bn_x12']);
        self::assertSame('1', $post['btn-continue']);
        self::assertSame([
            '1-5' => ['bill' => '1', 'partner' => '4', 'payer' => 'p12'],
            '2-6' => ['bill' => '1', 'partner' => '4', 'payer' => 's13'],
            '3-7' => ['bill' => '1', 'partner' => '4', 'payer' => 't14'],
        ], $post['claims']);
    }

    public function testNoClaimsGiveAnEmptyClaimsList(): void
    {
        self::assertSame([], CoreClaimGenerator::buildPost([])['claims']);
    }
}
