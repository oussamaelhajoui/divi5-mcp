<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\TextExtractor;
use Divi5Mcp\Layout\Values;
use PHPUnit\Framework\TestCase;

final class TextExtractorTest extends TestCase
{
    private function text(string $html, string $label = 'x'): Node
    {
        return Node::block('divi/text', Values::toObject([
            'content' => ['innerContent' => ['desktop' => ['value' => $html]]],
            'module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => $label]]]],
        ]));
    }

    public function testExtractsAndNormalizesInnerContent(): void
    {
        $roots = [Node::block('divi/section', null, [Node::block('divi/row', null, [Node::block('divi/column', null, [
            $this->text('<p>Hallo&nbsp;<b>wereld</b></p>', 'Not content'),
        ])])])];

        $this->assertSame(['Hallo wereld'], TextExtractor::texts($roots));
    }

    public function testSeparatesParagraphsAndKeepsInlineTagsTogether(): void
    {
        $node = $this->text("<p>Eerste</p>\n<p>Tweede&amp;  derde</p><p>Hal<b>lo</b></p>");

        $this->assertSame(['Eerste Tweede& derde Hallo'], TextExtractor::texts([$node]));
    }

    public function testCoversCoreBlocksAndTopLevelHtml(): void
    {
        $layout = Layout::fromContent("<!-- wp:paragraph -->\n<p>Kernblok <b>tekst</b></p>\n<!-- /wp:paragraph -->\n\n<p>Los stuk</p>\n\n<!-- wp:divi/section /-->");

        $this->assertSame(['Kernblok tekst', 'Los stuk'], TextExtractor::texts($layout->topNodes()));
    }

    public function testDroppedReportsCoreAndTopLevelText(): void
    {
        $old = Layout::fromContent("<!-- wp:paragraph -->\n<p>Oude kern</p>\n<!-- /wp:paragraph -->\n<p>Oude los</p>");
        $new = Layout::fromContent('');
        $new->replaceRoots([$this->text('<p>Nieuw</p>')], true);

        $this->assertSame(['Oude kern', 'Oude los'], TextExtractor::dropped($old->topNodes(), $new->topNodes()));
    }

    public function testWhitespaceOnlyTopLevelHtmlIsIgnored(): void
    {
        $layout = Layout::fromContent("<!-- wp:divi/section /-->\n\n<!-- wp:divi/section /-->");

        $this->assertSame([], TextExtractor::texts($layout->topNodes()));
    }

    public function testDeduplicatesAndSkipsEmpty(): void
    {
        $roots = [$this->text('<p>Zelfde</p>'), $this->text('Zelfde'), $this->text('<p> </p>'), $this->text('Ander')];

        $this->assertSame(['Zelfde', 'Ander'], TextExtractor::texts($roots));
    }

    public function testNestedInnerContentValues(): void
    {
        $button = Node::block('divi/button', Values::toObject([
            'button' => ['innerContent' => ['desktop' => ['value' => ['text' => 'Klik hier', 'linkUrl' => 'https://x.test']]]],
        ]));

        $this->assertSame(['Klik hier'], TextExtractor::texts([$button]));
    }

    public function testSkipsValuesThatAreNotProse(): void
    {
        $skipped = ['https://x.test/a', 'HTTP://x.test', '//cdn.x.test/a.js', '/over-ons', '#top', 'mailto:a@x.test', 'tel:+3112345', '12 / 34', '...'];
        $nodes = [];
        foreach ($skipped as $value) {
            $nodes[] = $this->text($value);
        }
        $nodes[] = $this->text('Gewone tekst');

        $this->assertSame(['Gewone tekst'], TextExtractor::texts($nodes));
    }

    public function testDroppedReportsTextThatDisappeared(): void
    {
        $old = [$this->text('<p>Blijft</p>'), $this->text('<p>Weg</p>')];
        $new = [$this->text('<p>Blijft</p>')];

        $this->assertSame(['Weg'], TextExtractor::dropped($old, $new));
    }

    public function testDroppedIgnoresTextThatMovedToAnotherModule(): void
    {
        $old = [$this->text('<p>Verhuisd</p>')];
        $new = [Node::block('divi/blurb', Values::toObject(['content' => ['innerContent' => ['desktop' => ['value' => 'Een Verhuisd stuk']]]]))];

        $this->assertSame([], TextExtractor::dropped($old, $new));
    }
}
