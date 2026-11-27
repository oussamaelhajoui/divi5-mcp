<?php
namespace Divi5Mcp\Tests\Wordfence;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Wordfence\ProtectionRules;
use Divi5Mcp\Wordfence\SettingsRules;
use PHPUnit\Framework\TestCase;

final class ProtectionRulesTest extends TestCase
{
    /** @return array<string, int|string|null> Wordfence 9.1.1 defaults, firewall still learning */
    private static function current(array $over = []): array
    {
        return $over + [
            'wafStatus' => 'learning-mode',
            'loginSecurityEnabled' => 1,
            'loginSec_maxFailures' => 20,
            'loginSec_maxForgotPasswd' => 20,
            'loginSec_countFailMins' => 240,
            'loginSec_lockoutMins' => 240,
            'loginSec_strongPasswds_enabled' => 1,
            'loginSec_strongPasswds' => 'pubs',
            'loginSec_breachPasswds_enabled' => 1,
            'loginSec_breachPasswds' => 'admins',
            'loginSec_maskLoginErrors' => 1,
            'loginSec_blockAdminReg' => 1,
            'loginSec_disableAuthorScan' => 1,
            'loginSec_disableOEmbedAuthor' => 0,
            'other_WFNet' => 1,
            'firewallEnabled' => 1,
            'autoBlockScanners' => 1,
            'maxGlobalRequests' => 'DISABLED',
            'maxRequestsCrawlers' => 'DISABLED',
            'max404Crawlers' => 'DISABLED',
            'maxRequestsHumans' => 'DISABLED',
            'max404Humans' => 'DISABLED',
            'disableCodeExecutionUploads' => 0,
            'other_hideWPVersion' => 0,
        ];
    }

    public function testEverySettingHasExactlyOneClass(): void
    {
        $this->assertSame(array_keys(self::current()), ProtectionRules::tightenKeys());
        $this->assertSame([], array_intersect(ProtectionRules::tightenKeys(), array_keys(ProtectionRules::OWNER_ONLY)));
        $classes = ProtectionRules::classification();
        $this->assertCount(count(SettingsRules::SETTINGS) + count(ProtectionRules::TIGHTEN) + count(ProtectionRules::OWNER_ONLY), $classes);
        $this->assertSame('write', $classes['scanType']);
        $this->assertSame('dangerous_tighten_only', $classes['wafStatus']);
        $this->assertSame('dangerous_tighten_only', $classes['loginSec_maxFailures']);
        $this->assertSame('dangerous_tighten_only', $classes['maxGlobalRequests']);
        foreach (['loginSec_requireAdminTwoFactor', 'loginSec_disableApplicationPasswords', 'loginSec_lockInvalidUsers', 'loginSec_userBlacklist', 'whitelisted', 'whitelistedServices', 'bannedURLs', 'blockedTime', 'maxGlobalRequests_action', 'cbl_countries', 'howGetIPs', 'alertEmails', 'apiKey', 'scan_exclude', 'wafRules', 'whitelistedURLParams', 'learningModeGracePeriod'] as $key) {
            $this->assertSame('owner_only', $classes[$key], $key);
        }
    }

    public function testFloorsNeverGoBelowWhatLocksPeopleOut(): void
    {
        $this->assertSame(5, min(ProtectionRules::TIGHTEN['loginSec_maxFailures'][2]));
        $this->assertSame(5, min(ProtectionRules::TIGHTEN['loginSec_maxForgotPasswd'][2]));
        $this->assertSame(1440, max(ProtectionRules::TIGHTEN['loginSec_lockoutMins'][2]));
        foreach (['maxGlobalRequests', 'maxRequestsCrawlers', 'maxRequestsHumans'] as $key) {
            $this->assertSame(120, min(ProtectionRules::TIGHTEN[$key][2]), $key);
        }
        foreach (['max404Crawlers', 'max404Humans'] as $key) {
            $this->assertSame(60, min(ProtectionRules::TIGHTEN[$key][2]), $key);
        }
        $this->assertSame(['enabled'], ProtectionRules::TIGHTEN['wafStatus'][2][1], 'the firewall mode can only become enabled');
    }

    public function testNormalise(): void
    {
        $this->assertSame(1, ProtectionRules::normalise('loginSecurityEnabled', '1'));
        $this->assertSame(0, ProtectionRules::normalise('loginSecurityEnabled', '0'));
        $this->assertSame(0, ProtectionRules::normalise('loginSecurityEnabled', null));
        $this->assertSame(20, ProtectionRules::normalise('loginSec_maxFailures', '20'));
        $this->assertNull(ProtectionRules::normalise('loginSec_maxFailures', ''));
        $this->assertSame('DISABLED', ProtectionRules::normalise('maxGlobalRequests', 'DISABLED'));
        $this->assertSame(240, ProtectionRules::normalise('maxGlobalRequests', '240'));
        $this->assertNull(ProtectionRules::normalise('maxGlobalRequests', 'x'));
        $this->assertSame('pubs', ProtectionRules::normalise('loginSec_strongPasswds', 'pubs'));
        $this->assertNull(ProtectionRules::normalise('loginSec_strongPasswds', 'everyone'));
        $this->assertNull(ProtectionRules::normalise('wafStatus', null));
        $this->assertTrue(ProtectionRules::forPlugin('firewallEnabled', 1));
        $this->assertSame(240, ProtectionRules::forPlugin('maxGlobalRequests', 240));
        $this->assertSame('enabled', ProtectionRules::forPlugin('wafStatus', 'enabled'));
    }

    public function testTighteningIsAccepted(): void
    {
        $plan = ProtectionRules::validateTighten([
            'wafStatus' => 'enabled',
            'loginSec_maxFailures' => 5,
            'loginSec_lockoutMins' => 1440,
            'loginSec_countFailMins' => 720,
            'loginSec_strongPasswds' => 'all',
            'loginSec_breachPasswds' => 'pubs',
            'loginSec_disableOEmbedAuthor' => true,
            'maxGlobalRequests' => 240,
            'max404Humans' => 60,
            'disableCodeExecutionUploads' => 1,
            'loginSecurityEnabled' => true,
            'loginSec_maxForgotPasswd' => 20,
        ], self::current());
        $this->assertSame([
            'wafStatus' => 'enabled',
            'loginSec_maxFailures' => 5,
            'loginSec_lockoutMins' => 1440,
            'loginSec_countFailMins' => 720,
            'loginSec_strongPasswds' => 'all',
            'loginSec_breachPasswds' => 'pubs',
            'loginSec_disableOEmbedAuthor' => 1,
            'maxGlobalRequests' => 240,
            'max404Humans' => 60,
            'disableCodeExecutionUploads' => 1,
        ], $plan['changes']);
        $this->assertSame(['loginSecurityEnabled', 'loginSec_maxForgotPasswd'], $plan['already']);
        $this->assertCount(10, ProtectionRules::warnings($plan['changes']));
        $this->assertStringStartsWith('wafStatus: An enabled firewall can block real requests', ProtectionRules::warnings($plan['changes'])[0]);

        $object = new \stdClass();
        $object->maxRequestsHumans = 120;
        $this->assertSame(['maxRequestsHumans' => 120], ProtectionRules::validateTighten($object, self::current(['maxRequestsHumans' => 480]))['changes']);
        $this->assertSame(['wafStatus' => 'enabled'], ProtectionRules::validateTighten(['wafStatus' => 'enabled'], self::current(['wafStatus' => 'disabled']))['changes']);
    }

    /** @dataProvider loosening */
    public function testLooseningIsRefused(array $changes, array $over = []): void
    {
        try {
            ProtectionRules::validateTighten($changes, self::current($over));
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString('would loosen protection or switch it off', $e->getMessage());
            $this->assertStringContainsString('the owner does it in wp-admin', $e->getMessage());
        }
    }

    public static function loosening(): array
    {
        return [
            'firewall off' => [['wafStatus' => 'disabled']],
            'firewall back to learning' => [['wafStatus' => 'learning-mode'], ['wafStatus' => 'enabled']],
            'brute force off' => [['loginSecurityEnabled' => false]],
            'brute force off as 0' => [['loginSecurityEnabled' => 0]],
            'brute force off as text' => [['loginSecurityEnabled' => '0']],
            'more failures' => [['loginSec_maxFailures' => 30]],
            'more failures from below the floor' => [['loginSec_maxFailures' => 5], ['loginSec_maxFailures' => 3]],
            'shorter lockout' => [['loginSec_lockoutMins' => 60]],
            'shorter counting period' => [['loginSec_countFailMins' => 5]],
            'weaker passwords' => [['loginSec_strongPasswds' => 'pubs'], ['loginSec_strongPasswds' => 'all']],
            'fewer breach checks' => [['loginSec_breachPasswds' => 'admins'], ['loginSec_breachPasswds' => 'pubs']],
            'rate limit off' => [['maxGlobalRequests' => 'DISABLED'], ['maxGlobalRequests' => 240]],
            'rate limit off, lower case' => [['maxRequestsHumans' => 'disabled'], ['maxRequestsHumans' => 240]],
            'higher rate limit' => [['maxRequestsCrawlers' => 960], ['maxRequestsCrawlers' => 240]],
            'rate limit up from below the floor' => [['max404Humans' => 60], ['max404Humans' => 30]],
            'network off' => [['other_WFNet' => false]],
            'one loosening among tightenings' => [['wafStatus' => 'enabled', 'firewallEnabled' => false]],
        ];
    }

    /** @dataProvider invalid */
    public function testInvalidIsRefused($changes, string $needle, array $over = []): void
    {
        try {
            ProtectionRules::validateTighten($changes, self::current($over));
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public static function invalid(): array
    {
        return [
            'not an object' => [null, 'non-empty object'],
            'a list' => [['wafStatus'], 'non-empty object'],
            'unknown' => [['made_up' => true], 'Unknown setting "made_up"'],
            'below the failure floor' => [['loginSec_maxFailures' => 3], 'must be one of: 200, 100, 50, 40, 30, 20, 10, 9, 8, 7, 6, 5'],
            'beyond one day' => [['loginSec_lockoutMins' => 2880], 'must be one of'],
            'below the rate floor' => [['maxGlobalRequests' => 60], 'must be one of: 1920, 960, 480, 240, 120'],
            'below the 404 floor' => [['max404Crawlers' => 30], 'must be one of'],
            'number as text' => [['loginSec_maxFailures' => '5'], 'must be one of'],
            'switch as text' => [['loginSecurityEnabled' => 'yes'], 'can only be set to true'],
            'unknown mode' => [['wafStatus' => 'paranoid'], 'must be one of: enabled'],
            'learning from disabled' => [['wafStatus' => 'learning-mode'], 'can only be set to enabled through the MCP', ['wafStatus' => 'disabled']],
            'unreadable current value' => [['wafStatus' => 'enabled'], 'cannot be read', ['wafStatus' => null]],
            'ordinary setting' => [['scanType' => 'limited'], 'change it with set_wordfence_settings'],
            'throttle or block' => [['maxGlobalRequests_action' => 'block'], 'whether that limit throttles or blocks'],
            'lock out unknown names' => [['loginSec_lockInvalidUsers' => true], 'one typo in the user name locks the owner out'],
        ];
    }

    /** @dataProvider ownerOnlyNames */
    public function testOwnerOnlyNamesAreRefusedByBothTools(string $name): void
    {
        foreach (['set_wordfence_settings', 'tighten_wordfence_protection'] as $tool) {
            $reason = ProtectionRules::refusal($name, $tool);
            $this->assertNotNull($reason, $name . ' via ' . $tool);
            $this->assertStringContainsString('is not changed through the MCP', (string) $reason);
            $this->assertStringContainsString('The owner does it in wp-admin > Wordfence', (string) $reason);
        }
        try {
            ProtectionRules::validateTighten([$name => true], self::current());
            $this->fail('expected a refusal for ' . $name);
        } catch (ToolException $e) {
            $this->assertStringContainsString('Refused, nothing was changed', $e->getMessage());
        }
    }

    public static function ownerOnlyNames(): array
    {
        $out = [];
        foreach (array_merge(array_keys(ProtectionRules::OWNER_ONLY), array_keys(ProtectionRules::ALIASES)) as $name) {
            $out[(string) $name] = [(string) $name];
        }
        return $out + [
            'spelling: Two-Factor' => ['Two-Factor'],
            'spelling: 2FA' => ['2FA'],
            'login security key' => ['require-2fa.administrator'],
            'login security secret' => ['recaptcha-secret'],
            'one service' => ['whitelistedServices.sucuri'],
            'case' => ['APIKEY'],
            'case of a config key' => ['alertemails'],
            'spaces' => ['block ip'],
        ];
    }

    public function testRefusalRoutesTheOtherNames(): void
    {
        $this->assertNull(ProtectionRules::refusal('scanType', 'set_wordfence_settings'));
        $this->assertNull(ProtectionRules::refusal('wafStatus', 'tighten_wordfence_protection'));
        $this->assertNull(ProtectionRules::refusal('made_up', 'set_wordfence_settings'));
        $this->assertStringContainsString('tighten_wordfence_protection', (string) ProtectionRules::refusal('firewallEnabled', 'set_wordfence_settings'));
        $this->assertStringContainsString('set_wordfence_settings', (string) ProtectionRules::refusal('alertOn_block', 'tighten_wordfence_protection'));
    }

    public function testHardeningOverlap(): void
    {
        $this->assertSame([], ProtectionRules::enforcedHardening([]));
        $this->assertSame([], ProtectionRules::enforcedHardening(['loginSec_disableAuthorScan' => 0, 'other_hideWPVersion' => '1']));
        $this->assertSame(
            ['hide_rest_users' => true, 'block_author_enumeration' => true, 'hide_user_sitemap' => true],
            ProtectionRules::enforcedHardening(['loginSec_disableAuthorScan' => 1, 'other_hideWPVersion' => 0])
        );
        $this->assertSame(['hide_version' => true], ProtectionRules::enforcedHardening(['other_hideWPVersion' => 1]));
        foreach (ProtectionRules::HARDENING_OVERLAP as $key => $switches) {
            $this->assertArrayHasKey($key, ProtectionRules::TIGHTEN, 'only switches the MCP can turn on');
            foreach ($switches as $switch) {
                $this->assertContains($switch, \Divi5Mcp\Admin\HardeningRules::SWITCHES);
            }
        }
    }

    public function testStricterValuesAndDescribe(): void
    {
        $this->assertSame(['enabled'], ProtectionRules::stricterValues('wafStatus', 'learning-mode'));
        $this->assertSame([], ProtectionRules::stricterValues('wafStatus', 'enabled'));
        $this->assertSame([], ProtectionRules::stricterValues('wafStatus', null));
        $this->assertSame([10, 9, 8, 7, 6, 5], ProtectionRules::stricterValues('loginSec_maxFailures', 20));
        $this->assertSame([], ProtectionRules::stricterValues('loginSec_maxFailures', 3));
        $this->assertSame([360, 720, 1440], ProtectionRules::stricterValues('loginSec_lockoutMins', 240));
        $this->assertSame([], ProtectionRules::stricterValues('loginSec_lockoutMins', 86400));
        $this->assertSame([1920, 960, 480, 240, 120], ProtectionRules::stricterValues('maxGlobalRequests', 'DISABLED'));
        $this->assertSame([120], ProtectionRules::stricterValues('maxGlobalRequests', 240));
        $this->assertSame([true], ProtectionRules::stricterValues('other_hideWPVersion', 0));
        $this->assertSame([], ProtectionRules::stricterValues('other_hideWPVersion', 1));

        $out = ProtectionRules::describe(self::current());
        $this->assertSame(ProtectionRules::tightenKeys(), array_keys($out['can_be_tightened']));
        $this->assertSame('learning-mode', $out['can_be_tightened']['wafStatus']['value']);
        $this->assertSame(['enabled'], $out['can_be_tightened']['wafStatus']['stricter_values']);
        $this->assertSame(array_keys(ProtectionRules::OWNER_ONLY), array_keys($out['owner_only']));
        foreach ($out['owner_only'] as $key => $entry) {
            $this->assertSame(['area', 'what', 'why'], array_keys($entry), $key . ': no value is shown');
        }
        $short = ProtectionRules::describe(self::current(), false);
        $this->assertSame(array_keys(ProtectionRules::OWNER_ONLY), $short['owner_only']);
        $this->assertSame(['value' => 20, 'stricter_values' => [10, 9, 8, 7, 6, 5]], $short['can_be_tightened']['loginSec_maxFailures']);
        $this->assertSame(['value' => 'DISABLED', 'stricter_values' => [1920, 960, 480, 240, 120]], $short['can_be_tightened']['maxGlobalRequests']);
    }
}
