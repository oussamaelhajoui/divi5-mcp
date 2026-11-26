<?php
namespace Divi5Mcp\Tests\Perf;

use Divi5Mcp\Layout\Node;
use Divi5Mcp\Perf\LayoutHints;
use Divi5Mcp\Perf\PsiParser;
use PHPUnit\Framework\TestCase;

final class PerfTest extends TestCase
{
    private function psi(): array
    {
        $json = json_decode((string) file_get_contents(__DIR__ . '/../integration/mu-plugins/fake-integrations.psi.json'), true);
        $this->assertIsArray($json);
        return $json;
    }

    public function testParsesScoreAndMetrics(): void
    {
        $r = PsiParser::parse($this->psi());
        $this->assertSame(62, $r['score']);
        $this->assertSame(2100, $r['metrics']['fcp_ms']);
        $this->assertSame(4300, $r['metrics']['lcp_ms']);
        $this->assertSame(0.085, $r['metrics']['cls']);
        $this->assertSame(410, $r['metrics']['tbt_ms']);
        $this->assertSame(3501, $r['metrics']['speed_index_ms']);
        $this->assertSame('4.3 s', $r['metrics']['lcp_ms_display']);
        $this->assertSame('AVERAGE', $r['field_data_category']);
        $this->assertSame('mobile', $r['form_factor']);
    }

    public function testOpportunitiesSortedBySavingsAndFlagged(): void
    {
        $r = PsiParser::parse($this->psi());
        $ids = array_column($r['opportunities'], 'id');
        $this->assertSame(['modern-image-formats', 'render-blocking-resources', 'uses-optimized-images'], $ids);
        $this->assertSame(910, $r['opportunities'][0]['savings_ms']);
        $this->assertSame(419840, $r['opportunities'][0]['savings_bytes']);
        $this->assertTrue($r['opportunities'][0]['can_fix_with_mcp']);
        $this->assertFalse($r['opportunities'][1]['can_fix_with_mcp']);
        $this->assertStringContainsString('import_media', $r['opportunities'][0]['hint']);
        $this->assertNotContains('unused-javascript', $ids, 'no savings: not listed');
    }

    public function testDiagnosticsOnlyFailingNonInformative(): void
    {
        $r = PsiParser::parse($this->psi());
        $this->assertSame(['unsized-images', 'dom-size'], array_column($r['diagnostics'], 'id'));
        $this->assertTrue($r['diagnostics'][0]['can_fix_with_mcp']);
    }

    public function testNoPerformanceResultThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Lighthouse said: NO_FCP');
        PsiParser::parse(['lighthouseResult' => ['runtimeError' => ['code' => 'NO_FCP', 'message' => 'NO_FCP']]]);
    }

    private function node(string $name, string $attrsJson, array $children = []): Node
    {
        return Node::block($name, json_decode($attrsJson), $children);
    }

    public function testLayoutHints(): void
    {
        $hero = $this->node('divi/section', '{"module":{"decoration":{"background":{"desktop":{"value":{"image":{"url":"https://x.test/hero.webp"}}}}}}}');
        $img1 = $this->node('divi/image', '{"image":{"innerContent":{"desktop":{"value":{"src":"https://x.test/a.webp","width":"600","height":"400"}}}}}');
        $img2 = $this->node('divi/image', '{"image":{"innerContent":{"desktop":{"value":{"src":"https://x.test/b.webp"}}}}}');
        $text = $this->node('divi/text', '{"module":{"decoration":{"font":{"font":{"desktop":{"value":{"family":"Roboto"}}}},"animation":{"desktop":{"value":{"style":"fade"}}}}},"content":{"innerContent":{"desktop":{"value":"<p><img src=\"https://x.test/c.jpg\" width=\"10\" height=\"10\"></p>"}}}}');
        $head = $this->node('divi/heading', '{"title":{"decoration":{"font":{"font":{"desktop":{"value":{"family":"Oswald"}}}}}}}');
        $vid = $this->node('divi/section', '{"module":{"decoration":{"background":{"desktop":{"value":{"video":{"mp4":"https://x.test/v.mp4"}}}}}}}');
        $video = $this->node('divi/video', '{"video":{"innerContent":{"desktop":{"value":{"src":"https://x.test/v.mp4"}}}}}');
        $r = LayoutHints::analyze([$hero, $img1, $img2, $text, $head, $vid, $video]);

        $this->assertSame(7, $r['module_count']);
        $this->assertSame(3, $r['image_count'], 'video src is not an image');
        $this->assertSame(1, $r['images_missing_dimensions']);
        $this->assertSame(['Oswald', 'Roboto'], $r['font_families']);
        $this->assertSame(1, $r['background_image_count']);
        $this->assertSame(1, $r['video_module_count']);
        $this->assertSame(1, $r['background_video_count']);
        $this->assertSame(1, $r['animation_count']);
        $this->assertSame(['src' => 'https://x.test/hero.webp', 'kind' => 'background image'], $r['likely_above_the_fold_image']);
        $ids = array_column($r['hints'], 'id');
        $this->assertContains('images_without_dimensions', $ids);
        $this->assertContains('video', $ids);
        $this->assertContains('above_the_fold_image', $ids);
        $this->assertNotContains('many_fonts', $ids);
    }

    public function testEmptyLayout(): void
    {
        $r = LayoutHints::analyze([]);
        $this->assertSame(0, $r['module_count']);
        $this->assertNull($r['likely_above_the_fold_image']);
        $this->assertSame([], $r['hints']);
    }
}
