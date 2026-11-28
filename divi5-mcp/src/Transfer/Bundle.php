<?php
namespace Divi5Mcp\Transfer;

use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\Variables\Ids;

/**
 * The bundle that carries a design from one site to another: its text form, its hash, its chunks, and the checks an
 * importer runs on a bundle from elsewhere. Pure.
 *
 * Text form (ASCII JSON):
 *   {"format":"divi5-mcp-bundle","format_version":1,"sha256":"<64 hex>","payload":<payload>}
 * The SHA-256 is taken over the exact bytes of <payload>. The payload is
 *   {"created": "...", "source": {"plugin_version", "divi_version", "wordpress_version"},
 *    "parts": {"<name>": {"version": 1, "data": ...}, ...}, "media": ["{{site_url}}/wp-content/uploads/..."], "notes": [...]}
 * Every part carries its own version, and an importer skips part names and part versions it does not know, so a new
 * part (for example "canvases") can be added without changing the format version: give it a name in PARTS here and
 * an exporter and importer in Wp\Transfer\Exporter::PARTS and Wp\Transfer\Importer::PARTS.
 */
final class Bundle
{
    const FORMAT = 'divi5-mcp-bundle';
    const FORMAT_VERSION = 1;
    const SITE = '{{site_url}}';
    const EMAIL = '{{email}}';
    const MAX_BYTES = 2000000;
    const CHUNK_DEFAULT = 8000;
    const CHUNK_MIN = 1000;
    const CHUNK_MAX = 40000;
    const MAX_DEPTH = 96;
    const MAX_VALUES = 400000;
    const MAX_STRING = 200000;
    /** Part name => the newest part version this plugin reads. The order is the import order. */
    const PARTS = ['variables' => 1, 'presets' => 1, 'library' => 1, 'theme_builder' => 1, 'design_system' => 1, 'acf_field_groups' => 1];
    const LIMITS = ['variables' => 1000, 'presets' => 500, 'library' => 200, 'theme_builder' => 100, 'acf_field_groups' => 100];
    const VARIABLE_GROUPS = ['numbers', 'fonts', 'strings', 'images', 'links'];
    const LIBRARY_TYPES = ['layout', 'section', 'row', 'module'];
    const AREA_MODES = ['global', 'custom', 'none', 'theme'];
    const MEDIA = '~\{\{site_url\}\}/[A-Za-z0-9_\-./%\~@+]+\.(?:jpe?g|png|gif|webp|avif|svg|ico|mp4|webm|mov|m4v|mp3|ogg|wav|pdf|woff2?|ttf|otf|json|lottie)\b~i';
    const SECRET_KEY = '/(api[_-]?key|secret|token|passw(or)?d|access[_-]?key|private[_-]?key)/i';
    const EMAIL_PATTERN = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.([A-Za-z]{2,})\b/';
    const NOT_A_TLD = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'css', 'js', 'json', 'mp4', 'webm'];
    /** PHP's serialize() output at the start of a string: arrays, objects, strings, numbers, booleans, null. */
    const SERIALIZED = '/^\s*(?:[aO]:\d+:[{"]|C:\d+:"|s:\d+:"|[bid]:-?[\d.]+(?:E[+-]?\d+)?;\s*$|N;\s*$)/';

    // ------------------------------------------------------------------ text form

    /** @param array|\stdClass $payload */
    public static function pack($payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \InvalidArgumentException('The bundle could not be encoded as JSON: ' . json_last_error_msg() . '.');
        }
        return self::prefix(hash('sha256', $json)) . $json . '}';
    }

    private static function prefix(string $sha): string
    {
        return '{"format":"' . self::FORMAT . '","format_version":' . self::FORMAT_VERSION . ',"sha256":"' . $sha . '","payload":';
    }

    /**
     * Reads a bundle text: checks the envelope, the size, the hash and that the payload is JSON of a sane depth.
     *
     * @return array{sha256: string, bytes: int, payload: \stdClass}
     * @throws \InvalidArgumentException with what is wrong
     */
    public static function unpack(string $text): array
    {
        $bytes = strlen($text);
        if ($bytes > self::MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf('The bundle is %d bytes; at most %d are accepted. Export fewer parts.', $bytes, self::MAX_BYTES));
        }
        if (preg_match('/[^\x20-\x7E]/', $text) === 1) {
            throw new \InvalidArgumentException('The bundle holds characters outside plain ASCII, so a chunk was changed on the way. Send the chunks again exactly as get_design_bundle_chunk returned them.');
        }
        if (preg_match('/^\{"format":"([a-z0-9-]+)","format_version":(\d{1,4}),"sha256":"([0-9a-f]{64})","payload":/', $text, $m) !== 1 || substr($text, -1) !== '}') {
            throw new \InvalidArgumentException('This is not a design bundle (or a chunk is missing or out of order): it does not start with the bundle header.');
        }
        if ($m[1] !== self::FORMAT) {
            throw new \InvalidArgumentException(sprintf('Unknown bundle format "%s".', $m[1]));
        }
        if ((int) $m[2] !== self::FORMAT_VERSION) {
            throw new \InvalidArgumentException(sprintf('This bundle has format version %d; this plugin reads version %d. Update the plugin on the older site and export again.', (int) $m[2], self::FORMAT_VERSION));
        }
        $json = substr($text, strlen($m[0]), -1);
        if (!hash_equals($m[3], hash('sha256', $json))) {
            throw new \InvalidArgumentException('The bundle does not match its SHA-256, so a chunk was changed on the way. Send the chunks again exactly as get_design_bundle_chunk returned them.');
        }
        $payload = json_decode($json, false, self::MAX_DEPTH);
        if (!($payload instanceof \stdClass)) {
            throw new \InvalidArgumentException('The bundle payload is not a JSON object (or is nested deeper than ' . self::MAX_DEPTH . ' levels).');
        }
        return ['sha256' => $m[3], 'bytes' => $bytes, 'payload' => $payload];
    }

    public static function chunkSize($size): int
    {
        $size = is_numeric($size) ? (int) $size : self::CHUNK_DEFAULT;
        return max(self::CHUNK_MIN, min(self::CHUNK_MAX, $size));
    }

    public static function chunkCount(string $text, int $size): int
    {
        return max(1, (int) ceil(strlen($text) / max(1, $size)));
    }

    public static function chunk(string $text, int $size, int $index): ?string
    {
        if ($index < 0 || $index >= self::chunkCount($text, $size)) {
            return null;
        }
        return (string) substr($text, $index * $size, $size);
    }

    public static function chunkHash(string $chunk): string
    {
        return substr(hash('sha256', $chunk), 0, 16);
    }

    // ------------------------------------------------------------------ walking values

    /**
     * Applies $fn to every string value (not to keys), depth first. $fn gets the string and the key it sits under.
     *
     * @param mixed $value
     * @param callable $fn function (string $value, string $key): mixed
     * @return mixed
     */
    public static function mapStrings($value, callable $fn, string $key = '')
    {
        if (is_string($value)) {
            return $fn($value, $key);
        }
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($value) as $k => $item) {
                $out->{(string) $k} = self::mapStrings($item, $fn, (string) $k);
            }
            return $out;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $item) {
                $out[$k] = self::mapStrings($item, $fn, is_string($k) ? $k : $key);
            }
            return $out;
        }
        return $value;
    }

    /**
     * For export: this site's address becomes {{site_url}}, e-mail addresses become {{email}}, values under keys that
     * look like credentials are emptied.
     *
     * @param mixed $value
     * @param string[] $siteUrls this site's addresses, for example ["https://example.org", "http://example.org"]
     * @param array{emails: int, secrets: int} $report counts, added to
     * @return mixed
     */
    public static function neutral($value, array $siteUrls, array &$report)
    {
        $search = [];
        foreach ($siteUrls as $url) {
            $url = rtrim($url, '/');
            if ($url !== '') {
                $search[] = $url;
                $search[] = str_replace('/', '\\/', $url);
            }
        }
        usort($search, static function (string $a, string $b): int {
            return strlen($b) - strlen($a);
        });
        return self::mapStrings($value, static function (string $text, string $key) use ($search, &$report) {
            if ($text !== '' && preg_match(self::SECRET_KEY, $key) === 1) {
                $report['secrets']++;
                return '';
            }
            $text = str_ireplace($search, self::SITE, $text);
            if (strpos($text, '@') !== false) {
                $text = (string) preg_replace_callback(self::EMAIL_PATTERN, static function (array $m) use (&$report): string {
                    if (in_array(strtolower($m[1]), self::NOT_A_TLD, true)) {
                        return $m[0];
                    }
                    $report['emails']++;
                    return self::EMAIL;
                }, $text);
            }
            return $text;
        });
    }

    /**
     * Media files the bundle points at, as {{site_url}}/... references.
     *
     * @param mixed $value
     * @return string[] unique, sorted
     */
    public static function mediaRefs($value): array
    {
        $found = [];
        self::mapStrings($value, static function (string $text) use (&$found) {
            if (strpos($text, self::SITE) !== false && preg_match_all(self::MEDIA, $text, $m) > 0) {
                foreach ($m[0] as $ref) {
                    $found[$ref] = true;
                }
            }
            return $text;
        });
        $refs = array_keys($found);
        sort($refs, SORT_STRING);
        return $refs;
    }

    /**
     * For import: media references become the address given for them in $mediaMap, the remaining {{site_url}}
     * becomes $siteUrl.
     *
     * @param mixed $value
     * @param array<string, string> $mediaMap bundle reference => URL on the importing site
     * @return mixed
     */
    public static function resolve($value, string $siteUrl, array $mediaMap)
    {
        $siteUrl = rtrim($siteUrl, '/');
        return self::mapStrings($value, static function (string $text) use ($siteUrl, $mediaMap) {
            if (strpos($text, self::SITE) === false) {
                return $text;
            }
            if ($mediaMap !== []) {
                $text = (string) preg_replace_callback(self::MEDIA, static function (array $m) use ($mediaMap): string {
                    return $mediaMap[$m[0]] ?? $m[0];
                }, $text);
            }
            return str_replace(self::SITE, $siteUrl, $text);
        });
    }

    /**
     * Replaces ids of the exporting site with those of the importing site: variable and colour ids anywhere in a
     * text, preset ids where a value is exactly that id, component ids under the key "globalModule".
     *
     * @param mixed $value
     * @param array<string, string> $variables old gcid-/gvid- id => new id
     * @param array<string, string> $presets old preset id => new id
     * @param array<string, string> $components old library id => new library id
     * @return mixed
     */
    public static function rewriteIds($value, array $variables, array $presets, array $components)
    {
        if ($variables === [] && $presets === [] && $components === []) {
            return $value;
        }
        return self::mapStrings($value, static function (string $text, string $key) use ($variables, $presets, $components) {
            if ($key === 'globalModule') {
                return $components[$text] ?? $text;
            }
            if (isset($presets[$text])) {
                return $presets[$text];
            }
            if ($variables !== [] && strpos($text, 'g') !== false) {
                $text = (string) preg_replace_callback('/g[cv]id-[A-Za-z0-9_-]+/', static function (array $m) use ($variables): string {
                    return $variables[$m[0]] ?? $m[0];
                }, $text);
            }
            return $text;
        });
    }

    /**
     * Library ids a layout references as components ("globalModule"), as strings.
     *
     * @param mixed $layout
     * @return string[]
     */
    public static function componentRefs($layout): array
    {
        $refs = [];
        $walk = static function ($value) use (&$walk, &$refs): void {
            if ($value instanceof \stdClass) {
                $value = get_object_vars($value);
            }
            if (!is_array($value)) {
                return;
            }
            foreach ($value as $key => $item) {
                if ($key === 'globalModule' && (is_int($item) || is_string($item)) && (string) $item !== '') {
                    $refs[(string) $item] = true;
                } else {
                    $walk($item);
                }
            }
        };
        $walk($layout);
        return array_map('strval', array_keys($refs));
    }

    /**
     * A get_page outline (with attrs) as the layout list create_page takes.
     *
     * @param array<int, array<string, mixed>> $outline
     * @return array<int, array<string, mixed>>
     */
    public static function specFromOutline(array $outline): array
    {
        $out = [];
        foreach ($outline as $entry) {
            $node = ['module' => (string) $entry['module']];
            if (isset($entry['attrs']) && ($entry['attrs'] instanceof \stdClass || is_array($entry['attrs'])) && count((array) $entry['attrs']) > 0) {
                $node['attrs'] = $entry['attrs'];
            }
            if (isset($entry['children']) && is_array($entry['children']) && count($entry['children']) > 0) {
                $node['children'] = self::specFromOutline($entry['children']);
            }
            $out[] = $node;
        }
        return $out;
    }

    // ------------------------------------------------------------------ checking a bundle from elsewhere

    /**
     * Checks the payload of a bundle that came from another site. Everything in it is untrusted.
     *
     * @return array{parts: array<string, int>, unknown_parts: string[], newer_parts: string[], media: string[], source: array<string, string>, created: string, notes: string[]}
     * @throws \InvalidArgumentException naming the first problems
     */
    public static function inspect(\stdClass $payload): array
    {
        $errors = [];
        $count = 0;
        self::scan($payload, 0, $count, $errors);
        if ($count > self::MAX_VALUES) {
            $errors[] = sprintf('the bundle holds more than %d values', self::MAX_VALUES);
        }
        $parts = isset($payload->parts) && $payload->parts instanceof \stdClass ? get_object_vars($payload->parts) : null;
        if ($parts === null) {
            $errors[] = '"parts" must be an object';
            $parts = [];
        }
        $known = [];
        $unknown = [];
        $newer = [];
        foreach ($parts as $name => $part) {
            $name = (string) $name;
            if (preg_match('/^[a-z][a-z0-9_]{0,40}\z/', $name) !== 1 || !($part instanceof \stdClass) || !isset($part->version) || !is_int($part->version) || $part->version < 1 || !property_exists($part, 'data')) {
                $errors[] = sprintf('part "%s" must be {"version": <number>, "data": ...}', substr($name, 0, 40));
                continue;
            }
            if (!isset(self::PARTS[$name])) {
                $unknown[] = $name;
                continue;
            }
            if ($part->version > self::PARTS[$name]) {
                $newer[] = $name;
                continue;
            }
            $problem = self::partProblem($name, $part->data);
            if ($problem !== null) {
                $errors[] = 'part "' . $name . '": ' . $problem;
                continue;
            }
            $known[$name] = self::partSize($name, $part->data);
        }
        if (count($errors) > 0) {
            throw new \InvalidArgumentException('The bundle is not valid: ' . implode('; ', array_slice($errors, 0, 8)) . '.');
        }
        $source = [];
        foreach (['plugin_version', 'divi_version', 'wordpress_version'] as $key) {
            $value = isset($payload->source) && $payload->source instanceof \stdClass && isset($payload->source->{$key}) && is_string($payload->source->{$key}) ? $payload->source->{$key} : '';
            $source[$key] = preg_match('/^[A-Za-z0-9._+-]{0,40}\z/', $value) === 1 ? $value : '';
        }
        $notes = [];
        foreach (isset($payload->notes) && is_array($payload->notes) ? array_slice($payload->notes, 0, 30) : [] as $note) {
            if (is_string($note)) {
                $notes[] = substr($note, 0, 500);
            }
        }
        return [
            'parts' => $known,
            'unknown_parts' => $unknown,
            'newer_parts' => $newer,
            'media' => self::mediaRefs($payload->parts ?? null),
            'source' => $source,
            'created' => isset($payload->created) && is_string($payload->created) && preg_match('/^[0-9T:Z+-]{10,30}\z/', $payload->created) === 1 ? $payload->created : '',
            'notes' => $notes,
        ];
    }

    /** @param mixed $value */
    private static function scan($value, int $depth, int &$count, array &$errors): void
    {
        $count++;
        if ($count > self::MAX_VALUES || count($errors) > 5) {
            return;
        }
        if (is_string($value)) {
            if (strlen($value) > self::MAX_STRING) {
                $errors[] = sprintf('a text value is longer than %d characters', self::MAX_STRING);
            } elseif (preg_match(self::SERIALIZED, $value) === 1) {
                $errors[] = 'a value holds serialized PHP data ("' . substr($value, 0, 24) . '..."), which is never imported';
            }
            return;
        }
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key) && (strlen($key) > 200 || preg_match('/[\x00-\x1F]/', $key) === 1)) {
                    $errors[] = 'an object key is too long or holds control characters';
                    return;
                }
                self::scan($item, $depth + 1, $count, $errors);
            }
        }
    }

    /** @param mixed $data */
    private static function partSize(string $name, $data): int
    {
        if ($name === 'design_system') {
            return count(get_object_vars($data));
        }
        if ($name === 'variables') {
            $n = count($data->colors);
            foreach (get_object_vars($data->variables) as $list) {
                $n += count($list);
            }
            return $n;
        }
        return count($data);
    }

    /**
     * @param mixed $data
     * @return string|null what is wrong with the part, null when its shape is fine
     */
    private static function partProblem(string $name, $data): ?string
    {
        $text = static function ($value, int $max): bool {
            return is_string($value) && strlen($value) <= $max;
        };
        $layout = static function ($value): bool {
            return is_array($value) && array_keys($value) === range(0, count($value) - 1) || $value === [];
        };
        switch ($name) {
            case 'design_system':
                return $data instanceof \stdClass ? null : 'data must be an object';
            case 'variables':
                if (!($data instanceof \stdClass) || !isset($data->colors, $data->variables) || !is_array($data->colors) || !($data->variables instanceof \stdClass)) {
                    return 'data must be {"colors": [...], "variables": {...}}';
                }
                $total = count($data->colors);
                foreach ($data->colors as $item) {
                    if (!($item instanceof \stdClass) || !isset($item->id, $item->label, $item->color) || !is_string($item->id) || !Ids::isKnownShape($item->id) || strpos($item->id, 'gcid-') !== 0 || !$text($item->label, 200) || !$text($item->color, 200)) {
                        return 'every colour must be {id: "gcid-...", label, color}';
                    }
                }
                foreach (get_object_vars($data->variables) as $group => $list) {
                    if (!in_array($group, self::VARIABLE_GROUPS, true) || !is_array($list)) {
                        return 'unknown variable group "' . substr((string) $group, 0, 40) . '"';
                    }
                    $total += count($list);
                    foreach ($list as $item) {
                        if (!($item instanceof \stdClass) || !isset($item->id, $item->label, $item->value) || !is_string($item->id) || !Ids::isKnownShape($item->id) || strpos($item->id, 'gvid-') !== 0 || !$text($item->label, 200) || !$text($item->value, 2000)) {
                            return 'every variable must be {id: "gvid-...", label, value}';
                        }
                    }
                }
                return $total > self::LIMITS['variables'] ? 'too many variables' : null;
            case 'presets':
                if (!is_array($data) || count($data) > self::LIMITS['presets']) {
                    return 'data must be a list of at most ' . self::LIMITS['presets'] . ' presets';
                }
                foreach ($data as $item) {
                    if (!($item instanceof \stdClass) || !isset($item->kind, $item->module_or_group, $item->id, $item->name, $item->attrs)
                        || !in_array($item->kind, ['element', 'group'], true) || !is_string($item->id) || !PresetShapes::isValidId($item->id)
                        || !$text($item->module_or_group, 100) || preg_match('/^[a-z][a-z0-9_-]*\/[a-z][a-z0-9_-]*\z/', $item->module_or_group) !== 1
                        || !$text($item->name, 200) || !($item->attrs instanceof \stdClass) || strlen((string) json_encode($item->attrs)) > PresetShapes::MAX_ATTRS_JSON) {
                        return 'every preset must be {kind, module_or_group, id, name, attrs} with attrs of at most ' . PresetShapes::MAX_ATTRS_JSON . ' characters';
                    }
                    if (isset($item->group_presets)) {
                        if (!($item->group_presets instanceof \stdClass)) {
                            return 'group_presets must be an object {group id: preset id}';
                        }
                        foreach (get_object_vars($item->group_presets) as $groupId => $presetId) {
                            if (!is_string($presetId) || !PresetShapes::isValidId($presetId) || preg_match('/^[A-Za-z0-9]+(\.[A-Za-z0-9]+)*\z/', (string) $groupId) !== 1) {
                                return 'group_presets must be an object {group id: preset id}';
                            }
                        }
                    }
                }
                return null;
            case 'library':
                if (!is_array($data) || count($data) > self::LIMITS['library']) {
                    return 'data must be a list of at most ' . self::LIMITS['library'] . ' library items';
                }
                $refs = [];
                foreach ($data as $item) {
                    if (!($item instanceof \stdClass) || !isset($item->ref, $item->title, $item->type, $item->scope, $item->layout) || !is_int($item->ref) || $item->ref <= 0
                        || isset($refs[$item->ref]) || !$text($item->title, 200) || trim($item->title) === '' || !in_array($item->type, self::LIBRARY_TYPES, true)
                        || !in_array($item->scope, ['global', 'non_global'], true) || !$layout($item->layout)) {
                        return 'every library item must be {ref: <number, unique>, title, type, scope, layout: [...]}';
                    }
                    $refs[$item->ref] = true;
                }
                return null;
            case 'theme_builder':
                if (!is_array($data) || count($data) > self::LIMITS['theme_builder']) {
                    return 'data must be a list of at most ' . self::LIMITS['theme_builder'] . ' templates';
                }
                foreach ($data as $item) {
                    if (!($item instanceof \stdClass) || !isset($item->title, $item->default, $item->enabled, $item->use_on, $item->exclude_from, $item->areas)
                        || !$text($item->title, 200) || !is_bool($item->default) || !is_bool($item->enabled) || !is_array($item->use_on) || !is_array($item->exclude_from)
                        || count($item->use_on) > 200 || count($item->exclude_from) > 200 || !($item->areas instanceof \stdClass)) {
                        return 'every template must be {title, default, enabled, use_on, exclude_from, areas}';
                    }
                    foreach (array_merge($item->use_on, $item->exclude_from) as $condition) {
                        if (!$text($condition, 300)) {
                            return 'conditions must be short texts';
                        }
                    }
                    foreach (get_object_vars($item->areas) as $area => $spec) {
                        if (!in_array($area, ['header', 'body', 'footer'], true) || !($spec instanceof \stdClass) || !isset($spec->mode) || !in_array($spec->mode, self::AREA_MODES, true)
                            || (isset($spec->layout) && !$layout($spec->layout)) || ($spec->mode === 'custom' && !isset($spec->layout)) || (isset($spec->enabled) && !is_bool($spec->enabled))) {
                            return 'every area must be {mode: global | custom | none | theme, layout (for custom), enabled}';
                        }
                    }
                }
                return null;
            case 'acf_field_groups':
                if (!is_array($data) || count($data) > self::LIMITS['acf_field_groups']) {
                    return 'data must be a list of at most ' . self::LIMITS['acf_field_groups'] . ' field groups';
                }
                foreach ($data as $item) {
                    if (!($item instanceof \stdClass) || !isset($item->key, $item->title) || !is_string($item->key) || preg_match('/^group_[a-z0-9_]{1,60}\z/', $item->key) !== 1 || !$text($item->title, 200)) {
                        return 'every field group must be an object with a key "group_..." and a title';
                    }
                }
                return null;
        }
        return 'unknown part';
    }

    /** JSON objects as associative arrays, lists as lists (for handing a part to code that takes arrays). */
    public static function toArray($value)
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            return array_map([self::class, 'toArray'], $value);
        }
        return $value;
    }
}
