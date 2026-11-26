<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Design\DesignValues;
use Divi5Mcp\Design\DiviTokens;
use Divi5Mcp\Design\Suggester;
use Divi5Mcp\Design\VariableRefs;
use Divi5Mcp\Variables\Ids;

/** The site's design system (colours, fonts, spacing, buttons, tone), kept in one option. */
final class DesignSystem
{
    const OPTION = 'divi5_mcp_design_system';
    const SUGGESTION_TRANSIENT = 'divi5_mcp_ds_suggestion';
    const SUGGESTION_TTL = 600;
    const SCAN_POSTS = 30;
    const SCAN_MAX_BYTES = 1500000;

    /**
     * As stored (validated); empty when nothing is configured. The mapping to Divi variables is limited to ids that
     * exist and are active in Divi now; dead roles are listed under VariableRefs::DROPPED_KEY so examples and starters
     * fall back to literal values and say so.
     *
     * @return array<string, mixed>
     */
    public static function stored(): array
    {
        $valid = self::read()['valid'];
        if (isset($valid[VariableRefs::MAP_KEY])) {
            try {
                $live = VariableRefs::liveMap($valid[VariableRefs::MAP_KEY], DiviGlobals::available() ? DiviGlobals::liveIds() : []);
            } catch (\Throwable $e) {
                $live = ['map' => [], 'dropped' => array_keys($valid[VariableRefs::MAP_KEY])];
            }
            if (count($live['map']) > 0) {
                $valid[VariableRefs::MAP_KEY] = $live['map'];
            } else {
                unset($valid[VariableRefs::MAP_KEY]);
            }
            if (count($live['dropped']) > 0) {
                $valid[VariableRefs::DROPPED_KEY] = $live['dropped'];
            }
        }
        return $valid;
    }

    /** @return string[] stored keys that were ignored because they are no longer valid */
    public static function ignoredKeys(): array
    {
        return self::read()['ignored'];
    }

    /**
     * Reads the option and drops only the keys that do not validate.
     *
     * @return array{valid: array<string, mixed>, ignored: string[]}
     */
    private static function read(): array
    {
        $option = get_option(self::OPTION, []);
        if (!is_array($option) || count($option) === 0) {
            return ['valid' => [], 'ignored' => []];
        }
        $valid = [];
        $ignored = [];
        $map = [];
        foreach ($option as $key => $value) {
            $key = (string) $key;
            if ($key === VariableRefs::MAP_KEY) {
                // role => Divi variable id, written by apply_design_system_to_divi
                foreach (is_array($value) ? $value : [] as $role => $id) {
                    if (is_string($id) && isset(DiviTokens::ROLES[(string) $role]) && Ids::isKnownShape($id)) {
                        $map[(string) $role] = $id;
                    }
                }
                continue;
            }
            // Groups are checked leaf by leaf, so one bad value does not take its neighbours with it.
            if (is_array($value) && isset(DesignValues::GROUPS[$key])) {
                foreach ($value as $sub => $leaf) {
                    self::take($valid, $ignored, [$key => [(string) $sub => $leaf]], $key . '.' . $sub);
                }
            } else {
                self::take($valid, $ignored, [$key => $value], $key);
            }
        }
        if (count($map) > 0) {
            $valid[VariableRefs::MAP_KEY] = $map;
        }
        return ['valid' => $valid, 'ignored' => $ignored];
    }

    /**
     * @param array<string, mixed> $valid
     * @param string[] $ignored
     * @param array<string, mixed> $partial
     */
    private static function take(array &$valid, array &$ignored, array $partial, string $label): void
    {
        try {
            $valid = DesignValues::merge($valid, DesignValues::normalize($partial));
        } catch (\InvalidArgumentException $e) {
            $ignored[] = $label;
        }
    }

    public static function isConfigured(): bool
    {
        return count(self::values()) > 0;
    }

    /** @return array<string, mixed> the stored design system without the Divi variable mapping */
    public static function values(): array
    {
        $stored = self::read()['valid'];
        unset($stored[VariableRefs::MAP_KEY], $stored[VariableRefs::DROPPED_KEY]);
        return $stored;
    }

    /** @return array<string, string> role => Divi variable or colour id, as stored (not checked against Divi) */
    public static function diviMap(): array
    {
        return VariableRefs::map(self::read()['valid']);
    }

    /** @param array<string, string> $map role => id; merged over the stored mapping */
    public static function saveDiviMap(array $map): void
    {
        $option = get_option(self::OPTION, []);
        $option = is_array($option) ? $option : [];
        $current = isset($option[VariableRefs::MAP_KEY]) && is_array($option[VariableRefs::MAP_KEY]) ? $option[VariableRefs::MAP_KEY] : [];
        $option[VariableRefs::MAP_KEY] = array_merge($current, $map);
        update_option(self::OPTION, $option, false);
    }

    /**
     * Merges a partial update into the stored system and saves it.
     *
     * @param array<string, mixed> $update
     * @return array<string, mixed> the stored system
     * @throws \InvalidArgumentException
     */
    public static function save(array $update): array
    {
        $clean = DesignValues::normalize($update);
        if (array_key_exists('tone', $clean) && is_string($clean['tone'])) {
            $clean['tone'] = sanitize_text_field($clean['tone']);
        }
        if (isset($clean['fonts']) && is_array($clean['fonts'])) {
            foreach ($clean['fonts'] as $key => $font) {
                if (is_string($font)) {
                    $clean['fonts'][$key] = sanitize_text_field($font);
                }
            }
        }
        $map = self::diviMap();
        $merged = DesignValues::merge(self::values(), $clean);
        if (count($map) > 0) {
            // the mapping to Divi variables survives, so a later sync updates instead of duplicating
            $merged[VariableRefs::MAP_KEY] = $map;
        }
        if (count($merged) === 0) {
            delete_option(self::OPTION);
        } else {
            update_option(self::OPTION, $merged, false);
        }
        return self::stored();
    }

    /** Clears the design system; the mapping to Divi variables is kept so a new sync reuses those variables. */
    public static function reset(): void
    {
        $map = self::diviMap();
        if (count($map) > 0) {
            update_option(self::OPTION, [VariableRefs::MAP_KEY => $map], false);
        } else {
            delete_option(self::OPTION);
        }
    }

    /**
     * A suggestion derived from the most recently edited published Divi pages and posts:
     * the colours and fonts they use most, plus neutral spacing defaults. Bounded:
     * IDs first, then at most SCAN_POSTS contents, at most SCAN_MAX_BYTES in total.
     *
     * @return array{design_system: array<string, mixed>, based_on: array{posts_scanned: int, colors_seen: int, fonts_seen: int}}
     */
    public static function suggestion(): array
    {
        $cached = get_transient(self::SUGGESTION_TRANSIENT);
        if (is_array($cached) && isset($cached['design_system'], $cached['based_on'])) {
            return $cached;
        }
        $fresh = self::scan();
        set_transient(self::SUGGESTION_TRANSIENT, $fresh, self::SUGGESTION_TTL);
        return $fresh;
    }

    /** @return array{design_system: array<string, mixed>, based_on: array{posts_scanned: int, colors_seen: int, fonts_seen: int}} */
    private static function scan(): array
    {
        global $wpdb;
        $colors = [];
        $fonts = [];
        $scanned = 0;
        try {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_status = 'publish' AND post_type IN ('page','post') ORDER BY post_modified DESC, ID DESC LIMIT %d",
                '%' . $wpdb->esc_like(SiteCatalog::DIVI_LIKE) . '%',
                self::SCAN_POSTS
            ));
            $bytes = 0;
            foreach ((array) $ids as $id) {
                $content = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", (int) $id));
                $bytes += strlen($content);
                Suggester::countColors($content, $colors);
                Suggester::countFonts($content, $fonts);
                $scanned++;
                unset($content);
                if ($bytes >= self::SCAN_MAX_BYTES) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            // suggest with whatever was collected
        }
        return [
            'design_system' => Suggester::suggest($colors, $fonts),
            'based_on' => ['posts_scanned' => $scanned, 'colors_seen' => count($colors), 'fonts_seen' => count($fonts)],
        ];
    }
}
