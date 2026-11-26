<?php
namespace Divi5Mcp\Presets;

use Divi5Mcp\Design\VariableRefs;

/**
 * A small, coherent preset set from the design system, using only attribute shapes verified in this codebase (the
 * text, heading and button shapes get_design_example and get_module_starter write). Group presets first, then element
 * presets that nest them (Elegant Themes' recommended structure). Pure.
 */
final class Starter
{
    const SKIPPED = [
        'Button group presets (divi/button): the composite button option group spans background, font and border; its group preset shape was not verified, so the buttons are element presets instead.',
        'Card shadow (divi/box-shadow): the box shadow value shape is only derived from source (see get_effect_recipe box_shadow), so the card has background, radius and padding only.',
    ];

    /**
     * @param array<string, mixed> $ds stored design system (with the Divi variable mapping, when applied)
     * @param bool $makeDefault true only when the caller asked: Button / Primary becomes the default divi/button preset
     * @return array<int, array<string, mixed>> specs: key, kind, sub, name, attrs, group_id?, module_name?, nests? (keys of group specs), make_default
     */
    public static function specs(array $ds, bool $makeDefault = false): array
    {
        $get = static function (string $path) use ($ds): ?string {
            $cur = $ds;
            foreach (explode('.', $path) as $key) {
                if (!is_array($cur) || !isset($cur[$key]) || $cur[$key] === '') {
                    return null;
                }
                $cur = $cur[$key];
            }
            return is_scalar($cur) ? (string) $cur : null;
        };
        $specs = [];
        $devices = ['desktop', 'tablet', 'phone'];

        foreach (['h1', 'h2', 'h3'] as $level) {
            $font = [];
            foreach ($devices as $device) {
                $value = [];
                if ($device === 'desktop') {
                    foreach (['family' => 'fonts.heading', 'weight' => 'fonts.heading_weight'] as $key => $path) {
                        if ($get($path) !== null) {
                            $value[$key] = $get($path);
                        }
                    }
                    $value['headingLevel'] = $level;
                }
                if ($get('type_scale.' . $level . '.' . $device) !== null) {
                    $value['size'] = $get('type_scale.' . $level . '.' . $device);
                }
                if ($value !== []) {
                    $font[$device] = ['value' => $value];
                }
            }
            $specs[] = ['key' => 'heading_' . $level, 'kind' => 'group', 'sub' => 'divi/font', 'name' => 'Heading / ' . strtoupper($level), 'group_id' => 'title.decoration.font', 'module_name' => 'divi/heading',
                'attrs' => ['title' => ['decoration' => ['font' => ['font' => $font]]]], 'make_default' => false];
        }

        $body = [];
        foreach ($devices as $device) {
            $value = [];
            if ($device === 'desktop') {
                foreach (['family' => 'fonts.body', 'weight' => 'fonts.body_weight'] as $key => $path) {
                    if ($get($path) !== null) {
                        $value[$key] = $get($path);
                    }
                }
                $value['lineHeight'] = '1.7em';
                if ($get('colors.text') !== null) {
                    $value['color'] = $get('colors.text');
                }
            }
            if ($get('type_scale.body.' . $device) !== null) {
                $value['size'] = $get('type_scale.body.' . $device);
            }
            if ($value !== []) {
                $body[$device] = ['value' => $value];
            }
        }
        $specs[] = ['key' => 'body', 'kind' => 'group', 'sub' => 'divi/font-body', 'name' => 'Text / Body', 'group_id' => 'content.decoration.bodyFont', 'module_name' => 'divi/text',
            'attrs' => ['content' => ['decoration' => ['bodyFont' => ['body' => ['font' => $body]]]]], 'make_default' => false];

        $radius = $get('radius') ?? '8px';
        $specs[] = ['key' => 'card_background', 'kind' => 'group', 'sub' => 'divi/background', 'name' => 'Card / Background', 'group_id' => 'module.decoration.background', 'module_name' => 'divi/column',
            'attrs' => ['module' => ['decoration' => ['background' => ['desktop' => ['value' => ['color' => '#ffffff']]]]]], 'make_default' => false];
        $specs[] = ['key' => 'card_border', 'kind' => 'group', 'sub' => 'divi/border', 'name' => 'Card / Radius', 'group_id' => 'module.decoration.border', 'module_name' => 'divi/column',
            'attrs' => ['module' => ['decoration' => ['border' => ['desktop' => ['value' => ['radius' => self::radius($radius)]]]]]], 'make_default' => false];
        $specs[] = ['key' => 'card_spacing', 'kind' => 'group', 'sub' => 'divi/spacing', 'name' => 'Card / Padding', 'group_id' => 'module.decoration.spacing', 'module_name' => 'divi/column',
            'attrs' => ['module' => ['decoration' => ['spacing' => ['desktop' => ['value' => ['padding' => ['top' => '40px', 'right' => '40px', 'bottom' => '40px', 'left' => '40px']]], 'phone' => ['value' => ['padding' => ['top' => '24px', 'right' => '24px', 'bottom' => '24px', 'left' => '24px']]]]]]], 'make_default' => false];

        $padding = [];
        foreach ($devices as $device) {
            $pad = $get('section_padding.' . $device);
            if ($pad !== null) {
                $padding[$device] = ['value' => ['padding' => ['top' => $pad, 'bottom' => $pad]]];
            }
        }
        if ($padding !== []) {
            $specs[] = ['key' => 'section_spacing', 'kind' => 'group', 'sub' => 'divi/spacing', 'name' => 'Section / Spacing', 'group_id' => 'module.decoration.spacing', 'module_name' => 'divi/section',
                'attrs' => ['module' => ['decoration' => ['spacing' => $padding]]], 'make_default' => false];
        }

        foreach (['primary' => [$get('button.background') ?? $get('colors.accent') ?? $get('colors.primary'), $get('button.text_color') ?? '#ffffff'],
            'secondary' => ['rgba(0, 0, 0, 0)', $get('colors.primary') ?? $get('colors.dark') ?? '#000000']] as $which => [$bg, $text]) {
            if ($bg === null) {
                continue;
            }
            $font = ['color' => $text, 'size' => '16px', 'weight' => '600'];
            if ($get('fonts.heading') !== null) {
                $font['family'] = $get('fonts.heading');
            }
            if ($get('button.uppercase') === '1') {
                $font['capitalization'] = 'uppercase';
            }
            $buttonRadius = $get('button.radius') ?? $radius;
            $specs[] = ['key' => 'button_' . $which, 'kind' => 'element', 'sub' => 'divi/button', 'name' => 'Button / ' . ucfirst($which), 'make_default' => $makeDefault && $which === 'primary',
                'attrs' => ['button' => ['decoration' => [
                    'button' => ['desktop' => ['value' => ['enable' => 'on']]],
                    'background' => ['desktop' => ['value' => ['color' => $bg]]],
                    'font' => ['font' => ['desktop' => ['value' => $font]]],
                    'border' => ['desktop' => ['value' => ['styles' => ['all' => ['width' => $which === 'primary' ? '0px' : '2px', 'color' => $which === 'primary' ? 'rgba(0, 0, 0, 0)' : $text]], 'radius' => self::radius($buttonRadius)]]],
                ]]]];
        }

        $specs[] = ['key' => 'element_heading', 'kind' => 'element', 'sub' => 'divi/heading', 'name' => 'Heading / H2', 'make_default' => false, 'nests' => ['heading_h2'],
            'attrs' => ['title' => ['decoration' => ['font' => ['font' => ['desktop' => ['value' => ['headingLevel' => 'h2']]]]]]]];
        $specs[] = ['key' => 'element_text', 'kind' => 'element', 'sub' => 'divi/text', 'name' => 'Text / Body', 'make_default' => false, 'nests' => ['body'],
            'attrs' => ['content' => ['decoration' => ['bodyFont' => ['body' => ['font' => ['desktop' => ['value' => ['lineHeight' => '1.7em']]]]]]]]];

        // colours and font families point at the Divi variables when the design system was applied
        foreach ($specs as $n => $spec) {
            $specs[$n]['attrs'] = VariableRefs::apply($spec['attrs'], $ds)['tree'];
        }
        return $specs;
    }

    /** groupPresets of an element preset: group id => {presetId: [id], groupName}. */
    public static function nest(array $specs, array $spec, array $ids): array
    {
        $out = [];
        foreach ((array) ($spec['nests'] ?? []) as $key) {
            foreach ($specs as $group) {
                if ($group['key'] === $key && isset($ids[$key])) {
                    $out[$group['group_id']] = ['presetId' => [$ids[$key]], 'groupName' => $group['sub']];
                }
            }
        }
        return $out;
    }

    private static function radius(string $r): array
    {
        return ['sync' => 'on', 'topLeft' => $r, 'topRight' => $r, 'bottomRight' => $r, 'bottomLeft' => $r];
    }
}
