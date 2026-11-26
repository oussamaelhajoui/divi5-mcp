<?php
namespace Divi5Mcp\Tests\Perf;

use Divi5Mcp\Perf\DiviPerformance;
use Divi5Mcp\Perf\StyleFlash;
use PHPUnit\Framework\TestCase;

final class DiviPerformanceTest extends TestCase
{
    public function testReadDefaultsStoredAndUnknown(): void
    {
        $r = DiviPerformance::read(['divi_critical_css' => 'off', 'divi_dynamic_new_thing' => 'on', 'et_pb_product_tour_global' => 'on', 'divi_logo' => 'x.png']);
        $this->assertSame('off', $r['settings']['critical_css']['value']);
        $this->assertTrue($r['settings']['critical_css']['stored']);
        $this->assertSame('Medium', $r['settings']['critical_threshold_height']['value']);
        $this->assertFalse($r['settings']['critical_threshold_height']['stored']);
        $this->assertSame(['divi_dynamic_new_thing' => 'on'], $r['unknown_keys']);
        $this->assertCount(count(DiviPerformance::SETTINGS), DiviPerformance::read(null)['settings']);
    }

    public function testChanges(): void
    {
        $this->assertSame(['divi_critical_css' => 'off', 'divi_critical_threshold_height' => 'High', 'divi_inline_stylesheet' => 'on'],
            DiviPerformance::changes(['critical_css' => false, 'critical_threshold_height' => 'high', 'inline_stylesheet' => 'on']));
        $this->assertSame('critical_css', DiviPerformance::idOf('divi_critical_css'));
        foreach ([[], ['nope' => 'on'], ['critical_css' => 'yes'], ['critical_threshold_height' => 'Huge'], 'x'] as $bad) {
            try {
                DiviPerformance::changes($bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFlashFixture(): void
    {
        $r = StyleFlash::analyze((string) file_get_contents(__DIR__ . '/../fixtures/styleflash/flash.html'));
        $this->assertTrue($r['first_module_found']);
        $this->assertTrue($r['divi_critical_css_present']);
        $this->assertFalse($r['global_variables_before_first_module']);
        $this->assertFalse($r['module_styles_before_first_module']);
        $ids = array_column($r['causes'], 'id');
        $this->assertSame(['divi_stylesheet_deferred', 'module_styles_late', 'global_variables_late', 'optimizer_rewrites_css'], $ids);
        $this->assertStringContainsString('critical_css: "off"', $r['causes'][0]['fix']);
        $this->assertContains('SiteGround Speed Optimizer (Combine CSS)', $r['optimizers_detected']);
        $modes = array_column($r['stylesheets'], 'mode', 'id');
        $this->assertSame('deferred (preload + onload)', $modes['divi-dynamic-late-css']);
        $this->assertSame('render-blocking', $modes['siteground-optimizer-combined-css-1a2b3c-css']);
        $this->assertSame('late (in the body)', $modes['wp-block-library-css']);
        $this->assertStringStartsWith('Likely style flash', $r['verdict']);
        $this->assertStringNotContainsString('?ver=', (string) json_encode($r));
    }

    public function testCleanFixture(): void
    {
        $r = StyleFlash::analyze((string) file_get_contents(__DIR__ . '/../fixtures/styleflash/clean.html'));
        $this->assertSame([], $r['causes']);
        $this->assertTrue($r['global_variables_before_first_module']);
        $this->assertTrue($r['module_styles_before_first_module']);
        $this->assertSame(1, $r['render_blocking_stylesheets']);
        $this->assertSame(1, $r['deferred_stylesheets']);
        $this->assertStringStartsWith('No style-flash pattern', $r['verdict']);
    }

    public function testNoModules(): void
    {
        $r = StyleFlash::analyze('<html><head><style>:root{--gcid-a:#000}</style></head><body><p>x</p></body></html>');
        $this->assertFalse($r['first_module_found']);
        $this->assertSame([], $r['causes']);
    }
}
