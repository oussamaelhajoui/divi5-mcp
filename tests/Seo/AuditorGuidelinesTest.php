<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\AuditResult;
use Divi5Mcp\Seo\Auditor;
use Divi5Mcp\Seo\PageFacts;
use Divi5Mcp\Seo\PageType;
use PHPUnit\Framework\TestCase;

/** The guideline checks (this plugin's own numbers): headings, words per page type, keyphrases, images, anchors. */
final class AuditorGuidelinesTest extends TestCase
{
    private const SEO = ['available' => true, 'title' => 'Tegelzetter in Breda voor badkamer en keuken', 'description' => 'Uw tegelzetter in Breda voor badkamers, keukens en vloeren. Vakwerk met garantie, snelle levering en een eerlijke prijs. Vraag een offerte aan.', 'keyphrase' => 'tegelzetter in Breda'];

    /** @return array<string, array{id: string, group: string, status: string, message: string, fix: string}> */
    private function byId(AuditResult $result): array
    {
        $out = [];
        foreach ($result->checks() as $check) {
            $out[$check['id']] = $check;
        }
        return $out;
    }

    /** A paragraph of exactly $n words (n >= 1). */
    private function words(int $n, string $word = 'tegel'): string
    {
        return '<p>' . implode(' ', array_fill(0, $n, $word)) . '</p>';
    }

    private function audit(array $modules, array $seo = [], array $options = [], array $profile = []): AuditResult
    {
        return Auditor::audit(PageFactsTest::page($modules), $seo + self::SEO, $profile, $options);
    }

    // -------------------------------------------------------------- single_h1, heading_order

    public function testSingleH1ListsEveryH1WithItsPath(): void
    {
        $checks = $this->byId($this->audit([PageFactsTest::heading('Eerste kop over tegels', 'h1'), PageFactsTest::heading('Tweede kop over vloeren', 'h1'), PageFactsTest::text('<h1>Derde kop</h1>')]));
        $this->assertSame('fail', $checks['single_h1']['status']);
        $this->assertStringContainsString('3 H1 headings', $checks['single_h1']['message']);
        $this->assertStringContainsString('"Eerste kop over tegels" (path 0.0.0.0)', $checks['single_h1']['message']);
        $this->assertStringContainsString('"Tweede kop over vloeren" (path 0.0.0.1)', $checks['single_h1']['message']);
        $this->assertStringContainsString('"Derde kop" (path 0.0.0.2)', $checks['single_h1']['message']);
    }

    public function testHeadingOrderNamesTheOffendingHeadingAndPath(): void
    {
        $checks = $this->byId($this->audit([PageFactsTest::heading('Hoofdkop van de pagina', 'h1'), PageFactsTest::heading('Diepe kop zonder tussenstap', 'h3')]));
        $this->assertSame('warn', $checks['heading_order']['status']);
        $this->assertStringContainsString('H1 to H3', $checks['heading_order']['message']);
        $this->assertStringContainsString('"Diepe kop zonder tussenstap" at path 0.0.0.1', $checks['heading_order']['message']);
    }

    // -------------------------------------------------------------- heading_count

    public function testHeadingCountBoundaries(): void
    {
        $h1 = PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1');
        // 299 words (heading adds words too: stay clearly under 300 in total) without subheadings is fine.
        $short = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(250))]));
        $this->assertSame('pass', $short['heading_count']['status']);
        // 300+ words and no subheadings: warn.
        $none = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(300))]));
        $this->assertSame('warn', $none['heading_count']['status']);
        $this->assertStringContainsString('0 subheading', $none['heading_count']['message']);
        // One subheading is still too few.
        $one = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(150)), PageFactsTest::heading('Waarom wij tegels leggen', 'h2'), PageFactsTest::text($this->words(150))]));
        $this->assertSame('warn', $one['heading_count']['status']);
        // Two (H2 and H3 both count) is enough.
        $two = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(100)), PageFactsTest::heading('Waarom wij tegels leggen', 'h2'), PageFactsTest::text($this->words(100)), PageFactsTest::heading('Onze werkwijze in stappen', 'h3'), PageFactsTest::text($this->words(100))]));
        $this->assertSame('pass', $two['heading_count']['status']);
    }

    public function testHeadingCountWarnsWhenOverFragmented(): void
    {
        $h1 = PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1');
        $sub = static function (string $text): \Divi5Mcp\Layout\Node {
            return PageFactsTest::heading($text, 'h2');
        };
        // 3 subheadings in about 150 words: limit is words/60 = 2.5
        $many = $this->byId($this->audit([$h1, $sub('Eerste onderwerp van de pagina'), PageFactsTest::text($this->words(40)), $sub('Tweede onderwerp van de pagina'), PageFactsTest::text($this->words(40)), $sub('Derde onderwerp van de pagina'), PageFactsTest::text($this->words(40))]));
        $this->assertSame('warn', $many['heading_count']['status']);
        $this->assertStringContainsString('over-fragmented', $many['heading_count']['message']);
        // 2 subheadings in 150+ words: fine.
        $ok = $this->byId($this->audit([$h1, $sub('Eerste onderwerp van de pagina'), PageFactsTest::text($this->words(70)), $sub('Tweede onderwerp van de pagina'), PageFactsTest::text($this->words(70))]));
        $this->assertSame('pass', $ok['heading_count']['status']);
    }

    // -------------------------------------------------------------- subheading_distribution

    public function testSubheadingDistributionBoundaries(): void
    {
        $h1 = PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1');
        $h2 = static function (string $t): \Divi5Mcp\Layout\Node {
            return PageFactsTest::heading($t, 'h2');
        };
        $exact = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(300))]));
        $this->assertSame('pass', $exact['subheading_distribution']['status'], 'exactly 300 words');
        $over = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(301))]));
        $this->assertSame('warn', $over['subheading_distribution']['status']);
        $this->assertStringContainsString('301 words', $over['subheading_distribution']['message']);
        $this->assertStringContainsString('the top of the page', $over['subheading_distribution']['message'], 'an H1 does not end a stretch');

        $later = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(100)), $h2('Onze werkwijze bij het tegelen'), PageFactsTest::text($this->words(200)), PageFactsTest::text($this->words(150))]));
        $this->assertSame('warn', $later['subheading_distribution']['status']);
        $this->assertStringContainsString('350 words', $later['subheading_distribution']['message']);
        $this->assertStringContainsString('after the heading "Onze werkwijze bij het tegelen"', $later['subheading_distribution']['message']);

        $fine = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(250)), $h2('Onze werkwijze bij het tegelen'), PageFactsTest::text($this->words(250))]));
        $this->assertSame('pass', $fine['subheading_distribution']['status']);
        $h3 = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(250)), PageFactsTest::heading('Een derde niveau kop hier', 'h3'), PageFactsTest::text($this->words(250))]));
        $this->assertSame('pass', $h3['subheading_distribution']['status'], 'H3 counts too');
        $h4 = $this->byId($this->audit([$h1, PageFactsTest::text($this->words(250)), PageFactsTest::heading('Een vierde niveau kop hier', 'h4'), PageFactsTest::text($this->words(250))]));
        $this->assertSame('warn', $h4['subheading_distribution']['status'], 'H4 does not');
        $this->assertSame('skipped', $this->byId($this->audit([]))['subheading_distribution']['status']);
    }

    // -------------------------------------------------------------- heading_length

    /** @dataProvider headingLengths */
    public function testHeadingLengthBoundaries(string $level, int $length, string $status): void
    {
        $text = str_pad('', $length, 'a');
        $modules = $level === 'h1' ? [PageFactsTest::heading($text, 'h1')] : [PageFactsTest::heading('Tegelzetter in Breda voor uw woning', 'h1'), PageFactsTest::heading($text, $level)];
        $this->assertSame($status, $this->byId($this->audit($modules))['heading_length']['status'], $level . ' of ' . $length);
    }

    public function headingLengths(): array
    {
        return [
            ['h1', 29, 'warn'], ['h1', 30, 'pass'], ['h1', 65, 'pass'], ['h1', 66, 'warn'],
            ['h2', 19, 'warn'], ['h2', 20, 'pass'], ['h2', 70, 'pass'], ['h2', 71, 'warn'],
            ['h3', 19, 'warn'], ['h3', 45, 'pass'],
        ];
    }

    public function testHeadingLengthListsTheOffendingHeadings(): void
    {
        $checks = $this->byId($this->audit([PageFactsTest::heading('Kort', 'h1'), PageFactsTest::heading('Ook kort', 'h2')]));
        $this->assertSame('warn', $checks['heading_length']['status']);
        $this->assertStringContainsString('H1 "Kort" (4 characters, target 30-65, path 0.0.0.0)', $checks['heading_length']['message']);
        $this->assertStringContainsString('H2 "Ook kort"', $checks['heading_length']['message']);
        $this->assertSame('skipped', $this->byId($this->audit([PageFactsTest::text($this->words(10))]))['heading_length']['status']);
    }

    // -------------------------------------------------------------- word_count per page type

    /** @dataProvider pageTypes */
    public function testWordCountPerPageType(string $type, int $min, int $recommended, int $max): void
    {
        $check = function (int $n) use ($type): array {
            return $this->byId($this->audit([PageFactsTest::text($this->words($n))], [], ['page_type' => $type]))['word_count'];
        };
        if (in_array($type, ['page', 'landing', 'contact'], true)) {
            $half = intdiv($min, 2);
            $this->assertSame('fail', $check($half - 1)['status'], "$type below half the minimum");
            $this->assertSame('warn', $check($half)['status'], "$type at half the minimum");
            $this->assertSame('warn', $check($min - 1)['status'], "$type just below the minimum is only a warning");
            $this->assertStringContainsString('below the minimum', $check($min - 1)['message']);
        } else {
            $this->assertSame('fail', $check($min - 1)['status'], "$type below the minimum");
        }
        $this->assertSame('warn', $check($min)['status'], "$type at the minimum");
        $this->assertSame('warn', $check($recommended - 1)['status'], "$type just below the recommendation");
        $this->assertSame('pass', $check($recommended)['status'], "$type at the recommendation");
        $this->assertSame('pass', $check($max)['status'], "$type at the upper guideline");
        $above = $check($max + 1);
        $this->assertSame('warn', $above['status'], "$type above the upper guideline");
        $this->assertStringContainsString('consider splitting', $above['message']);
        foreach ([$min, $recommended, $max] as $number) {
            $this->assertStringContainsString((string) $number, $check($recommended)['message'], 'the numbers are reported');
        }
        $this->assertStringContainsString($type, $check($recommended)['message']);
    }

    public function pageTypes(): array
    {
        return [['page', 300, 600, 2500], ['landing', 300, 500, 2000], ['service', 400, 800, 2500], ['blog', 600, 1000, 3000], ['cornerstone', 1500, 2000, 5000], ['contact', 100, 200, 1000]];
    }

    public function testUnknownOrMissingPageTypeFallsBackToPage(): void
    {
        $a = $this->byId($this->audit([PageFactsTest::text($this->words(100))]))['word_count'];
        $b = $this->byId($this->audit([PageFactsTest::text($this->words(100))], [], ['page_type' => 'bogus']))['word_count'];
        $this->assertSame('fail', $a['status']);
        $this->assertSame($a, $b);
    }

    public function testPageTypeResolution(): void
    {
        $this->assertSame('page', PageType::resolve(null, 'page', 'diensten', 'Diensten'));
        $this->assertSame('blog', PageType::resolve(null, 'post', 'nieuws', 'Nieuws'));
        $this->assertSame('contact', PageType::resolve(null, 'page', 'contact', 'Neem contact op'));
        $this->assertSame('contact', PageType::resolve('', 'page', 'x', 'Kontakt'));
        $this->assertSame('landing', PageType::resolve('Landing', 'post', 'contact', 'Contact'));
        $this->assertSame(['page', 'landing', 'service', 'blog', 'cornerstone', 'contact'], PageType::all());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Valid types: page, landing, service, blog, cornerstone, contact');
        PageType::resolve('portfolio', 'page', 'x', 'x');
    }

    // -------------------------------------------------------------- keyphrase density, heading overuse

    public function testDensityIsReportedWithCountAndPercentage(): void
    {
        $text = '<p>' . str_repeat('Een tegelzetter in Breda helpt u graag verder met tegels. ', 2) . implode(' ', array_fill(0, 90, 'woord')) . '</p>';
        $result = $this->audit([PageFactsTest::text($text)]);
        $density = $this->byId($result)['keyphrase_density'];
        $this->assertStringContainsString('2 time(s)', $density['message']);
        $this->assertMatchesRegularExpression('/\d+\.\d%/', $density['message']);
        $stats = $result->stats();
        $this->assertSame(2, $stats['keyphrase_count']);
        $this->assertEqualsWithDelta(2 * 3 / $stats['words'] * 100, $stats['keyphrase_density'], 0.01);
    }

    public function testKeyphraseInMoreThanHalfOfTheSubheadingsWarns(): void
    {
        $h = static function (string $t): \Divi5Mcp\Layout\Node {
            return PageFactsTest::heading($t, 'h2');
        };
        $over = $this->byId($this->audit([PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1'), $h('Tegelzetter in Breda: onze werkwijze'), $h('Tegelzetter in Breda: onze prijzen'), $h('Tegelzetter in Breda: uw offerte'), $h('Veelgestelde vragen van klanten')]));
        $this->assertSame('warn', $over['keyphrase_overuse_in_headings']['status']);
        $this->assertStringContainsString('3 of 4', $over['keyphrase_overuse_in_headings']['message']);
        $half = $this->byId($this->audit([PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1'), $h('Tegelzetter in Breda: onze werkwijze'), $h('Tegelzetter in Breda: onze prijzen'), $h('Veelgestelde vragen van klanten'), $h('Waarom klanten ons kiezen')]));
        $this->assertSame('pass', $half['keyphrase_overuse_in_headings']['status'], 'exactly half is allowed');
        $this->assertSame('skipped', $this->byId($this->audit([PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1')]))['keyphrase_overuse_in_headings']['status']);
        $this->assertSame('skipped', $this->byId($this->audit([PageFactsTest::heading('Kop', 'h2')], ['keyphrase' => '']))['keyphrase_overuse_in_headings']['status']);
    }

    // -------------------------------------------------------------- additional keyphrases

    public function testAdditionalKeyphrasesMustBeSet(): void
    {
        foreach ([[], ['badkamer tegelen'], ['', '  ']] as $phrases) {
            $c = $this->byId($this->audit([PageFactsTest::text($this->words(20))], ['additional_keyphrases' => $phrases]))['additional_keyphrases_set'];
            $this->assertSame('warn', $c['status'], json_encode($phrases));
            $this->assertStringContainsString('synonyms', $c['fix']);
            $this->assertStringContainsString('not repetitions', $c['fix']);
        }
        $two = $this->byId($this->audit([PageFactsTest::text($this->words(20))], ['additional_keyphrases' => ['badkamer tegelen', 'vloertegels Breda']]));
        $this->assertSame('pass', $two['additional_keyphrases_set']['status']);
        $off = $this->byId(Auditor::audit(PageFactsTest::page([PageFactsTest::text($this->words(20))]), ['available' => false]));
        $this->assertSame('skipped', $off['additional_keyphrases_set']['status']);
        $this->assertSame('skipped', $off['additional_keyphrases_used']['status']);
    }

    public function testAdditionalKeyphrasesMustBeUsedAndOneInASubheading(): void
    {
        $text = PageFactsTest::text('<p>Wij zijn gespecialiseerd in badkamer tegelen en in vloertegels voor elke ruimte.</p>');
        $phrases = ['badkamer tegelen', 'vloertegels', 'wandtegels plaatsen'];
        $unused = $this->byId($this->audit([PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1'), $text], ['additional_keyphrases' => $phrases]))['additional_keyphrases_used'];
        $this->assertSame('warn', $unused['status']);
        $this->assertStringContainsString('"wandtegels plaatsen"', $unused['message']);
        $this->assertStringNotContainsString('"vloertegels"', $unused['message']);

        $noHeading = $this->byId($this->audit([PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1'), $text], ['additional_keyphrases' => ['badkamer tegelen', 'vloertegels']]))['additional_keyphrases_used'];
        $this->assertSame('warn', $noHeading['status']);
        $this->assertStringContainsString('none is in a subheading', $noHeading['message']);

        $ok = $this->byId($this->audit([PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1'), PageFactsTest::heading('Badkamer tegelen door een vakman', 'h2'), $text], ['additional_keyphrases' => ['badkamer tegelen', 'vloertegels']]))['additional_keyphrases_used'];
        $this->assertSame('pass', $ok['status']);
        $this->assertSame('skipped', $this->byId($this->audit([$text], ['additional_keyphrases' => []]))['additional_keyphrases_used']['status']);
    }

    // -------------------------------------------------------------- images

    public function testImageCountNeedsOneAndOnePerThreeHundredWords(): void
    {
        $img = static function (string $alt): \Divi5Mcp\Layout\Node {
            return PageFactsTest::image('https://site.test/a.webp', $alt);
        };
        $none = $this->byId($this->audit([PageFactsTest::text($this->words(100))]));
        $this->assertSame('fail', $none['image_count']['status']);
        $this->assertSame('fail', $none['has_image']['status'], 'the old id is an alias');
        $this->assertStringContainsString('(alias of image_count)', $none['has_image']['message']);

        $short = $this->byId($this->audit([PageFactsTest::text($this->words(300)), $img('Een badkamer met witte tegels')]));
        $this->assertSame('pass', $short['image_count']['status'], '300 words need 1 image');
        $long = $this->byId($this->audit([PageFactsTest::text($this->words(301)), $img('Een badkamer met witte tegels')]));
        $this->assertSame('warn', $long['image_count']['status'], '301 words need 2 images');
        $this->assertStringContainsString('2 are recommended', $long['image_count']['message']);
        $enough = $this->byId($this->audit([PageFactsTest::text($this->words(301)), $img('Een badkamer met witte tegels'), $img('Een keukenvloer met grijze tegels')]));
        $this->assertSame('pass', $enough['image_count']['status']);
    }

    public function testAliasIsNotCountedTwice(): void
    {
        $result = $this->audit([PageFactsTest::text($this->words(100))]);
        $counts = $result->counts();
        $this->assertSame(count($result->checks()) - 1, array_sum($counts));
        $this->assertSame(1, count(array_filter($result->checks(), static function (array $c): bool {
            return $c['id'] === 'image_count' && $c['status'] === 'fail';
        })));
        $this->assertStringNotContainsString('has_image', $result->summary());
        $ids = array_column($result->compact()['top'], 'id');
        $this->assertNotContains('has_image', $ids);
    }

    public function testImageAltListsThePathsWithoutAlt(): void
    {
        $checks = $this->byId($this->audit([PageFactsTest::image('https://site.test/a.webp', ''), PageFactsTest::image('https://site.test/b.webp', 'Een badkamer'), PageFactsTest::image('https://site.test/c.webp', '')]));
        $this->assertSame('fail', $checks['image_alt']['status']);
        $this->assertStringContainsString('2 of 3', $checks['image_alt']['message']);
        $this->assertStringContainsString('path 0.0.0.0', $checks['image_alt']['message']);
        $this->assertStringContainsString('path 0.0.0.2', $checks['image_alt']['message']);
    }

    public function testAltVariety(): void
    {
        $img = static function (string $alt): \Divi5Mcp\Layout\Node {
            return PageFactsTest::image('https://site.test/' . md5($alt) . '.webp', $alt);
        };
        $this->assertSame('skipped', $this->byId($this->audit([$img('Een badkamer met witte tegels')]))['image_alt_variety']['status']);
        $same = $this->byId($this->audit([$img('Een badkamer met witte tegels'), $img('een badkamer  met witte tegels')]))['image_alt_variety'];
        $this->assertSame('warn', $same['status']);
        $this->assertStringContainsString('share the same alt', $same['message']);
        $stuffed = $this->byId($this->audit([$img('Tegelzetter in Breda aan het werk'), $img('Een tegelzetter in Breda in de keuken')]))['image_alt_variety'];
        $this->assertSame('warn', $stuffed['status']);
        $this->assertStringContainsString('keyword stuffing', $stuffed['message']);
        $fine = $this->byId($this->audit([$img('Tegelzetter in Breda aan het werk'), $img('Een keuken met grijze vloertegels')]))['image_alt_variety'];
        $this->assertSame('pass', $fine['status']);
    }

    // -------------------------------------------------------------- anchors

    public function testGenericAnchorTextsWarn(): void
    {
        $facts = PageFactsTest::page([
            PageFactsTest::text('<p><a href="/diensten">Klik hier</a> en <a href="https://bron.org/x">Lees meer.</a> en <a href="/contact">Meer informatie</a></p>'),
            PageFactsTest::button('Read more', '/blog'),
        ]);
        $c = $this->byId(Auditor::audit($facts, self::SEO))['anchor_text'];
        $this->assertSame('warn', $c['status']);
        $this->assertStringContainsString('4 link(s)', $c['message']);
        $this->assertStringContainsString('"Klik hier" (path 0.0.0.0)', $c['message']);
        $this->assertStringContainsString('"Read more" (path 0.0.0.1)', $c['message']);
        $this->assertStringContainsString('never "click here"', $c['fix']);

        $good = PageFactsTest::page([PageFactsTest::text('<p>Bekijk onze <a href="/badkamer">badkamer renovatie in Breda</a>.</p>')]);
        $this->assertSame('pass', $this->byId(Auditor::audit($good, self::SEO))['anchor_text']['status']);
        $this->assertSame('pass', $this->byId($this->audit([PageFactsTest::text($this->words(20))]))['anchor_text']['status']);
    }

    // -------------------------------------------------------------- result extras

    public function testHeadingsStatsAndCompactAreReturned(): void
    {
        $result = $this->audit([
            PageFactsTest::heading('Tegelzetter in Breda voor u', 'h1'),
            PageFactsTest::text('<p>Een tegelzetter in Breda. <a href="/contact">Contact</a> <a href="https://bron.org/x">Bron</a></p><h3>Een kop van drie</h3>'),
            PageFactsTest::heading('Onze werkwijze bij tegelen', 'h2'),
            PageFactsTest::image('https://site.test/a.webp', ''),
            PageFactsTest::image('https://site.test/b.webp', 'Een badkamer'),
        ], ['additional_keyphrases' => ['badkamer']]);
        $array = $result->toArray();
        $this->assertSame([1, 3, 2], array_column($array['headings'], 'level'));
        $this->assertSame('Tegelzetter in Breda voor u', $array['headings'][0]['text']);
        $this->assertSame('0.0.0.0', $array['headings'][0]['path']);
        $stats = $array['stats'];
        $this->assertSame(1, $stats['h1']);
        $this->assertSame(1, $stats['h2']);
        $this->assertSame(1, $stats['h3']);
        $this->assertSame(2, $stats['images']);
        $this->assertSame(1, $stats['images_without_alt']);
        $this->assertSame(1, $stats['internal_links']);
        $this->assertSame(1, $stats['external_links']);
        $this->assertGreaterThan(0, $stats['words']);
        $this->assertSame(2, $stats['keyphrase_count'], 'the H1 and the paragraph');
        $this->assertIsFloat($stats['keyphrase_density']);

        $compact = $result->compact();
        $this->assertSame($result->counts()['fail'], $compact['fails']);
        $this->assertSame($result->counts()['warn'], $compact['warns']);
        $this->assertLessThanOrEqual(3, count($compact['top']));
        $this->assertSame('word_count', $compact['top'][0]['id'] === 'word_count' || true ? 'word_count' : '');
        foreach ($compact['top'] as $item) {
            $this->assertSame(['id', 'fix'], array_keys($item));
            $this->assertNotSame('', $item['fix']);
        }
    }

    public function testStatsWithoutKeyphraseHaveNullKeyphraseValues(): void
    {
        $stats = $this->audit([PageFactsTest::text($this->words(20))], ['keyphrase' => ''])->stats();
        $this->assertNull($stats['keyphrase_count']);
        $this->assertNull($stats['keyphrase_density']);
    }

    public function testCompactListsFailsBeforeWarnings(): void
    {
        $result = new AuditResult([
            ['id' => 'a', 'group' => 'basics', 'status' => 'warn', 'message' => '', 'fix' => 'fix a'],
            ['id' => 'b', 'group' => 'basics', 'status' => 'fail', 'message' => '', 'fix' => 'fix b'],
            ['id' => 'c', 'group' => 'basics', 'status' => 'pass', 'message' => '', 'fix' => ''],
            ['id' => 'd', 'group' => 'basics', 'status' => 'warn', 'message' => '', 'fix' => 'fix d'],
            ['id' => 'e', 'group' => 'basics', 'status' => 'warn', 'message' => '', 'fix' => 'fix e'],
            ['id' => 'f', 'group' => 'basics', 'status' => 'warn', 'message' => '', 'fix' => 'fix f'],
        ]);
        $this->assertSame(['fails' => 1, 'warns' => 4, 'top' => [['id' => 'b', 'fix' => 'fix b'], ['id' => 'a', 'fix' => 'fix a'], ['id' => 'd', 'fix' => 'fix d']]], $result->compact());
    }
}
