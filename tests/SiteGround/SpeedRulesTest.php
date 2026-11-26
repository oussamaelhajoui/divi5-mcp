<?php
namespace Divi5Mcp\Tests\SiteGround;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\SiteGround\SpeedRules;
use PHPUnit\Framework\TestCase;

final class SpeedRulesTest extends TestCase
{
    public function testEverySettingIsWellFormed(): void
    {
        foreach (SpeedRules::SETTINGS as $key => $def) {
            $this->assertCount(9, $def, $key);
            $this->assertContains($def[0], SpeedRules::GROUPS, $key);
            $this->assertContains($def[1], ['bool', 'heartbeat', 'number', 'list'], $key);
            $this->assertContains($def[7], [SpeedRules::SAFE, SpeedRules::TEST_AFTER, SpeedRules::CAN_BREAK], $key);
            if ($def[2]) {
                $this->assertContains($def[1], ['bool', 'heartbeat'], $key . ' settable types');
            }
        }
        $this->assertNotContains('ssl_enabled', SpeedRules::settableKeys(), 'HTTPS enforcement stays in wp-admin');
        $this->assertNotContains('database_optimization', SpeedRules::settableKeys());
        $this->assertNotContains('compression_level', SpeedRules::settableKeys());
    }

    public function testValidateChangesTypes(): void
    {
        $this->assertSame(
            ['optimize_html' => 1, 'disable_emojis' => 0, 'lazyload_images' => 1, 'heartbeat_dashboard_interval' => 60],
            SpeedRules::validateChanges(['optimize_html' => true, 'disable_emojis' => 0, 'lazyload_images' => '1', 'heartbeat_dashboard_interval' => 60])
        );
        $this->assertSame([], SpeedRules::validateChanges([]));
        $this->assertSame(['optimize_css' => 1], SpeedRules::validateChanges((object) ['optimize_css' => true]));
    }

    /** @dataProvider badChanges */
    public function testValidateChangesRefuses($changes, string $needle): void
    {
        try {
            SpeedRules::validateChanges($changes);
            $this->fail('accepted');
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function badChanges(): array
    {
        return [
            'unknown' => [['turbo' => true], 'Unknown Speed Optimizer setting "turbo"'],
            'read only' => [['ssl_enabled' => true], 'cannot be changed through the MCP'],
            'not bool' => [['optimize_html' => 'yes'], 'true or false'],
            'heartbeat value' => [['heartbeat_post_interval' => 45], 'one of 0, 15, 30, 60, 90, 120'],
            'heartbeat string' => [['heartbeat_post_interval' => '60'], 'one of'],
            'list' => [[true], 'must be an object'],
        ];
    }

    public function testListItems(): void
    {
        $home = 'https://example.test/';
        $edits = SpeedRules::validateListEdits([
            'excluded_urls' => ['https://example.test/shop/*', '/contact/', '/contact/'],
            'async_javascript_exclude' => ['jquery-core'],
            'excluded_lazy_load_classes' => ['.wp-image-12'],
            'excluded_lazy_load_media_types' => ['lazyload_iframes'],
        ], 'exclude_add', $home);
        $this->assertSame(['/shop/*', '/contact/'], $edits['excluded_urls']);
        $this->assertSame(['jquery-core'], $edits['async_javascript_exclude']);
        $this->assertSame(['wp-image-12'], $edits['excluded_lazy_load_classes']);
        foreach ([
            ['excluded_urls', 'https://other.test/x'],
            ['excluded_urls', '/a b/'],
            ['minify_css_exclude', 'divi style'],
            ['excluded_lazy_load_classes', '1abc'],
            ['excluded_lazy_load_media_types', 'lazyload_everything'],
            ['post_types_exclude', 'Page'],
        ] as [$list, $item]) {
            try {
                SpeedRules::validateItem($list, $item, $home);
                $this->fail($list . ' accepted ' . $item);
            } catch (ToolException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(ToolException::class);
        SpeedRules::validateListEdits(['dns_prefetch_urls' => ['x']], 'exclude_add', $home);
    }

    public function testEditList(): void
    {
        $this->assertSame(['a', 'c', 'd'], SpeedRules::editList(['a', 'b', 'c'], ['d', 'a'], ['b']));
        $this->assertSame([], SpeedRules::editList(['a'], [], ['a']));
    }

    public function testSafeProfileOffSiteGround(): void
    {
        $p = SpeedRules::profile('safe', false, array_keys(SpeedRules::SETTINGS), ['wp-image-5']);
        $this->assertSame(1, $p['changes']['file_caching']);
        $this->assertSame(1, $p['changes']['lazyload_images']);
        $this->assertArrayNotHasKey('enable_cache', $p['changes']);
        $this->assertArrayNotHasKey('webp_support', $p['changes']);
        $this->assertArrayNotHasKey('optimize_css', $p['changes']);
        foreach (['combine_css', 'combine_javascript'] as $never) {
            $this->assertArrayNotHasKey($never, $p['changes']);
        }
        $this->assertSame(['excluded_lazy_load_classes' => ['wp-image-5']], $p['list_add']);
        $this->assertSame(['enable_cache', 'webp_support'], array_column($p['skipped'], 'setting'));
        $this->assertContains('combine_css', array_column($p['manual'], 'setting'));
        $this->assertContains('lazyload_images', $p['test_after']);
        $this->assertNotContains('enable_gzip_compression', $p['test_after']);
    }

    public function testBalancedProfileOnSiteGround(): void
    {
        $present = array_diff(array_keys(SpeedRules::SETTINGS), ['disable_emojis']);
        $p = SpeedRules::profile('balanced', true, $present);
        $this->assertSame(1, $p['changes']['enable_cache']);
        $this->assertSame(1, $p['changes']['webp_support']);
        $this->assertSame(1, $p['changes']['optimize_javascript_async']);
        $this->assertSame(SpeedRules::JQUERY_HANDLES, $p['list_add']['async_javascript_exclude']);
        $this->assertArrayNotHasKey('combine_javascript', $p['changes']);
        $this->assertSame([['setting' => 'disable_emojis', 'reason' => 'does not exist in the installed Speed Optimizer version']], $p['skipped']);
        $this->expectException(ToolException::class);
        SpeedRules::profile('turbo', true, $present);
    }

    public function testDiffAndHash(): void
    {
        $current = ['optimize_html' => 0, 'lazyload_images' => 1, 'heartbeat_post_interval' => null];
        $this->assertSame(
            ['optimize_html' => ['from' => 0, 'to' => 1], 'heartbeat_post_interval' => ['from' => null, 'to' => 60]],
            SpeedRules::diff($current, ['optimize_html' => 1, 'lazyload_images' => 1, 'heartbeat_post_interval' => 60])
        );
        $h = SpeedRules::hash(['b' => 1, 'a' => 0], ['x' => ['1']]);
        $this->assertSame($h, SpeedRules::hash(['a' => 0, 'b' => 1], ['x' => ['1']]), 'key order does not matter');
        $this->assertNotSame($h, SpeedRules::hash(['a' => 1, 'b' => 1], ['x' => ['1']]));
        $this->assertNotSame($h, SpeedRules::hash(['a' => 0, 'b' => 1], ['x' => ['1', '2']]));
        $this->assertSame(16, strlen($h));
    }

    public function testReadValueAndDescribe(): void
    {
        $this->assertSame(1, SpeedRules::readValue('optimize_html', '1'));
        $this->assertSame(0, SpeedRules::readValue('optimize_html', false));
        $this->assertNull(SpeedRules::readValue('heartbeat_frontend_interval', false));
        $this->assertSame(0, SpeedRules::readValue('heartbeat_frontend_interval', '0'));
        $this->assertSame(['a'], SpeedRules::readValue('database_optimization', ['a']));
        $d = SpeedRules::describe(['enable_cache' => 0, 'optimize_html' => 1], false);
        $this->assertFalse($d['caching']['enable_cache']['settable']);
        $this->assertStringContainsString('SiteGround hosting', $d['caching']['enable_cache']['note']);
        $this->assertTrue($d['frontend']['optimize_html']['settable']);
        $this->assertSame(SpeedRules::CAN_BREAK, $d['frontend']['combine_css']['risk']);
        $this->assertStringContainsString('Not found', $d['frontend']['combine_css']['note']);
    }

    public function testFrontendHeartbeatZeroIsAlwaysRefused(): void
    {
        foreach ([false, true] as $confirm) {
            try {
                SpeedRules::validateChanges(['heartbeat_frontend_interval' => 0], $confirm, true);
                $this->fail('accepted');
            } catch (ToolException $e) {
                $this->assertStringContainsString('Divi builder', $e->getMessage());
            }
        }
        $this->assertSame(['heartbeat_frontend_interval' => 60], SpeedRules::validateChanges(['heartbeat_frontend_interval' => 60]));
    }

    public function testOtherHeartbeatZeroNeedsConfirmation(): void
    {
        foreach (['heartbeat_post_interval', 'heartbeat_dashboard_interval'] as $key) {
            try {
                SpeedRules::validateChanges([$key => 0]);
                $this->fail('accepted');
            } catch (ToolException $e) {
                $this->assertStringContainsString('confirm_disable_heartbeat', $e->getMessage());
            }
            $this->assertSame([$key => 0], SpeedRules::validateChanges([$key => 0], true));
        }
    }

    public function testCombiningNeedsConfirmationToSwitchOn(): void
    {
        foreach (['combine_css', 'combine_javascript'] as $key) {
            try {
                SpeedRules::validateChanges([$key => true]);
                $this->fail('accepted');
            } catch (ToolException $e) {
                $this->assertStringContainsString('confirm_can_break_layout', $e->getMessage());
            }
            $this->assertSame([$key => 1], SpeedRules::validateChanges([$key => true], false, true));
            $this->assertSame([$key => 0], SpeedRules::validateChanges([$key => false]));
        }
    }

    public function testSnapshotRestoreSkipsFrontendHeartbeatZero(): void
    {
        $this->assertNotNull(SpeedRules::unsafeToRestore('heartbeat_frontend_interval', 0));
        $this->assertNull(SpeedRules::unsafeToRestore('heartbeat_frontend_interval', 60));
        $this->assertNull(SpeedRules::unsafeToRestore('heartbeat_frontend_interval', null));
        $this->assertNull(SpeedRules::unsafeToRestore('heartbeat_post_interval', 0));
    }

    public function testEffectNeedsFiles(): void
    {
        $this->assertSame(['advanced-cache.php', 'WP_CACHE'], SpeedRules::EFFECT_NEEDS['file_caching']);
        $this->assertSame(['object-cache.php'], SpeedRules::EFFECT_NEEDS['enable_memcached']);
    }

    public function testWpCacheConstantInConfig(): void
    {
        $this->assertTrue(SpeedRules::wpCacheEnabledInConfig("<?php\ndefine( 'WP_CACHE', true ); // Added by SG Optimizer\n"));
        $this->assertTrue(SpeedRules::wpCacheEnabledInConfig("define('WP_CACHE',true);"));
        $this->assertFalse(SpeedRules::wpCacheEnabledInConfig("// define( 'WP_CACHE', true );\n"));
        $this->assertFalse(SpeedRules::wpCacheEnabledInConfig("define( 'WP_CACHE', false );"));
        $this->assertFalse(SpeedRules::wpCacheEnabledInConfig(''));
    }

    public function testEmptyLazyClassesListIsValid(): void
    {
        $this->assertSame([], SpeedRules::lazyClasses([], ''));
        $this->assertSame(['wp-image-1'], SpeedRules::lazyClasses(['.wp-image-1'], ''));
    }

    public function testHtaccessBlocksRemoved(): void
    {
        $before = "# BEGIN WordPress\nrules\n# END WordPress\n<IfModule mod_deflate.c>\nAddOutputFilter x\n</IfModule>\n# BEGIN SG\nx\n# END SG\n";
        $after = "# BEGIN WordPress\nrules\n# END WordPress\n# BEGIN SG\nx\n# END SG\n";
        $this->assertSame(['<IfModule mod_deflate.c>'], SpeedRules::blocksRemoved($before, $after));
        $this->assertSame([], SpeedRules::blocksRemoved($before, $before));
        $this->assertSame(['# BEGIN SG'], SpeedRules::blocksRemoved($before, "# BEGIN WordPress\nrules\n# END WordPress\n<IfModule mod_deflate.c>\nAddOutputFilter x\n</IfModule>\n# BEGIN SG\nCHANGED\n# END SG\n"));
    }
}
