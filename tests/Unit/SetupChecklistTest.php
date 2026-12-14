<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\NetworkCheck;
use OpenEMR\Modules\ClaimRevConnector\RunEndpoint;
use OpenEMR\Modules\ClaimRevConnector\SetupChecklist;
use PHPUnit\Framework\TestCase;

final class SetupChecklistTest extends TestCase
{
    private const LINKS = [
        'keys' => '#claimrev-keys',
        'partner' => '#claimrev-partner',
        'globals' => '/oe/interface/super/edit_globals.php',
        'insurance' => '/oe/controller.php?practice_settings&insurance_company&action=list',
        'x12Partners' => '/oe/controller.php?practice_settings&x12_partner&action=list',
        'tracker' => 'x12Tracker.php',
        'runUrl' => '#claimrev-run-url',
    ];

    /**
     * A healthy site: every check passes (payers is info by design).
     *
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private static function facts(array $over = []): array
    {
        return $over + [
            'environment' => 'P',
            'activeHasKey' => true,
            'keyEnvironments' => ['P'],
            'hasClientCredentials' => false,
            'connectionTest' => ['ok' => true, 'environment' => 'P', 'at' => '2026-12-09 10:00:00', 'message' => ''],
            'networkCheck' => self::networkRun([
                ['auth.claimrev.com', NetworkCheck::REACHABLE],
                ['api.claimrev.com', NetworkCheck::REACHABLE],
            ]),
            'partnerExists' => true,
            'partnerSftp' => ['host' => '', 'login' => ''],
            'repointBlocked' => '',
            'payers' => ['routed' => 3, 'total' => 5],
            'autoSend' => true,
            'autoBill' => false,
            'autoPost' => false,
            'services' => [
                'ClaimRev_Send' => true,
                'ClaimRev_Receive' => true,
                'ClaimRev_Elig_Send_Receive' => true,
                'ClaimRev_Auto_Bill' => false,
                'ClaimRev_Auto_Post' => false,
            ],
            'missingTables' => [],
            'missingColumns' => [],
            'staleColumns' => [],
            'automationUserId' => 0,
            'automationUser' => null,
            'uploadErrors' => [],
            'uploadsWaitingStuck' => 0,
            'sendLastRun' => ['at' => '2026-12-10 09:58:00', 'minutesAgo' => 2, 'never' => false],
            'cronLine' => '* * * * * php /var/www/openemr/bin/console background:services run --site=default',
            'runUrlEnabled' => false,
        ];
    }

    /** @param array<string, mixed> $facts */
    private static function without(array $facts, string ...$keys): array
    {
        foreach ($keys as $key) {
            unset($facts[$key]);
        }
        return $facts;
    }

    // --- evaluate / summary ----------------------------------------------

    public function testHealthySiteHasEveryCheckInOrderAndAllPassing(): void
    {
        $items = SetupChecklist::evaluate(self::facts(), self::LINKS);
        self::assertSame(
            ['signIn', 'network', 'environmentKey', 'partner', 'partnerSftp', 'payers', 'autoSend', 'services', 'backgroundRunning', 'database', 'automationUser', 'uploads'],
            array_column($items, 'key')
        );
        self::assertSame(['passing' => 10, 'total' => 10], SetupChecklist::summary($items));
    }

    public function testEveryItemHasTheContractShape(): void
    {
        foreach (SetupChecklist::evaluate([], self::LINKS) as $item) {
            self::assertSame(['key', 'status', 'title', 'detail', 'fix'], array_keys($item));
            self::assertSame(SetupChecklist::UNKNOWN, $item['status'], $item['key']);
            self::assertNotSame('', $item['title']);
        }
    }

    public function testSummaryCountsUnknownButNotInfo(): void
    {
        $items = [
            ['key' => 'a', 'status' => SetupChecklist::PASS, 'title' => 'A', 'detail' => '', 'fix' => null],
            ['key' => 'b', 'status' => SetupChecklist::UNKNOWN, 'title' => 'B', 'detail' => '', 'fix' => null],
            ['key' => 'c', 'status' => SetupChecklist::INFO, 'title' => 'C', 'detail' => '', 'fix' => null],
            ['key' => 'd', 'status' => SetupChecklist::FAIL, 'title' => 'D', 'detail' => '', 'fix' => null],
        ];
        self::assertSame(['passing' => 1, 'total' => 3], SetupChecklist::summary($items));
    }

    /** @return array{key: string, status: string, title: string, detail: string, fix: null} */
    private static function row(string $key, string $status): array
    {
        return ['key' => $key, 'status' => $status, 'title' => $key, 'detail' => '', 'fix' => null];
    }

    public function testSectionStatusIsTheWorstOfItsRows(): void
    {
        $items = [
            self::row('signIn', SetupChecklist::PASS),
            self::row('environmentKey', SetupChecklist::WARN),
            self::row('partner', SetupChecklist::PASS),
            self::row('partnerSftp', SetupChecklist::INFO),
            self::row('services', SetupChecklist::PASS),
            self::row('backgroundRunning', SetupChecklist::FAIL),
            self::row('database', SetupChecklist::UNKNOWN),
        ];
        $status = SetupChecklist::sectionStatus($items);
        self::assertSame(SetupChecklist::WARN, $status[SetupChecklist::SECTION_KEYS]);
        self::assertSame(SetupChecklist::PASS, $status[SetupChecklist::SECTION_PARTNER]);
        self::assertSame(SetupChecklist::FAIL, $status[SetupChecklist::SECTION_SERVICES]);
        self::assertArrayNotHasKey(SetupChecklist::SECTION_NPI, $status);
    }

    public function testSectionWithOnlyInfoOrUnknownRows(): void
    {
        $status = SetupChecklist::sectionStatus([
            self::row('partnerSftp', SetupChecklist::INFO),
            self::row('database', SetupChecklist::UNKNOWN),
        ]);
        self::assertArrayNotHasKey(SetupChecklist::SECTION_PARTNER, $status);
        self::assertSame(SetupChecklist::UNKNOWN, $status[SetupChecklist::SECTION_SERVICES]);
    }

    public function testTheSectionAButtonBelongsToOpensAfterIt(): void
    {
        self::assertSame(SetupChecklist::SECTION_KEYS, SetupChecklist::sectionForPost(['csrf_token_form' => 'x', 'saveZitadelKey' => '']));
        self::assertSame(SetupChecklist::SECTION_SERVICES, SetupChecklist::sectionForPost(['runUrlRegenerate' => '']));
        self::assertSame(SetupChecklist::SECTION_SERVICES, SetupChecklist::sectionForPost(['runMigrations' => '']));
        self::assertSame(SetupChecklist::SECTION_PARTNER, SetupChecklist::sectionForPost(['createPartner' => '1']));
        self::assertSame(SetupChecklist::SECTION_NPI, SetupChecklist::sectionForPost(['deleteNpiOverride' => '']));
        self::assertNull(SetupChecklist::sectionForPost(['testConnection' => '']));
        self::assertNull(SetupChecklist::sectionForPost([]));
    }

    public function testEveryLinkedSectionExists(): void
    {
        foreach (SetupChecklist::links('') as $href) {
            if (str_starts_with($href, '#')) {
                self::assertContains(substr($href, 1), SetupChecklist::ANCHORS, $href);
            }
        }
    }

    public function testLinksAreWebrootAware(): void
    {
        $links = SetupChecklist::links('/openemr');
        self::assertSame('/openemr/interface/super/edit_globals.php', $links['globals']);
        self::assertSame('/openemr/controller.php?practice_settings&insurance_company&action=list', $links['insurance']);
        self::assertSame('/openemr/controller.php?practice_settings&x12_partner&action=list', $links['x12Partners']);
        self::assertSame('x12Tracker.php', $links['tracker']);
        self::assertSame('#claimrev-run-url', $links['runUrl']);
        self::assertSame('/interface/super/edit_globals.php', SetupChecklist::links('')['globals']);
    }

    // --- Sign-in ---------------------------------------------------------

    public function testSignInPassesWithLastCheckedTime(): void
    {
        $item = SetupChecklist::signIn(self::facts(), self::LINKS);
        self::assertSame(SetupChecklist::PASS, $item['status']);
        self::assertStringContainsString('Production (P)', $item['detail']);
        self::assertStringContainsString('Last checked 2026-12-09 10:00:00', $item['detail']);
        self::assertNull($item['fix']);
    }

    public function testSignInFailureLinksToKeysCard(): void
    {
        $item = SetupChecklist::signIn(self::facts(['connectionTest' => [
            'ok' => false, 'environment' => 'P', 'at' => '2026-12-09 10:00:00', 'message' => 'invalid_client',
        ]]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString('invalid_client', $item['detail']);
        self::assertStringContainsString('Last checked 2026-12-09 10:00:00', $item['detail']);
        self::assertSame('#claimrev-keys', $item['fix']['href'] ?? null);
    }

    public function testSignInNeverTestedOffersTestConnection(): void
    {
        $item = SetupChecklist::signIn(self::facts(['connectionTest' => null]), self::LINKS);
        self::assertSame(SetupChecklist::UNKNOWN, $item['status']);
        self::assertStringContainsString('Not tested yet', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_TEST_CONNECTION, $item['fix']['action'] ?? null);
    }

    public function testSignInTestedOnAnotherEnvironmentIsStale(): void
    {
        $item = SetupChecklist::signIn(self::facts(['connectionTest' => [
            'ok' => true, 'environment' => 'S', 'at' => '2026-12-09 10:00:00', 'message' => '',
        ]]), self::LINKS);
        self::assertSame(SetupChecklist::UNKNOWN, $item['status']);
        self::assertStringContainsString('Staging (S)', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_TEST_CONNECTION, $item['fix']['action'] ?? null);
    }

    public function testSignInUnknownWhenFactMissing(): void
    {
        $item = SetupChecklist::signIn(self::without(self::facts(), 'connectionTest'), self::LINKS);
        self::assertSame(SetupChecklist::UNKNOWN, $item['status']);
        self::assertStringContainsString("Couldn't check", $item['detail']);
    }

    public function testSignInFailureShowsWhatTheNetworkCheckFound(): void
    {
        $item = SetupChecklist::signIn(self::facts(['connectionTest' => [
            'ok' => false, 'environment' => 'P', 'at' => '2026-12-09 10:00:00', 'message' => 'Sign-in was refused: cURL error 28',
            'network' => "Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall.",
        ]]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString(
            "cURL error 28. Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall. Last checked",
            $item['detail']
        );
    }

    // --- Network -----------------------------------------------------------

    /**
     * A stored network check.
     *
     * @param list<array{0: string, 1: string, 2?: list<string>, 3?: int|null, 4?: string}> $hosts host, status, environments, errno, error
     * @param list<array{name: string, value: string}> $proxy
     * @return array<string, mixed>
     */
    private static function networkRun(array $hosts, string $scope = 'P', array $proxy = []): array
    {
        $results = [];
        foreach ($hosts as $h) {
            $results[] = [
                'host' => $h[0], 'port' => 443, 'purpose' => 'api', 'environments' => $h[2] ?? ['P'], 'url' => 'https://' . $h[0] . '/',
                'status' => $h[1], 'ips' => ['10.0.0.1'], 'httpStatus' => $h[1] === NetworkCheck::REACHABLE ? 200 : null,
                'errno' => $h[3] ?? null, 'error' => $h[4] ?? '',
            ];
        }
        return ['scope' => $scope, 'at' => '2026-12-09 11:00:00', 'results' => $results, 'proxy' => $proxy];
    }

    public function testNetworkPassesWhenEveryHostIsReachable(): void
    {
        $item = SetupChecklist::network(self::facts(), self::LINKS);
        self::assertSame(SetupChecklist::PASS, $item['status']);
        self::assertSame('Network', $item['title']);
        self::assertStringContainsString('auth.claimrev.com, api.claimrev.com', $item['detail']);
        self::assertStringContainsString('Last checked 2026-12-09 11:00:00', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_CHECK_NETWORK, $item['fix']['action'] ?? null, 'it can always be re-run');
    }

    public function testNetworkFailsNamingTheBlockedHostAndTheFix(): void
    {
        $item = SetupChecklist::network(self::facts(['networkCheck' => self::networkRun([
            ['auth.claimrev.com', NetworkCheck::BLOCKED, ['P'], 28, 'Connection timed out after 5001 milliseconds'],
            ['api.claimrev.com', NetworkCheck::REACHABLE],
        ])]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString("Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall.", $item['detail']);
        self::assertStringContainsString('Allow outbound HTTPS (443) from this server to auth.claimrev.com.', $item['detail']);
        self::assertStringContainsString('Reachable: api.claimrev.com.', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_CHECK_NETWORK, $item['fix']['action'] ?? null);
    }

    public function testNetworkShowsTheProxyItWentThrough(): void
    {
        $item = SetupChecklist::network(self::facts(['networkCheck' => self::networkRun(
            [['auth.claimrev.com', NetworkCheck::REACHABLE]],
            'P',
            [['name' => 'HTTPS_PROXY', 'value' => 'http://***@proxy:3128']]
        )]), self::LINKS);
        self::assertStringContainsString('Proxy: HTTPS_PROXY=http://***@proxy:3128.', $item['detail']);
    }

    public function testNetworkNeverCheckedOffersTheButton(): void
    {
        $item = SetupChecklist::network(self::facts(['networkCheck' => null]), self::LINKS);
        self::assertSame(SetupChecklist::UNKNOWN, $item['status']);
        self::assertStringContainsString('Not checked yet', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_CHECK_NETWORK, $item['fix']['action'] ?? null);
    }

    public function testNetworkCheckedForAnotherEnvironmentIsStale(): void
    {
        $item = SetupChecklist::network(self::facts(['networkCheck' => self::networkRun(
            [['testapi.claimrev.com', NetworkCheck::BLOCKED, ['S'], 7, 'Connection refused']],
            'S'
        )]), self::LINKS);
        self::assertSame(SetupChecklist::UNKNOWN, $item['status']);
        self::assertStringContainsString('was for Staging (S), not the active environment, Production (P)', $item['detail']);
    }

    public function testNetworkAllEnvironmentsRunJudgesOnlyTheActiveEnvironmentsHosts(): void
    {
        $item = SetupChecklist::network(self::facts(['networkCheck' => self::networkRun([
            ['auth.claimrev.com', NetworkCheck::REACHABLE, ['P']],
            ['testapi.claimrev.com', NetworkCheck::BLOCKED, ['S'], 7, 'Connection refused'],
        ], NetworkCheck::SCOPE_ALL)]), self::LINKS);
        self::assertSame(SetupChecklist::PASS, $item['status']);
        self::assertStringNotContainsString('testapi', $item['detail']);
    }

    public function testNetworkUnknownWhenFactMissing(): void
    {
        $item = SetupChecklist::network(self::without(self::facts(), 'networkCheck'), self::LINKS);
        self::assertSame(SetupChecklist::UNKNOWN, $item['status']);
        self::assertStringContainsString("Couldn't check", $item['detail']);
    }

    // --- Environment has a key -------------------------------------------

    public function testKeyForActiveEnvironmentPasses(): void
    {
        $item = SetupChecklist::environmentKey(self::facts(), self::LINKS);
        self::assertSame(SetupChecklist::PASS, $item['status']);
        self::assertStringContainsString('Production (P) has a ZITADEL key', $item['detail']);
    }

    public function testClientCredentialsWithoutAnyKeyPass(): void
    {
        $item = SetupChecklist::environmentKey(
            self::facts(['activeHasKey' => false, 'keyEnvironments' => [], 'hasClientCredentials' => true]),
            self::LINKS
        );
        self::assertSame(SetupChecklist::PASS, $item['status']);
        self::assertStringContainsString('Client ID and Client Secret', $item['detail']);
    }

    public function testClientCredentialsWithAKeyElsewhereWarnsAndNamesIt(): void
    {
        $item = SetupChecklist::environmentKey(
            self::facts(['activeHasKey' => false, 'keyEnvironments' => ['S'], 'hasClientCredentials' => true]),
            self::LINKS
        );
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('Staging (S)', $item['detail']);
        self::assertSame('#claimrev-keys', $item['fix']['href'] ?? null);
    }

    public function testNoKeyAndNoCredentialsFailsAndMentionsOtherKeys(): void
    {
        $item = SetupChecklist::environmentKey(
            self::facts(['activeHasKey' => false, 'keyEnvironments' => ['S', 'D'], 'hasClientCredentials' => false]),
            self::LINKS
        );
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString('cannot sign in', $item['detail']);
        self::assertStringContainsString('Staging (S), Custom (D),', $item['detail']);
        self::assertSame('#claimrev-keys', $item['fix']['href'] ?? null);
    }

    public function testNoKeyAnywhereFailsWithoutMentioningOthers(): void
    {
        $item = SetupChecklist::environmentKey(
            self::facts(['activeHasKey' => false, 'keyEnvironments' => [], 'hasClientCredentials' => false]),
            self::LINKS
        );
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringNotContainsString('stored for', $item['detail']);
    }

    public function testEnvironmentKeyUnknownWhenFactMissing(): void
    {
        $item = SetupChecklist::environmentKey(self::without(self::facts(), 'activeHasKey'), self::LINKS);
        self::assertSame(SetupChecklist::UNKNOWN, $item['status']);
    }

    // --- X12 partner -----------------------------------------------------

    public function testPartnerExistsPasses(): void
    {
        self::assertSame(SetupChecklist::PASS, SetupChecklist::partner(self::facts(), self::LINKS)['status']);
    }

    public function testMissingPartnerFailsWithCreateForm(): void
    {
        $item = SetupChecklist::partner(self::facts(['partnerExists' => false]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertSame('#claimrev-partner', $item['fix']['href'] ?? null);
    }

    public function testPartnerUnknownWhenFactMissing(): void
    {
        self::assertSame(
            SetupChecklist::UNKNOWN,
            SetupChecklist::partner(self::without(self::facts(), 'partnerExists'), self::LINKS)['status']
        );
    }

    // --- Partner SFTP credentials ----------------------------------------

    public function testPartnerWithoutSftpCredentialsPasses(): void
    {
        self::assertSame(SetupChecklist::PASS, SetupChecklist::partnerSftp(self::facts(), self::LINKS)['status']);
    }

    public function testPartnerSftpHostWarns(): void
    {
        $item = SetupChecklist::partnerSftp(self::facts(['partnerSftp' => ['host' => 'sftp.example.com', 'login' => '']]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('twice', $item['detail']);
        self::assertSame(self::LINKS['x12Partners'], $item['fix']['href'] ?? null);
    }

    public function testPartnerSftpLoginAloneWarns(): void
    {
        $item = SetupChecklist::partnerSftp(self::facts(['partnerSftp' => ['host' => '', 'login' => 'claimrev']]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
    }

    public function testRepointBlockedWithCredentialsStillSetFailsAndPointsAtThePartner(): void
    {
        $item = SetupChecklist::partnerSftp(self::facts([
            'partnerSftp' => ['host' => 'sftp.example.com', 'login' => 'x'],
            'repointBlocked' => 'The ClaimRev X12 partner has an SFTP host or login.',
        ]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString('The ClaimRev X12 partner has an SFTP host or login.', $item['detail']);
        self::assertStringContainsString('Run Upgrade', $item['detail']);
        self::assertSame(self::LINKS['x12Partners'], $item['fix']['href'] ?? null);
    }

    public function testRepointBlockedAfterFieldsClearedOffersRunUpgrade(): void
    {
        $item = SetupChecklist::partnerSftp(self::facts(['repointBlocked' => 'blocked reason']), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertSame(SetupChecklist::ACTION_RUN_UPGRADE, $item['fix']['action'] ?? null);
    }

    public function testRepointNeverRecordedIsNotBlocked(): void
    {
        self::assertSame(
            SetupChecklist::PASS,
            SetupChecklist::partnerSftp(self::facts(['repointBlocked' => null]), self::LINKS)['status']
        );
    }

    public function testPartnerSftpIsInfoWhenThereIsNoPartner(): void
    {
        $item = SetupChecklist::partnerSftp(self::facts(['partnerSftp' => null]), self::LINKS);
        self::assertSame(SetupChecklist::INFO, $item['status']);
    }

    public function testPartnerSftpUnknownWhenAFactIsMissing(): void
    {
        self::assertSame(
            SetupChecklist::UNKNOWN,
            SetupChecklist::partnerSftp(self::without(self::facts(), 'repointBlocked'), self::LINKS)['status']
        );
        self::assertSame(
            SetupChecklist::UNKNOWN,
            SetupChecklist::partnerSftp(self::without(self::facts(), 'partnerSftp'), self::LINKS)['status']
        );
    }

    // --- Payers routed ---------------------------------------------------

    public function testSomePayersRoutedIsInfoWithCounts(): void
    {
        $item = SetupChecklist::payers(self::facts(), self::LINKS);
        self::assertSame(SetupChecklist::INFO, $item['status']);
        self::assertStringContainsString('3 of 5', $item['detail']);
        self::assertSame(self::LINKS['insurance'], $item['fix']['href'] ?? null);
    }

    public function testNoPayersRoutedWarns(): void
    {
        $item = SetupChecklist::payers(self::facts(['payers' => ['routed' => 0, 'total' => 5]]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertSame(self::LINKS['insurance'], $item['fix']['href'] ?? null);
    }

    public function testNoActivePayersAtAllWarns(): void
    {
        $item = SetupChecklist::payers(self::facts(['payers' => ['routed' => 0, 'total' => 0]]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('No active insurance companies', $item['detail']);
    }

    public function testPayersUnknownWhenFactMissing(): void
    {
        self::assertSame(SetupChecklist::UNKNOWN, SetupChecklist::payers(self::without(self::facts(), 'payers'), self::LINKS)['status']);
    }

    // --- Auto Send Claim Files -------------------------------------------

    public function testAutoSendOnPasses(): void
    {
        self::assertSame(SetupChecklist::PASS, SetupChecklist::autoSend(self::facts(), self::LINKS)['status']);
    }

    public function testAutoSendOffWarnsWithGlobalsLink(): void
    {
        $item = SetupChecklist::autoSend(self::facts(['autoSend' => false]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertSame(self::LINKS['globals'], $item['fix']['href'] ?? null);
    }

    public function testAutoSendUnknownWhenFactMissing(): void
    {
        self::assertSame(SetupChecklist::UNKNOWN, SetupChecklist::autoSend(self::without(self::facts(), 'autoSend'), self::LINKS)['status']);
    }

    // --- Background services ---------------------------------------------

    public function testRequiredServicesActivePass(): void
    {
        self::assertSame(SetupChecklist::PASS, SetupChecklist::services(self::facts(), self::LINKS)['status']);
    }

    public function testMissingServiceWarnsWithSetDefaults(): void
    {
        $facts = self::facts();
        unset($facts['services']['ClaimRev_Receive']);
        $item = SetupChecklist::services($facts, self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('ClaimRev_Receive', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_SET_DEFAULTS, $item['fix']['action'] ?? null);
    }

    public function testInactiveServiceWarnsWithTurnOn(): void
    {
        $facts = self::facts();
        $facts['services']['ClaimRev_Send'] = false;
        $item = SetupChecklist::services($facts, self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('ClaimRev_Send', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_ACTIVATE_SERVICES, $item['fix']['action'] ?? null);
    }

    public function testAutoBillAndAutoPostServicesRequiredOnlyWhenEnabled(): void
    {
        $item = SetupChecklist::services(self::facts(['autoBill' => true]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('ClaimRev_Auto_Bill', $item['detail']);
        self::assertStringNotContainsString('ClaimRev_Auto_Post', $item['detail']);

        $item = SetupChecklist::services(self::facts(['autoPost' => true]), self::LINKS);
        self::assertStringContainsString('ClaimRev_Auto_Post', $item['detail']);
    }

    public function testRequiredServicesList(): void
    {
        self::assertSame(
            ['ClaimRev_Send', 'ClaimRev_Receive', 'ClaimRev_Elig_Send_Receive', 'ClaimRev_Auto_Bill', 'ClaimRev_Auto_Post'],
            SetupChecklist::requiredServices(true, true)
        );
        self::assertSame(
            ['ClaimRev_Send', 'ClaimRev_Receive', 'ClaimRev_Elig_Send_Receive'],
            SetupChecklist::requiredServices(false, false)
        );
    }

    public function testServicesUnknownWhenFactMissing(): void
    {
        self::assertSame(SetupChecklist::UNKNOWN, SetupChecklist::services(self::without(self::facts(), 'services'), self::LINKS)['status']);
    }

    // --- Database up to date ---------------------------------------------

    // --- Background services are running -------------------------------

    public function testSendRanWithin10MinutesPasses(): void
    {
        $item = SetupChecklist::backgroundRunning(self::facts(['sendLastRun' => ['at' => '2026-12-10 09:50:00', 'minutesAgo' => 10, 'never' => false]]), self::LINKS);
        self::assertSame(SetupChecklist::PASS, $item['status']);
        self::assertSame('Background services are running', $item['title']);
        self::assertStringContainsString('2026-12-10 09:50:00', $item['detail']);
        self::assertNull($item['fix']);
    }

    public function testSendNotRunFor11MinutesWarnsWithTheCronLineAndTheRunUrl(): void
    {
        $item = SetupChecklist::backgroundRunning(self::facts(['sendLastRun' => ['at' => '2026-12-10 09:49:00', 'minutesAgo' => 11, 'never' => false]]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('2026-12-10 09:49:00', $item['detail']);
        self::assertStringContainsString('* * * * * php /var/www/openemr/bin/console background:services run --site=default', $item['detail']);
        self::assertStringContainsString('run URL', $item['detail']);
        self::assertSame(['label' => 'Set up the run URL', 'href' => '#claimrev-run-url'], $item['fix']);
    }

    public function testSendNeverRanWarns(): void
    {
        $item = SetupChecklist::backgroundRunning(self::facts(['sendLastRun' => ['at' => '2017-05-09 17:38:10', 'minutesAgo' => 5000000, 'never' => true]]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('never run', $item['detail']);
    }

    public function testStalledWithTheRunUrlOnSaysNothingIsCallingIt(): void
    {
        $item = SetupChecklist::backgroundRunning(self::facts([
            'sendLastRun' => ['at' => '2026-12-10 09:00:00', 'minutesAgo' => 60, 'never' => false],
            'runUrlEnabled' => true,
        ]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('run URL is on', $item['detail']);
        self::assertSame('Check the run URL', $item['fix']['label'] ?? null);
    }

    public function testRunUrlCallThatRanWithErrorsWarnsEvenWhenSendIsCurrent(): void
    {
        foreach ([RunEndpoint::RESULT_RAN_WITH_ERRORS => 'ran with errors', RunEndpoint::RESULT_ERROR => 'failed'] as $result => $words) {
            $item = SetupChecklist::backgroundRunning(self::facts([
                'runUrlEnabled' => true,
                'runUrlLastCall' => ['at' => 1765400000, 'address' => '198.51.100.7', 'result' => $result],
            ]), self::LINKS);
            self::assertSame(SetupChecklist::WARN, $item['status'], $result);
            self::assertStringContainsString($words, $item['detail']);
            self::assertSame('Check the run URL', $item['fix']['label'] ?? null);
        }
    }

    public function testRunUrlCallThatRanCleanlyPasses(): void
    {
        $item = SetupChecklist::backgroundRunning(self::facts([
            'runUrlEnabled' => true,
            'runUrlLastCall' => ['at' => 1765400000, 'address' => '198.51.100.7', 'result' => RunEndpoint::RESULT_RAN],
        ]), self::LINKS);
        self::assertSame(SetupChecklist::PASS, $item['status']);
    }

    public function testMissingSendServiceWarnsWithSetDefaults(): void
    {
        $item = SetupChecklist::backgroundRunning(self::facts(['sendLastRun' => null]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertSame(SetupChecklist::ACTION_SET_DEFAULTS, $item['fix']['action'] ?? null);
    }

    public function testBackgroundRunningUnknownWhenFactMissing(): void
    {
        self::assertSame(SetupChecklist::UNKNOWN, SetupChecklist::backgroundRunning(self::without(self::facts(), 'sendLastRun'), self::LINKS)['status']);
    }

    public function testBackgroundRunningWithoutTheCronLineStillWarns(): void
    {
        $item = SetupChecklist::backgroundRunning(self::without(self::facts(['sendLastRun' => ['at' => '2026-12-10 09:00:00', 'minutesAgo' => 60, 'never' => false]]), 'cronLine', 'runUrlEnabled'), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('cron', $item['detail']);
    }

    public function testDatabaseUpToDatePasses(): void
    {
        self::assertSame(SetupChecklist::PASS, SetupChecklist::database(self::facts(), self::LINKS)['status']);
    }

    public function testMissingTableFailsWithRunUpgrade(): void
    {
        $item = SetupChecklist::database(self::facts(['missingTables' => ['mod_claimrev_uploads']]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString('mod_claimrev_uploads', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_RUN_UPGRADE, $item['fix']['action'] ?? null);
    }

    public function testMissingColumnFailsWithRunUpgrade(): void
    {
        $item = SetupChecklist::database(self::facts(['missingColumns' => ['attempt_sha256']]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString('attempt_sha256', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_RUN_UPGRADE, $item['fix']['action'] ?? null);
    }

    public function testAColumnStillOfItsOldTypeFailsWithRunUpgrade(): void
    {
        $item = SetupChecklist::database(self::facts(['staleColumns' => ['mod_claimrev_automation_state.value (varchar(255), needs TEXT)']]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString('mod_claimrev_automation_state.value (varchar(255), needs TEXT)', $item['detail']);
        self::assertStringContainsString('Click Run Upgrade', $item['detail']);
        self::assertSame(SetupChecklist::ACTION_RUN_UPGRADE, $item['fix']['action'] ?? null);
    }

    public function testDatabaseUnknownWhenFactMissing(): void
    {
        self::assertSame(SetupChecklist::UNKNOWN, SetupChecklist::database(self::without(self::facts(), 'missingColumns'), self::LINKS)['status']);
        self::assertSame(SetupChecklist::UNKNOWN, SetupChecklist::database(self::without(self::facts(), 'staleColumns'), self::LINKS)['status']);
    }

    // --- Automation User -------------------------------------------------

    public function testAutomationUserNotNeededWhenAutomationIsOff(): void
    {
        $item = SetupChecklist::automationUser(self::facts(), self::LINKS);
        self::assertSame(SetupChecklist::INFO, $item['status']);
    }

    public function testAutomationUserResolvedPasses(): void
    {
        $item = SetupChecklist::automationUser(
            self::facts(['autoBill' => true, 'automationUserId' => 7, 'automationUser' => 'claimrev-auto']),
            self::LINKS
        );
        self::assertSame(SetupChecklist::PASS, $item['status']);
        self::assertStringContainsString('claimrev-auto', $item['detail']);
    }

    public function testAutomationUserNotSetFails(): void
    {
        $item = SetupChecklist::automationUser(self::facts(['autoPost' => true]), self::LINKS);
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString('not set', $item['detail']);
        self::assertSame(self::LINKS['globals'], $item['fix']['href'] ?? null);
    }

    public function testInactiveAutomationUserFails(): void
    {
        $item = SetupChecklist::automationUser(
            self::facts(['autoBill' => true, 'automationUserId' => 7, 'automationUser' => null]),
            self::LINKS
        );
        self::assertSame(SetupChecklist::FAIL, $item['status']);
        self::assertStringContainsString('not an active user', $item['detail']);
    }

    public function testAutomationUserUnknownWhenFactMissing(): void
    {
        $item = SetupChecklist::automationUser(
            self::without(self::facts(['autoBill' => true]), 'automationUser'),
            self::LINKS
        );
        self::assertSame(SetupChecklist::UNKNOWN, $item['status']);
        self::assertSame(
            SetupChecklist::UNKNOWN,
            SetupChecklist::automationUser(self::without(self::facts(), 'autoBill'), self::LINKS)['status']
        );
    }

    // --- Uploads ---------------------------------------------------------

    public function testNoUploadProblemsPasses(): void
    {
        self::assertSame(SetupChecklist::PASS, SetupChecklist::uploads(self::facts(), self::LINKS)['status']);
    }

    public function testUploadErrorsWarnWithTrackerLink(): void
    {
        $item = SetupChecklist::uploads(
            self::facts(['uploadErrors' => ['upload-error' => 2, 'changed-after-upload' => 1]]),
            self::LINKS
        );
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('3 uploads', $item['detail']);
        self::assertStringContainsString('2 upload-error', $item['detail']);
        self::assertStringContainsString('1 changed-after-upload', $item['detail']);
        self::assertSame('x12Tracker.php', $item['fix']['href'] ?? null);
    }

    public function testStuckWaitingWarns(): void
    {
        $item = SetupChecklist::uploads(self::facts(['uploadsWaitingStuck' => 1]), self::LINKS);
        self::assertSame(SetupChecklist::WARN, $item['status']);
        self::assertStringContainsString('1 upload has been waiting for more than 30 minutes', $item['detail']);
    }

    public function testUploadsUnknownWhenFactMissing(): void
    {
        self::assertSame(SetupChecklist::UNKNOWN, SetupChecklist::uploads(self::without(self::facts(), 'uploadErrors'), self::LINKS)['status']);
    }

    // --- table.sql parsing -----------------------------------------------

    public function testModuleTablesParsedFromTableSql(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS `mod_a`(\n `id` int);\n-- CREATE TABLE `commented_out` (\n"
            . "#IfNotTable mod_b\nCREATE TABLE `mod_b` (\n `id` int);\n#EndIf\ncreate table mod_c (id int);\n"
            . "CREATE TABLE `mod_b` (`id` int);\n";
        self::assertSame(['mod_a', 'mod_b', 'mod_c'], SetupChecklist::tablesFromSql($sql));
    }

    public function testRealTableSqlListsTheUploadsAndKeysTables(): void
    {
        $tables = SetupChecklist::tablesFromSql((string) file_get_contents(dirname(__DIR__, 2) . '/table.sql'));
        self::assertContains('mod_claimrev_uploads', $tables);
        self::assertContains('mod_claimrev_auth_keys', $tables);
        self::assertContains('mod_claimrev_automation_state', $tables);
        self::assertContains('mod_claimrev_eligibility', $tables);
    }
}
