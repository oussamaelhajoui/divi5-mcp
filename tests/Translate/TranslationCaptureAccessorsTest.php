<?php
namespace Divi5Mcp\Tests\Translate;

use Divi5Mcp\Wp\TranslationCapture;
use PHPUnit\Framework\TestCase;

/** The optional extra TranslatePress node accessors: never a second accessor for what TranslatePress or an add-on has. */
final class TranslationCaptureAccessorsTest extends TestCase
{
    public function testAddsAllThreeWhenNothingExists(): void
    {
        $a = TranslationCapture::accessors(['text' => ['selector' => 'p', 'accessor' => 'outertext', 'attribute' => false]]);
        $this->assertSame('img[alt]', $a['image_alt']['selector']);
        $this->assertSame(implode(',', TranslationCapture::META_SELECTORS), $a['meta_desc']['selector']);
        $this->assertSame('title', $a['page_title']['selector']);
    }

    public function testSkipsEachKindAnAddOnProvides(): void
    {
        $existing = [
            'seo_alt' => ['selector' => 'img[alt]', 'accessor' => 'alt', 'attribute' => true],
            'seo_meta' => ['selector' => "meta[name='description'], meta[property=\"og:title\"]", 'accessor' => 'content', 'attribute' => true],
            'seo_title' => ['selector' => 'title', 'accessor' => 'innertext', 'attribute' => false],
        ];
        $a = TranslationCapture::accessors($existing);
        $this->assertArrayNotHasKey('image_alt', $a);
        $this->assertArrayNotHasKey('page_title', $a);
        $this->assertStringNotContainsString('name="description"', $a['meta_desc']['selector'], 'the description an add-on handles is not added twice');
        $this->assertStringNotContainsString('og:title', $a['meta_desc']['selector']);
        $this->assertStringContainsString('og:description', $a['meta_desc']['selector']);
        $this->assertSame('not an array', TranslationCapture::accessors('not an array'));
    }
}
