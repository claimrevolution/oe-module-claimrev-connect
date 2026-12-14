<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\SettingsSchema;
use PHPUnit\Framework\TestCase;

final class SettingsSchemaTest extends TestCase
{
    private const USERS = ['1' => 'Mitchell, Sarah (admin)', '7' => 'Biller, Bo (biller1)'];
    private const USERNAMES = ['admin', 'biller1'];

    /** @param array<string, mixed> $post */
    private static function validate(string $section, array $post): array
    {
        return SettingsSchema::validate($section, $post, self::USERS, self::USERNAMES);
    }

    public function testEveryFieldIsAModuleGlobalAndAppearsOnce(): void
    {
        $globals = (new GlobalConfig([]))->getGlobalSettingSectionConfiguration();
        $seen = [];
        foreach (SettingsSchema::sections() as $section) {
            foreach ($section['fields'] as $key) {
                self::assertArrayHasKey($key, $globals, $key);
                self::assertNotContains($key, $seen, $key . ' is in two sections');
                $seen[] = $key;
            }
        }
        // Auto-post's section points to the Automation User in Claims rather than repeating it.
        self::assertContains(GlobalConfig::CONFIG_AUTOMATION_USER, $seen);
    }

    public function testConnectionAndAdvancedSettingsAreNotOnThePage(): void
    {
        $keys = SettingsSchema::keys();
        foreach ([
            GlobalConfig::CONFIG_OPTION_ENVIRONMENT, GlobalConfig::CONFIG_OPTION_CLIENTID, GlobalConfig::CONFIG_OPTION_CLIENTSECRET,
            GlobalConfig::CONFIG_X12_PARTNER_NAME, GlobalConfig::CONFIG_OPTION_DEV_API_URL, GlobalConfig::CONFIG_OPTION_PORTAL_URL,
        ] as $key) {
            self::assertNotContains($key, $keys, $key);
        }
    }

    public function testSwitchesStoreOneOrEmptyLikeTheGlobalsPage(): void
    {
        $result = self::validate(SettingsSchema::SECTION_NOTIFY, [
            GlobalConfig::CONFIG_ENABLE_NOTIFICATIONS => '1',
            GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT => ['admin'],
        ]);
        self::assertSame([], $result['errors']);
        self::assertSame('1', $result['values'][GlobalConfig::CONFIG_ENABLE_NOTIFICATIONS]);
        self::assertSame('', $result['values'][GlobalConfig::CONFIG_ENABLE_WATCHDOG]);
        self::assertSame('', $result['values'][GlobalConfig::CONFIG_ENABLE_MENU]);
    }

    public function testNumbersAreCheckedAgainstTheirLimits(): void
    {
        $result = self::validate(SettingsSchema::SECTION_CLAIMS, [
            GlobalConfig::CONFIG_AUTO_BILL_INTERVAL => '2',
            GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS => 'soon',
            GlobalConfig::CONFIG_AUTOMATION_USER => '1',
        ]);
        self::assertArrayHasKey(GlobalConfig::CONFIG_AUTO_BILL_INTERVAL, $result['errors']);
        self::assertArrayHasKey(GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS, $result['errors']);

        $ok = self::validate(SettingsSchema::SECTION_CLAIMS, [
            GlobalConfig::CONFIG_AUTO_BILL_INTERVAL => ' 15 ',
            GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS => '3',
            GlobalConfig::CONFIG_AUTOMATION_USER => '1',
        ]);
        self::assertSame([], $ok['errors']);
        self::assertSame('15', $ok['values'][GlobalConfig::CONFIG_AUTO_BILL_INTERVAL]);
    }

    public function testTheAutomationUserMustBeAnActiveUserOrNotSet(): void
    {
        $bad = self::validate(SettingsSchema::SECTION_CLAIMS, [GlobalConfig::CONFIG_AUTOMATION_USER => '99', GlobalConfig::CONFIG_AUTO_BILL_INTERVAL => '60', GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS => '3']);
        self::assertArrayHasKey(GlobalConfig::CONFIG_AUTOMATION_USER, $bad['errors']);
        $none = self::validate(SettingsSchema::SECTION_CLAIMS, [GlobalConfig::CONFIG_AUTOMATION_USER => '', GlobalConfig::CONFIG_AUTO_BILL_INTERVAL => '60', GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS => '3']);
        self::assertSame([], $none['errors']);
        self::assertSame('', $none['values'][GlobalConfig::CONFIG_AUTOMATION_USER]);
    }

    public function testWeekdaysAreStoredAsTodaysCommaList(): void
    {
        $result = self::validate(SettingsSchema::SECTION_ELIGIBILITY, self::eligibility([
            GlobalConfig::CONFIG_SWEEP_DAYS => ['5', '1', '3', '1', '9'],
        ]));
        self::assertSame([], $result['errors']);
        self::assertSame('1,3,5', $result['values'][GlobalConfig::CONFIG_SWEEP_DAYS]);
        self::assertSame([1, 3, 5], SettingsSchema::weekdays('1,3,5'));
        self::assertSame([0, 6], SettingsSchema::weekdays('6, 0'));
        self::assertSame([1, 2, 3, 4, 5], SettingsSchema::weekdays(''));
    }

    public function testSweepOnWithNoDaysIsAnError(): void
    {
        $result = self::validate(SettingsSchema::SECTION_ELIGIBILITY, self::eligibility([
            GlobalConfig::CONFIG_ENABLE_SWEEP => '1',
            GlobalConfig::CONFIG_SWEEP_DAYS => [],
        ]));
        self::assertArrayHasKey(GlobalConfig::CONFIG_SWEEP_DAYS, $result['errors']);
    }

    public function testCodeListsAreCheckedAndTidied(): void
    {
        $result = self::validate(SettingsSchema::SECTION_ELIGIBILITY, self::eligibility([
            GlobalConfig::CONFIG_SERVICE_TYPE_CODES => ' 30, 98 ,al',
            GlobalConfig::CONFIG_BENEFIT_CODE_FILTER => '1,6,A,B,C',
        ]));
        self::assertSame([], $result['errors']);
        self::assertSame('30,98,AL', $result['values'][GlobalConfig::CONFIG_SERVICE_TYPE_CODES]);

        $bad = self::validate(SettingsSchema::SECTION_ELIGIBILITY, self::eligibility([GlobalConfig::CONFIG_SERVICE_TYPE_CODES => '30;98']));
        self::assertArrayHasKey(GlobalConfig::CONFIG_SERVICE_TYPE_CODES, $bad['errors']);
    }

    public function testClassificationsKeepTheirOrderAndAnyExtraValue(): void
    {
        $result = self::validate(SettingsSchema::SECTION_ERAS, [
            GlobalConfig::CONFIG_AUTO_POST_CLASSIFICATIONS => ['Denied', 'Paid', 'SomethingNew'],
            GlobalConfig::CONFIG_AUTO_POST_INTERVAL => '60',
            GlobalConfig::CONFIG_AUTO_POST_MAX_PAGES => '5',
            GlobalConfig::CONFIG_AUTO_POST_LOOKBACK_DAYS => '30',
            GlobalConfig::CONFIG_AUTOMATION_USER => '1',
        ]);
        self::assertSame([], $result['errors']);
        self::assertSame('Paid,Denied,SomethingNew', $result['values'][GlobalConfig::CONFIG_AUTO_POST_CLASSIFICATIONS]);
        self::assertSame(['Paid', 'PartiallyPaid', 'Odd'], SettingsSchema::classifications('Paid, PartiallyPaid,,Odd'));
    }

    public function testRecipientsMustBeUsersAndAreStoredWithSemicolons(): void
    {
        $ok = self::validate(SettingsSchema::SECTION_NOTIFY, [GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT => ['biller1', 'admin']]);
        self::assertSame('biller1;admin', $ok['values'][GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT]);
        $bad = self::validate(SettingsSchema::SECTION_NOTIFY, [GlobalConfig::CONFIG_ENABLE_NOTIFICATIONS => '1', GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT => ['ghost']]);
        self::assertArrayHasKey(GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT, $bad['errors']);
        self::assertSame(['admin', 'biller1'], SettingsSchema::recipients(' admin ; biller1;'));
    }

    public function testAnUnknownSectionChangesNothing(): void
    {
        $result = self::validate('nope', [GlobalConfig::CONFIG_ENABLE_MENU => '1']);
        self::assertSame([], $result['values']);
    }

    public function testWarningsForSettingsThatContradictEachOther(): void
    {
        $warnings = SettingsSchema::warnings([
            GlobalConfig::CONFIG_ENABLE_AUTO_BILL => '1',
            GlobalConfig::CONFIG_AUTOMATION_USER => '',
            GlobalConfig::CONFIG_AUTO_SEND_CLAIM_FILES => '',
            GlobalConfig::CONFIG_ENABLE_AUTO_POST => '1',
            GlobalConfig::CONFIG_ENABLE_SWEEP => '1',
            GlobalConfig::CONFIG_ENABLE_AUTO_SEND_ELIGIBILITY => '',
            GlobalConfig::CONFIG_ENABLE_TEST_MODE => '1',
        ]);
        self::assertSame(
            [SettingsSchema::WARN_NO_USER_BILL, SettingsSchema::WARN_AUTO_SEND_OFF],
            array_keys($warnings[SettingsSchema::SECTION_CLAIMS])
        );
        self::assertSame([SettingsSchema::WARN_NO_USER_POST], array_keys($warnings[SettingsSchema::SECTION_ERAS]));
        self::assertSame([SettingsSchema::WARN_SWEEP_NOT_SENT], array_keys($warnings[SettingsSchema::SECTION_ELIGIBILITY]));
        self::assertSame([SettingsSchema::WARN_TEST_MODE], array_keys($warnings[SettingsSchema::SECTION_NOTIFY]));

        self::assertSame([], SettingsSchema::warnings([
            GlobalConfig::CONFIG_ENABLE_AUTO_BILL => '1',
            GlobalConfig::CONFIG_AUTOMATION_USER => '1',
            GlobalConfig::CONFIG_AUTO_SEND_CLAIM_FILES => '1',
        ]));
    }

    public function testNextSweepIsTheNextRunOnAChosenWeekday(): void
    {
        // 2026-12-15 is a Tuesday; 2026-12-19 a Saturday.
        self::assertSame('2026-12-15 16:33:00', SettingsSchema::nextSweep('2026-12-15 16:33:00', [1, 2, 3, 4, 5]));
        self::assertSame('2026-12-17 16:33:00', SettingsSchema::nextSweep('2026-12-15 16:33:00', [4]));
        self::assertSame('2026-12-21 16:33:00', SettingsSchema::nextSweep('2026-12-19 16:33:00', [1, 2, 3, 4, 5]));
        self::assertNull(SettingsSchema::nextSweep('2026-12-15 16:33:00', []));
        self::assertNull(SettingsSchema::nextSweep('not a date', [1]));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function eligibility(array $overrides): array
    {
        return $overrides + [
            GlobalConfig::CONFIG_ENABLE_RESULTS_ELIGIBILITY => '30',
            GlobalConfig::CONFIG_SWEEP_DAYS => ['1', '2', '3', '4', '5'],
            GlobalConfig::CONFIG_SWEEP_LOOKAHEAD => '7',
            GlobalConfig::CONFIG_SERVICE_TYPE_CODES => '',
            GlobalConfig::CONFIG_BENEFIT_CODE_FILTER => '',
        ];
    }
}
