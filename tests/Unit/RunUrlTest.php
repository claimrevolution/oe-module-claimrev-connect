<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\RunUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunUrlTest extends TestCase
{
    public function testBuildsTheUrlWithWebroot(): void
    {
        self::assertSame(
            'https://emr.example.com/openemr/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php',
            RunUrl::build('https://emr.example.com', '/openemr', 'oe-module-claimrev-connect', 'default')
        );
    }

    public function testRootInstallAndTrailingSlash(): void
    {
        self::assertSame(
            'https://emr.example.com/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php',
            RunUrl::build('https://emr.example.com/', '', 'oe-module-claimrev-connect', 'default')
        );
    }

    public function testMultiSiteAddsTheSite(): void
    {
        self::assertSame(
            'https://emr.example.com/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php?site=clinic2',
            RunUrl::build('https://emr.example.com', '', 'oe-module-claimrev-connect', 'clinic2')
        );
    }

    public function testTheUrlIsAlwaysHttps(): void
    {
        self::assertSame(
            'https://emr.example.com:8443/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php',
            RunUrl::build('http://emr.example.com:8443', '', 'oe-module-claimrev-connect', 'default')
        );
        self::assertSame(
            'https://emr.example.com/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php',
            RunUrl::build('emr.example.com', '', 'oe-module-claimrev-connect', 'default')
        );
    }

    public function testValidPublicHttpsUrlHasNoProblems(): void
    {
        self::assertSame([], RunUrl::problems('https://emr.example.com/openemr/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php'));
        self::assertSame([], RunUrl::problems('https://oe8.claimrev.com:8443/x/run.php?site=default'));
        // Only whole labels count: these merely contain the words.
        self::assertSame([], RunUrl::problems('https://emr.corporation.com/run.php'));
        self::assertSame([], RunUrl::problems('https://lan.example.com/run.php'));
        self::assertSame([], RunUrl::problems('https://myhome.arpa-clinic.com/run.php'));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function badUrls(): iterable
    {
        yield 'http' => ['http://emr.example.com/run.php', RunUrl::PROBLEM_NOT_HTTPS];
        yield 'no scheme' => ['emr.example.com/run.php', RunUrl::PROBLEM_NOT_HTTPS];
        yield 'credentials' => ['https://user:pass@emr.example.com/run.php', RunUrl::PROBLEM_CREDENTIALS];
        yield 'user only' => ['https://user@emr.example.com/run.php', RunUrl::PROBLEM_CREDENTIALS];
        yield 'ipv4' => ['https://203.0.113.10/run.php', RunUrl::PROBLEM_IP_ADDRESS];
        yield 'ipv4 with port' => ['https://203.0.113.10:8443/run.php', RunUrl::PROBLEM_IP_ADDRESS];
        yield 'ipv6' => ['https://[2001:db8::1]/run.php', RunUrl::PROBLEM_IP_ADDRESS];
        yield 'ipv6 loopback' => ['https://[::1]:9300/run.php', RunUrl::PROBLEM_IP_ADDRESS];
        yield 'single label' => ['https://localhost/run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield 'single label with trailing dot' => ['https://openemr./run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield '.local' => ['https://emr.clinic.local/run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield '.LOCAL' => ['https://EMR.LOCAL/run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield '.internal' => ['https://openemr.internal/run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield '.localhost' => ['https://emr.localhost/run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield '.lan' => ['https://emr.lan/run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield '.home.arpa' => ['https://emr.home.arpa/run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield '.corp' => ['https://emr.clinic.corp/run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield '.CORP trailing dot' => ['https://EMR.CORP./run.php', RunUrl::PROBLEM_INTERNAL_NAME];
        yield 'no host' => ['https:///run.php', RunUrl::PROBLEM_NO_HOST];
    }

    #[DataProvider('badUrls')]
    public function testRejectsWhatClaimRevRejects(string $url, string $problem): void
    {
        self::assertContains($problem, RunUrl::problems($url));
    }

    public function testReportsEveryProblem(): void
    {
        $problems = RunUrl::problems('http://u:p@localhost/run.php');
        self::assertContains(RunUrl::PROBLEM_NOT_HTTPS, $problems);
        self::assertContains(RunUrl::PROBLEM_CREDENTIALS, $problems);
        self::assertContains(RunUrl::PROBLEM_INTERNAL_NAME, $problems);
    }

    public function testEveryProblemHasAReason(): void
    {
        foreach ([RunUrl::PROBLEM_NOT_HTTPS, RunUrl::PROBLEM_CREDENTIALS, RunUrl::PROBLEM_IP_ADDRESS, RunUrl::PROBLEM_INTERNAL_NAME, RunUrl::PROBLEM_NO_HOST] as $problem) {
            self::assertNotSame('', RunUrl::reason($problem));
        }
    }

    public function testForThisSiteUsesCoresSiteAddressWebrootAndSite(): void
    {
        \ClaimRevStubState::reset();
        \ClaimRevStubState::$globals = [
            'site_addr_oath' => 'https://emr.example.com',
            'OE_SITE_DIR' => '/var/www/openemr/sites/clinic2',
        ];
        self::assertSame(
            'https://emr.example.com/interface/modules/custom_modules/' . basename(dirname(__DIR__, 2)) . '/public/run.php?site=clinic2',
            RunUrl::forThisSite()
        );
    }

    public function testSiteLabel(): void
    {
        self::assertSame('Main Clinic', RunUrl::siteLabel(' Main Clinic ', 'default'));
        self::assertSame('Main Clinic (clinic2)', RunUrl::siteLabel('Main Clinic', 'clinic2'));
        self::assertSame('OpenEMR', RunUrl::siteLabel('', 'default'));
    }

    /** ClaimRev refuses a site label over 200 characters, so it is cut, keeping the site id. */
    public function testSiteLabelFitsClaimRevsLimit(): void
    {
        $long = str_repeat('é', 250);
        $label = RunUrl::siteLabel($long, 'clinic2');
        self::assertSame(RunUrl::SITE_LABEL_MAX, mb_strlen($label));
        self::assertStringEndsWith(' (clinic2)', $label);
        self::assertSame(RunUrl::SITE_LABEL_MAX, mb_strlen(RunUrl::siteLabel($long, 'default')));
    }

    public function testIsHttps(): void
    {
        self::assertTrue(RunUrl::isHttps('https://a.example.com/x'));
        self::assertTrue(RunUrl::isHttps('HTTPS://a.example.com/x'));
        self::assertFalse(RunUrl::isHttps('http://a.example.com/x'));
    }
}
