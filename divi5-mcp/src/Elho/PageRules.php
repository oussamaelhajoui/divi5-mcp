<?php
namespace Divi5Mcp\Elho;

use Divi5Mcp\Mcp\ToolException;

/**
 * The per-page settings of "Elho Modules for Divi 5" (pure): which settings there are, their allowed values, the
 * typed state of a page and the checks on a change. Keys, values and defaults follow the plugin's
 * PagePerformanceExtensions (version 3.4.12): its meta keys, the names it registers with Divi's Page Settings and
 * what its sanitiser accepts. The catalogue of design styles is the plugin's own; it is not repeated here, the
 * plugin's sanitiser decides on a write.
 */
final class PageRules
{
    const ROBOTS = ['default', 'index,follow', 'noindex,follow', 'index,nofollow', 'noindex,nofollow'];
    const MODES = ['auto', 'never', 'always'];
    const FETCHPRIORITY = ['auto', 'high', 'low'];
    const LOADING = ['default', 'lazy', 'eager'];
    const DECODING = ['default', 'async', 'sync'];
    const MAX_RULES = 20;
    const MAX_TEXT = 1000;
    const MAX_URL = 2000;
    /** The plugin's meta description box takes 160 characters; longer text is stored but cut by search engines. */
    const DESCRIPTION_LENGTH = 160;

    /** Setting => [post meta key, the field name of the plugin's own save code]. */
    const FIELDS = [
        'meta_description' => ['_elho_page_meta_description', 'elho_page_meta_description'],
        'robots' => ['_elho_page_robots', 'elho_page_robots'],
        'seo_override' => ['_elho_page_seo_override', 'elho_page_seo_override'],
        'canonical' => ['_elho_page_canonical', 'elho_page_canonical'],
        'og_title' => ['_elho_page_og_title', 'elho_page_og_title'],
        'og_description' => ['_elho_page_og_description', 'elho_page_og_description'],
        'og_image' => ['_elho_page_og_image', 'elho_page_og_image'],
        'design_style' => ['_elho_page_design_style', 'elho_page_design_style'],
        'design_override' => ['_elho_page_design_override', 'elho_page_design_override'],
        'image_rules' => ['_elho_page_image_rules', ''],
        'mobile_image_id' => ['_elho_page_mobile_image_id', 'elho_page_vb_mobile_image_id'],
        'head_code' => ['_elho_page_head_code', 'elho_page_head_code'],
        'body_open_code' => ['_elho_page_body_open_code', 'elho_page_body_open_code'],
        'footer_code' => ['_elho_page_footer_code', 'elho_page_footer_code'],
    ];
    const SEO_KEYS = ['meta_description', 'robots', 'seo_override', 'canonical', 'og_title', 'og_description', 'og_image'];
    const CODE_KEYS = ['head_code', 'body_open_code', 'footer_code'];
    /** The names set_elho_code uses for the three code fields. */
    const CODE_ARGS = ['head' => 'head_code', 'body_open' => 'body_open_code', 'footer' => 'footer_code'];
    /** Attachment settings: 0 means none. */
    const IMAGE_KEYS = ['og_image', 'mobile_image_id'];

    const DEFAULTS = [
        'meta_description' => '', 'robots' => 'default', 'seo_override' => 'auto', 'canonical' => '', 'og_title' => '',
        'og_description' => '', 'og_image' => 0, 'design_style' => 'none', 'design_override' => false, 'image_rules' => [],
        'mobile_image_id' => 0, 'head_code' => '', 'body_open_code' => '', 'footer_code' => '',
    ];

    const HELP = [
        'meta_description' => 'Text of the meta description tag.',
        'robots' => 'default (no override) | index,follow | noindex,follow | index,nofollow | noindex,nofollow.',
        'seo_override' => 'auto (follow the site-wide provider_mode) | never (Elho prints no SEO tags on this page) | always (Elho prints its tags even when an SEO plugin is active: two sets of tags).',
        'canonical' => 'Canonical address (http or https), or "" for none.',
        'og_title' => 'Open Graph title.',
        'og_description' => 'Open Graph description.',
        'og_image' => 'Attachment ID of the Open Graph image (list_media), 0 for none.',
        'design_style' => 'none, or a design profile slug of the plugin (editorial, swiss, soft-organic, craft, bold, or a brand profile from the list in its builder panel). The plugin decides: a slug it does not know is refused.',
        'design_override' => 'true: the page style also overrides the styles set on single elements.',
        'image_rules' => 'List of {attachment_id, fetchpriority auto|high|low, loading default|lazy|eager, decoding default|async|sync, preload true|false}: how that image loads on this page. The first rule with preload is the desktop hero (LCP) image.',
        'mobile_image_id' => 'Attachment ID of the hero image on phones: preloaded up to 980px wide. 0 for none.',
    ];

    /** @return string[] the settings set_elho_page_settings accepts */
    public static function settableKeys(): array
    {
        return array_values(array_diff(array_keys(self::FIELDS), self::CODE_KEYS));
    }

    /**
     * The typed state of a page from its stored post meta.
     *
     * @param array<string, mixed> $meta meta key => stored value ('' or missing when not set)
     * @return array<string, mixed>
     */
    public static function state(array $meta): array
    {
        $get = static function (string $setting) use ($meta) {
            $key = self::FIELDS[$setting][0];
            return array_key_exists($key, $meta) ? $meta[$key] : '';
        };
        $text = static function ($value): string {
            return is_scalar($value) ? (string) $value : '';
        };
        $state = self::DEFAULTS;
        foreach (['meta_description', 'canonical', 'og_title', 'og_description', 'head_code', 'body_open_code', 'footer_code'] as $key) {
            $state[$key] = $text($get($key));
        }
        $robots = strtolower(trim($text($get('robots'))));
        $state['robots'] = in_array($robots, self::ROBOTS, true) ? $robots : 'default';
        $mode = $text($get('seo_override'));
        $state['seo_override'] = in_array($mode, self::MODES, true) ? $mode : 'auto';
        foreach (self::IMAGE_KEYS as $key) {
            $state[$key] = max(0, (int) $text($get($key)));
        }
        $style = strtolower(trim($text($get('design_style'))));
        $state['design_style'] = $style === '' ? 'none' : $style;
        $state['design_override'] = $text($get('design_override')) === 'on';
        $state['image_rules'] = self::storedRules($get('image_rules'));
        return $state;
    }

    /**
     * @param mixed $stored the stored rules
     * @return array<int, array{attachment_id: int, fetchpriority: string, loading: string, decoding: string, preload: bool}>
     */
    public static function storedRules($stored): array
    {
        $out = [];
        foreach (is_array($stored) ? $stored : [] as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $pick = static function (string $key, array $allowed, string $default) use ($rule): string {
                $value = isset($rule[$key]) && is_scalar($rule[$key]) ? (string) $rule[$key] : $default;
                return in_array($value, $allowed, true) ? $value : $default;
            };
            $out[] = [
                'attachment_id' => max(0, (int) (isset($rule['attachment_id']) && is_scalar($rule['attachment_id']) ? $rule['attachment_id'] : 0)),
                'fetchpriority' => $pick('fetchpriority', self::FETCHPRIORITY, 'auto'),
                'loading' => $pick('loading', self::LOADING, 'default'),
                'decoding' => $pick('decoding', self::DECODING, 'default'),
                'preload' => isset($rule['preload']) && $rule['preload'] === 'yes',
            ];
        }
        return $out;
    }

    /**
     * The rules in the shape the plugin stores them.
     *
     * @param array<int, array<string, mixed>> $rules typed rules
     * @return array<int, array<string, mixed>>
     */
    public static function rulesForStorage(array $rules): array
    {
        $out = [];
        foreach ($rules as $rule) {
            $out[] = [
                'attachment_id' => (int) $rule['attachment_id'],
                'fetchpriority' => (string) $rule['fetchpriority'],
                'loading' => (string) $rule['loading'],
                'decoding' => (string) $rule['decoding'],
                'preload' => !empty($rule['preload']) ? 'yes' : 'no',
            ];
        }
        return $out;
    }

    public static function hash(array $state): string
    {
        ksort($state);
        return substr(hash('sha256', (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
    }

    /**
     * Checks "changes" and returns them typed.
     *
     * @param mixed $changes {setting: value}
     * @param string[] $allowed the settings this tool may change
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function changes($changes, array $allowed, string $tool = 'set_elho_page_settings'): array
    {
        if ($changes instanceof \stdClass) {
            $changes = get_object_vars($changes);
        }
        if (!is_array($changes) || $changes === []) {
            throw new ToolException('"changes" must be an object {setting: value} with at least one setting. Settings: ' . implode(', ', $allowed) . '.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::CODE_KEYS, true) && !in_array($key, $allowed, true)) {
                throw new ToolException(sprintf('"%s" is code that runs on the front end: set it with set_elho_code (group site_code), which checks it like set_site_code. Nothing was changed.', $key));
            }
            if (!in_array($key, $allowed, true)) {
                throw new ToolException(sprintf('Unknown setting "%s" for %s. Settings: %s.', $key, $tool, implode(', ', $allowed)));
            }
            $out[$key] = self::value($key, $value);
        }
        return $out;
    }

    /**
     * One value, typed and checked.
     *
     * @param mixed $value
     * @return mixed
     * @throws ToolException
     */
    public static function value(string $key, $value)
    {
        switch ($key) {
            case 'robots':
                return self::choice($key, $value, self::ROBOTS);
            case 'seo_override':
                return self::choice($key, $value, self::MODES);
            case 'canonical':
                return self::url($key, $value);
            case 'og_image':
            case 'mobile_image_id':
                if (!is_int($value) || $value < 0) {
                    throw new ToolException(sprintf('"%s" must be the ID of an image in the media library (a whole number, see list_media), or 0 for none.', $key));
                }
                return $value;
            case 'design_style':
                if (!is_string($value) || preg_match('/^[a-z0-9]+(?:[.-][a-z0-9]+)*$/', $value) !== 1 || strlen($value) > 60) {
                    throw new ToolException('"design_style" must be "none" or a design profile slug in lower case, for example "editorial" or "soft-organic".');
                }
                return $value;
            case 'design_override':
                if (!is_bool($value)) {
                    throw new ToolException('"design_override" must be true or false.');
                }
                return $value;
            case 'image_rules':
                return self::rules($value);
            case 'head_code':
            case 'body_open_code':
            case 'footer_code':
                if (!is_string($value)) {
                    throw new ToolException(sprintf('"%s" must be text (HTML), or "" to remove the code.', $key));
                }
                return $value;
        }
        return self::text($key, $value);
    }

    /** @param mixed $value @param string[] $allowed @throws ToolException */
    public static function choice(string $key, $value, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new ToolException(sprintf('"%s" must be one of: %s.', $key, implode(' | ', $allowed)));
        }
        return $value;
    }

    /** @param mixed $value @throws ToolException */
    public static function text(string $key, $value): string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            throw new ToolException(sprintf('"%s" must be text, or "" to clear it.', $key));
        }
        $value = trim($value);
        if (strlen($value) > self::MAX_TEXT) {
            throw new ToolException(sprintf('"%s" is %d bytes; at most %d.', $key, strlen($value), self::MAX_TEXT));
        }
        if ($value !== strip_tags($value) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            throw new ToolException(sprintf('"%s" must be plain text without HTML tags or control characters; the plugin would strip them.', $key));
        }
        return $value;
    }

    /** @param mixed $value @throws ToolException */
    public static function url(string $key, $value): string
    {
        if (!is_string($value)) {
            throw new ToolException(sprintf('"%s" must be an address starting with http:// or https://, or "" for none.', $key));
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $host = parse_url($value, PHP_URL_HOST);
        if (strlen($value) > self::MAX_URL || preg_match('#^https?://[^\s<>"\'\\\\]+$#i', $value) !== 1 || !is_string($host) || $host === '') {
            throw new ToolException(sprintf('"%s" must be a complete address starting with http:// or https:// without spaces, or "" for none.', $key));
        }
        return $value;
    }

    /**
     * @param mixed $value
     * @return array<int, array{attachment_id: int, fetchpriority: string, loading: string, decoding: string, preload: bool}>
     * @throws ToolException
     */
    public static function rules($value): array
    {
        $example = 'Example: [{"attachment_id": 12, "fetchpriority": "high", "loading": "eager", "preload": true}]. [] removes every rule.';
        if (!is_array($value) || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
            throw new ToolException('"image_rules" must be a list of rules. ' . $example);
        }
        if (count($value) > self::MAX_RULES) {
            throw new ToolException(sprintf('"image_rules" has %d rules; at most %d.', count($value), self::MAX_RULES));
        }
        $out = [];
        $seen = [];
        foreach ($value as $i => $rule) {
            if ($rule instanceof \stdClass) {
                $rule = get_object_vars($rule);
            }
            if (!is_array($rule)) {
                throw new ToolException(sprintf('image_rules[%d] must be an object. %s', $i, $example));
            }
            $unknown = array_diff(array_map('strval', array_keys($rule)), ['attachment_id', 'fetchpriority', 'loading', 'decoding', 'preload']);
            if ($unknown !== []) {
                throw new ToolException(sprintf('image_rules[%d] has unknown key(s) %s. Keys: attachment_id, fetchpriority, loading, decoding, preload.', $i, implode(', ', $unknown)));
            }
            if (!isset($rule['attachment_id']) || !is_int($rule['attachment_id']) || $rule['attachment_id'] < 1) {
                throw new ToolException(sprintf('image_rules[%d].attachment_id must be the ID of an image in the media library (see list_media).', $i));
            }
            $id = $rule['attachment_id'];
            if (isset($seen[$id])) {
                throw new ToolException(sprintf('image_rules names attachment %d twice; the plugin keeps one rule per image.', $id));
            }
            $seen[$id] = true;
            $preload = $rule['preload'] ?? false;
            if (!is_bool($preload)) {
                throw new ToolException(sprintf('image_rules[%d].preload must be true or false.', $i));
            }
            $out[] = [
                'attachment_id' => $id,
                'fetchpriority' => self::choice('image_rules[' . $i . '].fetchpriority', $rule['fetchpriority'] ?? 'auto', self::FETCHPRIORITY),
                'loading' => self::choice('image_rules[' . $i . '].loading', $rule['loading'] ?? 'default', self::LOADING),
                'decoding' => self::choice('image_rules[' . $i . '].decoding', $rule['decoding'] ?? 'default', self::DECODING),
                'preload' => $preload,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $before typed state
     * @param array<string, mixed> $changes typed changes
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $before, array $changes): array
    {
        $out = [];
        foreach ($changes as $key => $value) {
            if (!array_key_exists($key, $before) || $before[$key] !== $value) {
                $out[$key] = ['from' => $before[$key] ?? null, 'to' => $value];
            }
        }
        return $out;
    }

    /**
     * The text the plugin's own save code gets for a setting.
     *
     * @param mixed $value typed value
     */
    public static function persistValue(string $key, $value): string
    {
        if ($key === 'design_override') {
            return $value ? 'on' : 'off';
        }
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Every attachment a state refers to.
     *
     * @return array<int, string[]> attachment id => the settings that use it
     */
    public static function attachments(array $state): array
    {
        $out = [];
        foreach (self::IMAGE_KEYS as $key) {
            if (!empty($state[$key])) {
                $out[(int) $state[$key]][] = $key;
            }
        }
        foreach (is_array($state['image_rules'] ?? null) ? $state['image_rules'] : [] as $i => $rule) {
            if (!empty($rule['attachment_id'])) {
                $out[(int) $rule['attachment_id']][] = 'image_rules[' . $i . ']';
            }
        }
        return $out;
    }

    /** Whether a state holds anything the plugin stores for a page. */
    public static function isEmpty(array $state): bool
    {
        foreach (self::DEFAULTS as $key => $default) {
            if (($state[$key] ?? $default) !== $default) {
                return false;
            }
        }
        return true;
    }
}
