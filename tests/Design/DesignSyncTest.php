<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\DesignValues;
use Divi5Mcp\Design\DiviTokens;
use Divi5Mcp\Design\Examples;
use Divi5Mcp\Design\FluidSize;
use Divi5Mcp\Design\ModuleStarter;
use Divi5Mcp\Design\VariableRefs;
use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\MapColorResolver;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Layout\Values;
use Divi5Mcp\Variables\Catalogue;
use Divi5Mcp\Variables\Reference;
use Divi5Mcp\Variables\ValueGrammar;
use PHPUnit\Framework\TestCase;

final class DesignSyncTest extends TestCase
{
    public function testClampFormula(): void
    {
        // 34px at 375px viewport, 56px at 1440px: slope 22/1065 = 0.020657 -> 2.0657vw; intercept 34 - 7.7465 = 26.2535px = 1.6408rem
        $this->assertSame('clamp(2.125rem, 2.0657vw + 1.6408rem, 3.5rem)', FluidSize::clamp('34px', '56px'));
        $this->assertSame('1rem', FluidSize::clamp('16px', '1rem'));
        // shrinking towards desktop: min and max stay in order
        $this->assertSame('clamp(2rem, -1.5023vw + 3.3521rem, 3rem)', FluidSize::clamp('48px', '32px'));
        $this->assertNull(FluidSize::clamp('5vw', '56px'));
        foreach ([['34px', '56px'], ['40px', '80px'], ['16px', '18px'], ['48px', '32px'], ['1rem', '4.5rem']] as [$p, $d]) {
            $this->assertTrue(ValueGrammar::isNumber((string) FluidSize::clamp($p, $d)), (string) FluidSize::clamp($p, $d));
        }
        // the line passes through both end points
        $this->assertEqualsWithDelta(56.0, 2.0657 * 14.40 + 1.6408 * 16, 0.05);
        $this->assertEqualsWithDelta(34.0, 2.0657 * 3.75 + 1.6408 * 16, 0.05);
    }

    private function ds(): array
    {
        return DesignValues::normalize([
            'colors' => ['primary' => '#0b3d91', 'accent' => '#d9731a', 'dark' => '#14213d', 'light' => '#f4f6f8', 'text' => '#222222'],
            'fonts' => ['heading' => 'Rubik', 'body' => 'Lato'],
            'type_scale' => ['h1' => ['desktop' => '56px', 'phone' => '34px'], 'body' => ['desktop' => '18px']],
            'section_padding' => ['desktop' => '80px', 'tablet' => '60px', 'phone' => '40px'],
            'radius' => '8px',
        ]);
    }

    public function testTokensPlanIsIdempotent(): void
    {
        $ds = $this->ds();
        $values = DiviTokens::values($ds);
        $this->assertSame('clamp(2.125rem, 2.0657vw + 1.6408rem, 3.5rem)', $values['size.h1']);
        $this->assertSame('18px', $values['size.body']);
        $this->assertSame('clamp(2.5rem, 3.7559vw + 1.6197rem, 5rem)', $values['space.section']);
        $this->assertArrayNotHasKey('size.h2', $values);

        $factory = [];
        foreach (Catalogue::CUSTOMIZER_COLORS as $slot) {
            $factory[$slot] = ['color' => '#2ea3f2', 'label' => 'Factory', 'status' => 'active', 'folder' => 'customizer'];
        }
        $state = ['variables' => Catalogue::normalizeVariables([]), 'colors' => $factory];
        $plan = DiviTokens::plan($ds, [], $state);
        // primary, dark and text go into Divi's built-in slots (colour only); accent and light become custom colours
        $this->assertSame(['id' => 'gcid-primary-color', 'color' => '#0b3d91'], $plan['changes']['colors'][0]);
        $this->assertSame('Brand / Accent', $plan['changes']['colors'][1]['label']);
        $n = 0;
        $newId = static function (string $prefix) use (&$n): string {
            return $prefix . '-id' . (++$n);
        };
        $first = Catalogue::plan($state, $plan['changes'], $newId);
        $map = DiviTokens::mapping($plan['roles'], $first['items']);
        $this->assertSame('gcid-primary-color', $map['colors.primary']);
        $this->assertSame('gcid-heading-color', $map['colors.dark']);
        $this->assertSame('gcid-body-color', $map['colors.text']);
        $this->assertStringStartsWith('gcid-id', $map['colors.accent']);
        $this->assertStringStartsWith('gvid-', $map['size.h1']);
        $this->assertSame('#0b3d91', $first['colors_write']['gcid-primary-color']['color'], 'the factory colour is replaced');

        // second sync with the mapping: no new ids, nothing changes
        $after = ['variables' => $first['variables'], 'colors' => array_merge($factory, $first['colors_write'])];
        $again = DiviTokens::plan($ds, $map, $after);
        $second = Catalogue::plan($after, $again['changes'], $newId);
        $this->assertSame(['unchanged'], array_values(array_unique(array_column($second['items'], 'action'))));
        $this->assertSame($map, DiviTokens::mapping($again['roles'], $second['items']));

        // lost mapping: adopted by label, still no duplicate
        $adopt = DiviTokens::plan($ds, [], $after);
        $this->assertSame($map['fonts.heading'], $adopt['changes']['fonts'][0]['id']);
    }

    private function withMap(array $ds): array
    {
        $ds[VariableRefs::MAP_KEY] = ['colors.primary' => 'gcid-p1', 'colors.dark' => 'gcid-d1', 'colors.light' => 'gcid-l1', 'colors.text' => 'gcid-t1', 'colors.accent' => 'gcid-a1', 'fonts.heading' => 'gvid-fh', 'fonts.body' => 'gvid-fb'];
        return $ds;
    }

    public function testExamplesUseReferencesAndValidateWithResolver(): void
    {
        $ds = $this->withMap($this->ds());
        $example = Examples::build('cta_band', $ds);
        $json = json_encode($example['layout']);
        $this->assertTrue($example['divi_variables']['used']);
        $this->assertStringContainsString(json_encode(Reference::color('gcid-p1')), $json);
        $this->assertStringContainsString(json_encode(Reference::forGroup('fonts', 'gvid-fh')), $json);
        $this->assertStringNotContainsString('#0b3d91', $json);
        $this->assertStringContainsString('"size":"', $json); // sizes stay literal

        // switched off: literals
        $off = $ds;
        $off['use_divi_variables'] = false;
        $this->assertStringContainsString('#0b3d91', json_encode(Examples::build('cta_band', $off)['layout']));
        $this->assertArrayNotHasKey('divi_variables', Examples::build('cta_band', $off));

        // the validator resolves the background reference for its contrast warning
        $catalog = new ArrayCatalog([]);
        $wrongScheme = [Node::block('divi/section', Values::toObject(['module' => ['decoration' => ['background' => ['desktop' => ['value' => ['color' => Reference::color('gcid-l1')]]]]]]), [
            Node::block('divi/row', null, [Node::block('divi/column', null, [Node::block('divi/text', Values::toObject(['module' => ['advanced' => ['text' => ['text' => ['desktop' => ['value' => ['color' => 'dark']]]]]]]))])]),
        ])];
        $resolver = new MapColorResolver(['gcid-l1' => '#f4f6f8']);
        $with = Validator::validate($wrongScheme, $catalog, null, $resolver);
        $this->assertStringContainsString('#f4f6f8', implode("\n", $with->warnings));
        $without = Validator::validate($wrongScheme, $catalog);
        $this->assertStringNotContainsString('means LIGHT text', implode("\n", $without->warnings));

        // a whole example still validates with references in it
        $nodes = NodeFactory::listFromSpec(json_decode((string) json_encode($example['layout'])));
        $this->assertSame([], Validator::validate($nodes, $catalog, null, $resolver)->errors);
    }

    public function testDeadMappingEntriesFallBackToLiterals(): void
    {
        $ds = $this->withMap($this->ds());
        $live = VariableRefs::liveMap(VariableRefs::map($ds), ['gcid-d1' => true, 'gvid-fh' => true]);
        $this->assertSame(['colors.dark' => 'gcid-d1', 'fonts.heading' => 'gvid-fh'], $live['map']);
        $this->assertContains('colors.primary', $live['dropped']);
        $ds[VariableRefs::MAP_KEY] = $live['map'];
        $ds[VariableRefs::DROPPED_KEY] = $live['dropped'];
        $example = Examples::build('cta_band', $ds);
        $json = json_encode($example['layout']);
        $this->assertStringContainsString('#0b3d91', $json, 'primary falls back to the literal');
        $this->assertStringNotContainsString('gcid-p1', $json);
        $this->assertStringContainsString('colors.primary', $example['divi_variables']['note']);
    }

    public function testGradientStopsStayLiteral(): void
    {
        $ds = $this->withMap($this->ds());
        $tree = ['background' => ['gradient' => ['stops' => [['position' => '0', 'color' => '#14213d']]], 'color' => '#14213d']];
        $out = VariableRefs::apply($tree, $ds)['tree'];
        $this->assertSame('#14213d', $out['background']['gradient']['stops'][0]['color']);
        $this->assertSame(Reference::color('gcid-d1'), $out['background']['color']);
    }

    public function testResolverFollowsNestedColours(): void
    {
        $r = new MapColorResolver(['gcid-a' => 'var(--gcid-b)', 'gcid-b' => '#000000', 'gcid-loop' => 'gcid-loop']);
        $this->assertSame('#000000', $r->resolve(Reference::color('gcid-a')));
        $this->assertNull($r->resolve('gcid-missing'));
        $this->assertNull($r->resolve('gcid-loop'));
        $this->assertNull($r->resolve('#fff'));
    }

    public function testStarterFontFamilyBecomesReference(): void
    {
        $meta = ['settings' => [], 'default_attrs' => [], 'attributes' => [
            'title' => ['settings' => ['innerContent' => ['groupType' => 'group-item', 'item' => ['component' => ['name' => 'divi/text', 'props' => ['label' => 'Title']]]], 'decoration' => ['font' => []]]],
        ]];
        $out = ModuleStarter::build('divi/heading', $meta, ['design' => $this->withMap($this->ds())]);
        $family = $out['node']['attrs']->title->decoration->font->font->desktop->value->family ?? null;
        $this->assertSame(Reference::forGroup('fonts', 'gvid-fh'), $family);
    }

    public function testUseDiviVariablesIsABoolean(): void
    {
        $this->assertSame(['use_divi_variables' => false], DesignValues::normalize(['use_divi_variables' => false]));
        $this->expectException(\InvalidArgumentException::class);
        DesignValues::normalize(['use_divi_variables' => 'yes']);
    }
}
