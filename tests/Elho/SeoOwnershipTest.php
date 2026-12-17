<?php
namespace Divi5Mcp\Tests\Elho;

use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\SeoOwnership;
use Divi5Mcp\Elho\SiteRules;
use PHPUnit\Framework\TestCase;

final class SeoOwnershipTest extends TestCase
{
    const NONE = ['active' => false, 'id' => null, 'name' => null];
    const YOAST = ['active' => true, 'id' => 'yoast', 'name' => 'Yoast SEO'];
    const AIOSEO = ['active' => true, 'id' => 'aioseo', 'name' => 'All in One SEO'];
    const RANKMATH = ['active' => true, 'id' => 'rankmath', 'name' => 'Rank Math'];

    private function page(array $over = []): array
    {
        return $over + ['meta_description' => 'Elho description', 'canonical' => '', 'og_title' => 'Elho title', 'og_description' => '', 'og_image' => 5] + PageRules::DEFAULTS;
    }

    private function tags(array $page, array $provider, array $site = [], array $more = []): array
    {
        return SeoOwnership::tags($more + ['page' => $page, 'defaults' => $site + SiteRules::state([], 'no'), 'provider' => $provider, 'valid_images' => [5 => true, 6 => true]]);
    }

    /** @return array<string, string> tag => printed_by */
    private function who(array $result): array
    {
        return array_map(static function (array $tag): string {
            return $tag['printed_by'];
        }, $result['tags']);
    }

    public function testProviderDetectionFollowsThePlugin(): void
    {
        $this->assertSame(['active' => false, 'id' => null, 'name' => null, 'uncertain' => []], SeoOwnership::provider([], ['divi5-mcp/divi5-mcp.php']));
        $this->assertSame('yoast', SeoOwnership::provider(['yoast' => true], [])['id']);
        $this->assertSame('rankmath', SeoOwnership::provider(['yoast' => false, 'rankmath' => true], [])['id']);
        // Not loaded, but in the list of active plugins.
        $this->assertSame('All in One SEO', SeoOwnership::provider([], ['all-in-one-seo-pack/all_in_one_seo_pack.php'])['name']);
        $this->assertSame('seopress', SeoOwnership::provider([], ['wp-seopress/seopress.php'])['id']);
        $this->assertSame('tsf', SeoOwnership::provider([], ['autodescription/autodescription.php'])['id']);
        $this->assertSame('yoast', SeoOwnership::provider([], ['WordPress-SEO/wp-seo.php'])['id']);
        // Site Kit only counts where WordPress has is_plugin_active() loaded: reported, not counted.
        $siteKit = SeoOwnership::provider([], ['google-site-kit/google-site-kit.php', 'header-footer-code-manager/header-footer-code-manager.php']);
        $this->assertFalse($siteKit['active']);
        $this->assertSame(['Site Kit by Google', 'Header Footer Code Manager'], $siteKit['uncertain']);
        $this->assertSame([], SeoOwnership::provider(['yoast' => true], ['google-site-kit/google-site-kit.php'])['uncertain']);
    }

    public function testEffectiveMode(): void
    {
        $this->assertSame('auto', SeoOwnership::effectiveMode('auto', 'auto'));
        $this->assertSame('always', SeoOwnership::effectiveMode('auto', 'always'));
        $this->assertSame('never', SeoOwnership::effectiveMode('never', 'always'));
        $this->assertSame('always', SeoOwnership::effectiveMode('always', 'never'));
        $this->assertSame('auto', SeoOwnership::effectiveMode('auto', 'nonsense'));
    }

    public function testWithoutAnSeoPluginElhoPrintsItsTags(): void
    {
        $result = $this->tags($this->page(), self::NONE);
        $this->assertTrue($result['elho_prints_seo_tags']);
        $this->assertNull($result['seo_plugin']);
        $this->assertSame([
            'meta_description' => 'elho',
            'canonical' => 'elho_and_wordpress',
            'robots' => 'wordpress',
            'og_title' => 'elho',
            'og_description' => 'nobody',
            'og_image' => 'elho',
        ], $this->who($result));
        $this->assertSame('page', $result['tags']['meta_description']['elho_value_from']);
        // No explicit canonical: both tags carry the page address, so there is no warning.
        $this->assertSame([], $result['warnings']);
        $this->assertStringContainsString('the address of the page', $result['tags']['canonical']['explanation']);
    }

    public function testAnExplicitCanonicalWithoutAnSeoPluginGivesTwoDifferentTags(): void
    {
        $result = $this->tags($this->page(['canonical' => 'https://example.test/other/']), self::NONE);
        $this->assertSame('elho_and_wordpress', $result['tags']['canonical']['printed_by']);
        $this->assertStringContainsString('They differ', $result['tags']['canonical']['explanation']);
        $this->assertStringContainsString('two different canonical tags', $result['warnings'][0]);
        // The site default counts the same way.
        $default = $this->tags($this->page(), self::NONE, ['canonical' => 'https://example.test/one/']);
        $this->assertSame('site default', $default['tags']['canonical']['elho_value_from']);
        $this->assertNotSame([], $default['warnings']);
    }

    public function testSiteDefaultsFillEmptyPageValues(): void
    {
        $result = $this->tags($this->page(['meta_description' => '', 'og_image' => 0]), self::NONE, ['meta_description' => 'Default text', 'og_image' => 6, 'og_description' => 'Default social']);
        $this->assertSame(['Default text', 'site default', 'elho'], [$result['tags']['meta_description']['elho_value'], $result['tags']['meta_description']['elho_value_from'], $result['tags']['meta_description']['printed_by']]);
        $this->assertSame(['6', 'site default', 'elho'], [$result['tags']['og_image']['elho_value'], $result['tags']['og_image']['elho_value_from'], $result['tags']['og_image']['printed_by']]);
        $this->assertSame('elho', $result['tags']['og_description']['printed_by']);
    }

    public function testWithAnSeoPluginInAutoModeThePluginPrints(): void
    {
        $result = $this->tags($this->page(['robots' => 'noindex,follow', 'canonical' => 'https://example.test/x/']), self::YOAST);
        $this->assertFalse($result['elho_prints_seo_tags']);
        $this->assertSame('Yoast SEO', $result['seo_plugin']);
        $this->assertSame(['seo_plugin'], array_values(array_unique($this->who($result))));
        $this->assertStringContainsString('only used as its content when the page has no description in Yoast SEO', $result['tags']['meta_description']['explanation']);
        $this->assertStringContainsString('Elho hands it the address of this page setting', $result['tags']['canonical']['explanation']);
        // The page's own noindex makes the plugin add its fallback canonical.
        $this->assertStringContainsString('data-elho-canonical-fallback', $result['tags']['canonical']['explanation']);
        $this->assertStringContainsString('second canonical tag', implode(' ', $result['warnings']));
        $this->assertStringContainsString('stored but not printed', $result['tags']['robots']['explanation']);
        $this->assertStringContainsString('featured image (this page has none)', $result['tags']['og_image']['explanation']);
    }

    public function testAllInOneSeoGetsNothingFromElho(): void
    {
        $result = $this->tags($this->page(['canonical' => 'https://example.test/x/']), self::AIOSEO);
        $this->assertStringContainsString('stored but not printed (Elho has no hook for All in One SEO)', $result['tags']['canonical']['explanation']);
        $this->assertStringContainsString('The Elho text is stored but not printed', $result['tags']['meta_description']['explanation']);
        $this->assertStringContainsString('The Elho image is stored but not printed', $result['tags']['og_image']['explanation']);
        $rank = $this->tags($this->page(), self::RANKMATH);
        $this->assertStringContainsString('The Elho text is stored but not printed', $rank['tags']['meta_description']['explanation']);
        $this->assertStringContainsString('When Rank Math has no image', $rank['tags']['og_image']['explanation']);
    }

    public function testAlwaysNextToAnSeoPluginDoublesTheTags(): void
    {
        $result = $this->tags($this->page(['seo_override' => 'always', 'robots' => 'index,follow']), self::YOAST);
        $this->assertTrue($result['elho_prints_seo_tags']);
        $this->assertSame(['page' => 'always', 'site_default' => 'auto', 'effective' => 'always'], $result['mode']);
        $this->assertSame([
            'meta_description' => 'elho_and_seo_plugin',
            'canonical' => 'elho_and_seo_plugin',
            'robots' => 'elho_and_seo_plugin',
            'og_title' => 'elho_and_seo_plugin',
            'og_description' => 'seo_plugin',
            'og_image' => 'elho_and_seo_plugin',
        ], $this->who($result));
        $this->assertStringContainsString('which Elho also fills with this text', $result['tags']['meta_description']['explanation']);
        $this->assertStringContainsString('both print SEO tags', implode(' ', $result['warnings']));
        // The site-wide switch does the same for a page without its own.
        $site = $this->tags($this->page(), self::AIOSEO, ['provider_mode' => 'always']);
        $this->assertSame('always', $site['mode']['effective']);
        $this->assertStringContainsString('with the text stored there', $site['tags']['meta_description']['explanation']);
    }

    public function testNeverSwitchesElhoOff(): void
    {
        $result = $this->tags($this->page(['seo_override' => 'never', 'canonical' => 'https://example.test/x/']), self::NONE);
        $this->assertFalse($result['elho_prints_seo_tags']);
        $this->assertSame(['meta_description' => 'nobody', 'canonical' => 'wordpress', 'robots' => 'wordpress', 'og_title' => 'nobody', 'og_description' => 'nobody', 'og_image' => 'nobody'], $this->who($result));
        // With an SEO plugin and the page set to never, the canonical is not handed over either.
        $yoast = $this->tags($this->page(['seo_override' => 'never', 'canonical' => 'https://example.test/x/']), self::YOAST);
        $this->assertStringContainsString('prints the tag with its own address', $yoast['tags']['canonical']['explanation']);
    }

    public function testRobotsOnlyUsesThePagesOwnValue(): void
    {
        $result = $this->tags($this->page(['robots' => 'noindex,nofollow']), self::NONE, ['robots' => 'index,follow']);
        $this->assertSame(['elho', 'noindex,nofollow'], [$result['tags']['robots']['printed_by'], $result['tags']['robots']['elho_value']]);
        $this->assertStringContainsString('site-wide default robots value is stored but never printed', $result['tags']['robots']['explanation']);
        $default = $this->tags($this->page(), self::NONE, ['robots' => 'noindex,follow']);
        $this->assertSame(['wordpress', ''], [$default['tags']['robots']['printed_by'], $default['tags']['robots']['elho_value']]);
    }

    public function testAMissingImageIsNotPrinted(): void
    {
        $result = $this->tags($this->page(['og_image' => 99]), self::NONE);
        $this->assertSame('nobody', $result['tags']['og_image']['printed_by']);
        $this->assertStringContainsString('attachment 99, which is not an image', implode(' ', $result['warnings']));
    }

    public function testADiscouragedSiteGetsTheFallbackCanonical(): void
    {
        $result = $this->tags($this->page(['seo_override' => 'never']), self::NONE, [], ['search_engines_discouraged' => true]);
        $this->assertStringContainsString('data-elho-canonical-fallback', $result['tags']['canonical']['explanation']);
        $this->assertStringContainsString('next to the one of WordPress', implode(' ', $result['warnings']));
    }

    public function testWriteWarnings(): void
    {
        $yoast = $this->tags($this->page(), self::YOAST);
        $warnings = SeoOwnership::writeWarnings(['meta_description', 'og_description', 'robots'], $yoast);
        $this->assertCount(1, $warnings, 'only a value that is set and printed elsewhere warns');
        $this->assertStringContainsString('meta_description: Yoast SEO prints the tag', $warnings[0]);
        $this->assertStringContainsString('set_seo', $warnings[0]);
        // Elho prints its own description: nothing to warn about.
        $this->assertSame([], SeoOwnership::writeWarnings(['meta_description', 'og_title'], $this->tags($this->page(), self::NONE)));
        $always = SeoOwnership::writeWarnings(['og_title'], $this->tags($this->page(['seo_override' => 'always']), self::YOAST));
        $this->assertStringContainsString('Two og:title tags', $always[0]);
        $never = SeoOwnership::writeWarnings(['og_title'], $this->tags($this->page(['seo_override' => 'never']), self::NONE));
        $this->assertStringContainsString('switched off for this page', $never[0]);
    }

    public function testDifferences(): void
    {
        $this->assertSame([], SeoOwnership::differences(['meta_description' => 'Same', 'canonical' => 'https://example.test/a'], ['meta_description' => 'Same', 'canonical' => 'https://example.test/a/', 'og_title' => 'Only there']));
        $this->assertSame(
            [['field' => 'meta_description', 'elho' => 'One', 'seo_plugin' => 'Two'], ['field' => 'og_title', 'elho' => 'A', 'seo_plugin' => 'B']],
            SeoOwnership::differences(['meta_description' => 'One', 'og_title' => 'A', 'og_description' => ''], ['meta_description' => 'Two', 'og_title' => 'B', 'og_description' => 'x'])
        );
    }
}
