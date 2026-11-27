<?php
namespace Divi5Mcp\Tests\Wordfence;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Wordfence\ProtectionRules;
use Divi5Mcp\Wordfence\SettingsRules;
use PHPUnit\Framework\TestCase;

final class SettingsRulesTest extends TestCase
{
    /** @return array<string, int|string> a fresh Wordfence 9.1.1 install */
    private static function current(array $over = []): array
    {
        $out = [];
        foreach (SettingsRules::SETTINGS as $key => $def) {
            $out[$key] = $def[1] === SettingsRules::BOOL ? 1 : ($def[1] === SettingsRules::INT ? $def[2][0] : $def[2][0]);
        }
        return $over + ['scanType' => 'standard', 'schedMode' => 'auto'] + $out;
    }

    public function testCatalogueIsWellFormed(): void
    {
        foreach (SettingsRules::SETTINGS as $key => $def) {
            $this->assertCount(7, $def, $key);
            $this->assertContains($def[0], SettingsRules::GROUPS, $key);
            $this->assertContains($def[1], [SettingsRules::BOOL, SettingsRules::CHOICE, SettingsRules::INT], $key);
            $this->assertNotSame('', $def[3], $key);
            $this->assertNotSame('', $def[5], $key);
            if ($def[1] === SettingsRules::CHOICE) {
                $this->assertNotEmpty($def[2], $key);
                if ($def[4] !== null) {
                    $this->assertContains($def[4], $def[2], $key . ' recommends an allowed value');
                }
            } elseif ($def[1] === SettingsRules::INT) {
                $this->assertLessThan($def[2][1], $def[2][0], $key);
                if ($def[4] !== null) {
                    $this->assertGreaterThanOrEqual($def[2][0], $def[4], $key);
                    $this->assertLessThanOrEqual($def[2][1], $def[4], $key);
                }
            } else {
                $this->assertContains($def[4], [0, 1, null], $key);
            }
            foreach ($def[6] as $flag) {
                $this->assertContains($flag, [SettingsRules::ON_ONLY, SettingsRules::PREMIUM, SettingsRules::CUSTOM_SCAN], $key);
            }
        }
    }

    public function testNothingThatBlocksOrLetsPeopleInIsAnOrdinarySetting(): void
    {
        $this->assertSame([], array_intersect(SettingsRules::keys(), ProtectionRules::tightenKeys()));
        $this->assertSame([], array_intersect(SettingsRules::keys(), array_keys(ProtectionRules::OWNER_ONLY)));
        foreach (SettingsRules::keys() as $key) {
            $this->assertDoesNotMatchRegularExpression('/^(loginSec_|waf(Status|Rules)|max|cbl_|whitelist|howGetIPs|bannedURLs|apiKey|alertEmails|firewallEnabled|blockedTime)/', $key);
        }
    }

    public function testOnOnlyAndPremiumFlags(): void
    {
        foreach (['scheduledScansEnabled', 'alertOn_wordfenceDeactivated', 'alertOn_wafDeactivated', 'autoUpdate'] as $key) {
            $this->assertTrue(SettingsRules::has($key, SettingsRules::ON_ONLY), $key);
        }
        foreach (['schedMode', 'manualScanType', 'schedStartHour', 'scansEnabled_checkGSB', 'notification_promotions'] as $key) {
            $this->assertTrue(SettingsRules::has($key, SettingsRules::PREMIUM), $key);
        }
        $this->assertFalse(SettingsRules::has('scanType', SettingsRules::CUSTOM_SCAN));
        $this->assertTrue(SettingsRules::has('scansEnabled_malware', SettingsRules::CUSTOM_SCAN));
        $this->assertFalse(SettingsRules::has('nope', SettingsRules::ON_ONLY));
    }

    public function testNormaliseStoredValues(): void
    {
        $this->assertSame(1, SettingsRules::normalise('alertOn_block', '1'));
        $this->assertSame(0, SettingsRules::normalise('alertOn_block', '0'));
        $this->assertSame(0, SettingsRules::normalise('alertOn_block', ''));
        $this->assertNull(SettingsRules::normalise('alertOn_block', null));
        $this->assertSame(25, SettingsRules::normalise('alertOn_severityLevel', '25'));
        $this->assertSame(600, SettingsRules::normalise('wafAlertInterval', '600'));
        $this->assertNull(SettingsRules::normalise('wafAlertInterval', 'abc'));
        $this->assertSame('standard', SettingsRules::normalise('scanType', 'standard'));
        $this->assertNull(SettingsRules::normalise('scanType', false));
        $this->assertTrue(SettingsRules::forPlugin('alertOn_block', 1));
        $this->assertFalse(SettingsRules::forPlugin('alertOn_block', 0));
        $this->assertSame(50, SettingsRules::forPlugin('alertOn_severityLevel', 50));
        $this->assertSame('custom', SettingsRules::forPlugin('scanType', 'custom'));
    }

    public function testValidateAcceptsAndNormalises(): void
    {
        $this->assertSame(
            ['alertOn_update' => 1, 'alertOn_block' => 0, 'alertOn_severityLevel' => 75, 'alert_maxHourly' => 0, 'email_summary_interval' => 'daily', 'liveTraf_maxAge' => 7],
            SettingsRules::validateChanges(
                ['alertOn_update' => true, 'alertOn_block' => '0', 'alertOn_severityLevel' => 75, 'alert_maxHourly' => 0, 'email_summary_interval' => 'daily', 'liveTraf_maxAge' => 7],
                self::current(),
                false
            )
        );
        $object = new \stdClass();
        $object->scanType = 'highsensitivity';
        $this->assertSame(['scanType' => 'highsensitivity'], SettingsRules::validateChanges($object, self::current(), false));
    }

    public function testScanChecksNeedTheCustomScanType(): void
    {
        try {
            SettingsRules::validateChanges(['scansEnabled_themes' => true], self::current(), false);
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString('only used when scanType is "custom"; it is "standard"', $e->getMessage());
        }
        $this->assertSame(
            ['scansEnabled_themes' => 1, 'scanType' => 'custom'],
            SettingsRules::validateChanges(['scansEnabled_themes' => true, 'scanType' => 'custom'], self::current(), false)
        );
        $this->assertSame(
            ['scansEnabled_themes' => 1],
            SettingsRules::validateChanges(['scansEnabled_themes' => true], self::current(['scanType' => 'custom']), false)
        );
        $this->expectException(ToolException::class);
        SettingsRules::validateChanges(['scansEnabled_themes' => true, 'scanType' => 'standard'], self::current(['scanType' => 'custom']), false);
    }

    public function testPremiumSettingsNeedPremium(): void
    {
        $this->assertSame(['schedMode' => 'manual', 'schedStartHour' => 3], SettingsRules::validateChanges(['schedMode' => 'manual', 'schedStartHour' => 3], self::current(), true));
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('needs a Wordfence Premium licence');
        SettingsRules::validateChanges(['schedMode' => 'manual'], self::current(), false);
    }

    /** @dataProvider refused */
    public function testRefused($changes, string $needle, bool $premium = false): void
    {
        try {
            SettingsRules::validateChanges($changes, self::current(['liveTraf_maxAge' => null]), $premium);
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public static function refused(): array
    {
        return [
            'not an object' => ['x', 'non-empty object'],
            'a list' => [['alertOn_block'], 'non-empty object'],
            'empty' => [[], 'non-empty object'],
            'unknown' => [['made_up' => true], 'Unknown Wordfence setting "made_up"'],
            'not in this version' => [['liveTraf_maxAge' => 5], 'does not exist in the installed Wordfence version'],
            'switch as text' => [['alertOn_block' => 'yes'], 'must be true or false'],
            'number as text' => [['alert_maxHourly' => '5'], 'whole number from 0 to 1000'],
            'number too low' => [['wafAlertInterval' => 599], 'whole number from 600 to 86400'],
            'number too high' => [['schedStartHour' => 24], 'whole number from 0 to 23', true],
            'word not allowed' => [['scanType' => 'quick'], 'must be one of: "limited", "standard", "highsensitivity", "custom"'],
            'severity as text' => [['alertOn_severityLevel' => '75'], 'must be one of: 25, 50, 75, 100'],
            'custom schedule grid' => [['manualScanType' => 'custom'], 'must be one of', true],
            'on only: scheduled scans' => [['scheduledScansEnabled' => false], 'cannot be switched off through the MCP'],
            'on only: deactivation alert' => [['alertOn_wordfenceDeactivated' => 0], 'cannot be switched off through the MCP'],
            'on only: firewall alert' => [['alertOn_wafDeactivated' => false], 'cannot be switched off through the MCP'],
            'on only: auto update' => [['autoUpdate' => false], 'cannot be switched off through the MCP'],
            'firewall mode' => [['wafStatus' => 'disabled'], 'tighten_wordfence_protection'],
            'brute force' => [['loginSec_maxFailures' => 500], 'tighten_wordfence_protection'],
            'rate limit' => [['maxGlobalRequests' => 'DISABLED'], 'tighten_wordfence_protection'],
            'two-factor' => [['loginSec_requireAdminTwoFactor' => true], 'two-factor login'],
            'allowlist' => [['whitelisted' => '198.51.100.7'], 'allowlisted IP addresses'],
            'alert recipients' => [['alertEmails' => 'someone@example.com'], 'addresses that get the alerts'],
            'licence key' => [['apiKey' => 'abc'], 'licence key'],
            'application passwords' => [['loginSec_disableApplicationPasswords' => false], 'cuts this MCP connection'],
            'mixed with a valid one' => [['alertOn_block' => false, 'howGetIPs' => 'REMOTE_ADDR'], 'nothing was changed'],
            'scan exclusions' => [['scan_exclude' => '*'], 'files the scan skips'],
        ];
    }

    public function testDiffWarningsAndHash(): void
    {
        $current = self::current(['scanType' => 'custom', 'liveTrafficEnabled' => 0, 'alertOn_throttle' => 0]);
        $diff = SettingsRules::diff($current, ['scanType' => 'limited', 'scansEnabled_malware' => 0, 'scansEnabled_themes' => 1, 'alertOn_adminLogin' => 0, 'alertOn_throttle' => 1, 'liveTrafficEnabled' => 1, 'alertOn_block' => 1]);
        $this->assertSame(['from' => 'custom', 'to' => 'limited'], $diff['scanType']);
        $this->assertArrayNotHasKey('alertOn_block', $diff, 'unchanged values are left out');
        $this->assertArrayNotHasKey('scansEnabled_themes', $diff);
        $warnings = implode("\n", SettingsRules::warnings($diff));
        $this->assertStringContainsString('scanType limited', $warnings);
        $this->assertStringContainsString('scansEnabled_malware off', $warnings);
        $this->assertStringContainsString('alertOn_adminLogin off', $warnings);
        $this->assertStringContainsString('alertOn_throttle on', $warnings);
        $this->assertStringContainsString('liveTrafficEnabled on', $warnings);
        $this->assertSame([], SettingsRules::warnings(SettingsRules::diff($current, ['showAdminBarMenu' => 0, 'scanType' => 'standard'])));

        $this->assertSame(16, strlen(SettingsRules::hash($current)));
        $this->assertSame(SettingsRules::hash(['a' => 1, 'b' => 2]), SettingsRules::hash(['b' => 2, 'a' => 1]));
        $this->assertNotSame(SettingsRules::hash(['a' => 1]), SettingsRules::hash(['a' => 0]));
    }

    public function testSnapshotPutsBackWhatWasThere(): void
    {
        $snapshot = self::current(['scheduledScansEnabled' => 0, 'scansEnabled_malware' => 0, 'schedMode' => 'manual', 'alert_maxHourly' => 9999, 'liveTraf_maxAge' => 3]);
        $now = self::current(['liveTraf_maxAge' => null]);
        $plan = SettingsRules::fromSnapshot($snapshot + ['unknown_key' => 1], $now, false);
        $this->assertSame(['scansEnabled_malware' => 0, 'scheduledScansEnabled' => 0], $plan['changes'], 'on-only and custom-scan rules do not apply to a restore');
        $this->assertSame(['schedMode' => 'needs a Premium licence', 'alert_maxHourly' => 'the stored value is not valid any more', 'liveTraf_maxAge' => 'not in the installed Wordfence version'], $plan['skipped']);
        $this->assertSame(['changes' => [], 'skipped' => []], SettingsRules::fromSnapshot($now, $now, false));
        $this->assertSame('manual', SettingsRules::fromSnapshot($snapshot, $now, true)['changes']['schedMode']);
    }

    public function testDescribe(): void
    {
        $values = self::current(['liveTraf_maxAge' => null, 'scansEnabled_themes' => 1]);
        $effective = ['scansEnabled_themes' => false, 'scansEnabled_malware' => true];
        $short = SettingsRules::describe($values, $effective, false);
        $this->assertSame(SettingsRules::GROUPS, array_keys($short));
        $this->assertSame(['value' => 1, 'used_by_current_scan_type' => false, 'recommended' => 0], $short['scan']['scansEnabled_themes']);
        $this->assertSame(['value' => 'standard', 'recommended' => 'standard'], $short['scan']['scanType']);
        $this->assertSame(['value' => 'auto', 'recommended' => 'auto', 'settable' => false], $short['schedule']['schedMode']);
        $this->assertSame(['value' => 'auto', 'recommended' => 'auto'], SettingsRules::describe($values, $effective, true)['schedule']['schedMode']);
        $this->assertArrayNotHasKey('liveTraf_maxAge', $short['live_traffic']);
        $this->assertSame(['alerts'], array_keys(SettingsRules::describe($values, $effective, false, 'alerts')));

        $out = [];
        foreach (SettingsRules::GROUPS as $group) {
            $out += SettingsRules::describe($values, $effective, false, $group);
        }
        $this->assertSame(SettingsRules::GROUPS, array_keys($out));
        $this->assertArrayNotHasKey('liveTraf_maxAge', $out['live_traffic']);
        $themes = $out['scan']['scansEnabled_themes'];
        $this->assertSame(1, $themes['value']);
        $this->assertFalse($themes['used_by_current_scan_type']);
        $this->assertSame(0, $themes['recommended']['value']);
        $this->assertSame('Only used with scanType "custom".', $themes['note']);
        $this->assertSame(['limited', 'standard', 'highsensitivity', 'custom'], $out['scan']['scanType']['allowed']);
        $this->assertSame(['min' => 600, 'max' => 86400], $out['alerts']['wafAlertInterval']['allowed']);
        $this->assertFalse($out['schedule']['schedMode']['settable']);
        $this->assertSame('Needs a Wordfence Premium licence.', $out['schedule']['schedMode']['note']);
        $this->assertTrue(SettingsRules::describe($values, [], true, 'schedule')['schedule']['schedMode']['settable']);
        $this->assertSame('Can be switched on through the MCP, not off.', $out['general']['autoUpdate']['note']);
        foreach ($out as $group) {
            foreach ($group as $key => $entry) {
                foreach (['value', 'what', 'recommended', 'settable'] as $field) {
                    $this->assertArrayHasKey($field, $entry, $key);
                }
            }
        }
    }
}
