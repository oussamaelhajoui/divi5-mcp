<?php
namespace Divi5Mcp\Translate;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\ThemeBuilder\StateHash;

/**
 * TranslatePress settings rules, pure (no WordPress functions). Works on the stored arrays:
 * - trp_settings (default-language, translation-languages, publish-languages, url-slugs, ...),
 * - trp_language_switcher_settings (the "v2" switcher of TranslatePress 3.x: floater/shortcode/menu scopes),
 * - whether the legacy switcher is on (trp_advanced_settings.load_legacy_language_switcher = yes), which keeps the
 *   switcher settings in trp_settings (trp-ls-floater, floater-position, floater-options, floater-color, ...).
 * Written against TranslatePress 3.4.
 */
final class TrpSettings
{
    const POSITIONS = ['bottom-right', 'bottom-left', 'top-right', 'top-left'];
    const LEGACY_STYLES = ['full-names', 'short-names', 'flags-full-names', 'flags-short-names', 'only-flags'];
    const LEGACY_COLORS = ['dark', 'light'];
    const V2_TYPES = ['dropdown', 'side-by-side'];
    const V2_NAMES = ['full', 'short', 'none'];
    const FLOATER_V2 = ['enabled', 'position', 'type', 'language_names', 'opposite_language', 'show_powered_by'];
    const FLOATER_LEGACY = ['enabled', 'position', 'style', 'color', 'show_powered_by'];
    const REQUEST_KEYS = ['default_language', 'add_languages', 'remove_languages', 'published', 'url_slugs', 'subdirectory_for_default_language', 'language_names', 'floater', 'automatic_translation'];

    /** URL slugs a language must not use: WordPress or TranslatePress already uses them as the first URL segment. */
    const RESERVED_SLUGS = ['wp-admin', 'wp-json', 'wp-content', 'wp-includes', 'feed', 'page', 'author', 'category', 'tag', 'search', 'comments', 'embed', 'sitemap', 'wp-login.php'];

    /** trp_settings keys this tool changes (and restores); every other key belongs to wp-admin and add-ons. */
    const MANAGED_KEYS = ['default-language', 'translation-languages', 'publish-languages', 'url-slugs', 'add-subdirectory-to-default-language', 'native_or_english_name', 'trp-ls-floater', 'floater-position', 'floater-options', 'floater-color', 'trp-ls-show-poweredby'];

    /**
     * @param array<string, mixed> $current trp_settings now
     * @param array<string, mixed> $snapshot trp_settings of a history entry
     * @return array<string, mixed> current with only the managed keys taken from the snapshot
     */
    public static function mergeManaged(array $current, array $snapshot): array
    {
        foreach (self::MANAGED_KEYS as $key) {
            if (array_key_exists($key, $snapshot)) {
                $current[$key] = $snapshot[$key];
            }
        }
        return $current;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $snapshot
     * @return string[] managed keys whose value differs
     */
    public static function differingManagedKeys(array $current, array $snapshot): array
    {
        $out = [];
        foreach (self::MANAGED_KEYS as $key) {
            if (array_key_exists($key, $snapshot) && (!array_key_exists($key, $current) || $current[$key] !== $snapshot[$key])) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** TranslatePress's own check (trp_is_valid_language_code): A-Z a-z 0-9 - _ only. */
    public static function validCode(string $code): bool
    {
        return $code !== '' && preg_match('/[^A-Za-z0-9\-_]/', $code) !== 1;
    }

    /** Default URL slug for a newly added language, as TranslatePress's own add-language ability makes it ("en" for en_US). */
    public static function defaultSlug(string $code): string
    {
        $base = strtolower((string) strtok($code, '_'));
        return preg_match('/^[a-z0-9][a-z0-9-]*$/', $base) === 1 ? $base : strtolower(str_replace('_', '-', $code));
    }

    /**
     * Normalised, comparable view of the settings (the basis of state_hash and of the per-field verification).
     *
     * @param array<string, mixed> $trp trp_settings
     * @param array<string, mixed> $switcher trp_language_switcher_settings (completed with the defaults)
     * @param array{enabled: bool, engine: string} $mt
     * @return array<string, mixed>
     */
    public static function view(array $trp, array $switcher, bool $legacy, array $mt): array
    {
        $default = self::str($trp, 'default-language');
        $codes = self::codes($trp, 'translation-languages');
        $published = self::codes($trp, 'publish-languages');
        $slugs = isset($trp['url-slugs']) && is_array($trp['url-slugs']) ? $trp['url-slugs'] : [];
        $languages = [];
        foreach (self::defaultFirst($codes, $default) as $code) {
            $languages[] = [
                'code' => $code,
                'slug' => isset($slugs[$code]) && is_scalar($slugs[$code]) && (string) $slugs[$code] !== '' ? (string) $slugs[$code] : $code,
                'published' => $code === $default || in_array($code, $published, true),
                'is_default' => $code === $default,
            ];
        }
        if ($legacy) {
            $floater = [
                'enabled' => self::str($trp, 'trp-ls-floater', 'yes') === 'yes',
                'position' => self::str($trp, 'floater-position', 'bottom-right'),
                'style' => self::str($trp, 'floater-options', 'flags-full-names'),
                'color' => self::str($trp, 'floater-color', 'dark'),
                'show_powered_by' => self::str($trp, 'trp-ls-show-poweredby', 'no') === 'yes',
            ];
            $shortcode = ['style' => self::str($trp, 'shortcode-options', 'flags-full-names')];
            $menu = ['style' => self::str($trp, 'menu-options', 'flags-full-names')];
        } else {
            $f = isset($switcher['floater']) && is_array($switcher['floater']) ? $switcher['floater'] : [];
            $desktop = isset($f['layoutCustomizer']['desktop']) && is_array($f['layoutCustomizer']['desktop']) ? $f['layoutCustomizer']['desktop'] : [];
            $floater = [
                'enabled' => !empty($f['enabled']),
                'position' => isset($desktop['position']) ? (string) $desktop['position'] : 'bottom-right',
                'type' => isset($f['type']) ? (string) $f['type'] : 'dropdown',
                'language_names' => isset($desktop['languageNames']) ? (string) $desktop['languageNames'] : 'full',
                'opposite_language' => !empty($f['oppositeLanguage']),
                'show_powered_by' => !empty($f['showPoweredBy']),
            ];
            $s = isset($switcher['shortcode']) && is_array($switcher['shortcode']) ? $switcher['shortcode'] : [];
            $sd = isset($s['layoutCustomizer']['desktop']) && is_array($s['layoutCustomizer']['desktop']) ? $s['layoutCustomizer']['desktop'] : [];
            $shortcode = ['language_names' => isset($sd['languageNames']) ? (string) $sd['languageNames'] : 'full', 'opposite_language' => !empty($s['oppositeLanguage'])];
            $m = isset($switcher['menu']['layoutCustomizer']['desktop']) && is_array($switcher['menu']['layoutCustomizer']['desktop']) ? $switcher['menu']['layoutCustomizer']['desktop'] : [];
            $menu = ['language_names' => isset($m['languageNames']) ? (string) $m['languageNames'] : 'full', 'flag_position' => isset($m['flagIconPosition']) ? (string) $m['flagIconPosition'] : 'before'];
        }
        return [
            'default_language' => $default,
            'languages' => $languages,
            'subdirectory_for_default_language' => self::str($trp, 'add-subdirectory-to-default-language', 'no') === 'yes',
            'force_language_in_custom_links' => self::str($trp, 'force-language-to-custom-links', 'yes') === 'yes',
            'language_names' => self::str($trp, 'native_or_english_name', 'english_name') === 'native_name' ? 'native' : 'english',
            'switcher' => [
                'mode' => $legacy ? 'legacy' : 'v2',
                'floater' => $floater,
                'shortcode' => $shortcode,
                'menu' => $menu,
            ],
            'automatic_translation' => ['enabled' => !empty($mt['enabled']), 'engine' => isset($mt['engine']) ? (string) $mt['engine'] : ''],
        ];
    }

    /** @param array<string, mixed> $view */
    public static function hash(array $view): string
    {
        return StateHash::of($view);
    }

    /**
     * Applies a set_translation_settings request to the stored arrays. Nothing is saved here.
     *
     * @param array<string, mixed> $trp trp_settings as stored
     * @param array<string, mixed> $switcher trp_language_switcher_settings (completed with the defaults)
     * @param array<string, mixed> $req the request (keys of REQUEST_KEYS)
     * @param string[] $known language codes TranslatePress knows (empty: only the format is checked)
     * @param int $maxAdditional the edition's limit of additional languages (filter trp_secondary_languages, 1 in the free edition)
     * @param string[] $contentSlugs slugs of the existing top-level pages and posts (a language slug equal to one would hide it)
     * @return array{trp: array<string, mixed>, switcher: array<string, mixed>, mt_enabled: bool|null, subdirectory_enabled: bool, default_changed: bool, old_default: string, added: string[], removed: string[]}
     * @throws \InvalidArgumentException with a message for the caller
     */
    public static function apply(array $trp, array $switcher, bool $legacy, array $req, array $known, int $maxAdditional, array $contentSlugs = []): array
    {
        $unknown = array_diff(array_map('strval', array_keys($req)), self::REQUEST_KEYS);
        if (count($unknown) > 0) {
            throw new \InvalidArgumentException('Unknown setting(s): ' . implode(', ', $unknown) . '. Valid: ' . implode(', ', self::REQUEST_KEYS) . '.');
        }
        $oldDefault = self::str($trp, 'default-language', 'en_US');
        $default = $oldDefault;
        $codes = self::codes($trp, 'translation-languages');
        if (!in_array($oldDefault, $codes, true)) {
            array_unshift($codes, $oldDefault);
        }
        $oldAdditional = count($codes) - 1;
        $published = self::codes($trp, 'publish-languages');
        $slugs = isset($trp['url-slugs']) && is_array($trp['url-slugs']) ? $trp['url-slugs'] : [];
        $added = [];
        $removed = [];

        if (array_key_exists('default_language', $req) && $req['default_language'] !== null && $req['default_language'] !== '') {
            $default = self::checkCode($req['default_language'], $known, 'default_language');
            if (!in_array($default, $codes, true)) {
                $codes[] = $default;
                $added[] = $default;
            }
        }
        foreach (self::listArg($req, 'add_languages') as $code) {
            $code = self::checkCode($code, $known, 'add_languages');
            if (!in_array($code, $codes, true)) {
                $codes[] = $code;
                $published[] = $code;
                $added[] = $code;
            }
        }
        foreach (self::listArg($req, 'remove_languages') as $code) {
            $code = is_string($code) ? trim($code) : '';
            if (!in_array($code, $codes, true)) {
                throw new \InvalidArgumentException(sprintf('remove_languages: "%s" is not a language of this site (configured: %s).', $code, implode(', ', $codes)));
            }
            if ($code === $default) {
                throw new \InvalidArgumentException(sprintf('remove_languages: "%s" is the default language and cannot be removed. Make another language the default first.', $code));
            }
            $codes = array_values(array_diff($codes, [$code]));
            $published = array_values(array_diff($published, [$code]));
            unset($slugs[$code]);
            $removed[] = $code;
        }
        $additional = count($codes) - 1;
        if ($additional > $maxAdditional && $additional > $oldAdditional) {
            throw new \InvalidArgumentException(sprintf(
                'This TranslatePress edition allows %d additional language%s besides the default language; this change would make %d (%s). %sRemove a language in the same call (remove_languages) or ask the owner to upgrade TranslatePress. Nothing was changed.',
                $maxAdditional,
                $maxAdditional === 1 ? '' : 's',
                $additional,
                implode(', ', array_values(array_diff($codes, [$default]))),
                $maxAdditional === 1 ? 'The free edition has exactly one additional language. ' : ''
            ));
        }
        $checkSlugs = [];
        foreach ($codes as $code) {
            if (!isset($slugs[$code]) || !is_scalar($slugs[$code]) || (string) $slugs[$code] === '') {
                $slugs[$code] = self::defaultSlug($code);
                $checkSlugs[$code] = true;
            }
        }

        if (array_key_exists('published', $req) && $req['published'] !== null) {
            foreach (self::mapArg($req, 'published') as $code => $on) {
                if (!in_array($code, $codes, true)) {
                    throw new \InvalidArgumentException(sprintf('published: "%s" is not a language of this site (configured after this change: %s).', $code, implode(', ', $codes)));
                }
                try {
                    $on = StrictFlag::parse($on, 'published.' . $code);
                } catch (ToolException $e) {
                    throw new \InvalidArgumentException('published: every value must be true or false.');
                }
                if (!$on && $code === $default) {
                    throw new \InvalidArgumentException('published: the default language is always published.');
                }
                $published = $on ? array_values(array_unique(array_merge($published, [$code]))) : array_values(array_diff($published, [$code]));
            }
        }
        if (array_key_exists('url_slugs', $req) && $req['url_slugs'] !== null) {
            foreach (self::mapArg($req, 'url_slugs') as $code => $slug) {
                if (!in_array($code, $codes, true)) {
                    throw new \InvalidArgumentException(sprintf('url_slugs: "%s" is not a language of this site (configured after this change: %s).', $code, implode(', ', $codes)));
                }
                $slug = is_string($slug) ? strtolower(trim($slug)) : '';
                if (in_array($slug, self::RESERVED_SLUGS, true)) {
                    throw new \InvalidArgumentException(self::reservedMessage($slug, $code));
                }
                if (preg_match('/^[a-z0-9][a-z0-9-]{0,31}\z/', $slug) !== 1) {
                    throw new \InvalidArgumentException(sprintf('url_slugs: "%s" is not a valid URL slug for %s (lowercase letters, digits and hyphens, at most 32, for example "en" or "en-gb").', is_string($slug) ? $slug : '?', $code));
                }
                $slugs[$code] = $slug;
                $checkSlugs[$code] = true;
            }
        }
        $kept = [];
        foreach (self::defaultFirst($codes, $default) as $code) {
            $kept[$code] = (string) $slugs[$code];
        }
        $subdirectoryAfter = self::str($trp, 'add-subdirectory-to-default-language', 'no') === 'yes';
        if (array_key_exists('subdirectory_for_default_language', $req) && $req['subdirectory_for_default_language'] !== null) {
            $subdirectoryAfter = self::boolArg($req['subdirectory_for_default_language'], 'subdirectory_for_default_language');
        }
        $taken = array_map('strtolower', array_map('strval', $contentSlugs));
        foreach (array_keys($checkSlugs) as $code) {
            if (!isset($kept[$code]) || ($code === $default && !$subdirectoryAfter)) {
                continue; // the default language's slug is not in any URL while the subdirectory switch is off
            }
            $slug = strtolower($kept[$code]);
            if (in_array($slug, self::RESERVED_SLUGS, true)) {
                throw new \InvalidArgumentException(self::reservedMessage($slug, $code));
            }
            if (in_array($slug, $taken, true)) {
                throw new \InvalidArgumentException(sprintf('The URL slug "%s" of %s equals the slug of an existing page or post at the top level of the site; that page would become unreachable. Choose another slug with url_slugs.', $slug, $code));
            }
        }
        $dupes = array_keys(array_filter(array_count_values($kept), static function (int $n): bool {
            return $n > 1;
        }));
        if (count($dupes) > 0) {
            throw new \InvalidArgumentException('Two languages would get the same URL slug (' . implode(', ', $dupes) . '); TranslatePress would then reset every slug to the full language code. Give each language its own slug with url_slugs.');
        }

        $out = $trp;
        $out['default-language'] = $default;
        $out['translation-languages'] = self::defaultFirst($codes, $default);
        $published = array_values(array_unique(array_merge([$default], array_values(array_intersect($published, $codes)))));
        $out['publish-languages'] = self::defaultFirst($published, $default);
        $out['url-slugs'] = $kept;

        $subdirectoryBefore = self::str($trp, 'add-subdirectory-to-default-language', 'no') === 'yes';
        if (array_key_exists('subdirectory_for_default_language', $req) && $req['subdirectory_for_default_language'] !== null) {
            $out['add-subdirectory-to-default-language'] = $subdirectoryAfter ? 'yes' : 'no';
        }
        if (array_key_exists('language_names', $req) && $req['language_names'] !== null) {
            $mode = $req['language_names'];
            if ($mode !== 'english' && $mode !== 'native') {
                throw new \InvalidArgumentException('language_names must be "english" (English names such as "Dutch") or "native" (names in the language itself such as "Nederlands").');
            }
            $out['native_or_english_name'] = $mode === 'native' ? 'native_name' : 'english_name';
        }

        $newSwitcher = $switcher;
        if (array_key_exists('floater', $req) && $req['floater'] !== null) {
            $floater = self::mapArg($req, 'floater');
            $allowed = $legacy ? self::FLOATER_LEGACY : self::FLOATER_V2;
            $bad = array_diff(array_keys($floater), $allowed);
            if (count($bad) > 0) {
                throw new \InvalidArgumentException(sprintf(
                    'floater: %s cannot be set with the %s language switcher of this site. Valid: %s.',
                    implode(', ', $bad),
                    $legacy ? 'legacy' : 'current (v2)',
                    implode(', ', $allowed)
                ));
            }
            if ($legacy) {
                $out = self::legacyFloater($out, $floater);
            } else {
                $newSwitcher = self::v2Floater($switcher, $floater);
            }
        }
        $mt = null;
        if (array_key_exists('automatic_translation', $req) && $req['automatic_translation'] !== null) {
            $mt = self::boolArg($req['automatic_translation'], 'automatic_translation');
        }

        return [
            'trp' => $out,
            'switcher' => $newSwitcher,
            'mt_enabled' => $mt,
            'subdirectory_enabled' => $subdirectoryAfter && !$subdirectoryBefore,
            'default_changed' => $default !== $oldDefault,
            'old_default' => $oldDefault,
            'added' => array_values(array_unique($added)),
            'removed' => $removed,
        ];
    }

    /**
     * Flat list of differences between two views: path => [before, after].
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $a = self::flatten($before);
        $b = self::flatten($after);
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            $x = array_key_exists($k, $a) ? $a[$k] : null;
            $y = array_key_exists($k, $b) ? $b[$k] : null;
            if ($x !== $y) {
                $out[$k] = [$x, $y];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Per changed field: does the stored view now hold the planned value?
     *
     * @param string[] $paths
     * @return array<string, bool>
     */
    public static function verify(array $planned, array $actual, array $paths): array
    {
        $p = self::flatten($planned);
        $a = self::flatten($actual);
        $out = [];
        foreach ($paths as $path) {
            $out[$path] = (array_key_exists($path, $p) ? $p[$path] : null) === (array_key_exists($path, $a) ? $a[$path] : null);
        }
        return $out;
    }

    /**
     * The dictionary tables among table names: {prefix}trp_dictionary_{default}_{language} (codes lowercased).
     *
     * @param string[] $tables
     * @param string[] $codes known language codes
     * @return array<int, array{table: string, default: string, language: string}>
     */
    public static function dictionaryTables(array $tables, string $prefix, array $codes): array
    {
        $lower = [];
        foreach ($codes as $c) {
            $lower[strtolower((string) $c)] = (string) $c;
        }
        $base = $prefix . 'trp_dictionary_';
        $out = [];
        foreach ($tables as $t) {
            $t = (string) $t;
            if (strpos($t, $base) !== 0) {
                continue;
            }
            $rest = substr($t, strlen($base));
            $found = null;
            foreach ($lower as $lc => $code) {
                if (strpos($rest, $lc . '_') === 0 && isset($lower[substr($rest, strlen($lc) + 1)])) {
                    $found = ['table' => $t, 'default' => $code, 'language' => $lower[substr($rest, strlen($lc) + 1)]];
                    break;
                }
            }
            if ($found !== null) {
                $out[] = $found;
            }
        }
        return $out;
    }

    /** Deep fill of missing keys (TranslatePress does the same in get_initial_config(), but also saves). */
    public static function fillMissing(array $have, array $defaults): array
    {
        foreach ($defaults as $k => $v) {
            if (!array_key_exists($k, $have)) {
                $have[$k] = $v;
            } elseif (is_array($v) && is_array($have[$k])) {
                $have[$k] = self::fillMissing($have[$k], $v);
            }
        }
        return $have;
    }

    /** @param array<string, mixed> $floater */
    private static function legacyFloater(array $trp, array $floater): array
    {
        foreach ($floater as $key => $value) {
            switch ($key) {
                case 'enabled':
                    $trp['trp-ls-floater'] = self::boolArg($value, 'floater.enabled') ? 'yes' : 'no';
                    break;
                case 'show_powered_by':
                    $trp['trp-ls-show-poweredby'] = self::boolArg($value, 'floater.show_powered_by') ? 'yes' : 'no';
                    break;
                case 'position':
                    $trp['floater-position'] = self::oneOf($value, self::POSITIONS, 'floater.position');
                    break;
                case 'style':
                    $trp['floater-options'] = self::oneOf($value, self::LEGACY_STYLES, 'floater.style');
                    break;
                case 'color':
                    $trp['floater-color'] = self::oneOf($value, self::LEGACY_COLORS, 'floater.color');
                    break;
            }
        }
        return $trp;
    }

    /** @param array<string, mixed> $floater */
    private static function v2Floater(array $switcher, array $floater): array
    {
        $f = isset($switcher['floater']) && is_array($switcher['floater']) ? $switcher['floater'] : [];
        foreach ($floater as $key => $value) {
            switch ($key) {
                case 'enabled':
                    $f['enabled'] = self::boolArg($value, 'floater.enabled');
                    break;
                case 'show_powered_by':
                    $f['showPoweredBy'] = self::boolArg($value, 'floater.show_powered_by');
                    break;
                case 'opposite_language':
                    $f['oppositeLanguage'] = self::boolArg($value, 'floater.opposite_language');
                    break;
                case 'type':
                    $f['type'] = self::oneOf($value, self::V2_TYPES, 'floater.type');
                    break;
                case 'position':
                case 'language_names':
                    $v = $key === 'position' ? self::oneOf($value, self::POSITIONS, 'floater.position') : self::oneOf($value, self::V2_NAMES, 'floater.language_names');
                    $field = $key === 'position' ? 'position' : 'languageNames';
                    foreach (['desktop', 'mobile'] as $device) {
                        if (!isset($f['layoutCustomizer'][$device]) || !is_array($f['layoutCustomizer'][$device])) {
                            $f['layoutCustomizer'][$device] = [];
                        }
                        $f['layoutCustomizer'][$device][$field] = $v;
                    }
                    break;
            }
        }
        $switcher['floater'] = $f;
        return $switcher;
    }

    private static function reservedMessage(string $slug, string $code): string
    {
        return sprintf('The URL slug "%s" of %s is reserved (WordPress or TranslatePress uses it for something else). Reserved: %s. Choose another with url_slugs, for example "en".', $slug, $code, implode(', ', self::RESERVED_SLUGS));
    }

    /** @param mixed $value */
    private static function oneOf($value, array $valid, string $name): string
    {
        if (!is_string($value) || !in_array($value, $valid, true)) {
            throw new \InvalidArgumentException(sprintf('%s must be one of: %s.', $name, implode(', ', $valid)));
        }
        return $value;
    }

    /** @param mixed $value */
    private static function boolArg($value, string $name): bool
    {
        try {
            return StrictFlag::parse($value, $name);
        } catch (ToolException $e) {
            throw new \InvalidArgumentException($e->getMessage());
        }
    }

    /** @param mixed $code */
    private static function checkCode($code, array $known, string $name): string
    {
        $code = is_string($code) ? trim($code) : '';
        if (!self::validCode($code)) {
            throw new \InvalidArgumentException(sprintf('%s: "%s" is not a language code (use a locale such as nl_NL or en_US; get_translation_settings with include_available_languages lists them).', $name, $code));
        }
        if (count($known) > 0 && !in_array($code, $known, true)) {
            $hint = [];
            foreach ($known as $k) {
                if (strcasecmp($k, $code) === 0 || stripos($k, strtok($code, '_') . '_') === 0) {
                    $hint[] = $k;
                }
            }
            throw new \InvalidArgumentException(sprintf('%s: TranslatePress does not know the language "%s".%s Use get_translation_settings with include_available_languages: true for the list.', $name, $code, count($hint) > 0 ? ' Did you mean: ' . implode(', ', array_slice($hint, 0, 8)) . '?' : ''));
        }
        return $code;
    }

    /** @return array<int, mixed> */
    private static function listArg(array $req, string $key): array
    {
        if (!array_key_exists($key, $req) || $req[$key] === null) {
            return [];
        }
        if (!is_array($req[$key]) || ($req[$key] !== [] && array_keys($req[$key]) !== range(0, count($req[$key]) - 1))) {
            throw new \InvalidArgumentException($key . ' must be a list of language codes, for example ["en_US"].');
        }
        return $req[$key];
    }

    /** @return array<string, mixed> */
    private static function mapArg(array $req, string $key): array
    {
        $v = $req[$key];
        if (is_object($v)) {
            $v = get_object_vars($v);
        }
        if (!is_array($v) || ($v !== [] && array_keys($v) === range(0, count($v) - 1))) {
            throw new \InvalidArgumentException($key . ' must be an object, for example ' . ($key === 'floater' ? '{"enabled": true, "position": "bottom-right"}' : '{"en_US": ' . ($key === 'published' ? 'true' : '"en"') . '}') . '.');
        }
        $out = [];
        foreach ($v as $k => $x) {
            $out[(string) $k] = $x;
        }
        return $out;
    }

    /** @return string[] */
    private static function codes(array $trp, string $key): array
    {
        $v = isset($trp[$key]) && is_array($trp[$key]) ? $trp[$key] : [];
        $out = [];
        foreach ($v as $c) {
            if (is_scalar($c) && (string) $c !== '' && !in_array((string) $c, $out, true)) {
                $out[] = (string) $c;
            }
        }
        return $out;
    }

    /** @param string[] $codes @return string[] */
    private static function defaultFirst(array $codes, string $default): array
    {
        $rest = array_values(array_filter($codes, static function (string $c) use ($default): bool {
            return $c !== $default;
        }));
        return $default === '' ? $rest : array_merge([$default], $rest);
    }

    private static function str(array $a, string $key, string $default = ''): string
    {
        return isset($a[$key]) && is_scalar($a[$key]) ? (string) $a[$key] : $default;
    }

    /** @return array<string, mixed> */
    private static function flatten(array $view, string $prefix = ''): array
    {
        $out = [];
        foreach ($view as $k => $v) {
            if ($k === 'languages' && $prefix === '' && is_array($v)) {
                foreach ($v as $lang) {
                    $c = (string) $lang['code'];
                    $out['languages.' . $c . '.configured'] = true;
                    $out['languages.' . $c . '.slug'] = $lang['slug'];
                    $out['languages.' . $c . '.published'] = $lang['published'];
                }
                continue;
            }
            if (is_array($v)) {
                $out += self::flatten($v, $prefix . $k . '.');
            } else {
                $out[$prefix . $k] = $v;
            }
        }
        return $out;
    }
}
