<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Seo\AuditResult;
use Divi5Mcp\Seo\Auditor;
use Divi5Mcp\Seo\PageFacts;
use PHPUnit\Framework\TestCase;

/** faq_as_text, list_as_text and gallery_as_images: advisory, warn only, never part of the score. */
final class StructureHintsTest extends TestCase
{
    private function ids(PageFacts $facts): array
    {
        $out = [];
        foreach (Auditor::audit($facts, ['available' => true, 'title' => 'x', 'description' => 'y', 'keyphrase' => 'z'], [])->checks() as $check) {
            $out[$check['id']] = $check;
        }
        return $out;
    }

    private function faqHtml(int $questions, string $tag = 'h3'): string
    {
        $html = '';
        for ($i = 1; $i <= $questions; $i++) {
            $html .= '<' . $tag . '>Wat kost vraag ' . $i . '?</' . $tag . '><p>Het antwoord op vraag ' . $i . ' staat hier.</p>';
        }
        return $html;
    }

    public function testQuestionHeadingsInATextModuleWarnAndPointToTheAccordion(): void
    {
        $checks = $this->ids(PageFactsTest::page([PageFactsTest::text($this->faqHtml(3))]));

        $this->assertArrayHasKey('faq_as_text', $checks);
        $this->assertSame(AuditResult::WARN, $checks['faq_as_text']['status']);
        $this->assertSame('structure', $checks['faq_as_text']['group']);
        $this->assertStringContainsString('3 questions', $checks['faq_as_text']['message']);
        $this->assertStringContainsString('path 0.0.0.0', $checks['faq_as_text']['message']);
        $this->assertStringContainsString('get_module_starter', $checks['faq_as_text']['fix']);
        $this->assertStringContainsString('divi/accordion', $checks['faq_as_text']['fix']);
    }

    public function testBoldQuestionLinesCountToo(): void
    {
        $html = '';
        for ($i = 1; $i <= 3; $i++) {
            $html .= '<p><strong>Kan dat in een dag ' . $i . '?</strong></p><p>Meestal wel, antwoord ' . $i . '.</p>';
        }

        $this->assertArrayHasKey('faq_as_text', $this->ids(PageFactsTest::page([PageFactsTest::text($html)])));
    }

    public function testQuestionsSpreadOverTextModulesAreAddedUp(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::text($this->faqHtml(2)), PageFactsTest::text($this->faqHtml(1, 'h2'))]);

        $this->assertArrayHasKey('faq_as_text', $this->ids($facts));
    }

    public function testTwoQuestionsAreNotEnough(): void
    {
        $this->assertArrayNotHasKey('faq_as_text', $this->ids(PageFactsTest::page([PageFactsTest::text($this->faqHtml(2))])));
    }

    public function testAQuestionWithoutAParagraphAfterItDoesNotCount(): void
    {
        $html = '<h3>Eén vraag?</h3><h3>Nog een vraag?</h3><h3>En nog een vraag?</h3><ul><li>geen alinea</li></ul>';

        $this->assertArrayNotHasKey('faq_as_text', $this->ids(PageFactsTest::page([PageFactsTest::text($html)])));
    }

    public function testBoldTextThatIsNotAQuestionOrNotTheWholeLineDoesNotCount(): void
    {
        $html = '';
        for ($i = 1; $i <= 4; $i++) {
            $html .= '<p><strong>Let op</strong> wat kost dit?</p><p>Antwoord.</p><p><strong>Belangrijk ' . $i . '.</strong></p><p>Tekst.</p>';
        }

        $this->assertArrayNotHasKey('faq_as_text', $this->ids(PageFactsTest::page([PageFactsTest::text($html)])));
    }

    public function testNoHintWhenThePageAlreadyHasAnAccordionOrToggle(): void
    {
        foreach (['divi/accordion', 'divi/toggle'] as $module) {
            $facts = PageFactsTest::page([PageFactsTest::text($this->faqHtml(4)), PageFactsTest::module($module, [])]);
            $this->assertArrayNotHasKey('faq_as_text', $this->ids($facts), $module);
        }
    }

    public function testQuestionsInAHeadingModuleAreNotInsideATextModule(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::heading('Wat kost het?', 'h2'), PageFactsTest::heading('Hoe lang duurt het?', 'h2'), PageFactsTest::heading('Is er garantie?', 'h2')]);

        $this->assertArrayNotHasKey('faq_as_text', $this->ids($facts));
    }

    public function testNumberedListAsText(): void
    {
        $html = '<p>Zo werkt het:</p><ol><li>Intake bij u thuis</li><li>Offerte binnen twee dagen</li><li>Uitvoering door ons team</li></ol>';
        $checks = $this->ids(PageFactsTest::page([PageFactsTest::text($html)]));

        $this->assertSame(AuditResult::WARN, $checks['list_as_text']['status']);
        $this->assertStringContainsString('3 steps', $checks['list_as_text']['message']);
        $this->assertStringContainsString('advice, not an error', $checks['list_as_text']['message']);
        $this->assertStringContainsString('divi/icon-list', $checks['list_as_text']['fix']);
    }

    public function testStepParagraphsAsText(): void
    {
        $html = '<p>Stap 1: intake.</p><p>Stap 2: offerte.</p><p>Stap 3: uitvoering.</p>';

        $this->assertArrayHasKey('list_as_text', $this->ids(PageFactsTest::page([PageFactsTest::text($html)])));
    }

    public function testShortOrUnorderedListsAreFine(): void
    {
        $short = '<ol><li>Een</li><li>Twee</li></ol>';
        $bullets = '<ul><li>Een</li><li>Twee</li><li>Drie</li><li>Vier</li></ul>';

        $this->assertArrayNotHasKey('list_as_text', $this->ids(PageFactsTest::page([PageFactsTest::text($short . $bullets)])));
    }

    public function testNoListHintWhenThereIsAnIconListOrTimeline(): void
    {
        $html = '<ol><li>Een</li><li>Twee</li><li>Drie</li></ol>';
        foreach (['divi/icon-list', 'divi/timeline'] as $module) {
            $this->assertArrayNotHasKey('list_as_text', $this->ids(PageFactsTest::page([PageFactsTest::text($html), PageFactsTest::module($module, [])])), $module);
        }
    }

    public function testFourImagesInOneRowSuggestAGallery(): void
    {
        $images = [];
        for ($i = 1; $i <= 4; $i++) {
            $images[] = PageFactsTest::image('https://site.test/wp-content/uploads/' . $i . '.webp', 'Foto ' . $i);
        }
        $checks = $this->ids(PageFactsTest::page($images));

        $this->assertSame(AuditResult::WARN, $checks['gallery_as_images']['status']);
        $this->assertStringContainsString('4 separate image modules', $checks['gallery_as_images']['message']);
        $this->assertStringContainsString('divi/gallery', $checks['gallery_as_images']['fix']);
    }

    public function testImagesInDifferentRowsDoNotCountTogether(): void
    {
        $row = static function (int $n): Node {
            $images = [];
            for ($i = 0; $i < $n; $i++) {
                $images[] = PageFactsTest::image('https://site.test/a' . $i . '.webp', 'Foto ' . $i);
            }
            return Node::block('divi/row', null, [Node::block('divi/column', null, $images)]);
        };
        $layout = Layout::fromContent('');
        $layout->replaceRoots([Node::block('divi/section', null, [$row(3), $row(3)])], true);
        $facts = PageFacts::fromLayout($layout, ['site_host' => 'site.test']);

        $this->assertArrayNotHasKey('gallery_as_images', $this->ids($facts));
    }

    public function testThreeImagesOrAnExistingGalleryGiveNoHint(): void
    {
        $three = [];
        for ($i = 1; $i <= 3; $i++) {
            $three[] = PageFactsTest::image('https://site.test/' . $i . '.webp', 'Foto ' . $i);
        }
        $this->assertArrayNotHasKey('gallery_as_images', $this->ids(PageFactsTest::page($three)));

        $four = $three;
        $four[] = PageFactsTest::image('https://site.test/4.webp', 'Foto 4');
        $four[] = PageFactsTest::module('divi/gallery', []);
        $this->assertArrayNotHasKey('gallery_as_images', $this->ids(PageFactsTest::page($four)));
    }

    public function testTheHintsNeverFailAndAreLeftOutOfTheScore(): void
    {
        $plain = PageFactsTest::page([PageFactsTest::text('<p>Gewone tekst zonder vragen.</p>')]);
        $withHints = PageFactsTest::page([PageFactsTest::text('<p>Gewone tekst zonder vragen.</p>' . $this->faqHtml(3) . '<ol><li>a</li><li>b</li><li>c</li></ol>')]);
        $seo = ['available' => true, 'title' => 'x', 'description' => 'y', 'keyphrase' => 'z'];

        $a = Auditor::audit($plain, $seo, []);
        $b = Auditor::audit($withHints, $seo, []);

        $hints = array_filter($b->checks(), static function (array $c): bool {
            return in_array($c['id'], AuditResult::UNSCORED, true);
        });
        $this->assertCount(2, $hints);
        foreach ($hints as $check) {
            $this->assertSame(AuditResult::WARN, $check['status']);
            $this->assertSame('structure', $check['group']);
        }
        // the extra words change other checks a little, so compare the score of the same checks without the hints
        $without = new AuditResult(array_values(array_filter($b->checks(), static function (array $c): bool {
            return !in_array($c['id'], AuditResult::UNSCORED, true);
        })), true);
        $this->assertSame($without->score(), $b->score());
        $this->assertSame($a->hasFailures(), $b->hasFailures());
    }

    public function testAPageWithoutAnyOfThisAddsNoStructureCheck(): void
    {
        $checks = $this->ids(PageFactsTest::page([PageFactsTest::heading('Tegelzetter in Breda', 'h1'), PageFactsTest::text('<p>Gewone tekst.</p>')]));

        foreach ($checks as $check) {
            $this->assertNotSame('structure', $check['group']);
        }
    }
}
