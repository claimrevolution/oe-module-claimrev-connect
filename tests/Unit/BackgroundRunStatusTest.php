<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\BackgroundRunStatus;
use PHPUnit\Framework\TestCase;

final class BackgroundRunStatusTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testLastSendRunComesFromNextRunMinusTheInterval(): void
    {
        \ClaimRevStubState::$queryResults = [['last_start' => '2026-12-10 09:58:00', 'minutes_ago' => '2']];
        self::assertSame(
            ['at' => '2026-12-10 09:58:00', 'minutesAgo' => 2, 'never' => false],
            BackgroundRunStatus::sendLastRun()
        );
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('next_run - INTERVAL execute_interval MINUTE', $q['sql']);
        self::assertStringContainsString('NOW()', $q['sql']);
        self::assertSame(['ClaimRev_Send'], $q['binds']);
    }

    public function testTheSeededNextRunMeansNeverRan(): void
    {
        \ClaimRevStubState::$queryResults = [['last_start' => '2017-05-09 17:38:10', 'minutes_ago' => '5000000']];
        self::assertTrue(BackgroundRunStatus::sendLastRun()['never'] ?? false);
    }

    public function testMissingServiceRowIsNull(): void
    {
        \ClaimRevStubState::$queryResults = [false];
        self::assertNull(BackgroundRunStatus::sendLastRun());
    }

    public function testNegativeAgeClampsToZero(): void
    {
        \ClaimRevStubState::$queryResults = [['last_start' => '2026-12-10 10:05:00', 'minutes_ago' => '-3']];
        self::assertSame(0, BackgroundRunStatus::sendLastRun()['minutesAgo'] ?? null);
    }

    // --- dashboard banner --------------------------------------------------

    public function testNoBannerWithin30Minutes(): void
    {
        self::assertNull(BackgroundRunStatus::stalledBanner(['at' => '2026-12-10 09:31:00', 'minutesAgo' => 29, 'never' => false]));
        self::assertNull(BackgroundRunStatus::stalledBanner(['at' => '2026-12-10 09:30:00', 'minutesAgo' => 0, 'never' => false]));
    }

    public function testBannerAt30Minutes(): void
    {
        self::assertSame(
            "Claims haven't been sent since 2026-12-10 09:30:00. ClaimRev's background services are not running.",
            BackgroundRunStatus::stalledBanner(['at' => '2026-12-10 09:30:00', 'minutesAgo' => 30, 'never' => false])
        );
    }

    public function testBannerWhenItNeverRan(): void
    {
        self::assertSame(
            "Claims haven't been sent: ClaimRev's background services have never run on this site.",
            BackgroundRunStatus::stalledBanner(['at' => '2017-05-09 17:38:10', 'minutesAgo' => 5000000, 'never' => true])
        );
    }

    public function testNoBannerWhenTheServiceIsUnknown(): void
    {
        self::assertNull(BackgroundRunStatus::stalledBanner(null));
    }

    // --- cron line ---------------------------------------------------------

    public function testCronLineOn81AndLater(): void
    {
        self::assertSame(
            '* * * * * php /var/www/openemr/bin/console background:services run --site=default',
            BackgroundRunStatus::cronLine(true, '/var/www/openemr/', 'default')
        );
    }

    public function testCronLineOn7xAnd80(): void
    {
        self::assertSame(
            '* * * * * php /var/www/openemr/library/ajax/execute_background_services.php clinic2',
            BackgroundRunStatus::cronLine(false, '/var/www/openemr', 'clinic2')
        );
    }

    /** In the official Docker image cron runs on the host, inside the container as apache. */
    public function testDockerCronLine(): void
    {
        self::assertSame(
            '* * * * * docker exec -u apache <container> php /var/www/openemr/bin/console background:services run --site=default',
            BackgroundRunStatus::dockerCronLine(true, '/var/www/openemr', 'default')
        );
        self::assertSame(
            '* * * * * docker exec -u apache <container> php /var/www/openemr/library/ajax/execute_background_services.php clinic2',
            BackgroundRunStatus::dockerCronLine(false, '/var/www/openemr', 'clinic2')
        );
    }
}
