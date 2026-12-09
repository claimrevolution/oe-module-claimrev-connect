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

    /** @return array<string, mixed> a run at $at for P whose ZITADEL host has $status */
    private static function productionRun(string $at, string $status, string $scope = 'P'): array
    {
        return [
            'scope' => $scope,
            'at' => $at,
            'results' => [
                ['host' => 'auth.claimrev.com', 'port' => 443, 'purpose' => NetworkCheck::PURPOSE_ZITADEL, 'environments' => ['P'],
                    'url' => 'https://auth.claimrev.com/.well-known/openid-configuration', 'status' => $status,
                    'ips' => ['34.1.2.3'], 'httpStatus' => null, 'errno' => 28, 'error' => 'Connection timed out after 5001 milliseconds'],
                ['host' => 'api.claimrev.com', 'port' => 443, 'purpose' => NetworkCheck::PURPOSE_API, 'environments' => ['P'],
                    'url' => 'https://api.claimrev.com/', 'status' => NetworkCheck::REACHABLE,
                    'ips' => ['20.1.1.1'], 'httpStatus' => 401, 'errno' => null, 'error' => ''],
            ],
            'proxy' => [],
        ];
    }

    public function testSignInIsSkippedWhileARecentCheckFoundTheSignInHostBlocked(): void
    {
        $now = (int) strtotime('2026-12-09 10:09:00');
        $blocked = self::productionRun('2026-12-09 10:00:00', NetworkCheck::BLOCKED);

        self::assertSame(ConnectivityInfo::SKIP_SIGN_IN_BLOCKED, ConnectivityInfo::signInSkipReason($blocked, 'P', true, $now, false));
        self::assertSame('skipped: sign-in host unreachable (see Network)', ConnectivityInfo::SKIP_SIGN_IN_BLOCKED);
        self::assertSame('', ConnectivityInfo::signInSkipReason($blocked, 'P', true, $now + 120, false), 'older than 10 minutes: try again');
        self::assertSame('', ConnectivityInfo::signInSkipReason($blocked, 'S', true, $now, false), 'another environment');
        self::assertSame('', ConnectivityInfo::signInSkipReason($blocked, 'P', false, $now, false), 'B2C sign-in uses another host');
        self::assertSame('', ConnectivityInfo::signInSkipReason(self::productionRun('2026-12-09 10:00:00', NetworkCheck::REACHABLE), 'P', true, $now, false));
        self::assertSame('', ConnectivityInfo::signInSkipReason(null, 'P', true, $now, false));
        self::assertSame(
            ConnectivityInfo::SKIP_SIGN_IN_BLOCKED,
            ConnectivityInfo::signInSkipReason(self::productionRun('2026-12-09 10:00:00', NetworkCheck::INTERCEPTED, NetworkCheck::SCOPE_ALL), 'P', true, $now, false),
            'an all-environments check counts for the active one'
        );
    }

    public function testTheCheckNetworkPostNeverSignsIn(): void
    {
        $now = (int) strtotime('2026-12-09 10:00:05');
        self::assertSame(
            ConnectivityInfo::SKIP_SIGN_IN_BLOCKED,
            ConnectivityInfo::signInSkipReason(self::productionRun('2026-12-09 10:00:00', NetworkCheck::BLOCKED), 'P', true, $now, true)
        );
        self::assertSame(
            ConnectivityInfo::SKIP_SIGN_IN_NETWORK_CHECK,
            ConnectivityInfo::signInSkipReason(self::productionRun('2026-12-09 10:00:00', NetworkCheck::REACHABLE), 'P', true, $now, true)
        );
        self::assertSame(ConnectivityInfo::SKIP_SIGN_IN_NETWORK_CHECK, ConnectivityInfo::signInSkipReason(null, 'P', true, $now, true));
    }

    public function testEveryStatusHasALabel(): void
    {
        foreach ([NetworkCheck::REACHABLE, NetworkCheck::DNS_FAILED, NetworkCheck::DNS_FILTERED, NetworkCheck::BLOCKED, NetworkCheck::TLS_FAILED, NetworkCheck::INTERCEPTED, NetworkCheck::ERROR] as $status) {
            self::assertArrayHasKey($status, ConnectivityInfo::NETWORK_STATUS_LABELS);
        }
    }
}
