<?php
namespace Divi5Mcp\Design;

/**
 * Recipes for Divi 5 effects, from Divi's PHP source on the live server (findings 05). Each recipe: the attribute path,
 * a minimal example in the attrs format of update_module, the allowed values the source lists, and notes. None of them
 * was rendered on a page yet: try each one on a draft and look at get_preview_link. Pure.
 */
final class Effects
{
    const STATUS = 'source-derived, not yet rendered';

    /** @return string[] */
    public static function names(): array
    {
        return array_keys(self::all());
    }

    /** @return array<string, mixed>|null */
    public static function get(string $effect): ?array
    {
        $all = self::all();
        if (!isset($all[$effect])) {
            return null;
        }
        return ['effect' => $effect] + $all[$effect] + ['status' => self::STATUS];
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'animation' => [
                'title' => 'Entrance animation',
                'path' => 'module.decoration.animation',
                'applies_to' => 'any module, row, column or section (on the module element)',
                'example' => ['module' => ['decoration' => ['animation' => ['desktop' => ['value' => [
                    'style' => 'fade', 'direction' => 'bottom', 'duration' => '800ms', 'delay' => '0ms', 'startingOpacity' => '0%', 'speedCurve' => 'ease-in-out', 'repeat' => 'once',
                ]]]]]],
                'allowed' => [
                    'style' => ['none', 'fade', 'slide', 'bounce', 'zoom', 'flip', 'fold', 'roll'],
                    'direction' => ['center', 'top', 'bottom', 'left', 'right'],
                    'speedCurve' => ['ease-in-out', 'ease', 'ease-in', 'ease-out', 'linear'],
                    'repeat' => ['once'],
                ],
                'notes' => 'Defaults: duration 1000ms, delay 0ms, startingOpacity 0%. intensity is an object per style ({"slide": "50%"}) and only applies to slide, zoom, flip, fold and roll. The other repeat value(s) were not read. Keep entrance animations short and subtle.',
            ],
            'scroll_effects' => [
                'title' => 'Scroll effects (parallax-like motion, fade, scale, rotate, blur while scrolling)',
                'path' => 'module.decoration.scroll',
                'applies_to' => 'any module, row, column or section',
                'example' => ['module' => ['decoration' => ['scroll' => ['desktop' => ['value' => [
                    'motionTriggerStart' => 'middle',
                    'verticalMotion' => ['enable' => 'on', 'viewport' => ['bottom' => '0', 'end' => '50', 'start' => '50', 'top' => '100'], 'offset' => ['start' => '4', 'mid' => '0', 'end' => '-4']],
                ]]]]]],
                'allowed' => [
                    'effects' => ['verticalMotion', 'horizontalMotion', 'fade', 'scaling', 'rotating', 'blur'],
                    'enable' => ['on', 'off'],
                ],
                'notes' => 'Every effect has enable, viewport {bottom, end, start, top} and offset {start, mid, end}; all numbers are strings without a unit. fade defaults offset {start 0, mid 100, end 100}, scaling {70, 100, 100}, rotating {90, 0, 0}, blur {10, 0, 0}. Use at most one or two effects per page.',
            ],
            'sticky' => [
                'title' => 'Sticky position',
                'path' => 'module.decoration.sticky',
                'applies_to' => 'any module, row, column or section',
                'example' => ['module' => ['decoration' => ['sticky' => ['desktop' => ['value' => [
                    'position' => 'top', 'offset' => ['top' => '0px', 'bottom' => '0px', 'surrounding' => 'on'], 'limit' => ['top' => 'none', 'bottom' => 'none'], 'transition' => 'on',
                ]]]]]],
                'allowed' => ['position' => ['none', 'top', 'bottom', 'topBottom']],
                'notes' => 'Default position is none. Other limit values than "none" were not read.',
            ],
            'transform' => [
                'title' => 'Transform (scale, translate, rotate, skew, origin)',
                'path' => 'module.decoration.transform',
                'applies_to' => 'any module, row, column or section',
                'example' => ['module' => ['decoration' => ['transform' => ['desktop' => ['value' => [
                    'rotate' => ['z' => '-2deg'], 'origin' => ['x' => '50%', 'y' => '50%'],
                ]]]]]],
                'allowed' => ['keys' => ['scale {x, y} in %', 'translate {x, y}', 'rotate {x, y, z}', 'skew {x, y}', 'origin {x, y}']],
                'notes' => 'scale is a percentage ("105%"). Units of rotate and skew in deg are assumed.',
            ],
            'hover_lift' => [
                'title' => 'Hover lift (transform on hover)',
                'path' => 'module.decoration.transform',
                'applies_to' => 'cards (columns), buttons, images',
                'example' => ['module' => ['decoration' => ['transform' => ['desktop' => ['hover' => [
                    'translate' => ['y' => '-6px'], 'scale' => ['x' => '102%', 'y' => '102%'],
                ]]]]]],
                'allowed' => new \stdClass(),
                'notes' => 'Same shape as transform, under desktop.hover instead of desktop.value. Combine with module.decoration.transition for a smooth change.',
            ],
            'box_shadow' => [
                'title' => 'Box shadow',
                'path' => 'module.decoration.boxShadow',
                'applies_to' => 'sections, rows, columns and most modules (not images: see image_shadow)',
                'example' => ['module' => ['decoration' => ['boxShadow' => ['desktop' => ['value' => [
                    'style' => 'preset1', 'horizontal' => '0px', 'vertical' => '12px', 'blur' => '32px', 'spread' => '0px', 'color' => 'rgba(0,0,0,0.12)', 'position' => 'outer',
                ]]]]]],
                'allowed' => ['style' => ['none', 'preset1', 'preset2', 'preset3', 'preset4', 'preset5', 'preset6', 'preset7'], 'position' => ['outer', 'inner']],
                'notes' => 'style is required: without it (or with none) no shadow is drawn. preset1: 0px 2px 18px 0px rgba(0,0,0,0.3) outer; the other values override the preset.',
            ],
            'image_shadow' => [
                'title' => 'Shadow on an image module',
                'path' => 'image.decoration.boxShadow',
                'applies_to' => 'divi/image (on the image element, not module)',
                'example' => ['image' => ['decoration' => ['boxShadow' => ['desktop' => ['value' => [
                    'style' => 'preset1', 'vertical' => '16px', 'blur' => '40px', 'color' => 'rgba(0,0,0,0.18)', 'position' => 'outer',
                ]]]]]],
                'allowed' => ['style' => ['none', 'preset1', 'preset2', 'preset3', 'preset4', 'preset5', 'preset6', 'preset7'], 'position' => ['outer', 'inner']],
                'notes' => 'On divi/image, border and boxShadow sit on the image element; module.decoration of the image has neither.',
            ],
            'image_border' => [
                'title' => 'Border and radius on an image module',
                'path' => 'image.decoration.border',
                'applies_to' => 'divi/image',
                'example' => ['image' => ['decoration' => ['border' => ['desktop' => ['value' => [
                    'radius' => ['sync' => 'on', 'topLeft' => '16px', 'topRight' => '16px', 'bottomRight' => '16px', 'bottomLeft' => '16px'],
                    'styles' => ['all' => ['width' => '0px', 'color' => 'rgba(0,0,0,0)']],
                ]]]]]],
                'allowed' => new \stdClass(),
                'notes' => 'The radius shape is the one get_design_example writes for images; the styles shape is the one it writes for buttons.',
            ],
            'section_divider' => [
                'title' => 'Section divider (shape at the top or bottom of a section)',
                'path' => 'module.advanced.dividers',
                'applies_to' => 'divi/section only',
                'example' => ['module' => ['advanced' => ['dividers' => ['bottom' => ['desktop' => ['value' => [
                    'style' => 'REPLACE: a divider shape name', 'color' => '#ffffff', 'height' => '100px', 'repeat' => '1x', 'flip' => [], 'arrangement' => 'below',
                ]]]]]]],
                'allowed' => ['placement' => ['top', 'bottom'], 'arrangement' => ['below']],
                'notes' => 'The list of valid shape names, the elements of flip and the other arrangement value were NOT found in the PHP source: set a divider once in the Visual Builder on a draft, read it back with get_page and copy the style name. Without color the divider takes the colour of the neighbouring section. A CSS shape (set_page_css) is the verified alternative.',
            ],
        ];
    }
}
