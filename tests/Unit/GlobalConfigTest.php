<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use PHPUnit\Framework\TestCase;

final class GlobalConfigTest extends TestCase
{
    private const AUTOMATION_KEYS = [
        GlobalConfig::CONFIG_AUTOMATION_USER,
        GlobalConfig::CONFIG_ENABLE_AUTO_BILL,
        GlobalConfig::CONFIG_AUTO_BILL_INTERVAL,
        GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS,
        GlobalConfig::CONFIG_ENABLE_AUTO_POST,
        GlobalConfig::CONFIG_AUTO_POST_INTERVAL,
        GlobalConfig::CONFIG_AUTO_POST_CLASSIFICATIONS,
        GlobalConfig::CONFIG_AUTO_POST_MAX_PAGES,
        GlobalConfig::CONFIG_AUTO_POST_LOOKBACK_DAYS,
    ];

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    /** Never saved (a fresh install) shows the menu; an admin unticking it in Globals saves '' or '0'. */
    public function testMenuShowsUnlessSwitchedOff(): void
    {
        self::assertTrue(GlobalConfig::menuEnabled(null));
        self::assertTrue(GlobalConfig::menuEnabled('1'));
        self::assertTrue(GlobalConfig::menuEnabled(1));
        self::assertFalse(GlobalConfig::menuEnabled(''));
        self::assertFalse(GlobalConfig::menuEnabled('0'));
        $config = (new GlobalConfig([]))->getGlobalSettingSectionConfiguration();
        self::assertSame('1', $config[GlobalConfig::CONFIG_ENABLE_MENU]['default']);
    }

    public function testAutomationSettingsAreGlobalOnly(): void
    {
        $config = new GlobalConfig(\ClaimRevStubState::$globals);
        $settings = $config->getGlobalSettingSectionConfiguration();

        foreach (self::AUTOMATION_KEYS as $key) {
            self::assertArrayHasKey($key, $settings, "missing config for $key");
            self::assertArrayHasKey('user_setting', $settings[$key], "$key should declare user_setting");
            self::assertFalse($settings[$key]['user_setting'], "$key must be global-only (user_setting => false)");
        }
    }

    public function testNonAutomationSettingsDefaultToUserOverridable(): void
    {
        $config = new GlobalConfig(\ClaimRevStubState::$globals);
        $settings = $config->getGlobalSettingSectionConfiguration();

        // A representative non-automation setting should not declare
        // user_setting => false; Bootstrap falls back to true for these.
        self::assertArrayNotHasKey('user_setting', $settings[GlobalConfig::CONFIG_ENABLE_MENU]);
    }

    public function testAutomationUserOptionsKeepsAnInactiveSavedValue(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTOMATION_USER] = '42';
        // No active users returned by the stubbed query, simulating that
        // user 42 was deactivated after the setting was saved.
        \ClaimRevStubState::$queryResults = [[]];

        $config = new GlobalConfig(\ClaimRevStubState::$globals);
        $settings = $config->getGlobalSettingSectionConfiguration();

        $options = $settings[GlobalConfig::CONFIG_AUTOMATION_USER]['type'];
        self::assertIsArray($options);
        self::assertArrayHasKey('42', $options);
        self::assertSame('(inactive user #42)', $options['42']);
    }

    public function testAutomationUserOptionsOmitsCurrentWhenUnset(): void
    {
        \ClaimRevStubState::$queryResults = [[]];

        $config = new GlobalConfig(\ClaimRevStubState::$globals);
        $settings = $config->getGlobalSettingSectionConfiguration();

        $options = $settings[GlobalConfig::CONFIG_AUTOMATION_USER]['type'];
        self::assertIsArray($options);
        self::assertSame(['' => '(not set)'], $options);
    }
}
