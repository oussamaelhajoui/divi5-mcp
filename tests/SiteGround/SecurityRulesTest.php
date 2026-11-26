<?php
namespace Divi5Mcp\Tests\SiteGround;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\SiteGround\SecurityRules;
use PHPUnit\Framework\TestCase;

final class SecurityRulesTest extends TestCase
{
    public function testAllowListMatchesTheBrief(): void
    {
        $this->assertSame(
            ['lock_system_folders', 'wp_remove_version', 'disable_file_edit', 'disable_xml_rpc', 'disable_feed', 'xss_protection', 'rest_user_enumeration', 'disable_usernames', 'login_attempts'],
            SecurityRules::settableKeys()
        );
        foreach (['sg2fa', 'custom_login_url', 'login_access'] as $key) {
            $this->assertFalse(SecurityRules::SETTINGS[$key][2], $key . ' is never settable');
            $this->assertTrue(SecurityRules::SETTINGS[$key][7], $key . ' has lockout risk');
        }
        $this->assertTrue(SecurityRules::SETTINGS['login_attempts'][7]);
    }

    public function testValidate(): void
    {
        $this->assertSame(
            ['disable_feed' => 0, 'xss_protection' => 1, 'login_attempts' => 5],
            SecurityRules::validateChanges(['disable_feed' => false, 'xss_protection' => '1', 'login_attempts' => 5])
        );
    }

    public function testLoginAttemptsOnlyFiveOrTenAndWarns(): void
    {
        $this->assertSame([5, 10], SecurityRules::LOGIN_ATTEMPTS);
        $this->assertSame(['login_attempts' => 10], SecurityRules::validateChanges(['login_attempts' => 10]));
        $this->assertStringContainsString('BLOCKED after 5 tries', (string) SecurityRules::lockoutWarning('login_attempts', 5));
        $this->assertNull(SecurityRules::lockoutWarning('xss_protection', 1));
    }

    /** @dataProvider refused */
    public function testRefused($changes, string $needle): void
    {
        try {
            SecurityRules::validateChanges($changes);
            $this->fail('accepted');
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function refused(): array
    {
        return [
            '2fa' => [['sg2fa' => true], 'wp-admin > Security Optimizer'],
            'login url, even mixed with an allowed one' => [['xss_protection' => true, 'login_url' => 'secret'], 'the custom login URL cannot be changed through the MCP'],
            'ip access' => [['login_access' => ['1.2.3.4']], 'login access by IP address'],
            'password reset' => [['force_password_reset' => true], 'lock the owner out'],
            'log out' => [['logout_all_users' => true], 'logging out all users'],
            'readme' => [['delete_readme' => true], 'cannot be changed through the MCP'],
            'unknown' => [['firewall' => true], 'Unknown Security Optimizer setting'],
            'attempts' => [['login_attempts' => 4], '5 or 10'],
            'attempts off' => [['login_attempts' => 0], '5 or 10'],
            'attempts 3' => [['login_attempts' => 3], 'never lower'],
            'bool' => [['xss_protection' => 'on'], 'true or false'],
            'empty' => [[], 'non-empty object'],
        ];
    }

    public function testHardeningOverlapAndHash(): void
    {
        $this->assertSame(
            ['disable_xmlrpc' => true, 'hide_rest_users' => true],
            SecurityRules::enforcedHardening(['disable_xml_rpc' => 1, 'wp_remove_version' => 0, 'rest_user_enumeration' => 1])
        );
        $this->assertNotSame(SecurityRules::hash(['a' => 1]), SecurityRules::hash(['a' => 0]));
        $this->assertSame(['login_attempts' => ['from' => 5, 'to' => 3]], SecurityRules::diff(['login_attempts' => 5, 'xss_protection' => 1], ['login_attempts' => 3, 'xss_protection' => 1]));
        $d = SecurityRules::describe(['login_attempts' => 5]);
        $this->assertTrue($d['login_security']['login_attempts']['lockout_risk']);
        $this->assertSame(5, $d['login_security']['login_attempts']['recommended']['value']);
        $this->assertArrayHasKey('note', $d['login_security']['sg2fa']);
    }
}
