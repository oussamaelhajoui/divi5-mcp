<?php
namespace Divi5Mcp\Tests\Translate;

use Divi5Mcp\Translate\TrpSettings;
use PHPUnit\Framework\TestCase;

final class TrpSettingsTest extends TestCase
{
    /** The owner's situation: TranslatePress just activated on a Dutch site, default en_US, no other language. */
    private function fresh(): array
    {
        return [
            'default-language' => 'en_US',
            'translation-languages' => ['en_US'],
            'publish-languages' => ['en_US'],
            'native_or_english_name' => 'english_name',
            'add-subdirectory-to-default-language' => 'no',
            'force-language-to-custom-links' => 'yes',
            'trp-ls-floater' => 'yes',
            'shortcode-options' => 'flags-full-names',
            'menu-options' => 'flags-full-names',
            'floater-options' => 'flags-full-names',
            'floater-position' => 'bottom-right',
            'floater-color' => 'dark',
            'trp-ls-show-poweredby' => 'no',
            'url-slugs' => ['en_US' => 'en', ''],
        ];
    }

    private function switcher(): array
    {
        $lc = ['position' => 'bottom-right', 'languageNames' => 'full', 'flagIconPosition' => 'before'];
        return [
            'floater' => ['enabled' => true, 'type' => 'dropdown', 'oppositeLanguage' => false, 'showPoweredBy' => false, 'layoutCustomizer' => ['desktop' => $lc, 'mobile' => $lc]],
            'shortcode' => ['oppositeLanguage' => false, 'layoutCustomizer' => ['desktop' => $lc, 'mobile' => $lc]],
            'menu' => ['layoutCustomizer' => ['desktop' => $lc, 'mobile' => $lc]],
        ];
    }

    private function known(): array
    {
        return ['en_US', 'en_GB', 'nl_NL', 'nl_BE', 'de_DE', 'fr_FR'];
    }

    public function testDefaultChangeKeepsOldDefaultAsAdditionalLanguage(): void
    {
        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['default_language' => 'nl_NL'], $this->known(), 1);
        $this->assertTrue($p['default_changed']);
        $this->assertSame('en_US', $p['old_default']);
        $this->assertSame('nl_NL', $p['trp']['default-language']);
        $this->assertSame(['nl_NL', 'en_US'], $p['trp']['translation-languages']);
        $this->assertSame(['nl_NL', 'en_US'], $p['trp']['publish-languages']);
        $this->assertSame(['nl_NL' => 'nl', 'en_US' => 'en'], $p['trp']['url-slugs'], 'the stray "" entry is dropped, the new language gets "nl"');
    }

    public function testFreeLimitRefusesASecondAdditionalLanguage(): void
    {
        $trp = $this->fresh();
        $trp['translation-languages'] = ['en_US', 'nl_NL'];
        $trp['url-slugs'] = ['en_US' => 'en', 'nl_NL' => 'nl'];
        try {
            TrpSettings::apply($trp, $this->switcher(), false, ['add_languages' => ['de_DE']], $this->known(), 1);
            $this->fail('expected refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('allows 1 additional language', $e->getMessage());
            $this->assertStringContainsString('free edition', $e->getMessage());
        }
        // swapping one language for another stays within the limit
        $p = TrpSettings::apply($trp, $this->switcher(), false, ['add_languages' => ['de_DE'], 'remove_languages' => ['nl_NL']], $this->known(), 1);
        $this->assertSame(['en_US', 'de_DE'], $p['trp']['translation-languages']);
        $this->assertSame(['nl_NL'], $p['removed']);
        $this->assertArrayNotHasKey('nl_NL', $p['trp']['url-slugs']);
        // a paid edition with a higher limit allows it
        $p = TrpSettings::apply($trp, $this->switcher(), false, ['add_languages' => ['de_DE']], $this->known(), 5);
        $this->assertSame(['en_US', 'nl_NL', 'de_DE'], $p['trp']['translation-languages']);
    }

    public function testDefaultChangeToANewLanguageCountsAgainstTheLimit(): void
    {
        $trp = $this->fresh();
        $trp['translation-languages'] = ['en_US', 'nl_NL'];
        $this->expectException(\InvalidArgumentException::class);
        TrpSettings::apply($trp, $this->switcher(), false, ['default_language' => 'de_DE'], $this->known(), 1);
    }

    public function testValidation(): void
    {
        $cases = [
            [['default_language' => 'xx_XX'], 'does not know'],
            [['default_language' => 'nl NL'], 'not a language code'],
            [['remove_languages' => ['en_US']], 'default language'],
            [['remove_languages' => ['de_DE']], 'not a language of this site'],
            [['published' => ['en_US' => false]], 'always published'],
            [['published' => ['de_DE' => true]], 'not a language of this site'],
            [['url_slugs' => ['en_US' => 'Engels!']], 'not a valid URL slug'],
            [['floater' => ['color' => 'dark']], 'cannot be set with the current (v2)'],
            [['floater' => ['position' => 'middle']], 'floater.position must be one of'],
            [['floater' => ['enabled' => 'yes']], 'true or false'],
            [['language_names' => 'dutch'], 'language_names'],
            [['add_languages' => 'nl_NL'], 'must be a list'],
            [['colour' => 'x'], 'Unknown setting'],
        ];
        foreach ($cases as [$req, $needle]) {
            try {
                TrpSettings::apply($this->fresh(), $this->switcher(), false, $req, $this->known(), 1);
                $this->fail('accepted: ' . json_encode($req));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($needle, $e->getMessage(), json_encode($req));
            }
        }
    }

    /** @dataProvider reservedSlugs */
    public function testReservedSlugsAreRefused(string $slug): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('reserved');
        TrpSettings::apply($this->fresh(), $this->switcher(), false, ['default_language' => 'nl_NL', 'url_slugs' => ['en_US' => $slug]], $this->known(), 1);
    }

    public function reservedSlugs(): array
    {
        $out = [];
        foreach (['wp-admin', 'wp-json', 'wp-content', 'wp-includes', 'feed', 'page', 'author', 'category', 'tag', 'search', 'comments', 'embed', 'sitemap', 'wp-login.php'] as $s) {
            $out[$s] = [$s];
        }
        return $out;
    }

    public function testSlugEqualToAnExistingTopLevelPageIsRefused(): void
    {
        try {
            TrpSettings::apply($this->fresh(), $this->switcher(), false, ['default_language' => 'nl_NL', 'url_slugs' => ['en_US' => 'contact']], $this->known(), 1, ['contact', 'about']);
            $this->fail('accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('existing page or post', $e->getMessage());
        }
        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['default_language' => 'nl_NL', 'url_slugs' => ['en_US' => 'english']], $this->known(), 1, ['contact']);
        $this->assertSame('english', $p['trp']['url-slugs']['en_US']);
    }

    public function testAutomaticSlugOfAnAddedLanguageIsChecked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TrpSettings::apply($this->fresh(), $this->switcher(), false, ['default_language' => 'nl_NL', 'add_languages' => ['de_DE'], 'remove_languages' => ['en_US']], $this->known(), 1, ['de']);
    }

    public function testSubdirectoryForDefaultLanguageIsFlagged(): void
    {
        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['subdirectory_for_default_language' => true], $this->known(), 1);
        $this->assertTrue($p['subdirectory_enabled']);
        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['subdirectory_for_default_language' => false], $this->known(), 1);
        $this->assertFalse($p['subdirectory_enabled']);
        $already = $this->fresh();
        $already['add-subdirectory-to-default-language'] = 'yes';
        $p = TrpSettings::apply($already, $this->switcher(), false, ['subdirectory_for_default_language' => true], $this->known(), 1);
        $this->assertFalse($p['subdirectory_enabled'], 'already on: no URL change');
    }

    public function testStringBooleansAreParsedStrictly(): void
    {
        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['automatic_translation' => 'true', 'floater' => ['enabled' => 'false']], $this->known(), 1);
        $this->assertTrue($p['mt_enabled']);
        $this->assertFalse($p['switcher']['floater']['enabled']);
        $this->expectException(\InvalidArgumentException::class);
        TrpSettings::apply($this->fresh(), $this->switcher(), false, ['automatic_translation' => 'yes'], $this->known(), 1);
    }

    public function testRestoreTouchesOnlyManagedKeys(): void
    {
        $current = $this->fresh();
        $current['default-language'] = 'nl_NL';
        $current['some-other-addon-key'] = 'changed in wp-admin';
        $current['trp-ls-floater'] = 'no';
        $snapshot = $this->fresh();
        $snapshot['some-other-addon-key'] = 'old value';
        $merged = TrpSettings::mergeManaged($current, $snapshot);
        $this->assertSame('en_US', $merged['default-language']);
        $this->assertSame('yes', $merged['trp-ls-floater']);
        $this->assertSame('changed in wp-admin', $merged['some-other-addon-key']);
        $this->assertSame(['default-language', 'trp-ls-floater'], TrpSettings::differingManagedKeys($current, $snapshot));
        $this->assertSame([], TrpSettings::differingManagedKeys($snapshot, $snapshot));
    }

    public function testDuplicateSlugsAreRefused(): void
    {
        $this->expectExceptionMessage('same URL slug');
        // en_GB would get the default slug "en", which en_US already has
        TrpSettings::apply($this->fresh(), $this->switcher(), false, ['add_languages' => ['en_GB']], $this->known(), 1);
    }

    public function testDuplicateSlugResolvedInTheSameCall(): void
    {
        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['add_languages' => ['en_GB'], 'url_slugs' => ['en_GB' => 'en-gb']], $this->known(), 1);
        $this->assertSame('en-gb', $p['trp']['url-slugs']['en_GB']);
    }

    public function testV2FloaterAndLegacyFloater(): void
    {
        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['floater' => ['enabled' => false, 'position' => 'top-left', 'language_names' => 'short']], $this->known(), 1);
        $this->assertFalse($p['switcher']['floater']['enabled']);
        $this->assertSame('top-left', $p['switcher']['floater']['layoutCustomizer']['desktop']['position']);
        $this->assertSame('top-left', $p['switcher']['floater']['layoutCustomizer']['mobile']['position']);
        $this->assertSame('short', $p['switcher']['floater']['layoutCustomizer']['mobile']['languageNames']);
        $this->assertSame('yes', $p['trp']['trp-ls-floater'], 'v2 leaves the legacy key alone');

        $p = TrpSettings::apply($this->fresh(), $this->switcher(), true, ['floater' => ['enabled' => false, 'style' => 'only-flags', 'color' => 'light']], $this->known(), 1);
        $this->assertSame('no', $p['trp']['trp-ls-floater']);
        $this->assertSame('only-flags', $p['trp']['floater-options']);
        $this->assertSame('light', $p['trp']['floater-color']);
        $this->assertSame($this->switcher(), $p['switcher']);
    }

    public function testOtherSettings(): void
    {
        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['subdirectory_for_default_language' => true, 'language_names' => 'native', 'automatic_translation' => false], $this->known(), 1);
        $this->assertSame('yes', $p['trp']['add-subdirectory-to-default-language']);
        $this->assertSame('native_name', $p['trp']['native_or_english_name']);
        $this->assertFalse($p['mt_enabled']);
    }

    public function testViewHashDiffAndVerify(): void
    {
        $mt = ['enabled' => false, 'engine' => 'mtapi'];
        $before = TrpSettings::view($this->fresh(), $this->switcher(), false, $mt);
        $this->assertSame('v2', $before['switcher']['mode']);
        $this->assertTrue($before['switcher']['floater']['enabled']);
        $this->assertSame([['code' => 'en_US', 'slug' => 'en', 'published' => true, 'is_default' => true]], $before['languages']);

        $p = TrpSettings::apply($this->fresh(), $this->switcher(), false, ['default_language' => 'nl_NL', 'floater' => ['enabled' => false]], $this->known(), 1);
        $after = TrpSettings::view($p['trp'], $p['switcher'], false, $mt);
        $this->assertNotSame(TrpSettings::hash($before), TrpSettings::hash($after));
        $this->assertSame(TrpSettings::hash($before), TrpSettings::hash(TrpSettings::view($this->fresh(), $this->switcher(), false, $mt)));

        $diff = TrpSettings::diff($before, $after);
        $this->assertSame(['en_US', 'nl_NL'], $diff['default_language']);
        $this->assertSame([null, true], $diff['languages.nl_NL.configured']);
        $this->assertSame([true, false], $diff['switcher.floater.enabled']);
        $this->assertArrayNotHasKey('languages.en_US.slug', $diff);

        $ok = TrpSettings::verify($after, $after, array_keys($diff));
        $this->assertSame([true], array_values(array_unique($ok)));
        $bad = TrpSettings::verify($after, $before, array_keys($diff));
        $this->assertFalse($bad['default_language']);

        $legacy = TrpSettings::view($this->fresh(), [], true, $mt);
        $this->assertSame('legacy', $legacy['switcher']['mode']);
        $this->assertSame('flags-full-names', $legacy['switcher']['floater']['style']);
    }

    public function testDictionaryTablesAreParsedWithKnownCodes(): void
    {
        $tables = ['wp_trp_dictionary_en_us_nl_nl', 'wp_trp_dictionary_nl_nl_en_us', 'wp_trp_gettext_nl_nl', 'wp_trp_dictionary_en_us_xx', 'wp_posts'];
        $out = TrpSettings::dictionaryTables($tables, 'wp_', $this->known());
        $this->assertSame([
            ['table' => 'wp_trp_dictionary_en_us_nl_nl', 'default' => 'en_US', 'language' => 'nl_NL'],
            ['table' => 'wp_trp_dictionary_nl_nl_en_us', 'default' => 'nl_NL', 'language' => 'en_US'],
        ], $out);
    }

    public function testFillMissingAndSlugs(): void
    {
        $this->assertSame(['a' => ['b' => 1, 'c' => 2], 'd' => 3], TrpSettings::fillMissing(['a' => ['b' => 1]], ['a' => ['b' => 9, 'c' => 2], 'd' => 3]));
        $this->assertSame('en', TrpSettings::defaultSlug('en_US'));
        $this->assertSame('pt', TrpSettings::defaultSlug('pt_BR'));
        $this->assertTrue(TrpSettings::validCode('de_DE_formal'));
        $this->assertFalse(TrpSettings::validCode('de DE'));
    }
}
