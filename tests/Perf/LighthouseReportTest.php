<?php
namespace Divi5Mcp\Tests\Perf;

use Divi5Mcp\Perf\FixHints;
use Divi5Mcp\Perf\LighthouseReport;
use PHPUnit\Framework\TestCase;

final class LighthouseReportTest extends TestCase
{
    private function json(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../integration/mu-plugins/it-lighthouse.psi.json'), true);
    }

    public function testSummary(): void
    {
        $s = LighthouseReport::build($this->json(), ['summary'])['summary'];
        $this->assertSame(['performance' => 52, 'accessibility' => 81, 'best-practices' => 78, 'seo' => 90], $s['scores']);
        $this->assertSame(5200, $s['lab']['lcp_ms']);
        $this->assertSame(0.717, $s['lab']['cls']);
        $this->assertSame(120, $s['lab']['ttfb_ms']);
        $this->assertSame('page', $s['field']['scope']);
        $this->assertSame(['p75' => 0.71, 'category' => 'SLOW'], $s['field']['cls']);
        $this->assertSame(3400, $s['field']['lcp_ms']['p75']);
        $this->assertSame('mobile', $s['form_factor']);
    }

    public function testOpportunities(): void
    {
        $o = LighthouseReport::build($this->json(), ['opportunities'])['opportunities'];
        $this->assertSame(['render-blocking-resources', 'unused-css-rules'], array_column($o['savings'], 'id'));
        $this->assertStringContainsString('diagnose_style_flash', $o['savings'][0]['fix_hint']);
        $this->assertSame(600, $o['render_blocking'][0]['wasted_ms']);
        $this->assertStringContainsString('et_pb_image', $o['lcp']['element']['selector']);
        $this->assertSame(['TTFB' => 600, 'Load Delay' => 2100, 'Load Time' => 1800, 'Render Delay' => 700], $o['lcp']['phases_ms']);
        $this->assertStringContainsString('preload_image', $o['lcp']['fix_hint']);
        $this->assertSame('a.et_pb_button_0', $o['cls_culprits'][0]['element']['selector'], 'largest shift first');
        $this->assertSame(180, $o['long_tasks'][0]['duration_ms']);
        $this->assertSame('Google Fonts', $o['third_parties'][1]['entity']);
    }

    public function testConsoleAndNetwork(): void
    {
        $r = LighthouseReport::build($this->json(), ['console', 'network'], ['network_sort' => 'size', 'network_top' => 3]);
        $c = $r['console'];
        $this->assertSame(2, $c['error_count']);
        $this->assertSame('javascript', $c['errors'][1]['source']);
        $this->assertSame(42, $c['errors'][1]['line']);
        $this->assertNotNull($c['fix_hint']);
        $n = $r['network'];
        $this->assertSame(5, $n['requests']);
        $this->assertSame(21000 + 98000 + 420000 + 400 + 98000, $n['transfer_bytes']);
        $this->assertSame('https://site.test/wp-content/uploads/missing.woff2', $n['failed'][0]['url'], 'failed requests listed separately');
        $this->assertCount(3, $n['top']);
        $this->assertSame(420000, $n['top'][0]['transfer_bytes']);
        $this->assertSame(['requests' => 1, 'transfer_bytes' => 420000], $n['per_type']['Image']);
        $byStart = LighthouseReport::build($this->json(), ['network'], ['network_sort' => 'start'])['network']['top'];
        $this->assertSame([0, 620, 900, 2700], array_column($byStart, 'start_ms'));
    }

    public function testAccessibilitySeoDiagnostics(): void
    {
        $r = LighthouseReport::build($this->json(), ['accessibility', 'seo', 'diagnostics']);
        $this->assertSame(81, $r['accessibility']['score']);
        $this->assertSame(['image-alt', 'meta-viewport'], array_column($r['accessibility']['failed'], 'id'));
        $this->assertStringContainsString('viewport_zoom', $r['accessibility']['failed'][1]['fix_hint']);
        $this->assertStringContainsString('user-scalable=0', $r['accessibility']['failed'][1]['nodes'][0]['snippet']);
        $this->assertSame(['meta-description'], array_column($r['seo']['failed'], 'id'));
        $this->assertStringContainsString('set_seo', $r['seo']['failed'][0]['fix_hint']);
        $ids = array_column($r['diagnostics'], 'id');
        $this->assertContains('largest-contentful-paint-element', $ids);
        $this->assertContains('image-aspect-ratio', $ids);
        $this->assertNotContains('errors-in-console', $ids);
    }

    public function testSizeAndErrors(): void
    {
        $all = LighthouseReport::build($this->json(), LighthouseReport::SECTIONS);
        $this->assertLessThan(20480, strlen((string) json_encode($all)));
        $this->expectException(\InvalidArgumentException::class);
        LighthouseReport::build(['lighthouseResult' => ['runtimeError' => ['message' => 'NO_FCP']]], ['summary']);
    }

    /** The recorded fixture blown up: 20 failing a11y audits x 5 long nodes, 200 requests with long URLs, 30 long console errors. */
    private function oversized(): array
    {
        $j = $this->json();
        $lh = &$j['lighthouseResult'];
        $long = str_repeat('x', 400);
        for ($i = 0; $i < 20; $i++) {
            $id = 'a11y-audit-' . $i;
            $lh['categories']['accessibility']['auditRefs'][] = ['id' => $id, 'weight' => 20 - $i];
            $nodes = [];
            for ($n = 0; $n < 5; $n++) {
                $nodes[] = ['node' => ['selector' => 'div.et_pb_section_' . $i . ' > div.row_' . $n . ' ' . $long, 'snippet' => '<div class="' . $long . '">', 'nodeLabel' => 'Label ' . $long]];
            }
            $lh['audits'][$id] = ['id' => $id, 'title' => 'Audit ' . $i, 'score' => 0, 'scoreDisplayMode' => 'binary', 'details' => ['type' => 'table', 'items' => $nodes]];
        }
        for ($i = 0; $i < 200; $i++) {
            $lh['audits']['network-requests']['details']['items'][] = ['url' => 'https://site.test/wp-content/plugins/some-plugin/assets/' . $i . '/' . $long, 'resourceType' => 'Script', 'statusCode' => 200, 'transferSize' => 1000 + $i, 'networkRequestTime' => $i, 'networkEndTime' => $i + 50, 'priority' => 'Low', 'finished' => true];
        }
        for ($i = 0; $i < 30; $i++) {
            $lh['audits']['errors-in-console']['details']['items'][] = ['source' => 'javascript', 'description' => 'Error ' . $i . ' ' . $long, 'sourceLocation' => ['url' => 'https://site.test/x' . $i . '.js?' . $long, 'line' => $i]];
        }
        return $j;
    }

    public function testEveryAnswerFitsTheBudgetAndSaysWhatWasLeftOut(): void
    {
        $big = $this->oversized();
        foreach ([LighthouseReport::SECTIONS, ['accessibility'], ['network'], ['console'], ['accessibility', 'network', 'console']] as $sections) {
            $r = LighthouseReport::build($big, $sections, ['network_top' => 60]);
            $this->assertLessThanOrEqual(LighthouseReport::BUDGET, LighthouseReport::bytes($r), implode(',', $sections));
            $this->assertArrayHasKey('truncated', $r, implode(',', $sections));
            $this->assertNotEmpty($r['truncated']['next_pages']);
            $this->assertStringContainsString('offset', $r['truncated']['how_to_get_the_rest']);
        }
        // One section: the omitted count is exact and the next page starts where this one stopped.
        $a = LighthouseReport::build($big, ['accessibility']);
        $shown = count($a['accessibility']['failed']);
        $this->assertSame(15 - $shown, $a['truncated']['omitted_rows']['accessibility.failed']);
        $this->assertSame([['section' => 'accessibility', 'offset' => $shown]], $a['truncated']['next_pages']);
        $this->assertSame(22, $a['accessibility']['failed_total']);
        $next = LighthouseReport::build($big, ['accessibility'], ['offset' => $shown, 'limit' => 3]);
        $this->assertCount(3, $next['accessibility']['failed']);
        $this->assertNotContains($next['accessibility']['failed'][0]['id'], array_column($a['accessibility']['failed'], 'id'), 'the next page has new rows');
        $this->assertArrayNotHasKey('truncated', $next, 'a small page fits as it is');
        // A tight budget (what the tool leaves after its own fields) is honoured too.
        $this->assertLessThanOrEqual(9000, LighthouseReport::bytes(LighthouseReport::build($big, LighthouseReport::SECTIONS, ['budget' => 9000])));
    }

    public function testFixHintsMentionRealTools(): void
    {
        $this->assertStringContainsString('update_media', FixHints::hint('image-alt'));
        $this->assertFalse(FixHints::fixable('legacy-javascript'));
        $this->assertTrue(FixHints::fixable('image-alt'));
        $this->assertStringContainsString('Not something', FixHints::hint('made-up-audit'));
    }
}
