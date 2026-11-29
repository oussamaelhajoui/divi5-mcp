<?php
namespace Divi5Mcp\Offerte;

/**
 * Finds the Offerte Wizard in post content (pure): the shortcode [offerte_wizard] and the bare element
 * <offerte-wizard data-offerte-wizard>. Name, attributes and defaults follow OfferteWizard\Shortcode::render() of
 * version 1.10.1. Divi 5 stores module text inside block-comment JSON, so escaped quotes and angle brackets are read too.
 */
final class Placement
{
    const SHORTCODE = 'offerte_wizard';
    /** The marker the plugin itself looks for to load its script (Shortcode::maybeEnqueue). */
    const ELEMENT_MARKER = 'data-offerte-wizard';

    /** attribute => [default, what it does]. "mode" also accepts the plugin's extraction modes. */
    const ATTRIBUTES = [
        'fullpage' => ['0', '"1" shows the wizard full screen on top of the page; anything else places it in the column.'],
        'mode' => ['', 'Floor plan reading for this placement: auto, ai, tekst or handmatig. Empty or another value = the site setting "mode".'],
        'bouwplan' => ['aan', '"uit" hides the floor plan upload; anything else shows it.'],
    ];

    /** @return array<int, array{code: string, where: string}> */
    public static function snippets(): array
    {
        return [
            ['code' => '[offerte_wizard]', 'where' => 'In a column or section.'],
            ['code' => '[offerte_wizard fullpage="1"]', 'where' => 'Full screen, on top of the page.'],
            ['code' => '[offerte_wizard mode="handmatig" bouwplan="uit"]', 'where' => 'Options per placement: mode = auto, ai, tekst or handmatig; bouwplan="uit" hides the floor plan upload.'],
            ['code' => '<offerte-wizard data-offerte-wizard style="display:block"></offerte-wizard>', 'where' => 'Without a shortcode. The script then only loads on a single page or post whose own content holds this element, or with the setting load_everywhere.'],
        ];
    }

    /** Undoes the escapes of text stored inside block-comment JSON. */
    public static function unescape(string $content): string
    {
        return str_replace(
            ['\\u0022', '\\u003c', '\\u003e', '\\u0026', '\\u0027', '\\u003C', '\\u003E', '\\"', '\\/'],
            ['"', '<', '>', '&', "'", '<', '>', '"', '/'],
            $content
        );
    }

    /**
     * @param string[] $modes the plugin's extraction modes
     * @return array<int, array{kind: string, attributes: array<string, string>, fullpage: bool, mode: string, floor_plan_upload: bool, unknown_attributes: string[]}>
     */
    public static function find(string $content, array $modes = SettingsRules::CHOICES['mode']): array
    {
        if (strpos($content, self::SHORTCODE) === false && strpos($content, 'offerte-wizard') === false) {
            return [];
        }
        $content = self::unescape($content);
        $out = [];
        // An escaped shortcode [[offerte_wizard]] is text, not a placement.
        if (preg_match_all('/(\[?)\[' . self::SHORTCODE . '(?![\w-])([^\]]*)\](\]?)/', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                if ($m[1] === '[' && $m[3] === ']') {
                    continue;
                }
                $out[] = self::placement('shortcode', self::attributes(rtrim($m[2], '/ ')), $modes);
            }
        }
        if (preg_match_all('/<offerte-wizard\b([^>]*)>/i', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $attrs = self::attributes($m[1]);
                if (!array_key_exists(self::ELEMENT_MARKER, $attrs)) {
                    continue;
                }
                $mapped = [];
                foreach (['fullpage', 'mode', 'bouwplan'] as $name) {
                    if (isset($attrs['data-' . $name])) {
                        $mapped[$name] = $attrs['data-' . $name];
                    }
                }
                $out[] = self::placement('element', $mapped, $modes);
            }
        }
        return $out;
    }

    /** @return array<string, string> name => value; an attribute without a value gets "" */
    public static function attributes(string $text): array
    {
        $out = [];
        if (preg_match_all('/([A-Za-z_][\w-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+)))?/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $out[strtolower($m[1])] = (string) ($m[2] ?? '') !== '' ? $m[2] : ((string) ($m[3] ?? '') !== '' ? $m[3] : (string) ($m[4] ?? ''));
            }
        }
        return $out;
    }

    /** @param array<string, string> $attrs @param string[] $modes */
    private static function placement(string $kind, array $attrs, array $modes): array
    {
        $known = array_intersect_key($attrs, self::ATTRIBUTES);
        $mode = isset($known['mode']) && in_array($known['mode'], $modes, true) ? $known['mode'] : '';
        return [
            'kind' => $kind,
            'attributes' => $known,
            'fullpage' => ($known['fullpage'] ?? '0') === '1',
            'mode' => $mode === '' ? 'site setting' : $mode,
            'floor_plan_upload' => ($known['bouwplan'] ?? 'aan') !== 'uit',
            'unknown_attributes' => $kind === 'shortcode' ? array_values(array_diff(array_keys($attrs), array_keys(self::ATTRIBUTES))) : [],
        ];
    }
}
