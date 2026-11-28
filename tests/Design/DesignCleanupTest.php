<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\DesignCleanup;
use PHPUnit\Framework\TestCase;

final class DesignCleanupTest extends TestCase
{
    private function presets(): array
    {
        return [
            'module' => [
                'divi/button' => ['default' => 'btn-default', 'items' => [
                    'btn-default' => ['id' => 'btn-default', 'name' => 'Button / Primary', 'attrs' => []],
                    'btn-unused' => ['id' => 'btn-unused', 'name' => 'Button / Old', 'attrs' => []],
                    'btn-used' => ['id' => 'btn-used', 'name' => 'Button / Used', 'attrs' => [], 'groupPresets' => ['button.decoration.font' => ['presetId' => ['font-nested']], 'x' => ['presetId' => ['font-gone']]]],
                ]],
                'thirdparty/slider' => ['default' => '', 'items' => [
                    'gone-module' => ['id' => 'gone-module', 'name' => 'Slider / Hero', 'attrs' => []],
                ]],
            ],
            'group' => [
                'divi/font' => ['default' => '', 'items' => [
                    'font-nested' => ['id' => 'font-nested', 'name' => 'Type / H1', 'groupId' => 'title.decoration.font', 'moduleName' => 'divi/heading', 'attrs' => []],
                    'font-text' => ['id' => 'font-text', 'name' => 'Type / Interaction', 'groupId' => 'title.decoration.font', 'moduleName' => 'divi/heading', 'attrs' => []],
                ]],
            ],
        ];
    }

    private function usage(array $overrides = []): array
    {
        $none = ['posts' => 0, 'nested_in' => [], 'text_posts' => 0, 'truncated' => false];
        return $overrides + [
            'btn-default' => $none,
            'btn-unused' => $none,
            'btn-used' => ['posts' => 2] + $none,
            'gone-module' => $none,
            'font-nested' => ['nested_in' => ['btn-used']] + $none,
            'font-text' => ['text_posts' => 1] + $none,
        ];
    }

    private function byId(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row['id']] = $row;
        }
        return $out;
    }

    public function testPresetsAreSortedIntoUnusedInUseAndOrphaned(): void
    {
        $known = static function (string $module): bool {
            return strpos($module, 'divi/') === 0;
        };
        $rows = $this->byId(DesignCleanup::presetRows($this->presets(), $this->usage(), $known));
        $this->assertCount(6, $rows);

        $this->assertSame('unused', $rows['btn-unused']['state']);
        $this->assertTrue($rows['btn-unused']['removable']);
        $this->assertFalse($rows['btn-unused']['orphaned']);

        $this->assertSame('in_use', $rows['btn-default']['state'], 'a default preset is used by every module without its own');
        $this->assertFalse($rows['btn-default']['removable']);
        $this->assertStringContainsString('default preset of divi/button', $rows['btn-default']['reason']);

        $this->assertSame('in_use', $rows['btn-used']['state']);
        $this->assertStringContainsString('2 post(s)', $rows['btn-used']['reason']);

        $this->assertFalse($rows['font-nested']['removable']);
        $this->assertStringContainsString('nested in preset btn-used', strtolower($rows['font-nested']['reason']));
        $this->assertSame('divi/font', $rows['font-nested']['group']);

        $this->assertFalse($rows['font-text']['removable'], 'an id mentioned elsewhere in content (an interaction) keeps the preset');
        $this->assertStringContainsString('interaction', $rows['font-text']['reason']);

        $this->assertTrue($rows['gone-module']['orphaned']);
        $this->assertTrue($rows['gone-module']['removable'], 'orphaned and unused: removable');
        $this->assertStringContainsString('thirdparty/slider', $rows['gone-module']['orphan_reason']);
    }

    public function testWithoutAModuleListNothingIsCalledOrphanedAndUncheckedPresetsStay(): void
    {
        $usage = $this->usage();
        unset($usage['btn-unused']);
        $rows = $this->byId(DesignCleanup::presetRows($this->presets(), $usage, null));
        $this->assertFalse($rows['gone-module']['orphaned']);
        $this->assertSame('not_checked', $rows['btn-unused']['state']);
        $this->assertFalse($rows['btn-unused']['removable']);

        $truncated = $this->byId(DesignCleanup::presetRows($this->presets(), $this->usage(['gone-module' => ['posts' => 0, 'nested_in' => [], 'text_posts' => 0, 'truncated' => true]]), null));
        $this->assertTrue($truncated['gone-module']['scan_truncated']);
    }

    public function testNestedReferencesToPresetsThatAreGoneAreReported(): void
    {
        $this->assertSame([['missing_id' => 'font-gone', 'referenced_by' => ['btn-used']]], DesignCleanup::missingPresetRefs($this->presets()));
        $this->assertSame([], DesignCleanup::missingPresetRefs([]));
    }

    private function state(): array
    {
        return [
            'variables' => [
                'numbers' => [
                    'gvid-used' => ['id' => 'gvid-used', 'label' => 'Space / Section', 'value' => '4rem', 'status' => 'active'],
                    'gvid-unused' => ['id' => 'gvid-unused', 'label' => 'Space / Old', 'value' => '1rem', 'status' => 'active'],
                    'gvid-alias' => ['id' => 'gvid-alias', 'label' => 'Space / Base', 'value' => '2rem', 'status' => 'active'],
                    'gvid-owner' => ['id' => 'gvid-owner', 'label' => 'Space / Double', 'value' => 'calc(var(--gvid-alias) * 2)', 'status' => 'active'],
                    'gvid-archived' => ['id' => 'gvid-archived', 'label' => 'Gone', 'value' => '1px', 'status' => 'archived'],
                    'gvid-zombie' => ['id' => 'gvid-zombie', 'label' => 'Zombie', 'value' => '1px', 'status' => 'archived'],
                ],
                'gradients' => [
                    'gvid-grad' => ['id' => 'gvid-grad', 'label' => 'Gradient', 'value' => ['stops' => []], 'status' => 'active'],
                ],
                'fonts' => [],
            ],
            'colors' => [
                'gcid-primary-color' => ['label' => 'Primary', 'color' => '#111111', 'status' => 'active'],
                'gcid-unused' => ['label' => 'Brand / Old', 'color' => '#ff0000', 'status' => 'active'],
                'gcid-preset' => ['label' => 'Brand / Accent', 'color' => '#00ff00', 'status' => 'active'],
                'gcid-off' => ['label' => 'Off', 'color' => '#000000', 'status' => 'inactive'],
            ],
        ];
    }

    private const COUNTS = [
        'gvid-used' => [12 => 3, 15 => 1],
        'gvid-owner' => [12 => 1],
        'gcid-preset' => [0 => 2],
        'gvid-zombie' => [20 => 1],
        'gvid-nowhere' => [12 => 1, 0 => 1],
    ];

    public function testVariablesAndColoursAreSortedByUsage(): void
    {
        $rows = $this->byId(DesignCleanup::variableRows($this->state(), self::COUNTS));
        $this->assertCount(11, $rows);

        $this->assertSame('in_use', $rows['gvid-used']['state']);
        $this->assertSame(2, $rows['gvid-used']['used_on_posts']);
        $this->assertStringContainsString('2 post(s)', $rows['gvid-used']['reason']);

        $this->assertSame('unused', $rows['gvid-unused']['state']);
        $this->assertTrue($rows['gvid-unused']['removable']);
        $this->assertSame('numbers', $rows['gvid-unused']['type']);

        $this->assertSame('in_use', $rows['gvid-alias']['state'], 'the value of another variable points at it');
        $this->assertSame(['gvid-owner'], $rows['gvid-alias']['used_by']);
        $this->assertStringContainsString('the value of gvid-owner', $rows['gvid-alias']['reason']);

        $this->assertSame('retired', $rows['gvid-archived']['state']);
        $this->assertFalse($rows['gvid-archived']['removable']);
        $this->assertSame('retired_but_referenced', $rows['gvid-zombie']['state']);

        $this->assertSame('unused', $rows['gvid-grad']['state']);
        $this->assertFalse($rows['gvid-grad']['removable'], 'gradients are not written by this plugin');
        $this->assertStringContainsString('Variable Manager', $rows['gvid-grad']['reason']);

        $this->assertSame('built_in', $rows['gcid-primary-color']['state']);
        $this->assertFalse($rows['gcid-primary-color']['removable']);
        $this->assertTrue($rows['gcid-unused']['removable']);
        $this->assertSame('colors', $rows['gcid-unused']['type']);
        $this->assertSame('#ff0000', $rows['gcid-unused']['value']);
        $this->assertTrue($rows['gcid-preset']['used_in_presets']);
        $this->assertSame('in_use', $rows['gcid-preset']['state']);
        $this->assertStringContainsString('presets', $rows['gcid-preset']['reason']);
        $this->assertSame('retired', $rows['gcid-off']['state']);
    }

    public function testIdsThatContentReferencesButThatAreNotStoredAreMissing(): void
    {
        $this->assertSame(
            [['id' => 'gvid-nowhere', 'posts' => [12], 'in_presets' => true]],
            DesignCleanup::missingVariableRefs($this->state(), self::COUNTS)
        );
    }

    public function testAPlanRefusesWhatIsInUseUnknownOrNotChecked(): void
    {
        $rows = DesignCleanup::variableRows($this->state(), self::COUNTS);
        $plan = DesignCleanup::plan(['gvid-unused', 'gcid-unused', 'gvid-unused'], $rows, 'variable');
        $this->assertSame([], $plan['refused']);
        $this->assertSame(['gvid-unused', 'gcid-unused'], array_column($plan['items'], 'id'), 'a repeated id counts once');
        $this->assertSame([
            'numbers' => [['id' => 'gvid-unused', 'status' => 'archived']],
            'colors' => [['id' => 'gcid-unused', 'status' => 'inactive']],
        ], DesignCleanup::variableChanges($plan['items']));

        $bad = DesignCleanup::plan(['gvid-unused', 'gvid-used', 'gvid-what', 'gcid-primary-color'], $rows, 'variable');
        $this->assertCount(1, $bad['items']);
        $this->assertCount(3, $bad['refused']);
        $this->assertStringContainsString('"gvid-used" (Space / Section) cannot be removed: Referenced in 2 post(s).', $bad['refused'][0]);
        $this->assertStringContainsString('Variable "gvid-what" does not exist.', $bad['refused'][1]);
        $this->assertStringContainsString('Customizer colour', $bad['refused'][2]);

        $presetRows = DesignCleanup::presetRows($this->presets(), ['btn-unused' => ['posts' => 0, 'nested_in' => [], 'text_posts' => 0, 'truncated' => false]], null);
        $presetPlan = DesignCleanup::plan(['btn-unused', 'btn-used'], $presetRows, 'preset');
        $this->assertSame(['btn-unused'], array_column($presetPlan['items'], 'id'));
        $this->assertStringContainsString('Preset "btn-used" (Button / Used) cannot be removed: The usage of this preset was not checked', $presetPlan['refused'][0]);
    }

    public function testIdListsAreChecked(): void
    {
        $this->assertSame([], DesignCleanup::idList(null, 'preset_ids'));
        $this->assertSame(['a', 'b'], DesignCleanup::idList(['a', ' b ', 'a'], 'preset_ids'));
        foreach (['x', ['a' => 'b'], [1], [''], [str_repeat('a', 101)], array_fill(0, DesignCleanup::MAX_IDS + 1, 'a')] as $bad) {
            try {
                DesignCleanup::idList($bad, 'preset_ids');
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('preset_ids', $e->getMessage());
            }
        }
    }
}
