<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\RankMathSettingsCatalog;
use Divi5Mcp\Seo\RedirectRules;
use Divi5Mcp\Seo\SettingsCatalog as C;
use PHPUnit\Framework\TestCase;

final class RankMathCatalogTest extends TestCase
{
    private function catalog(): array
    {
        return RankMathSettingsCatalog::build(
            [
                'post' => ['label' => 'Posts', 'archive' => false, 'taxonomies' => ['category', 'post_tag']],
                'page' => ['label' => 'Pages', 'archive' => false, 'taxonomies' => []],
                'attachment' => ['label' => 'Media', 'archive' => false, 'taxonomies' => []],
                'project' => ['label' => 'Projects', 'archive' => true, 'taxonomies' => ['project_category']],
            ],
            ['category' => ['label' => 'Categories'], 'post_tag' => ['label' => 'Tags'], 'project_category' => ['label' => 'Project categories']]
        );
    }

    public function testCatalogIsWellFormed(): void
    {
        $catalog = $this->catalog();
        SettingsCatalogTest::assertCatalog($this, $catalog, RankMathSettingsCatalog::GROUPS);
        $this->assertSame(array_keys(RankMathSettingsCatalog::GROUPS), array_values(array_unique(array_column($catalog, 'group'))), 'every group is used, in the order of the screens');
        foreach ($catalog as $key => $def) {
            $this->assertContains($def['opt'], ['general', 'titles', 'sitemap', 'module'], "$key: a Rank Math option");
            $this->assertContains($def['field'], ['toggle', 'text', 'textarea', 'select', 'checkboxlist', 'number', 'module'], "$key: a Rank Math field type");
            $this->assertArrayHasKey('def', $def, "$key: the value used while nothing is stored");
            if ($def['opt'] !== 'module') {
                $this->assertSame($def['def'], C::validate($key, $def, $def['def']), "$key: the default is a valid value");
            }
        }
        $this->assertGreaterThan(180, count($catalog));
    }

    public function testModulesAndDynamicKeys(): void
    {
        $catalog = $this->catalog();
        foreach (['module_sitemap', 'module_redirections', 'module_local-seo', 'module_404-monitor', 'module_rich-snippet'] as $key) {
            $this->assertSame('module', $catalog[$key]['opt']);
            $this->assertSame(C::BOOL, $catalog[$key]['type']);
        }
        $this->assertSame('redirections', $catalog['module_redirections']['module_id']);
        $this->assertTrue($catalog['module_sitemap']['rec']);
        // Modules that need an account, and PRO modules, are not switches of this tool.
        foreach (['module_analytics', 'module_content-ai', 'module_ai-visibility', 'module_news-sitemap', 'module_video-sitemap', 'module_link-genius'] as $key) {
            $this->assertArrayNotHasKey($key, $catalog);
        }
        foreach (['pt_page_title', 'pt_page_robots', 'pt_post_primary_taxonomy', 'pt_project_archive_title', 'tax_category_title', 'tax_post_tag_robots', 'pt_page_sitemap', 'tax_category_sitemap', 'pt_attachment_sitemap'] as $key) {
            $this->assertArrayHasKey($key, $catalog);
        }
        $this->assertArrayNotHasKey('pt_post_archive_title', $catalog);
        $this->assertArrayNotHasKey('pt_page_primary_taxonomy', $catalog);
        $this->assertArrayNotHasKey('pt_attachment_add_meta_box', $catalog);
        $this->assertSame(['off', 'category', 'post_tag'], $catalog['pt_post_primary_taxonomy']['allowed']);
        $this->assertSame(['post', 'page', 'project'], $catalog['llms_post_types']['allowed']);

        // settings of a module carry its id, so they are only offered while it is on
        $this->assertSame('redirections', $catalog['redirections_fallback']['module']);
        $this->assertSame('sitemap', $catalog['pt_page_sitemap']['module']);
        $this->assertSame('local-seo', $catalog['phone']['module']);
        $this->assertArrayNotHasKey('module', $catalog['knowledgegraph_name']);
    }

    public function testRisksRecommendationsAndSecrets(): void
    {
        $catalog = $this->catalog();
        $this->assertSame(C::RISK_HIDES, $catalog['robots_global']['risk']);
        $this->assertSame(['index'], $catalog['robots_global']['rec']);
        $this->assertSame(['noindex'], $catalog['tax_post_tag_robots']['rec']);
        $this->assertSame(C::RISK_URLS, $catalog['strip_category_base']['risk']);
        $this->assertSame('company', $catalog['knowledgegraph_type']['rec']);
        $this->assertSame('default', $catalog['redirections_fallback']['rec']);
        $this->assertSame('knowledgegraph_logo', $catalog['knowledgegraph_logo_id']['pair']);
        $this->assertTrue($catalog['social_additional_profiles']['lines']);
        $this->assertSame(C::CODE, $catalog['google_verify']['type']);

        // a robots list that hides content needs a confirmation; index and noindex exclude each other
        $diff = C::diff($catalog, ['pt_page_robots' => ['index']], ['pt_page_robots' => ['noindex', 'nofollow']]);
        $this->assertSame(['pt_page_robots'], C::hiding($catalog, $diff));
        $this->expectException(\InvalidArgumentException::class);
        try {
            foreach (['facebook_secret', 'maps_api_key', 'indexnow_api_key', 'htaccess_content', 'robots_txt_content', 'usage_tracking', 'setup_mode', 'local_address', 'opening_hours'] as $key) {
                $this->assertArrayNotHasKey($key, $catalog);
            }
            $reasons = json_encode(RankMathSettingsCatalog::notSettable());
            foreach (['facebook_secret', 'indexnow_api_key', 'PRO', 'htaccess', 'set_site_file', 'set_business_profile', 'account'] as $needle) {
                $this->assertStringContainsString($needle, $reasons);
            }
        } catch (\Throwable $e) {
            $this->fail($e->getMessage());
        }
        C::validate('pt_page_robots', $catalog['pt_page_robots'], ['index', 'noindex']);
    }

    public function testRedirectSourceAndComparison(): void
    {
        $this->assertSame('oude-pagina', RedirectRules::source('/oude-pagina', 'example.nl'));
        $this->assertSame('diensten/oud/', RedirectRules::source('https://www.example.nl/diensten/oud/', 'example.nl'));
        $this->assertSame('oud?x=1', RedirectRules::source('oud?x=1', 'example.nl'));
        foreach (['', '/', 'https://example.nl/', 'https://elders.test/pagina', "a\nb", 'a"b'] as $bad) {
            try {
                RedirectRules::source($bad, 'example.nl');
                $this->fail('expected a refusal for ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('"source"', $e->getMessage());
            }
        }
        $this->assertSame('exact', RedirectRules::comparison('exact', 'a'));
        $this->assertSame('start', RedirectRules::comparison('start', 'oude-map'));
        foreach ([['regex', 'oud', 'Regular expression'], ['fuzzy', 'oud', 'must be one of'], ['contains', 'ab', 'at least 4'], ['start', '/wp/', 'at least 4']] as $case) {
            try {
                RedirectRules::comparison($case[0], $case[1]);
                $this->fail('expected a refusal');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($case[2], $e->getMessage());
            }
        }
    }

    public function testRedirectNeverCatchesProtectedPaths(): void
    {
        foreach ([
            ['wp-admin', 'exact'], ['wp-admin/options.php', 'exact'], ['wp-login.php', 'exact'], ['wp-json', 'exact'], ['wp-json/wp/v2/posts', 'exact'],
            ['wp-json/divi5-mcp/v1/mcp', 'exact'], ['WP-ADMIN', 'exact'], ['admin', 'contains'], ['wp-j', 'start'], ['.php', 'end'], ['json', 'contains'],
            ['wp-content/uploads/2026/logo.png', 'exact'], ['robots.txt', 'exact'], ['index.php', 'exact'], ['sitemap', 'start'], ['login', 'contains'], ['mcp', 'end'],
        ] as $case) {
            $this->assertNotNull(RedirectRules::protectedMatch($case[0], $case[1]), json_encode($case) . ' must be refused');
        }
        $this->assertSame('/api', RedirectRules::protectedMatch('api', 'exact', ['api']), 'a custom REST prefix is protected too');
        foreach ([['oude-pagina', 'exact'], ['diensten/tegels', 'start'], ['oud-', 'contains'], ['-2019', 'end'], ['administratie', 'exact'], ['contact', 'exact']] as $case) {
            $this->assertNull(RedirectRules::protectedMatch($case[0], $case[1]), json_encode($case) . ' is an ordinary path');
        }
    }

    public function testRedirectCodeDestinationLoopAndStatus(): void
    {
        $this->assertSame(301, RedirectRules::code('301'));
        $this->assertSame(410, RedirectRules::code(410));
        foreach ([200, '303', 'x', null, 301.5] as $bad) {
            try {
                RedirectRules::code($bad);
                $this->fail('expected a refusal for ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('"code"', $e->getMessage());
            }
        }
        $this->assertSame('/nieuw/', RedirectRules::destination(' /nieuw/ ', 301));
        $this->assertSame('https://elders.test/x', RedirectRules::destination('https://elders.test/x', 302));
        $this->assertSame('', RedirectRules::destination('/wordt-genegeerd/', 410));
        foreach (['', 'nieuw', 'javascript:alert(1)', '//elders.test', 'ftp://x.test/a'] as $bad) {
            try {
                RedirectRules::destination($bad, 301);
                $this->fail('expected a refusal for ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('"destination"', $e->getMessage());
            }
        }
        $this->assertTrue(RedirectRules::loops('oud', 'exact', '/oud/', 'example.nl'));
        $this->assertTrue(RedirectRules::loops('oud', 'exact', 'https://www.example.nl/oud?x=1', 'example.nl'));
        $this->assertTrue(RedirectRules::loops('dienst', 'start', '/diensten/', 'example.nl'));
        $this->assertFalse(RedirectRules::loops('oud', 'exact', '/nieuw/', 'example.nl'));
        $this->assertFalse(RedirectRules::loops('oud', 'exact', 'https://elders.test/oud', 'example.nl'));
        $this->assertFalse(RedirectRules::loops('oud', 'exact', '', 'example.nl'));
        $this->assertSame('inactive', RedirectRules::status('inactive'));
        $this->expectException(\InvalidArgumentException::class);
        RedirectRules::status('trashed');
    }
}
