<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ConnectivityInfo;
use OpenEMR\Modules\ClaimRevConnector\NetworkCheck;
use PHPUnit\Framework\TestCase;

final class ConnectivityInfoTest extends TestCase
{
    /** @return array{scope: string, at: string, results: list<array<string, mixed>>, proxy: list<array{name: string, value: string}>} */
    private static function networkRun(): array
    {
        return [
            'scope' => NetworkCheck::SCOPE_ALL,
            'at' => '2026-12-09 11:00:00',
            'results' => [
                [
                    'host' => 'auth.claimrev.com', 'port' => 443, 'purpose' => NetworkCheck::PURPOSE_ZITADEL, 'environments' => ['P'],
                    'url' => 'https://auth.claimrev.com/.well-known/openid-configuration', 'status' => NetworkCheck::BLOCKED,
                    'ips' => ['34.1.2.3', '34.1.2.4'], 'httpStatus' => null, 'errno' => 28, 'error' => 'Connection timed out after 5001 milliseconds',
                ],
                [
                    'host' => 'testapi.claimrev.com', 'port' => 443, 'purpose' => NetworkCheck::PURPOSE_API, 'environments' => ['S'],
                    'url' => 'https://testapi.claimrev.com/', 'status' => NetworkCheck::REACHABLE,
                    'ips' => ['20.1.1.1'], 'httpStatus' => 404, 'errno' => null, 'error' => '',
                ],
            ],
            'proxy' => [],
        ];
    }

    public function testNetworkRowsDescribeEachHostForTheTable(): void
    {
        $rows = ConnectivityInfo::networkRows(self::networkRun());

        self::assertCount(2, $rows);
        self::assertSame('auth.claimrev.com', $rows[0]['host']);
        self::assertSame('Sign-in (ZITADEL key)', $rows[0]['purpose']);
        self::assertSame('Production (P)', $rows[0]['environments']);
        self::assertSame(NetworkCheck::BLOCKED, $rows[0]['status']);
        self::assertSame('Blocked', $rows[0]['statusLabel']);
        self::assertSame('34.1.2.3, 34.1.2.4', $rows[0]['ips']);
        self::assertSame('', $rows[0]['httpStatus']);
        self::assertStringContainsString("can't connect to auth.claimrev.com on port 443 (connection timed out)", $rows[0]['message']);
        self::assertStringContainsString('Allowlist by hostname', $rows[0]['fix']);

        self::assertSame('Reachable', $rows[1]['statusLabel']);
        self::assertSame('Staging (S)', $rows[1]['environments']);
        self::assertSame('404', $rows[1]['httpStatus']);
        self::assertSame('', $rows[1]['fix']);
    }

    public function testEveryStatusHasALabel(): void
    {
        foreach ([NetworkCheck::REACHABLE, NetworkCheck::DNS_FAILED, NetworkCheck::DNS_FILTERED, NetworkCheck::BLOCKED, NetworkCheck::TLS_FAILED, NetworkCheck::INTERCEPTED, NetworkCheck::ERROR] as $status) {
            self::assertArrayHasKey($status, ConnectivityInfo::NETWORK_STATUS_LABELS);
        }
    }
}
