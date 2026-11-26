<?php
namespace Divi5Mcp\Tests\Variables;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Variables\Catalogue;
use Divi5Mcp\Variables\Ids;
use Divi5Mcp\Variables\Reference;
use Divi5Mcp\Variables\Usage;
use Divi5Mcp\Variables\ValueGrammar;
use PHPUnit\Framework\TestCase;

final class VariablesTest extends TestCase
{
    public function testNumberGrammar(): void
    {
        foreach (['16px', '1.5rem', '0', '100%', '6vw', 'clamp(1.25rem, 4vw + 0.5rem, 3.5rem)', 'calc(100% - 2rem)', 'min(90vw, 1200px)',
            'max(1rem, 2vh)', 'clamp(2rem, calc(1rem + 2vw), 4rem)', 'calc(var(--gvid-abc123) * 2)', '-8px', '.5em'] as $ok) {
            $this->assertTrue(ValueGrammar::isNumber($ok), $ok);
        }
        foreach (['', 'url(x)', 'clamp(1rem, 2rem)', 'calc(1rem + 2rem', '1rem)', 'red', '16px; color: red', 'expression(alert(1))', '1rem + 2rem',
            'clamp(1rem,2vw,3rem)}', 'var(--other)', str_repeat('1', 121), 'calc()', 'attr(x)'] as $bad) {
            $this->assertFalse(ValueGrammar::isNumber($bad), $bad);
        }
    }

    public function testUrlsAndFonts(): void
    {
        $this->assertTrue(ValueGrammar::isUrl('/contact/'));
        $this->assertTrue(ValueGrammar::isUrl('https://site.test/a.webp'));
        $this->assertFalse(ValueGrammar::isUrl('javascript:alert(1)'));
        $this->assertFalse(ValueGrammar::isUrl('//evil.test/x'));
        $this->assertTrue(ValueGrammar::isSameSite('https://Site.test/x', 'site.test'));
        $this->assertFalse(ValueGrammar::isSameSite('https://other.test/x', 'site.test'));
        $this->assertTrue(ValueGrammar::isFont('Open Sans'));
        $this->assertFalse(ValueGrammar::isFont('Arial; x'));
    }

    /** Divi prints image variables unquoted as url(VALUE) and fonts as 'VALUE' inside :root{} on every page. */
    public function testNoValueBreaksOutOfItsCssContext(): void
    {
        foreach (['https://site.test/a.jpg);}body{display:none}x{y:url(https://site.test/b', 'https://site.test/a b.jpg', 'https://site.test/a.jpg"x',
            "https://site.test/a.jpg'x", 'https://site.test/a(1).jpg', 'https://site.test/a;b', 'https://site.test/{a}', '/a,b', '/a\\b', '/a<b'] as $bad) {
            $this->assertFalse(ValueGrammar::isUrl($bad), $bad);
        }
        foreach (['https://site.test/wp-content/uploads/2026/11/a-b_c.webp', '/contact/?a=1&b=2#x', 'https://site.test/%C3%A9.jpg'] as $ok) {
            $this->assertTrue(ValueGrammar::isUrl($ok), $ok);
        }
        foreach (["Open Sans'", "O'Neil", 'A;B', 'A}B'] as $bad) {
            $this->assertFalse(ValueGrammar::isFont($bad), $bad);
        }
        foreach (['1px/*x*/', 'calc(1px /* x */ + 2px)', '1px\\', 'calc(1px+2px)}', 'expression(1)', 'min(1px;2px)', 'var(--gvid-a)}'] as $bad) {
            $this->assertFalse(ValueGrammar::isNumber($bad), $bad);
        }
        foreach (['a < b', 'a } b', '<b>x</b>'] as $bad) {
            $this->assertFalse(ValueGrammar::isString($bad), $bad);
        }
        $this->assertTrue(ValueGrammar::isString('Call 020-123 45 67, open Mon-Fri; "quotes" ok'));
    }

    public function testUsageSeesEscapedDashesAndAliases(): void
    {
        // BlockSerializer writes "--" as -- inside block comments
        $u = '\\' . 'u002d';
        $counts = Usage::countIn('{"size":"var(' . $u . $u . 'gvid-abc12)","c":"var(' . strtoupper($u) . strtoupper($u) . 'gcid-x9)"}');
        $this->assertSame(1, $counts['gvid-abc12'] ?? null);
        $this->assertSame(1, $counts['gcid-x9'] ?? null);

        $state = [
            'variables' => ['numbers' => [
                'gvid-a' => ['id' => 'gvid-a', 'value' => '1rem', 'status' => 'active'],
                'gvid-b' => ['id' => 'gvid-b', 'value' => 'calc(var(--gvid-a) * 2)', 'status' => 'active'],
            ]],
            'colors' => [
                'gcid-p' => ['color' => '#000'],
                'gcid-q' => ['color' => Reference::color('gcid-p')],
                'gcid-r' => ['color' => 'var(--gcid-p)'],
            ],
        ];
        $this->assertSame(['gvid-b'], Usage::aliasesOf($state, 'gvid-a'));
        $this->assertSame(['gcid-q', 'gcid-r'], Usage::aliasesOf($state, 'gcid-p'));
        $this->assertSame([], Usage::aliasesOf($state, 'gvid-b'));
        // retired aliases (archived variables, inactive colours) no longer count
        $state['variables']['numbers']['gvid-b']['status'] = 'archived';
        $state['colors']['gcid-q']['status'] = 'inactive';
        $this->assertSame([], Usage::aliasesOf($state, 'gvid-a'));
        $this->assertSame(['gcid-r'], Usage::aliasesOf($state, 'gcid-p'));
    }

    public function testRetiringItemsAndColourRestore(): void
    {
        $items = [
            ['id' => 'gvid-a', 'group' => 'numbers', 'status' => 'archived', 'action' => 'update'],
            ['id' => 'gvid-b', 'group' => 'numbers', 'status' => 'archived', 'action' => 'unchanged'],
            ['id' => 'gcid-c', 'group' => 'colors', 'status' => 'inactive', 'action' => 'update'],
            ['id' => 'gvid-d', 'group' => 'numbers', 'status' => 'active', 'action' => 'update'],
        ];
        $this->assertSame(['gvid-a', 'gcid-c'], Catalogue::retiring($items));

        $snap = ['gcid-primary-color' => ['color' => '#111'], 'gcid-old' => ['color' => '#222', 'status' => 'active']];
        $now = ['gcid-primary-color' => ['color' => '#333'], 'gcid-old' => ['color' => '#444', 'status' => 'active'], 'gcid-new' => ['color' => '#555', 'status' => 'active', 'label' => 'N']];
        $out = Catalogue::restorableColors($snap, $now);
        $this->assertSame('#222', $out['colors']['gcid-old']['color']);
        $this->assertSame('inactive', $out['colors']['gcid-new']['status']);
        $this->assertSame('#555', $out['colors']['gcid-new']['color']);
        $this->assertSame(['gcid-new'], $out['kept_inactive']);
    }

    public function testIdGeneration(): void
    {
        $seq = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9];
        $i = 0;
        $rand = static function (int $min, int $max) use (&$i, $seq): int {
            return $seq[$i++ % 10];
        };
        $id = Ids::generate('gvid', [], $rand);
        $this->assertSame('gvid-abcdefghij', $id);
        $this->assertTrue(Ids::isSafe($id, 'gvid'));
        $this->assertFalse(Ids::isSafe('gvid-Abc_d', 'gvid'));
        $real = Ids::generate('gcid');
        $this->assertMatchesRegularExpression('/^gcid-[a-z0-9]{10}$/', $real);
        // a taken id is never returned (here the generator can only make that one id)
        $i = 0;
        $this->expectException(\RuntimeException::class);
        Ids::generate('gvid', ['gvid-abcdefghij'], $rand);
    }

    public function testReferences(): void
    {
        $this->assertSame('$variable({"type":"color","value":{"name":"gcid-primary-color","settings":{}}})$', Reference::color('gcid-primary-color'));
        $this->assertSame('$variable({"type":"content","value":{"name":"gvid-abc","settings":{}}})$', Reference::forGroup('fonts', 'gvid-abc'));
        $this->assertSame('gcid-x1', Reference::colorId(Reference::color('gcid-x1')));
        $this->assertSame('gcid-x1', Reference::colorId('var(--gcid-x1)'));
        $this->assertSame('gcid-x1', Reference::colorId('gcid-x1'));
        $this->assertNull(Reference::colorId('#fff'));
        $this->assertNull(Reference::colorId(Reference::forGroup('numbers', 'gvid-a')));
        $this->assertTrue(Reference::isReference('calc(var(--gvid-a) * 2)'));
    }

    private function state(): array
    {
        return [
            'variables' => Catalogue::normalizeVariables([
                'numbers' => (object) ['gvid-aaa' => ['label' => 'Space', 'value' => '80px', 'status' => 'active', 'allowedActions' => ['x' => true]]],
                'fonts' => ['--et_global_heading_font' => ['id' => '--et_global_heading_font', 'label' => 'Heading', 'value' => 'Open Sans']],
                'colors' => [],
            ]),
            'colors' => Catalogue::normalizeColors(['gcid-primary-color' => ['color' => '#2ea3f2', 'status' => 'active', 'label' => 'Primary Color', 'folder' => 'customizer']]),
        ];
    }

    private function newId(): callable
    {
        $n = 0;
        return static function (string $prefix, array $taken) use (&$n): string {
            $n++;
            return $prefix . '-new' . $n;
        };
    }

    public function testNormalizeDropsCustomizerFontsAndAllowedActions(): void
    {
        $s = $this->state();
        $this->assertEquals(['id' => 'gvid-aaa', 'label' => 'Space', 'value' => '80px', 'status' => 'active'], array_intersect_key($s['variables']['numbers']['gvid-aaa'], ['id' => 1, 'label' => 1, 'value' => 1, 'status' => 1]));
        $this->assertArrayNotHasKey('allowedActions', $s['variables']['numbers']['gvid-aaa']);
        $this->assertSame([], $s['variables']['fonts']);
        $this->assertArrayNotHasKey('colors', $s['variables']);
    }

    public function testPlanMergesKeepsEveryIdAndVerifies(): void
    {
        $s = $this->state();
        $plan = Catalogue::plan($s, [
            'numbers' => [['id' => 'gvid-aaa', 'value' => 'clamp(3rem, 6vw, 6rem)'], ['label' => 'Size / H1', 'value' => '3rem']],
            'colors' => [['label' => 'Brand / Primary', 'color' => '#0b3d91'], ['id' => 'gcid-primary-color', 'color' => '#0b3d91']],
        ], $this->newId());
        $this->assertArrayHasKey('gvid-aaa', $plan['variables']['numbers']);
        $this->assertArrayHasKey('gvid-new1', $plan['variables']['numbers']);
        $this->assertSame('gvid-new1', $plan['variables']['numbers']['gvid-new1']['id']);
        $this->assertSame(['update', 'create', 'create', 'update'], array_column($plan['items'], 'action'));
        $this->assertCount(2, $plan['colors_write']);

        $read = ['variables' => $plan['variables'], 'colors' => array_merge($s['colors'], $plan['colors_write'])];
        $ok = Catalogue::verify($plan['items'], $read);
        $this->assertTrue($ok['verified'], json_encode($ok['items']));
        $this->assertTrue($ok['saved']);

        // silent no-op: nothing stored
        $none = Catalogue::verify($plan['items'], $s);
        $this->assertFalse($none['verified']);
        $this->assertFalse($none['saved']);
    }

    public function testPlanRefusesBadInput(): void
    {
        $cases = [
            ['numbers' => [['label' => 'x', 'value' => 'url(a)']]],
            ['numbers' => [['value' => '1rem']]],
            ['numbers' => [['id' => 'gvid-missing', 'value' => '1rem']]],
            ['fonts' => [['id' => 'gvid-aaa', 'value' => 'Lato']]],
            ['colors' => [['label' => 'x', 'color' => 'red']]],
            ['colors' => [['id' => 'gcid-primary-color', 'label' => 'New']]],
            ['images' => [['label' => 'x', 'value' => 'https://other.test/a.png']]],
            ['gradients' => [['label' => 'x', 'value' => 'y']]],
            [],
        ];
        foreach ($cases as $n => $changes) {
            try {
                Catalogue::plan($this->state(), $changes, $this->newId(), 'site.test');
                $this->fail('case ' . $n . ' should be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Nothing was saved', $e->getMessage());
            }
        }
    }

    public function testUnchangedAndHash(): void
    {
        $s = $this->state();
        $plan = Catalogue::plan($s, ['numbers' => [['id' => 'gvid-aaa', 'value' => '80px']]], $this->newId());
        $this->assertSame('unchanged', $plan['items'][0]['action']);
        $other = $s;
        $other['colors']['gcid-primary-color']['lastUpdated'] = 'changes on every read';
        $this->assertSame(Catalogue::hash($s), Catalogue::hash($other));
        $other['variables']['numbers']['gvid-aaa']['value'] = '81px';
        $this->assertNotSame(Catalogue::hash($s), Catalogue::hash($other));
    }

    public function testRestorableArchivesNewIds(): void
    {
        $snap = $this->state()['variables'];
        $current = $snap;
        $current['numbers']['gvid-later'] = ['id' => 'gvid-later', 'label' => 'L', 'value' => '1px', 'status' => 'active'];
        $out = Catalogue::restorable($snap, $current);
        $this->assertSame('archived', $out['numbers']['gvid-later']['status']);
        $this->assertSame('80px', $out['numbers']['gvid-aaa']['value']);
    }

    public function testUsageCountsAndPaths(): void
    {
        // QQ stands for the escaped quote Divi writes inside block comments (backslash u0022)
        $content = str_replace('QQ', '\\' . 'u0022', '<!-- wp:divi/section {"module":{"decoration":{"background":{"desktop":{"value":{"color":"$variable({QQtypeQQ:QQcolorQQ,QQvalueQQ:{QQnameQQ:QQgcid-abc123QQ,QQsettingsQQ:{}}})$"}}}}}} -->')
            . '<!-- wp:divi/row --><!-- wp:divi/column --><!-- wp:divi/text {"content":{"decoration":{"bodyFont":{"body":{"font":{"desktop":{"value":{"size":"var(--gvid-size1)"}}}}}}}} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->';
        $counts = Usage::countIn($content);
        $this->assertSame(1, $counts['gcid-abc123']);
        $this->assertSame(1, $counts['gvid-size1']);
        $paths = Usage::pathsIn(Layout::fromContent($content)->roots(), ['gcid-abc123', 'gvid-size1']);
        $this->assertSame(['0'], $paths['gcid-abc123']);
        $this->assertSame(['0.0.0.0'], $paths['gvid-size1']);
    }
}
