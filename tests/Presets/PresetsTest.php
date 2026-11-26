<?php
namespace Divi5Mcp\Tests\Presets;

use Divi5Mcp\Design\DesignValues;
use Divi5Mcp\Design\VariableRefs;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\Presets\Starter;
use PHPUnit\Framework\TestCase;

final class PresetsTest extends TestCase
{
    public function testIdsAndAttrs(): void
    {
        $uuid = PresetShapes::uuid();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);
        $this->assertTrue(PresetShapes::isValidId($uuid));
        $this->assertFalse(PresetShapes::isValidId('default'));
        $this->assertFalse(PresetShapes::isValidId('_initial'));
        $this->assertFalse(PresetShapes::isValidId('a b'));
        $this->assertSame(['a' => 1], PresetShapes::checkAttrs((object) ['a' => 1]));
        foreach ([[], [1, 2], 'x', null, ['a' => str_repeat('x', 20001)], ['a' => '<script>x</script>']] as $bad) {
            try {
                PresetShapes::checkAttrs($bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testItemShapesUpsertFindRemoveVerify(): void
    {
        $group = PresetShapes::item(['kind' => 'group', 'sub' => 'divi/font', 'name' => 'Heading / H1', 'attrs' => ['title' => ['x' => 1]], 'group_id' => 'title.decoration.font', 'module_name' => 'divi/heading'], 'g1', 100, '5.18.2');
        $this->assertSame(['id', 'created', 'name', 'version', 'updated', 'attrs', 'styleAttrs', 'type', 'groupName', 'groupId', 'moduleName'], array_keys($group));
        $this->assertSame('group', $group['type']);
        $element = PresetShapes::item(['kind' => 'element', 'sub' => 'divi/heading', 'name' => 'Heading / H2', 'attrs' => ['title' => ['y' => 1]], 'group_presets' => ['title.decoration.font' => ['presetId' => ['g1'], 'groupName' => 'divi/font']]], 'm1', 100, '5.18.2');
        $this->assertSame('module', $element['type']);
        $this->assertSame('divi/heading', $element['moduleName']);

        $data = PresetShapes::upsert([], 'group', 'divi/font', $group, false);
        $data = PresetShapes::upsert($data, 'element', 'divi/heading', $element, true);
        $this->assertSame('m1', $data['module']['divi/heading']['default']);
        $this->assertSame('', $data['group']['divi/font']['default']);
        $this->assertSame('group', PresetShapes::find($data, 'g1')['kind']);
        $this->assertTrue(PresetShapes::verify($data, $element, 'element', 'divi/heading', true));
        $this->assertFalse(PresetShapes::verify([], $element, 'element', 'divi/heading', true));
        $this->assertSame(['g1' => ['m1']], PresetShapes::nestedRefs($data));
        $this->assertSame('Heading / H1', PresetShapes::findByName($data, 'group', 'divi/font', 'Heading / H1')['name']);
        // filtered by module: the element preset and the group preset designed on that module
        $this->assertSame(['m1', 'g1'], array_column(PresetShapes::summary($data, 'divi/heading'), 'id'));
        $this->assertTrue(PresetShapes::summary($data, 'divi/heading')[0]['default']);

        $removed = PresetShapes::remove($data, 'm1');
        $this->assertNull(PresetShapes::find($removed, 'm1'));
        $this->assertSame('', $removed['module']['divi/heading']['default']);
    }

    public function testPatchesAndUsage(): void
    {
        $group = PresetShapes::item(['kind' => 'group', 'sub' => 'divi/font', 'name' => 'H', 'attrs' => ['title' => []], 'group_id' => 'title.decoration.font', 'module_name' => 'divi/heading'], 'g1', 1, '5');
        $data = PresetShapes::upsert([], 'group', 'divi/font', $group, false);
        $this->assertSame(['modulePreset' => ['m1']], PresetShapes::modulePresetPatch('m1'));
        $this->assertSame(['groupPreset' => ['title.decoration.font' => ['presetId' => ['g1'], 'groupName' => 'divi/font']]], PresetShapes::groupPresetPatch($data, ['title.decoration.font' => 'g1']));
        $this->expectException(\InvalidArgumentException::class);
        PresetShapes::groupPresetPatch($data, ['title.decoration.font' => 'nope']);
    }

    public function testUsageOnParsedLayout(): void
    {
        $content = '<!-- wp:divi/section --><!-- wp:divi/row --><!-- wp:divi/column -->'
            . '<!-- wp:divi/heading {"modulePreset":["m1"],"groupPreset":{"title.decoration.font":{"presetId":["g1"],"groupName":"divi/font"}}} /-->'
            . '<!-- wp:divi/button {"modulePreset":"m2"} /--><!-- wp:divi/text {"modulePreset":["default"]} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->';
        $usage = PresetShapes::usageIn(Layout::fromContent($content)->roots());
        $this->assertSame(['0.0.0.0'], $usage['m1']);
        $this->assertSame(['0.0.0.0'], $usage['g1']);
        $this->assertSame(['0.0.0.1'], $usage['m2']);
        $this->assertArrayNotHasKey('default', $usage);
    }

    public function testValueChecks(): void
    {
        PresetShapes::checkValues(['button' => ['decoration' => ['background' => ['desktop' => ['value' => ['color' => '$variable({"type":"color","value":{"name":"gcid-a","settings":{}}})$']]]]]]);
        PresetShapes::checkValues(['module' => ['decoration' => ['spacing' => ['desktop' => ['value' => ['padding' => ['top' => 'clamp(1rem, 2vw, 3rem)']]]]]]]);
        foreach (['red;}body{x:y', 'url(https://x.test/a)', 'expression(alert(1))', '<b>', 'a\\b', '1px/*x*/', 'javascript:x', '$variable({"type":"color","value":{"name":"gcid-a"}})$;x'] as $bad) {
            try {
                PresetShapes::checkValues(['a' => ['b' => $bad]]);
                $this->fail('accepted ' . $bad);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('a.b', $e->getMessage());
            }
        }
    }

    public function testStarterDefaultIsExplicit(): void
    {
        $ds = DesignValues::normalize(['colors' => ['accent' => '#d9731a'], 'radius' => '8px']);
        foreach (Starter::specs($ds) as $spec) {
            $this->assertFalse($spec['make_default'], $spec['key']);
        }
        $made = array_column(Starter::specs($ds, true), 'make_default', 'key');
        $this->assertTrue($made['button_primary']);
        $this->assertFalse($made['button_secondary']);
    }

    public function testStarterSpecs(): void
    {
        $ds = DesignValues::normalize(['colors' => ['primary' => '#0b3d91', 'accent' => '#d9731a', 'text' => '#222222'], 'fonts' => ['heading' => 'Rubik', 'body' => 'Lato'],
            'type_scale' => ['h1' => ['desktop' => '56px', 'phone' => '34px']], 'section_padding' => ['desktop' => '80px'], 'radius' => '8px']);
        $specs = Starter::specs($ds);
        $keys = array_column($specs, 'key');
        foreach (['heading_h1', 'heading_h2', 'heading_h3', 'body', 'card_background', 'card_border', 'card_spacing', 'section_spacing', 'button_primary', 'button_secondary', 'element_heading', 'element_text'] as $key) {
            $this->assertContains($key, $keys);
        }
        $byKey = array_combine($keys, $specs);
        $this->assertSame('56px', $byKey['heading_h1']['attrs']['title']['decoration']['font']['font']['desktop']['value']['size']);
        $this->assertSame('34px', $byKey['heading_h1']['attrs']['title']['decoration']['font']['font']['phone']['value']['size']);
        $this->assertSame('on', $byKey['button_primary']['attrs']['button']['decoration']['button']['desktop']['value']['enable']);
        $this->assertFalse($byKey['button_primary']['make_default'], 'never a default unless asked');
        foreach ($specs as $spec) {
            PresetShapes::checkAttrs($spec['attrs']);
            if ($spec['kind'] === 'group') {
                $this->assertContains($spec['sub'], PresetShapes::GROUP_NAMES);
                $this->assertArrayHasKey((string) strtok($spec['group_id'], '.'), $spec['attrs']);
            }
        }
        $nest = Starter::nest($specs, $byKey['element_heading'], ['heading_h2' => 'g2']);
        $this->assertSame(['title.decoration.font' => ['presetId' => ['g2'], 'groupName' => 'divi/font']], $nest);

        // with the design system applied to Divi, colours and families are references
        $ds[VariableRefs::MAP_KEY] = ['colors.accent' => 'gcid-acc', 'fonts.heading' => 'gvid-fh'];
        $json = json_encode(Starter::specs($ds));
        $this->assertStringContainsString('gcid-acc', $json);
        $this->assertStringContainsString('gvid-fh', $json);
        $this->assertStringNotContainsString('#d9731a', $json);
    }
}
