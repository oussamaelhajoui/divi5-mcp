<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\Previews;
use Divi5Mcp\Admin\SettingsRules;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class SettingsRulesTest extends TestCase
{
    private function refused(string $option, $value, string $needle, array $context = []): void
    {
        try {
            SettingsRules::validate($option, $value, $context);
            $this->fail('expected a refusal for ' . $option);
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testOptionsOutsideTheAllowListAreRefusedWithTheList(): void
    {
        foreach (['siteurl', 'admin_email', 'users_can_register', 'default_role', 'wp_user_roles', 'active_plugins'] as $option) {
            $this->refused($option, 'x', 'Allowed options: blogname');
        }
    }

    public function testValidValuesAreNormalized(): void
    {
        $this->assertSame('Shop', SettingsRules::validate('blogname', '  Shop '));
        $this->assertSame('Europe/Amsterdam', SettingsRules::validate('timezone_string', 'Europe/Amsterdam'));
        $this->assertSame(1, SettingsRules::validate('start_of_week', '1'));
        $this->assertSame(10, SettingsRules::validate('posts_per_page', 10));
        $this->assertSame('', SettingsRules::validate('WPLANG', 'en_US'));
        $this->assertSame('nl_NL', SettingsRules::validate('WPLANG', 'nl_NL', ['languages' => ['nl_NL']]));
        $this->assertSame(0, SettingsRules::validate('blog_public', false));
        $this->assertSame(1, SettingsRules::validate('comment_moderation', true));
        $this->assertSame('closed', SettingsRules::validate('default_comment_status', 'closed'));
        $this->assertSame('/%year%/%postname%/', SettingsRules::validate('permalink_structure', '/%year%/%postname%/'));
        $this->assertSame('', SettingsRules::validate('permalink_structure', ''));
        $this->assertSame('https://www.example.test', SettingsRules::validate('home', 'https://www.example.test/'));
        $this->assertSame('https://example.test/sub', SettingsRules::validate('home', 'https://example.test/sub'));
        $this->assertSame(12, SettingsRules::validate('page_on_front', 12));
        $this->assertSame('page', SettingsRules::validate('show_on_front', 'page'));
    }

    public function testInvalidValuesAreRefused(): void
    {
        $this->refused('blogname', '<script>x</script>', 'HTML');
        $this->refused('blogname', 5, 'must be text');
        $this->refused('blogname', str_repeat('a', 201), '0 to 200');
        $this->refused('timezone_string', 'Mars/Base', 'not a known time zone');
        $this->refused('start_of_week', 7, '0 to 6');
        $this->refused('posts_per_page', 0, '1 to 100');
        $this->refused('posts_per_page', 1.5, '1 to 100');
        $this->refused('WPLANG', 'de_DE', 'not installed', ['languages' => ['nl_NL']]);
        $this->refused('default_comment_status', 'maybe', 'open, closed');
        $this->refused('blog_public', 'yes', 'true or false');
        $this->refused('permalink_structure', 'postname', 'must start with "/"');
        $this->refused('permalink_structure', '/%evil%/', 'Unknown permalink tag');
        $this->refused('permalink_structure', '/blog/', 'at least one tag');
        $this->refused('permalink_structure', '/%postname%/%', 'stray');
        $this->refused('home', 'http://example.test', 'https URL');
        $this->refused('home', 'https://user:pw@example.test', 'user name');
        $this->refused('home', 'https://example.test/?a=1', 'query string');
        $this->refused('home', 'javascript:alert(1)', 'https URL');
        $this->refused('home', 'https://exa mple.test', 'invalid host');
        $this->refused('show_on_front', 'blog', 'posts, page');
    }

    public function testFrontPageRulesMatchSetFrontPage(): void
    {
        SettingsRules::frontPage(['show_on_front' => 'page', 'page_on_front' => 4, 'page_for_posts' => 5]);
        SettingsRules::frontPage(['show_on_front' => 'posts', 'page_on_front' => 0, 'page_for_posts' => 0]);
        $this->addToAssertionCount(2);
        foreach ([
            [['show_on_front' => 'page', 'page_on_front' => 0, 'page_for_posts' => 0], 'needs page_on_front'],
            [['show_on_front' => 'page', 'page_on_front' => 4, 'page_for_posts' => 4], 'different pages'],
        ] as $case) {
            try {
                SettingsRules::frontPage($case[0]);
                $this->fail('expected a refusal');
            } catch (ToolException $e) {
                $this->assertStringContainsString($case[1], $e->getMessage());
            }
        }
    }

    public function testPreviewWarnsForDangerousChanges(): void
    {
        $preview = Previews::settingsChange([
            'blog_public' => ['old' => 1, 'new' => 0],
            'permalink_structure' => ['old' => '/%postname%/', 'new' => ''],
            'home' => ['old' => 'https://a.test', 'new' => 'https://b.test'],
        ]);
        $this->assertStringContainsString('Change 3 site setting(s)', $preview['summary']);
        $this->assertStringContainsString('home: "https://a.test" -> "https://b.test"', $preview['summary']);
        $all = implode("\n", $preview['warnings']);
        $this->assertStringContainsString('NOT to index', $all);
        $this->assertStringContainsString('every post and page URL changes', $all);
        $this->assertStringContainsString('from https://a.test to https://b.test', $all);
        $this->assertStringContainsString('unreachable', $all);
        $this->assertStringContainsString('snapshot 0', $preview['undo']);

        $restore = Previews::settingsRestore(2, '2026-11-21 10:00 UTC', 'admin', ['blogname' => ['current' => 'B', 'restored' => 'A']]);
        $this->assertStringContainsString('Restore snapshot 2', $restore['summary']);
        $this->assertStringContainsString('blogname: "B" -> "A"', $restore['summary']);
    }
}
