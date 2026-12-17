<?php
namespace Divi5Mcp\Tests\Elho;

use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\SiteRules;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class PageAndSiteRulesTest extends TestCase
{
    private function refused(callable $call, string $needle): void
    {
        try {
            $call();
            $this->fail('expected a refusal containing: ' . $needle);
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testAPageWithoutMetaHasTheDefaults(): void
    {
        $state = PageRules::state([]);
        $this->assertSame(PageRules::DEFAULTS, $state);
        $this->assertTrue(PageRules::isEmpty($state));
        $this->assertSame(16, strlen(PageRules::hash($state)));
    }

    public function testStateReadsWhatThePluginStores(): void
    {
        $state = PageRules::state([
            '_elho_page_meta_description' => 'Stucwerk in de regio.',
            '_elho_page_robots' => 'noindex,follow',
            '_elho_page_seo_override' => 'always',
            '_elho_page_canonical' => 'https://example.test/a/',
            '_elho_page_og_image' => '12',
            '_elho_page_design_style' => 'editorial',
            '_elho_page_design_override' => 'on',
            '_elho_page_mobile_image_id' => 7,
            '_elho_page_head_code' => '<meta name="x" content="y">',
            '_elho_page_image_rules' => [
                ['attachment_id' => 12, 'fetchpriority' => 'high', 'loading' => 'eager', 'decoding' => 'async', 'preload' => 'yes'],
                ['attachment_id' => '13', 'fetchpriority' => 'weird', 'preload' => 'no'],
                'not a rule',
            ],
        ]);
        $this->assertSame('Stucwerk in de regio.', $state['meta_description']);
        $this->assertSame('noindex,follow', $state['robots']);
        $this->assertSame('always', $state['seo_override']);
        $this->assertSame(12, $state['og_image']);
        $this->assertSame('editorial', $state['design_style']);
        $this->assertTrue($state['design_override']);
        $this->assertSame(7, $state['mobile_image_id']);
        $this->assertSame('<meta name="x" content="y">', $state['head_code']);
        $this->assertSame([
            ['attachment_id' => 12, 'fetchpriority' => 'high', 'loading' => 'eager', 'decoding' => 'async', 'preload' => true],
            ['attachment_id' => 13, 'fetchpriority' => 'auto', 'loading' => 'default', 'decoding' => 'default', 'preload' => false],
        ], $state['image_rules']);
        $this->assertFalse(PageRules::isEmpty($state));
        $this->assertSame([12 => ['og_image', 'image_rules[0]'], 7 => ['mobile_image_id'], 13 => ['image_rules[1]']], PageRules::attachments($state));
        // Unknown stored values fall back like the plugin's own reading.
        $odd = PageRules::state(['_elho_page_robots' => 'nonsense', '_elho_page_seo_override' => 'x', '_elho_page_design_override' => 'yes', '_elho_page_og_image' => '0']);
        $this->assertSame(['default', 'auto', false, 0], [$odd['robots'], $odd['seo_override'], $odd['design_override'], $odd['og_image']]);
    }

    public function testRulesAreStoredInThePluginsShape(): void
    {
        $rules = PageRules::rules([['attachment_id' => 5, 'preload' => true], ['attachment_id' => 6, 'loading' => 'lazy']]);
        $this->assertSame([
            ['attachment_id' => 5, 'fetchpriority' => 'auto', 'loading' => 'default', 'decoding' => 'default', 'preload' => 'yes'],
            ['attachment_id' => 6, 'fetchpriority' => 'auto', 'loading' => 'lazy', 'decoding' => 'default', 'preload' => 'no'],
        ], PageRules::rulesForStorage($rules));
        $this->assertSame($rules, PageRules::storedRules(PageRules::rulesForStorage($rules)));
        $this->assertSame([], PageRules::rules([]));
    }

    public function testChangesAreTyped(): void
    {
        $changes = PageRules::changes((object) [
            'meta_description' => '  Een tekst.  ',
            'robots' => 'index,nofollow',
            'canonical' => ' https://example.test/pagina/ ',
            'og_image' => 4,
            'design_style' => 'soft-organic',
            'design_override' => true,
            'mobile_image_id' => 0,
        ], PageRules::settableKeys());
        $this->assertSame(['meta_description' => 'Een tekst.', 'robots' => 'index,nofollow', 'canonical' => 'https://example.test/pagina/', 'og_image' => 4, 'design_style' => 'soft-organic', 'design_override' => true, 'mobile_image_id' => 0], $changes);
        $diff = PageRules::diff(PageRules::DEFAULTS, $changes);
        $this->assertSame(['meta_description', 'robots', 'canonical', 'og_image', 'design_style', 'design_override'], array_keys($diff));
        $this->assertSame(['from' => 0, 'to' => 4], $diff['og_image']);
        $this->assertSame('on', PageRules::persistValue('design_override', true));
        $this->assertSame('off', PageRules::persistValue('design_override', false));
        $this->assertSame('4', PageRules::persistValue('og_image', 4));
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function refusals(): array
    {
        return [
            'no changes' => [[], 'at least one setting'],
            'not an object' => ['robots', 'at least one setting'],
            'unknown setting' => [['title' => 'x'], 'Unknown setting "title"'],
            'code through the settings tool' => [['head_code' => '<script></script>'], 'set_elho_code'],
            'robots value' => [['robots' => 'noindex'], 'must be one of: default | index,follow'],
            'mode value' => [['seo_override' => 'on'], 'auto | never | always'],
            'canonical without scheme' => [['canonical' => 'example.test/a'], 'starting with http:// or https://'],
            'canonical with a space' => [['canonical' => 'https://example.test/a b'], 'without spaces'],
            'canonical javascript' => [['canonical' => 'javascript:alert(1)'], 'starting with http://'],
            'image as text' => [['og_image' => '12'], 'whole number'],
            'negative image' => [['mobile_image_id' => -1], 'whole number'],
            'style with capitals' => [['design_style' => 'Editorial'], 'lower case'],
            'style with a space' => [['design_style' => 'soft organic'], 'lower case'],
            'override as text' => [['design_override' => 'on'], 'true or false'],
            'html in a text' => [['og_title' => 'A <b>title</b>'], 'plain text without HTML'],
            'text not text' => [['meta_description' => ['x']], 'must be text'],
            'text too long' => [['og_description' => str_repeat('a', 1001)], 'at most 1000'],
            'rules not a list' => [['image_rules' => ['attachment_id' => 3]], 'must be a list of rules'],
            'rule not an object' => [['image_rules' => [3]], 'must be an object'],
            'rule without image' => [['image_rules' => [['preload' => true]]], 'attachment_id must be the ID'],
            'rule with unknown key' => [['image_rules' => [['attachment_id' => 3, 'media' => 'x']]], 'unknown key(s) media'],
            'rule twice' => [['image_rules' => [['attachment_id' => 3], ['attachment_id' => 3]]], 'names attachment 3 twice'],
            'rule preload as text' => [['image_rules' => [['attachment_id' => 3, 'preload' => 'yes']]], 'preload must be true or false'],
            'rule priority' => [['image_rules' => [['attachment_id' => 3, 'fetchpriority' => 'urgent']]], 'auto | high | low'],
            'too many rules' => [['image_rules' => array_map(static function (int $i): array {
                return ['attachment_id' => $i];
            }, range(1, 21))], 'at most 20'],
        ];
    }

    /**
     * @dataProvider refusals
     * @param mixed $changes
     */
    public function testEveryBadPageChangeIsRefused($changes, string $needle): void
    {
        $this->refused(static function () use ($changes): void {
            PageRules::changes($changes, PageRules::settableKeys());
        }, $needle);
    }

    public function testCodeKeysAreOnlyAcceptedWhereAllowed(): void
    {
        $this->assertSame(['head_code' => '<meta name="a" content="b">'], PageRules::changes(['head_code' => '<meta name="a" content="b">'], PageRules::CODE_KEYS));
        $this->refused(static function (): void {
            PageRules::changes(['head_code' => 5], PageRules::CODE_KEYS);
        }, 'must be text (HTML)');
        $this->assertNotContains('head_code', PageRules::settableKeys());
        $this->assertSame(['head' => 'head_code', 'body_open' => 'body_open_code', 'footer' => 'footer_code'], PageRules::CODE_ARGS);
    }

    public function testSiteStateAndForm(): void
    {
        $this->assertSame(['provider_mode' => 'auto', 'meta_description' => '', 'robots' => 'default', 'canonical' => '', 'og_title' => '', 'og_description' => '', 'head_code' => '', 'og_image' => 0, 'delete_data_on_uninstall' => false], SiteRules::state(false, 'no'));
        $state = SiteRules::state(['provider_mode' => 'always', 'robots' => 'x', 'og_image' => '9', 'head_code' => '<meta name="a" content="b">', 'extra' => 1], 'yes');
        $this->assertSame('always', $state['provider_mode']);
        $this->assertSame('default', $state['robots']);
        $this->assertSame(9, $state['og_image']);
        $this->assertTrue($state['delete_data_on_uninstall']);
        // The form has the plugin's option keys and nothing else.
        $this->assertSame(['provider_mode', 'meta_description', 'robots', 'canonical', 'og_title', 'og_description', 'head_code', 'og_image'], array_keys(SiteRules::form($state)));
        $this->assertSame(9, SiteRules::form($state)['og_image']);
        $this->assertNotSame(SiteRules::hash($state), SiteRules::hash(SiteRules::state([], 'no')));
        $effect = SiteRules::uninstallEffect();
        $this->assertStringContainsString('quote request', $effect['deleted'][0]);
        $this->assertStringContainsString('oedh_divi5_seo_defaults', $effect['kept'][0]);
    }

    public function testSiteChanges(): void
    {
        $this->assertSame(
            ['provider_mode' => 'never', 'og_image' => 0, 'canonical' => '', 'delete_data_on_uninstall' => false],
            SiteRules::changes(['provider_mode' => 'never', 'og_image' => 0, 'canonical' => '', 'delete_data_on_uninstall' => false])
        );
        $this->assertContains('delete_data_on_uninstall', SiteRules::settableKeys());
        $this->assertNotContains('head_code', SiteRules::settableKeys());
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function siteRefusals(): array
    {
        return [
            'no changes' => [null, 'at least one setting'],
            'unknown' => [['mode' => 'auto'], 'Unknown setting "mode"'],
            'uninstall on' => [['delete_data_on_uninstall' => true], 'enable_elho_uninstall_data_removal'],
            'uninstall as text' => [['delete_data_on_uninstall' => 'no'], 'true or false'],
            'head code' => [['head_code' => '<script></script>'], 'set_elho_code'],
            'version' => [['version' => '9.9.9'], 'written by the plugin itself'],
            'mode' => [['provider_mode' => 'sometimes'], 'auto | never | always'],
            'robots' => [['robots' => 'noindex'], 'must be one of'],
            'image' => [['og_image' => 'x'], 'whole number'],
            'canonical' => [['canonical' => 'ftp://example.test/'], 'starting with http://'],
        ];
    }

    /**
     * @dataProvider siteRefusals
     * @param mixed $changes
     */
    public function testEveryBadSiteChangeIsRefused($changes, string $needle): void
    {
        $this->refused(static function () use ($changes): void {
            SiteRules::changes($changes);
        }, $needle);
    }
}
