<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\SettingsCatalog as C;
use Divi5Mcp\Seo\YoastSettingsCatalog;
use PHPUnit\Framework\TestCase;

final class SettingsCatalogTest extends TestCase
{
    private function def(string $type, array $more = []): array
    {
        return ['group' => 'g', 'type' => $type, 'what' => 'What it does.'] + $more;
    }

    /** @param mixed $value */
    private function refused(array $def, $value, string $needle): void
    {
        try {
            C::validate('key', $def, $value);
            $this->fail('expected a refusal for ' . json_encode($value));
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
            $this->assertStringContainsString('"key"', $e->getMessage());
        }
    }

    public function testBool(): void
    {
        $def = $this->def(C::BOOL);
        $this->assertTrue(C::validate('key', $def, true));
        $this->assertFalse(C::validate('key', $def, 'false'));
        foreach ([1, 0, 'yes', 'on', null, []] as $bad) {
            $this->refused($def, $bad, 'true or false');
        }
    }

    public function testTextAndTextarea(): void
    {
        $this->assertSame('Een titel', C::validate('key', $this->def(C::TEXT), "  Een\ntitel "));
        $this->assertSame("regel 1\nregel 2", C::validate('key', $this->def(C::TEXTAREA), "regel 1\r\nregel 2\n"));
        $this->refused($this->def(C::TEXT, ['max' => 5]), 'te lang', 'too long');
        $this->refused($this->def(C::TEXT), 12, 'must be text');
        $this->refused($this->def(C::TEXT), "a\x00b", 'control characters');
        $this->assertSame('', C::validate('key', $this->def(C::TEXT), ''));
    }

    public function testUrlAndLists(): void
    {
        $this->assertSame('https://example.test/a', C::validate('key', $this->def(C::URL), ' https://example.test/a '));
        $this->assertSame('', C::validate('key', $this->def(C::URL), ''));
        foreach (['example.test', 'ftp://example.test', 'javascript:alert(1)', 'https://exa mple.test'] as $bad) {
            $this->refused($this->def(C::URL), $bad, 'http');
        }
        $this->assertSame(['https://a.test/x', 'https://b.test/y'], C::validate('key', $this->def(C::URL_LIST), ['https://a.test/x', 'https://b.test/y', 'https://a.test/x']));
        $this->refused($this->def(C::URL_LIST), 'https://a.test', 'must be a list');
        $this->refused($this->def(C::URL_LIST), ['geen url'], 'http');
        $this->refused($this->def(C::URL_LIST), ['a' => 'https://a.test'], 'must be a list');
        $this->assertSame([3, 7], C::validate('key', $this->def(C::ID_LIST), [3, '7', 3]));
        $this->refused($this->def(C::ID_LIST), [0], 'IDs');
    }

    public function testIntEnumIdListHandleCode(): void
    {
        $int = $this->def(C::INT, ['min' => 1, 'max' => 500]);
        $this->assertSame(40, C::validate('key', $int, '40'));
        $this->refused($int, 0, 'between 1 and 500');
        $this->refused($int, 1.5, 'whole number');

        $enum = $this->def(C::ENUM, ['allowed' => ['0', 'category']]);
        $this->assertSame('0', C::validate('key', $enum, 0));
        $this->assertSame('category', C::validate('key', $enum, 'category'));
        $this->refused($enum, 'post_tag', 'must be one of: 0, category');

        $this->assertSame(12, C::validate('key', $this->def(C::ID), '12'));
        $this->assertSame(0, C::validate('key', $this->def(C::ID), 0));
        $this->refused($this->def(C::ID), -1, 'ID');

        $list = $this->def(C::LIST, ['allowed' => ['index', 'noindex', 'nofollow'], 'exclusive' => [['index', 'noindex']]]);
        $this->assertSame(['noindex', 'nofollow'], C::validate('key', $list, ['noindex', 'nofollow', 'noindex']));
        $this->refused($list, ['index', 'noindex'], 'both index and noindex');
        $this->refused($list, ['follow'], 'may only contain');

        $this->assertSame('voorbeeld', C::validate('key', $this->def(C::HANDLE), 'https://x.com/voorbeeld'));
        $this->assertSame('', C::validate('key', $this->def(C::HANDLE), ''));
        $this->refused($this->def(C::HANDLE), 'https://example.test/x', 'account name');

        $this->assertSame('abc-DEF_123', C::validate('key', $this->def(C::CODE), ' abc-DEF_123 '));
        $this->refused($this->def(C::CODE), '<meta name="google-site-verification" content="abc">', 'verification code');
    }

    public function testSame(): void
    {
        $this->assertTrue(C::same($this->def(C::BOOL), true, true));
        $this->assertFalse(C::same($this->def(C::BOOL), true, 'on'));
        $this->assertTrue(C::same($this->def(C::URL), 'https://Example.test', 'https://example.test/'));
        $this->assertTrue(C::same($this->def(C::TEXT), 'A &amp; B', 'A & B'));
        $this->assertTrue(C::same($this->def(C::ENUM, ['allowed' => ['0']]), '0', 0));
        $this->assertTrue(C::same($this->def(C::LIST, ['allowed' => ['a', 'b']]), ['a', 'b'], ['b', 'a']));
        $this->assertFalse(C::same($this->def(C::URL_LIST), ['https://a.test', 'https://b.test'], ['https://b.test', 'https://a.test']), 'the order of a URL list counts');
        $this->assertFalse(C::same($this->def(C::INT), 40, '40'), 'the driver returns typed values');
        $this->assertFalse(C::same($this->def(C::TEXT), 'x', null));
    }

    public function testValidateChangesDiffAndHiding(): void
    {
        $catalog = [
            'enable_xml_sitemap' => $this->def(C::BOOL, ['rec' => true, 'why' => 'Search engines need it.']),
            'noindex-page' => $this->def(C::BOOL, ['risk' => C::RISK_HIDES, 'rec' => false, 'why' => 'Customers must find these.']),
            'robots' => $this->def(C::LIST, ['allowed' => ['index', 'noindex'], 'risk' => C::RISK_HIDES]),
            'name' => $this->def(C::TEXT),
        ];
        $changes = C::validateChanges($catalog, (object) ['enable_xml_sitemap' => 'false', 'noindex-page' => true, 'robots' => ['noindex'], 'name' => 'x'], 'get_seo_settings');
        $this->assertSame(['enable_xml_sitemap' => false, 'noindex-page' => true, 'robots' => ['noindex'], 'name' => 'x'], $changes);
        $current = ['enable_xml_sitemap' => true, 'noindex-page' => false, 'robots' => ['index'], 'name' => 'x'];
        $diff = C::diff($catalog, $current, $changes);
        $this->assertSame(['enable_xml_sitemap', 'noindex-page', 'robots'], array_keys($diff));
        $this->assertSame(['from' => true, 'to' => false], $diff['enable_xml_sitemap']);
        $this->assertSame(['noindex-page', 'robots'], C::hiding($catalog, $diff));
        $this->assertSame([], C::hiding($catalog, C::diff($catalog, ['noindex-page' => true, 'robots' => ['noindex']], ['noindex-page' => false, 'robots' => ['index']])), 'switching it off needs no confirmation');

        foreach ([[null, 'Pass "changes"'], [[], 'Pass "changes"'], [['enable_xml_sitemaps' => true], 'did you mean "enable_xml_sitemap"'], [['licence_key' => 'x'], 'Unknown setting "licence_key"']] as $case) {
            try {
                C::validateChanges($catalog, $case[0], 'get_seo_settings');
                $this->fail('expected a refusal');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($case[1], $e->getMessage());
            }
        }

        $this->assertSame(['enable_xml_sitemap' => ['value' => false, 'recommended' => true, 'reason' => 'Search engines need it.']], C::notRecommended($catalog, ['enable_xml_sitemap' => false, 'noindex-page' => false]));
        $entry = C::entry($catalog['noindex-page'], false);
        $this->assertSame(['value' => false, 'type' => 'bool', 'what' => 'What it does.', 'recommended' => ['value' => false, 'reason' => 'Customers must find these.', 'is_set' => true], 'risk' => 'hides_from_search'], $entry);
        $this->assertNull(C::entry($catalog['name'], 'x')['recommended']['value']);
        $this->assertSame(['g' => ['enable_xml_sitemap' => true, 'noindex-page' => null, 'robots' => null, 'name' => null]], C::overview($catalog, ['enable_xml_sitemap' => true]));
        $this->assertSame(C::hash('yoast', ['a' => 1, 'b' => 2]), C::hash('yoast', ['b' => 2, 'a' => 1]));
        $this->assertNotSame(C::hash('yoast', ['a' => 1]), C::hash('rankmath', ['a' => 1]));
        $this->assertNotSame(C::hash('yoast', ['a' => 1]), C::hash('yoast', ['a' => 2]));
    }

    /** @param array<string, array<string, mixed>> $catalog @param array<string, string> $groups */
    public static function assertCatalog(TestCase $t, array $catalog, array $groups): void
    {
        $types = array_keys(C::TYPE_HINTS);
        foreach ($catalog as $key => $def) {
            $t->assertArrayHasKey($def['group'], $groups, "$key: its group has a title");
            $t->assertContains($def['type'], $types, "$key: a known type");
            $t->assertNotSame('', trim((string) $def['what']), "$key says what it does");
            $t->assertTrue(isset($def['why']) && trim((string) $def['why']) !== '', "$key gives a reason or what to fill in");
            if ($def['type'] === C::ENUM || $def['type'] === C::LIST) {
                $t->assertNotEmpty($def['allowed'], "$key lists its allowed values");
            }
            if (array_key_exists('rec', $def)) {
                $t->assertSame($def['rec'], C::validate($key, $def, $def['rec']), "$key: the recommended value is a valid value");
            }
            // Nothing that looks like a secret may be settable.
            $t->assertSame(0, preg_match('/(secret|token|password(?!_protected)|api_?key|licen[cs]e|oauth)/i', $key), "$key must not be a secret");
            if (isset($def['risk']) && $def['risk'] === C::RISK_HIDES && array_key_exists('rec', $def)) {
                $t->assertTrue(in_array($def['type'], [C::BOOL, C::LIST], true));
            }
        }
    }

    public function testYoastCatalog(): void
    {
        $postTypes = [
            'post' => ['label' => 'Posts', 'archive' => false, 'taxonomies' => ['category', 'post_tag', 'post_format']],
            'page' => ['label' => 'Pages', 'archive' => false, 'taxonomies' => []],
            'attachment' => ['label' => 'Media', 'archive' => false, 'taxonomies' => []],
            'project' => ['label' => 'Projects', 'archive' => true, 'taxonomies' => ['project_category']],
        ];
        $taxonomies = ['category' => ['label' => 'Categories'], 'post_tag' => ['label' => 'Tags'], 'post_format' => ['label' => 'Formats'], 'project_category' => ['label' => 'Project categories']];
        $catalog = YoastSettingsCatalog::build($postTypes, $taxonomies);
        self::assertCatalog($this, $catalog, YoastSettingsCatalog::GROUPS);
        $this->assertSame(array_keys(YoastSettingsCatalog::GROUPS), array_values(array_unique(array_column($catalog, 'group'))), 'every group is used, in the order of the screens');

        // per post type and taxonomy
        foreach (['title-page', 'metadesc-page', 'noindex-page', 'display-metabox-pt-page', 'schema-page-type-page', 'schema-article-type-page', 'title-project', 'title-ptarchive-project', 'noindex-ptarchive-project', 'title-tax-category', 'noindex-tax-post_tag', 'taxonomy-category-ptparent', 'post_types-post-maintax', 'post_types-project-maintax'] as $key) {
            $this->assertArrayHasKey($key, $catalog);
        }
        $this->assertArrayNotHasKey('title-ptarchive-post', $catalog, 'built-in types have no archive settings');
        $this->assertArrayNotHasKey('post_types-page-maintax', $catalog, 'a type without taxonomies has no breadcrumb taxonomy');
        $this->assertSame(['0', 'category', 'post_tag', 'post_format'], $catalog['post_types-post-maintax']['allowed']);
        $this->assertSame(['0', 'post', 'page', 'project'], $catalog['taxonomy-category-ptparent']['allowed']);

        // recommendations for a local business
        $this->assertFalse($catalog['noindex-page']['rec']);
        $this->assertTrue($catalog['noindex-tax-post_tag']['rec']);
        $this->assertTrue($catalog['enable_xml_sitemap']['rec']);
        $this->assertSame('company', $catalog['company_or_person']['rec']);
        $this->assertSame(C::RISK_HIDES, $catalog['noindex-page']['risk']);
        $this->assertSame(C::RISK_URLS, $catalog['stripcategorybase']['risk']);
        $this->assertSame('company_logo', $catalog['company_logo_id']['pair']);

        // verification codes are settable; secrets, account connections and Premium settings are not
        foreach (['googleverify', 'msverify', 'pinterestverify'] as $key) {
            $this->assertSame(C::CODE, $catalog[$key]['type']);
        }
        foreach (['index_now_key', 'enable_index_now', 'myyoast-oauth', 'semrush_tokens', 'wincher_tokens', 'tracking', 'enable_ai_generator', 'enable_link_suggestions', 'social-title-page', 'version', 'site_type', 'mastodon_url', 'deny_gptbot_crawling', 'deny_ccbot_crawling', 'deny_google_extended_crawling'] as $key) {
            $this->assertArrayNotHasKey($key, $catalog);
        }
        $reasons = json_encode(YoastSettingsCatalog::notSettable());
        foreach (['Premium', 'secrets', 'index_now_key', 'tracking', 'redirects', 'set_site_identity'] as $needle) {
            $this->assertStringContainsString($needle, $reasons);
        }

        // without custom types the dynamic part shrinks, the fixed part stays
        $small = YoastSettingsCatalog::build(['page' => ['label' => 'Pages']], []);
        $this->assertArrayHasKey('title-page', $small);
        $this->assertArrayNotHasKey('title-tax-category', $small);
        $this->assertArrayHasKey('stripcategorybase', $small);
    }
}
