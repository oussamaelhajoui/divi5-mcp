<?php
namespace Divi5Mcp\Design;

use Divi5Mcp\Layout\Validator;

/**
 * The building blocks of the design examples: sections, rows, columns, text, buttons, images and dividers.
 * Only structures seen on a live Divi 5 site are used (section > row > column > text/image/button/divider,
 * attribute paths as Divi writes them). Pure: it only builds arrays.
 */
final class ExampleParts
{
    const DEVICES = ['desktop', 'tablet', 'phone'];

    /** Section padding from the design system for every device. */
    public static function padding(ExampleValues $v): array
    {
        $out = [];
        foreach (self::DEVICES as $device) {
            $pad = $v->get('section_padding.' . $device);
            $out[$device] = ['value' => ['padding' => ['top' => $pad, 'bottom' => $pad]]];
        }
        return $out;
    }

    /**
     * A full-width band: the background (if any) sits on the SECTION, with explicit padding.
     *
     * @param array|null $background module.decoration.background.desktop.value, or null for none
     * @param array $children rows
     */
    public static function section(ExampleValues $v, ?array $background, array $children, array $extraDecoration = []): array
    {
        $decoration = [];
        if ($background !== null) {
            $decoration['background'] = ['desktop' => ['value' => $background]];
        }
        // An explicit layout given by the example wins key by key over this default.
        $layout = ['display' => 'flex', 'flexDirection' => 'column', 'rowGap' => self::SECTION_ROW_GAP];
        $given = isset($extraDecoration['layout']['desktop']['value']) && is_array($extraDecoration['layout']['desktop']['value']) ? $extraDecoration['layout']['desktop']['value'] : [];
        $extraDecoration['layout'] = (isset($extraDecoration['layout']) && is_array($extraDecoration['layout']) ? $extraDecoration['layout'] : []);
        $extraDecoration['layout']['desktop'] = ['value' => $given + $layout];
        return ['module' => 'divi/section', 'attrs' => ['module' => ['decoration' => $decoration + $extraDecoration + ['spacing' => self::padding($v)]]], 'children' => $children];
    }

    /** Explicit gap between the rows of a section (Divi's default is 40px, which reads as unexplained whitespace). */
    const SECTION_ROW_GAP = '24px';

    /**
     * A row that constrains the content width (design system content_width) and carries no vertical padding of its
     * own (the section has it).
     *
     * @param array|null $layout module.decoration.layout (device => {value: ...})
     */
    public static function row(ExampleValues $v, string $structure, string $flex, array $columns, ?array $layout = null): array
    {
        $module = ['advanced' => ['columnStructure' => ['desktop' => ['value' => $structure]], 'flexColumnStructure' => ['desktop' => ['value' => $flex]]]];
        $decoration = [
            'sizing' => ['desktop' => ['value' => ['maxWidth' => $v->get('content_width')]]],
            'spacing' => ['desktop' => ['value' => ['padding' => ['top' => '0px', 'bottom' => '0px']]]],
        ];
        if ($layout !== null) {
            $decoration['layout'] = $layout;
        }
        $module['decoration'] = $decoration;
        return ['module' => 'divi/row', 'attrs' => ['module' => $module], 'children' => $columns];
    }

    /**
     * @param string $type column width as Divi names it (4_4, 1_2, 1_3, ...)
     * @param array<string, string> $flex device => flexType (12_24 = half, 24_24 = full width)
     * @param array $decoration extra module.decoration groups (background, spacing, border)
     */
    public static function column(string $type, array $flex, array $children, array $decoration = []): array
    {
        $sizing = [];
        foreach (self::DEVICES as $device) {
            if (isset($flex[$device])) {
                $sizing[$device] = ['value' => ['flexType' => $flex[$device]]];
            }
        }
        $module = ['advanced' => ['type' => ['desktop' => ['value' => $type]]], 'decoration' => ['sizing' => $sizing] + $decoration];
        return ['module' => 'divi/column', 'attrs' => ['module' => $module], 'children' => $children];
    }

    /** A row layout that keeps columns side by side on desktop and wraps them on tablet. */
    public static function wrapLayout(string $gap): array
    {
        return [
            'desktop' => ['value' => ['display' => 'flex', 'flexWrap' => 'nowrap', 'columnGap' => $gap]],
            'tablet' => ['value' => ['display' => 'flex', 'flexWrap' => 'wrap', 'rowGap' => '32px']],
        ];
    }

    /**
     * The text colour scheme for a background: it names the BACKGROUND ("dark" renders light text). Null when the
     * background is not clearly dark or light (the explicit font colours then carry the contrast).
     */
    public static function schemeFor(string $background): ?string
    {
        $lum = Contrast::luminance($background);
        if ($lum === null) {
            return null;
        }
        if (Contrast::prefersDarkText($background)) {
            return $lum >= 0.3 ? 'light' : null;
        }
        return 'dark';
    }

    /**
     * A text colour that reads on $background: the design system's dark (or light) colour when it contrasts
     * enough, else pure black (or white).
     */
    public static function readableOn(ExampleValues $v, string $background): string
    {
        $dark = Contrast::prefersDarkText($background);
        $candidates = $dark ? [$v->opt('colors.dark'), '#000000'] : [$v->opt('colors.light'), '#ffffff'];
        foreach ($candidates as $candidate) {
            if ($candidate !== null) {
                $ratio = Contrast::ratio($candidate, $background);
                if ($ratio !== null && $ratio >= 4.5) {
                    return $candidate;
                }
            }
        }
        return $dark ? '#000000' : '#ffffff';
    }

    /** $preferred when it reads on $background (contrast 4.5:1), else readableOn(). */
    public static function readableWith(ExampleValues $v, string $background, ?string $preferred): string
    {
        if ($preferred !== null) {
            $ratio = Contrast::ratio($preferred, $background);
            if ($ratio !== null && $ratio >= 4.5) {
                return $preferred;
            }
        }
        return self::readableOn($v, $background);
    }

    /**
     * Heading and body colours for text on $background: the design system's dark/light for headings and its text
     * colour (or light) for body copy, each checked for contrast.
     *
     * @return array{scheme: ?string, heading: string, body: string}
     */
    public static function colorsOn(ExampleValues $v, string $background): array
    {
        $light = !Contrast::prefersDarkText($background);
        return [
            'scheme' => self::schemeFor($background),
            'heading' => self::readableOn($v, $background),
            'body' => self::readableWith($v, $background, $light ? $v->opt('colors.light') : $v->opt('colors.text')),
        ];
    }

    /**
     * A text module with fonts and sizes from the design system (heading and body family and weight, type scale for
     * desktop, tablet and phone).
     *
     * @param array{scheme?: ?string, heading: string, body: string, align?: string, level?: ?string, heading_family?: ?string, body_scale?: string, body_family?: ?string, body_weight?: ?string, line_height?: string, max_width?: ?string} $o
     */
    public static function text(ExampleValues $v, string $html, array $o): array
    {
        $align = isset($o['align']) ? $o['align'] : 'left';
        $textValue = ['orientation' => $align];
        if (isset($o['scheme']) && $o['scheme'] !== null) {
            $textValue['color'] = $o['scheme'];
        }
        $module = ['advanced' => ['text' => ['text' => ['desktop' => ['value' => $textValue]]]]];
        if (isset($o['max_width']) && $o['max_width'] !== null) {
            $module['decoration'] = ['sizing' => ['desktop' => ['value' => ['maxWidth' => $o['max_width']]]]];
        }

        $decoration = [];
        $level = isset($o['level']) ? $o['level'] : null;
        if ($level !== null) {
            $headingFont = [
                'desktop' => ['value' => ['family' => isset($o['heading_family']) && $o['heading_family'] !== null ? $o['heading_family'] : $v->get('fonts.heading'), 'weight' => $v->get('fonts.heading_weight'), 'size' => $v->size($level, 'desktop'), 'lineHeight' => $level === 'h3' ? '1.3em' : '1.2em', 'color' => $o['heading']]],
                'tablet' => ['value' => ['size' => $v->size($level, 'tablet')]],
                'phone' => ['value' => ['size' => $v->size($level, 'phone')]],
            ];
            $decoration['headingFont'] = [$level => ['font' => $headingFont]];
        }
        $scale = isset($o['body_scale']) ? $o['body_scale'] : 'body';
        $bodyFont = [
            'desktop' => ['value' => ['family' => isset($o['body_family']) && $o['body_family'] !== null ? $o['body_family'] : $v->get('fonts.body'), 'weight' => isset($o['body_weight']) && $o['body_weight'] !== null ? $o['body_weight'] : $v->get('fonts.body_weight'), 'size' => $v->size($scale, 'desktop'), 'lineHeight' => isset($o['line_height']) ? $o['line_height'] : '1.7em', 'color' => $o['body']]],
            'tablet' => ['value' => ['size' => $v->size($scale, 'tablet')]],
            'phone' => ['value' => ['size' => $v->size($scale, 'phone')]],
        ];
        $decoration['bodyFont'] = ['body' => ['font' => $bodyFont]];

        return ['module' => 'divi/text', 'attrs' => [
            'module' => $module,
            'content' => ['innerContent' => ['desktop' => ['value' => $html]], 'decoration' => $decoration],
        ]];
    }

    /**
     * The stored button style wins; colours that are not stored are chosen so the button is legible.
     * $band is the colour of the band the button sits on (null when not relevant).
     */
    public static function button(ExampleValues $v, string $label, string $url, string $background, bool $center = false, ?string $band = null): array
    {
        $background = $v->opt('button.background') ?? $background;
        $stored = $v->opt('button.text_color');
        if ($stored !== null) {
            $color = $stored;
            $ratio = Contrast::ratio($color, $background);
            if ($ratio !== null && $ratio < 3) {
                $v->warnings[] = sprintf('The stored button text colour %s has a poor contrast (%.1f:1) against the button background %s, so the button is hard to read. It is kept as the owner chose it; consider changing button.text_color or button.background with set_design_system.', $color, $ratio, $background);
            }
        } else {
            $color = self::readableOn($v, $background);
        }

        $borderWidth = '0px';
        $borderColor = 'rgba(0, 0, 0, 0)';
        if ($band !== null) {
            $bandRatio = Contrast::ratio($background, $band);
            if (strtolower(trim($background)) === strtolower(trim($band)) || ($bandRatio !== null && $bandRatio < 1.5)) {
                $borderWidth = '2px';
                $borderColor = $color;
                $v->warnings[] = sprintf('The button background %s is (almost) the same as the band colour %s, so the button would disappear; it was given a 2px border in its text colour %s. Choose a different button.background or colors.accent for a clearer call to action.', $background, $band, $color);
            }
        }
        $radius = $v->opt('button.radius') ?? $v->get('radius');
        $font = ['color' => $color, 'size' => '16px', 'weight' => '600', 'family' => $v->get('fonts.heading')];
        if ($v->opt('button.uppercase') === '1') {
            $font['capitalization'] = 'uppercase';
        }
        $module = $center ? ['module' => ['advanced' => ['alignment' => ['desktop' => ['value' => 'center']]]]] : [];
        return ['module' => 'divi/button', 'attrs' => $module + ['button' => [
            'innerContent' => ['desktop' => ['value' => ['text' => $label, 'linkUrl' => $url]]],
            'decoration' => [
                'button' => ['desktop' => ['value' => ['enable' => 'on']]],
                'background' => ['desktop' => ['value' => ['color' => $background]]],
                'font' => ['font' => ['desktop' => ['value' => $font]]],
                'border' => ['desktop' => ['value' => [
                    'styles' => ['all' => ['width' => $borderWidth, 'color' => $borderColor]],
                    'radius' => self::radius($radius),
                ]]],
            ],
        ]]];
    }

    /** @return array<string, string> a synced corner radius */
    public static function radius(string $radius): array
    {
        return ['sync' => 'on', 'topLeft' => $radius, 'topRight' => $radius, 'bottomRight' => $radius, 'bottomLeft' => $radius];
    }

    /** An image module with the placeholder url (the Validator refuses it until a real url from import_media is used). */
    public static function image(ExampleValues $v, string $altHint): array
    {
        return ['module' => 'divi/image', 'attrs' => ['image' => [
            'innerContent' => ['desktop' => ['value' => ['src' => Validator::PLACEHOLDER_URL, 'alt' => $altHint]]],
            'decoration' => ['border' => ['desktop' => ['value' => ['radius' => self::radius($v->get('radius'))]]]],
        ]]];
    }

    /** A short accent line, as on the live site (sizing height and maxWidth, divider.advanced.line colour and weight). */
    public static function divider(string $color): array
    {
        return ['module' => 'divi/divider', 'attrs' => [
            'module' => ['decoration' => ['sizing' => ['desktop' => ['value' => ['height' => '4px', 'maxWidth' => '80px']]]]],
            'divider' => ['advanced' => ['line' => ['desktop' => ['value' => ['color' => $color, 'weight' => '4px']]]]],
        ]];
    }
}
