<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\Values;
use Divi5Mcp\Seo\PageFacts;
use PHPUnit\Framework\TestCase;

final class PageFactsTest extends TestCase
{
    public static function module(string $name, array $attrs): Node
    {
        return Node::block($name, Values::toObject($attrs));
    }

    public static function text(string $html): Node
    {
        return self::module('divi/text', ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]]);
    }

    public static function heading(string $text, ?string $level): Node
    {
        $attrs = ['title' => ['innerContent' => ['desktop' => ['value' => $text]]]];
        if ($level !== null) {
            $attrs['title']['decoration'] = ['font' => ['font' => ['desktop' => ['value' => ['headingLevel' => $level]]]]];
        }
        return self::module('divi/heading', $attrs);
    }

    public static function image(string $src, string $alt, string $link = ''): Node
    {
        return self::module('divi/image', ['image' => ['innerContent' => ['desktop' => ['value' => ['src' => $src, 'alt' => $alt, 'linkUrl' => $link]]]]]);
    }

    public static function button(string $text, string $url): Node
    {
        return self::module('divi/button', ['button' => ['innerContent' => ['desktop' => ['value' => ['text' => $text, 'linkUrl' => $url]]]]]);
    }

    /** @param Node[] $modules */
    public static function page(array $modules, array $meta = []): PageFacts
    {
        $section = Node::block('divi/section', null, [Node::block('divi/row', null, [Node::block('divi/column', null, $modules)])]);
        $layout = Layout::fromContent('');
        $layout->replaceRoots([$section], true);
        return PageFacts::fromLayout($layout, $meta + ['site_host' => 'example.nl', 'slug' => 'tegelzetter-breda']);
    }

    public function testHeadingsFromHtmlAndHeadingModuleWithLevelsAndPaths(): void
    {
        $facts = self::page([
            self::heading('Hoofdkop', 'h1'),
            self::heading('Zonder niveau', null),
            self::text('<h3>Kop drie</h3><p>Tekst</p>'),
        ]);

        $this->assertSame([1, 1, 3], $facts->headingLevels()); // divi/heading defaults to h1
        $this->assertSame('0.0.0.0', $facts->headings[0]['path']);
        $this->assertSame('divi/heading', $facts->headings[0]['source']);
        $this->assertSame('html', $facts->headings[2]['source']);
        $this->assertSame('0.0.0.2', $facts->headings[2]['path']);
    }

    public function testFirstParagraphWordCountAndParagraphs(): void
    {
        $facts = self::page([
            self::heading('Titel hier', 'h1'),
            self::text("<p>Eerste alinea met vijf woorden.</p>\n<p>Tweede alinea.</p>"),
        ]);

        $this->assertSame('Eerste alinea met vijf woorden.', $facts->firstParagraph['text']);
        $this->assertCount(2, $facts->paragraphs);
        $this->assertSame(2 + 5 + 2, $facts->wordCount);
    }

    public function testImagesFromModuleAndHtmlAndBackgrounds(): void
    {
        $bg = self::module('divi/column', ['module' => ['decoration' => ['background' => ['desktop' => ['value' => ['image' => ['url' => 'https://example.nl/bg.jpg']]]]]]]);
        $section = Node::block('divi/section', null, [Node::block('divi/row', null, [$bg, Node::block('divi/column', null, [
            self::image('https://example.nl/a.jpg', 'Een tegelvloer'),
            self::image('https://example.nl/b.jpg', ''),
            self::text('<p><img src="/c.jpg" alt="Badkamer"> <img src="/d.jpg"></p>'),
        ])])]);
        $layout = Layout::fromContent('');
        $layout->replaceRoots([$section], true);
        $facts = PageFacts::fromLayout($layout, ['site_host' => 'example.nl']);

        $this->assertCount(4, $facts->images);
        $this->assertSame(1, $facts->backgroundImages);
        $this->assertSame('Een tegelvloer', $facts->images[0]['alt']);
        $this->assertSame('', $facts->images[1]['alt']);
        $this->assertSame('Badkamer', $facts->images[2]['alt']);
        $this->assertSame('html', $facts->images[3]['source']);
        $this->assertSame('', $facts->images[3]['alt']);
    }

    public function testLinksSplitInternalExternalAndIgnoreAnchors(): void
    {
        $facts = self::page([
            self::text('<p><a href="https://www.example.nl/contact">Contact</a> <a href="/over-ons">Over</a> <a href="https://andere.com/x">Bron</a> <a href="#top">Top</a> <a href="mailto:a@b.nl">Mail</a> <a href="tel:0612">Bel</a></p>'),
            self::button('Offerte', 'https://example.nl/offerte'),
            self::image('https://example.nl/a.jpg', 'x', 'https://derde.org/'),
        ]);

        $this->assertCount(3, $facts->internalLinks());
        $this->assertCount(2, $facts->externalLinks());
        $this->assertSame('Contact', $facts->internalLinks()[0]['text']);
    }

    public function testBrokenHtmlAndUnicodeDoNotFail(): void
    {
        $facts = self::page([self::text('<p>Café <b>één</b> <p>tweede <i>zonder sluiting<h2>Kop ü</h3> <<>')]);

        $this->assertGreaterThan(3, $facts->wordCount);
        $this->assertStringContainsString('Café één', $facts->text);
    }

    public function testCoreBlocksAndFreeHtmlOnAnUnwrappedPage(): void
    {
        $layout = Layout::fromContent("<p>Los stuk met tekst</p>\n\n<!-- wp:paragraph -->\n<p>Kernblok tekst</p>\n<!-- /wp:paragraph -->");
        $facts = PageFacts::fromLayout($layout, []);

        $this->assertSame(6, $facts->wordCount);
        $this->assertNull($facts->paragraphs[0]['path']);
        $this->assertSame('0', $facts->paragraphs[1]['path']);
    }

    public function testEmptyLayout(): void
    {
        $facts = PageFacts::fromLayout(Layout::fromContent(''), []);

        $this->assertSame(0, $facts->wordCount);
        $this->assertNull($facts->firstParagraph);
    }

    public function testBlurbAndFullwidthImageAreReadGenerically(): void
    {
        $blurb = self::module('divi/blurb', [
            'imageIcon' => ['innerContent' => ['desktop' => ['value' => ['src' => 'https://example.nl/i.png', 'titleText' => 'Titel als alt']]]],
            'title' => ['innerContent' => ['desktop' => ['value' => 'Blurb kop']]],
            'content' => ['innerContent' => ['desktop' => ['value' => '<p>Blurb tekst</p>']]],
        ]);
        $full = self::module('divi/fullwidth-image', ['image' => ['innerContent' => ['desktop' => ['value' => ['src' => 'https://example.nl/f.jpg', 'alt' => 'Breed']]]]]);
        $facts = self::page([$blurb, $full]);

        $this->assertCount(2, $facts->images);
        $this->assertSame('Titel als alt', $facts->images[0]['alt']);
        $this->assertSame('Breed', $facts->images[1]['alt']);
        $this->assertSame([], $facts->headings); // a blurb title without headingLevel is text, not a heading
        $this->assertStringContainsString('Blurb kop', $facts->text);
    }

    public function testTitleWithHeadingLevelOnOtherModuleIsAHeading(): void
    {
        $facts = self::page([self::module('divi/blurb', ['title' => ['innerContent' => ['desktop' => ['value' => 'Kop']], 'decoration' => ['font' => ['font' => ['desktop' => ['value' => ['headingLevel' => 'h4']]]]]]])]);

        $this->assertSame([4], $facts->headingLevels());
    }

    public function testListOfImagesInAttributesIsAGallery(): void
    {
        $gallery = self::module('divi/gallery', ['images' => ['innerContent' => ['desktop' => ['value' => [
            ['url' => 'https://example.nl/1.jpg', 'alt' => 'Een'],
            ['src' => 'https://example.nl/2.jpg', 'alt' => ''],
        ]]]]]);
        $facts = self::page([$gallery]);

        $this->assertCount(2, $facts->images);
        $this->assertSame([], $facts->unreadableImageModules);
    }

    public function testImageModuleWithoutReadableImagesIsReported(): void
    {
        $facts = self::page([self::module('divi/slider', ['module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => 'x']]]]])]);

        $this->assertCount(0, $facts->images);
        $this->assertSame('divi/slider', $facts->unreadableImageModules[0]['module']);
        $this->assertSame('0.0.0.0', $facts->unreadableImageModules[0]['path']);
    }

    public function testNoscriptImagesAreIgnored(): void
    {
        $facts = self::page([self::text('<p><img src="/a.jpg" alt="x"><noscript><img src="/a.jpg" alt="x"></noscript></p>')]);

        $this->assertCount(1, $facts->images);
    }

    public function testBrSeparatesWordsAndTextBlocksStaySeparate(): void
    {
        $facts = self::page([self::text('<p>Tegels<br>Breda</p><p>Eind</p><div>Begin</div>')]);

        $this->assertSame(4, $facts->wordCount);
        $this->assertContains('Tegels Breda', $facts->textBlocks);
    }

    public function testPostStatusIsKept(): void
    {
        $this->assertSame('draft', self::page([], ['post_status' => 'draft'])->postStatus);
    }

    public function testVideoAndAudioSourcesAreNotImages(): void
    {
        $video = self::module('divi/video', ['video' => ['innerContent' => ['desktop' => ['value' => ['src' => 'https://example.nl/a.mp4']]]]]);
        $cover = self::module('divi/text', ['clip' => ['innerContent' => ['desktop' => ['value' => ['src' => 'https://example.nl/b.WEBM?x=1']]]]]);
        $audioKey = self::module('divi/text', ['audioPlayer' => ['innerContent' => ['desktop' => ['value' => ['src' => 'https://example.nl/c.jpg']]]]]);
        $sound = self::module('divi/text', ['file' => ['innerContent' => ['desktop' => ['value' => ['src' => '/x.mp3']]]]]);
        $real = self::module('divi/image', ['image' => ['innerContent' => ['desktop' => ['value' => ['src' => 'https://example.nl/d.jpg?v=2', 'alt' => 'Echt']]]]]);
        $more = self::module('divi/text', ['a' => ['innerContent' => ['desktop' => ['value' => ['src' => '/a.mkv']]]], 'b' => ['innerContent' => ['desktop' => ['value' => ['src' => '/b.FLAC']]]], 'c' => ['innerContent' => ['desktop' => ['value' => ['src' => '/c.3gp']]]]]);
        $facts = self::page([$video, $cover, $audioKey, $sound, $more, $real]);

        $this->assertCount(1, $facts->images);
        $this->assertSame('Echt', $facts->images[0]['alt']);
        $this->assertSame([], $facts->unreadableImageModules); // video is not an image-type module
    }
}
