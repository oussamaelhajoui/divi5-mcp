<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\AuditResult;
use Divi5Mcp\Seo\Auditor;
use Divi5Mcp\Seo\PageFacts;
use PHPUnit\Framework\TestCase;

final class AuditorTest extends TestCase
{
    private const TITLE = 'Tegelzetter in Breda voor badkamer en keuken';
    private const DESC = 'Uw tegelzetter in Breda voor badkamers, keukens en vloeren. Vakwerk met garantie, snelle levering en een eerlijke prijs. Vraag een offerte aan.';

    /** @return array<string, array{id: string, group: string, status: string, message: string, fix: string}> */
    private function byId(AuditResult $result): array
    {
        $out = [];
        foreach ($result->checks() as $check) {
            $out[$check['id']] = $check;
        }
        return $out;
    }

    private function body(int $words): string
    {
        $sentence = 'Wij leggen tegels met zorg en aandacht voor elk detail in uw huis.';
        $per = 13;
        $html = '';
        for ($i = 0; $i < (int) ceil($words / $per); $i++) {
            $html .= '<p>' . $sentence . '</p>';
        }
        return $html;
    }

    private function goodFacts(): PageFacts
    {
        return PageFactsTest::page([
            PageFactsTest::heading('Tegelzetter in Breda', 'h1'),
            PageFactsTest::text('<p>Zoekt u een tegelzetter in Breda? Wij helpen graag. <a href="/contact">Contact</a> <a href="https://bron.org/x">Bron</a></p>' . $this->body(400)),
            PageFactsTest::heading('Waarom een tegelzetter in Breda kiezen', 'h2'),
            PageFactsTest::image('https://example.nl/a.jpg', 'Tegelzetter in Breda aan het werk'),
        ], ['slug' => 'tegelzetter-in-breda']);
    }

    private function goodSeo(): array
    {
        return ['available' => true, 'title' => self::TITLE, 'description' => self::DESC, 'keyphrase' => 'Tegelzetter in Breda'];
    }

    public function testGoodPagePassesEverything(): void
    {
        $result = Auditor::audit($this->goodFacts(), $this->goodSeo(), ['primary_keyword' => 'tegelzetter', 'location' => 'Breda']);

        foreach ($result->checks() as $check) {
            $this->assertNotSame(AuditResult::FAIL, $check['status'], $check['id'] . ': ' . $check['message']);
        }
        $this->assertFalse($result->hasFailures());
        $this->assertGreaterThanOrEqual(90, $result->score());
    }

    public function testEveryCheckHasTheFullShape(): void
    {
        foreach (Auditor::audit($this->goodFacts(), $this->goodSeo(), [])->checks() as $check) {
            $this->assertSame(['id', 'group', 'status', 'message', 'fix'], array_keys($check));
            $this->assertContains($check['status'], ['pass', 'warn', 'fail', 'skipped']);
            $this->assertContains($check['group'], ['basics', 'keywords', 'readability']);
            $this->assertNotSame('', $check['message']);
        }
    }

    public function testNoKeyphraseFailsOnceAndSkipsDependents(): void
    {
        $seo = $this->goodSeo();
        $seo['keyphrase'] = '';
        $checks = $this->byId(Auditor::audit($this->goodFacts(), $seo, []));

        $this->assertSame('fail', $checks['keyphrase_set']['status']);
        $this->assertStringContainsString('set_seo', $checks['keyphrase_set']['fix']);
        foreach (['keyphrase_in_title', 'keyphrase_in_slug', 'keyphrase_in_description', 'keyphrase_in_intro', 'keyphrase_in_subheading', 'keyphrase_in_image_alt', 'keyphrase_density'] as $id) {
            $this->assertSame('skipped', $checks[$id]['status'], $id);
        }
    }

    public function testSkippedChecksDoNotCountInScore(): void
    {
        $seo = $this->goodSeo();
        $seo['keyphrase'] = '';
        $result = Auditor::audit($this->goodFacts(), $seo, []);

        $this->assertGreaterThan(0, $result->score());
        // 8 keyphrase dependents (incl. keyphrase_overuse_in_headings) + 2 profile checks + additional_keyphrases_used + image_alt_variety (one image)
        $this->assertSame(8 + 2 + 1 + 1, $result->counts()['skipped']);
    }

    public function testH1CountAndFixNamesThePath(): void
    {
        $none = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('Kop', 'h2')]), $this->goodSeo(), []));
        $this->assertSame('fail', $none['single_h1']['status']);

        $two = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('A', 'h1'), PageFactsTest::heading('B', 'h1')]), $this->goodSeo(), []));
        $this->assertSame('fail', $two['single_h1']['status']);
        $this->assertStringContainsString('0.0.0.1', $two['single_h1']['fix']);
        $this->assertStringContainsString('update_module', $two['single_h1']['fix']);
    }

    public function testHeadingOrderWarnsOnSkippedLevel(): void
    {
        $checks = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('A', 'h1'), PageFactsTest::heading('B', 'h3')]), $this->goodSeo(), []));

        $this->assertSame('warn', $checks['heading_order']['status']);
        $this->assertStringContainsString('H2', $checks['heading_order']['fix']);
    }

    public function testTitleAndDescriptionLengths(): void
    {
        $seo = ['available' => true, 'title' => 'Te kort', 'description' => str_repeat('x', 170), 'keyphrase' => 'tegelzetter'];
        $checks = $this->byId(Auditor::audit($this->goodFacts(), $seo, []));

        $this->assertSame('warn', $checks['seo_title_length']['status']);
        $this->assertStringContainsString('7 characters', $checks['seo_title_length']['message']);
        $this->assertSame('warn', $checks['meta_description_length']['status']);
        $this->assertSame('pass', $checks['seo_title_present']['status']);
    }

    public function testMissingTitleFailsAndUsesEffectiveForLength(): void
    {
        $seo = ['available' => true, 'title' => '', 'effective_title' => self::TITLE, 'description' => '', 'keyphrase' => 'tegelzetter'];
        $checks = $this->byId(Auditor::audit($this->goodFacts(), $seo, []));

        $this->assertSame('fail', $checks['seo_title_present']['status']);
        $this->assertSame('pass', $checks['seo_title_length']['status']);
        $this->assertSame('fail', $checks['meta_description_present']['status']);
        $this->assertSame('skipped', $checks['meta_description_length']['status']);
        $this->assertSame('skipped', $checks['keyphrase_in_description']['status']);
    }

    public function testSmartTagTitleWithoutEffectiveIsSkippedNotMeasured(): void
    {
        $seo = ['available' => true, 'title' => '#post_title #separator_sa #site_title', 'keyphrase' => 'x'];
        $checks = $this->byId(Auditor::audit($this->goodFacts(), $seo, []));

        $this->assertSame('pass', $checks['seo_title_present']['status']);
        $this->assertSame('skipped', $checks['seo_title_length']['status']);
    }

    public function testWithoutAioseoTitleAndDescriptionChecksAreSkipped(): void
    {
        $checks = $this->byId(Auditor::audit($this->goodFacts(), ['available' => false], []));

        foreach (['seo_title_present', 'seo_title_length', 'meta_description_present', 'meta_description_length', 'keyphrase_in_title', 'keyphrase_in_description'] as $id) {
            $this->assertSame('skipped', $checks[$id]['status'], $id);
        }
        $this->assertSame('warn', $checks['word_count']['status'], 'about 400 words: above the minimum of 300, below the recommended 600');
        $this->assertSame('pass', $checks['single_h1']['status']);
    }

    public function testWordCountThresholds(): void
    {
        $few = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('A', 'h1'), PageFactsTest::text($this->body(100))]), $this->goodSeo(), []));
        $this->assertSame('fail', $few['word_count']['status'], 'about 100 words: below half of the 300 minimum');
        $half = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('A', 'h1'), PageFactsTest::text($this->body(200))]), $this->goodSeo(), []));
        $this->assertSame('warn', $half['word_count']['status'], 'about 200 words: between half the minimum and the minimum is a warning for a page');
        $some = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('A', 'h1'), PageFactsTest::text($this->body(400))]), $this->goodSeo(), []));
        $this->assertSame('warn', $some['word_count']['status']);
        $tiny = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::text('<p>Kort.</p>')]), $this->goodSeo(), []));
        $this->assertSame('fail', $tiny['word_count']['status']);
    }

    public function testLinksAndImages(): void
    {
        $facts = PageFactsTest::page([
            PageFactsTest::image('https://example.nl/a.jpg', ''),
            PageFactsTest::text('<p>Tekst <img src="/b.jpg"></p>'),
        ]);
        $checks = $this->byId(Auditor::audit($facts, $this->goodSeo(), []));

        $this->assertSame('warn', $checks['internal_link']['status']);
        $this->assertSame('warn', $checks['external_link']['status']);
        $this->assertSame('pass', $checks['has_image']['status']);
        $this->assertSame('fail', $checks['image_alt']['status']);
        $this->assertStringContainsString('0.0.0.0', $checks['image_alt']['fix']);
        $this->assertStringContainsString('0.0.0.1', $checks['image_alt']['fix']);
        $this->assertStringContainsString('2 of 2', $checks['image_alt']['message']);
    }

    public function testNoImageFailsAndBackgroundDoesNotCount(): void
    {
        $checks = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::text('<p>x</p>')]), $this->goodSeo(), []));

        $this->assertSame('fail', $checks['has_image']['status']);
        $this->assertSame('skipped', $checks['image_alt']['status']);
        $this->assertStringContainsString('import_media', $checks['has_image']['fix']);
    }

    public function testKeyphraseMatchingIsCaseHyphenAndInflectionTolerant(): void
    {
        $facts = PageFactsTest::page([
            PageFactsTest::heading('Welkom', 'h1'),
            PageFactsTest::text('<p>De BESTE Tegelzetters van Breda!</p>'),
        ], ['slug' => 'beste-tegelzetter']);
        $seo = ['available' => true, 'title' => 'Beste-Tegelzetter', 'description' => 'beste tegelzetter', 'keyphrase' => 'beste tegelzetter'];
        $checks = $this->byId(Auditor::audit($facts, $seo, []));

        $this->assertSame('pass', $checks['keyphrase_in_title']['status']);
        $this->assertSame('pass', $checks['keyphrase_in_slug']['status']);
        $this->assertSame('pass', $checks['keyphrase_in_intro']['status']);
    }

    public function testKeyphraseWithAccentsAndNotInMiddleOfWord(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::heading('Café', 'h1'), PageFactsTest::text('<p>Een caféterras en een kleincafé.</p>')], ['slug' => 'x']);
        $checks = $this->byId(Auditor::audit($facts, ['available' => true, 'title' => 'Café nieuws', 'description' => 'd', 'keyphrase' => 'Café'], []));
        $this->assertSame('pass', $checks['keyphrase_in_title']['status']);
        $this->assertSame('pass', $checks['keyphrase_in_intro']['status']);

        $facts = PageFactsTest::page([PageFactsTest::text('<p>Een kleincafé.</p>')], ['slug' => 'x']);
        $checks = $this->byId(Auditor::audit($facts, ['available' => true, 'title' => 'Café', 'description' => 'd', 'keyphrase' => 'Café'], []));
        $this->assertSame('fail', $checks['keyphrase_in_intro']['status']);
    }

    public function testKeyphraseChecksFailWithFixNamingTheModule(): void
    {
        $facts = PageFactsTest::page([
            PageFactsTest::heading('Welkom', 'h1'),
            PageFactsTest::text('<p>Iets heel anders.</p>'),
            PageFactsTest::image('https://example.nl/a.jpg', 'Foto'),
        ], ['slug' => 'welkom']);
        $checks = $this->byId(Auditor::audit($facts, ['available' => true, 'title' => 'Niets', 'description' => 'Niets', 'keyphrase' => 'tegelzetter'], []));

        foreach (['keyphrase_in_title', 'keyphrase_in_description', 'keyphrase_in_intro'] as $id) {
            $this->assertSame('fail', $checks[$id]['status'], $id);
        }
        $this->assertSame('warn', $checks['keyphrase_in_slug']['status']);
        $this->assertSame('warn', $checks['keyphrase_in_subheading']['status']);
        $this->assertSame('warn', $checks['keyphrase_in_image_alt']['status']);
        $this->assertStringContainsString('0.0.0.1', $checks['keyphrase_in_intro']['fix']);
    }

    public function testDensityWarnsOutsideRange(): void
    {
        $low = $this->byId(Auditor::audit($this->goodFacts(), ['available' => true, 'title' => self::TITLE, 'description' => self::DESC, 'keyphrase' => 'Breda'], []));
        $this->assertSame('pass', $low['keyphrase_density']['status']);

        $spam = PageFactsTest::page([PageFactsTest::text('<p>' . str_repeat('tegelzetter ', 10) . 'en nog wat andere woorden hier om het gevarieerd te maken.</p>')]);
        $high = $this->byId(Auditor::audit($spam, $this->goodSeo(), []));
        $this->assertSame('warn', $high['keyphrase_density']['status']);
        $this->assertStringContainsString('%', $high['keyphrase_density']['message']);

        $none = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::text($this->body(100))]), $this->goodSeo(), []));
        $this->assertSame('warn', $none['keyphrase_density']['status']);
    }

    public function testLongParagraphAndLongSentences(): void
    {
        $long = '<p>' . str_repeat('woord ', 160) . '.</p>';
        $checks = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::text($long)]), $this->goodSeo(), []));

        $this->assertSame('warn', $checks['paragraph_length']['status']);
        $this->assertStringContainsString('0.0.0.0', $checks['paragraph_length']['fix']);
        $this->assertSame('warn', $checks['sentence_length']['status']);
    }

    public function testProfileChecksAreAdvisoryAndSkippedWithoutProfile(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::heading('Welkom', 'h1'), PageFactsTest::text('<p>Hallo daar.</p>')]);

        $none = $this->byId(Auditor::audit($facts, $this->goodSeo(), []));
        $this->assertSame('skipped', $none['profile_keyword_in_h1_or_intro']['status']);
        $this->assertSame('skipped', $none['profile_location_in_text']['status']);

        // Without a focus keyphrase of its own the page is held to the site's primary keyword.
        $noKey = ['available' => true, 'title' => self::TITLE, 'description' => self::DESC];
        $set = $this->byId(Auditor::audit($facts, $noKey, ['primary_keyword' => 'tegels', 'location' => 'Tilburg']));
        $this->assertSame('warn', $set['profile_keyword_in_h1_or_intro']['status']);
        $this->assertSame('warn', $set['profile_location_in_text']['status']);

        $ok = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('Tegels in Tilburg', 'h1')]), $noKey, ['primary_keyword' => 'tegels', 'location' => 'Tilburg']));
        $this->assertSame('pass', $ok['profile_keyword_in_h1_or_intro']['status']);
        $this->assertSame('pass', $ok['profile_location_in_text']['status']);
    }

    public function testProfileKeywordIsSkippedWhenThePageHasItsOwnFocusKeyphrase(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::heading('Welkom', 'h1'), PageFactsTest::text('<p>Hallo daar.</p>')]);
        $checks = $this->byId(Auditor::audit($facts, $this->goodSeo(), ['primary_keyword' => 'tegels', 'location' => 'Tilburg']));
        $this->assertSame('skipped', $checks['profile_keyword_in_h1_or_intro']['status']);
        $this->assertStringContainsString('focus keyphrase', $checks['profile_keyword_in_h1_or_intro']['message']);
        $this->assertSame('warn', $checks['profile_location_in_text']['status'], 'the location check stays');
    }

    public function testAccordionAndToggleTitlesBreakALongStretchOfText(): void
    {
        $item = function (string $title, ?string $level) {
            $attrs = ['title' => ['innerContent' => ['desktop' => ['value' => $title]]], 'content' => ['innerContent' => ['desktop' => ['value' => $this->body(200)]]]];
            if ($level !== null) {
                $attrs['title']['decoration'] = ['font' => ['font' => ['desktop' => ['value' => ['headingLevel' => $level]]]]];
            }
            return $attrs;
        };
        $accordion = \Divi5Mcp\Layout\Node::block('divi/accordion', null, [
            PageFactsTest::module('divi/accordion-item', $item('Hoe lang duurt het?', 'h5')),
            PageFactsTest::module('divi/accordion-item', $item('Wat kost het?', null)),
        ]);
        $facts = PageFactsTest::page([
            PageFactsTest::heading('Veelgestelde vragen', 'h2'),
            $accordion,
            PageFactsTest::module('divi/toggle', $item('Werkt u ook in het weekend?', null)),
        ]);
        $this->assertGreaterThan(500, $facts->wordCount);
        $checks = $this->byId(Auditor::audit($facts, $this->goodSeo(), []));
        $this->assertSame('pass', $checks['subheading_distribution']['status'], $checks['subheading_distribution']['message']);

        // the same text in plain text modules is one long stretch
        $plain = PageFactsTest::page([PageFactsTest::heading('Veelgestelde vragen', 'h2'), PageFactsTest::text($this->body(200) . $this->body(200) . $this->body(200))]);
        $this->assertSame('warn', $this->byId(Auditor::audit($plain, $this->goodSeo(), []))['subheading_distribution']['status']);
    }

    public function testSlugAdviceDependsOnPostStatus(): void
    {
        $seo = ['available' => true, 'title' => 'Niets', 'description' => 'Niets', 'keyphrase' => 'tegelzetter'];
        $draft = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('Welkom', 'h1')], ['slug' => 'welkom', 'post_status' => 'draft']), $seo, []));
        $live = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::heading('Welkom', 'h1')], ['slug' => 'welkom', 'post_status' => 'publish']), $seo, []));

        $this->assertSame('warn', $draft['keyphrase_in_slug']['status']);
        $this->assertStringContainsString('change the slug with set_page_meta', $draft['keyphrase_in_slug']['fix']);
        $this->assertSame('warn', $live['keyphrase_in_slug']['status']);
        $this->assertStringContainsString('breaks existing links', $live['keyphrase_in_slug']['fix']);
        $this->assertStringNotContainsString('change the slug with set_page_meta', $live['keyphrase_in_slug']['fix']);
    }

    public function testNoDetectedImageButImageModulesWarnsNamingThem(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::module('divi/slider', ['x' => 1])]);
        $checks = $this->byId(Auditor::audit($facts, $this->goodSeo(), []));

        $this->assertSame('warn', $checks['has_image']['status']);
        $this->assertStringContainsString('divi/slider', $checks['has_image']['message']);
    }

    public function testDensityDoesNotCountAcrossBlockBoundaries(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::text('<p>tegelzetter</p><p>Breda</p>')]);
        $checks = $this->byId(Auditor::audit($facts, ['available' => true, 'title' => 'x', 'description' => 'x', 'keyphrase' => 'tegelzetter breda'], []));

        $this->assertStringContainsString('0 time(s)', $checks['keyphrase_density']['message']);
    }

    public function testBrDoesNotMergeWordsIntoAPhrase(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::text('<p>Tegels<br>Breda</p>')]);
        $checks = $this->byId(Auditor::audit($facts, ['available' => true, 'title' => 'x', 'description' => 'x', 'keyphrase' => 'tegels breda'], []));

        $this->assertStringContainsString('1 time(s)', $checks['keyphrase_density']['message']);
    }

    public function testAccentInsensitiveMatching(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::heading('Welkom', 'h1'), PageFactsTest::text('<p>Gezellig café in de stad.</p>')]);
        $checks = $this->byId(Auditor::audit($facts, ['available' => true, 'title' => 'Beste CAFE', 'description' => 'x', 'keyphrase' => 'cafe'], []));

        $this->assertSame('pass', $checks['keyphrase_in_title']['status']);
        $this->assertSame('pass', $checks['keyphrase_in_intro']['status']);
    }

    public function testScoreDiffersByAioseoAvailabilityWhenNoKeyphrase(): void
    {
        $withPlugin = Auditor::audit($this->goodFacts(), ['available' => true, 'title' => self::TITLE, 'description' => self::DESC, 'keyphrase' => ''], []);
        $withoutPlugin = Auditor::audit($this->goodFacts(), ['available' => false], []);

        $this->assertLessThan($withoutPlugin->score(), $withPlugin->score());
    }
}
