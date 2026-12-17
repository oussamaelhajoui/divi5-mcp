<?php
namespace Divi5Mcp\Design;

/**
 * The contract by which a plugin with its own Divi 5 modules explains them (filter divi5_mcp_module_descriptors,
 * contract version 1). This class checks what plugins return: every text is treated as data (tags and control
 * characters removed, cut to its limit), entries of the wrong shape are left out with a note, and the total size is
 * capped. Pure.
 *
 * A set: {version: 1, set: string, summary?: string, modules: {<block name>: {purpose, use_when?, avoid_when?,
 * child?, fields?: {<attribute path>: note}, example?: {module, attrs?, children?}, legacy?: bool, replaced_by?,
 * images?: [{src: <attribute path>, alt: <attribute path>}], recipient_fields?: [<attribute path>]}},
 * native_attributes?: {<top-level attribute key on divi/* blocks>: note}}.
 *
 * "images" and "recipient_fields" were added later and are optional, so every version 1 entry stays valid: images
 * names the module's pictures and the field that holds each alt text (for the delivery check), recipient_fields the
 * fields that decide where a form mails its entries (a change of them needs the user's confirmation).
 */
final class ModuleDescriptors
{
    const VERSION = 1;
    const MAX_SETS = 20;
    const MAX_MODULES = 200;
    const MAX_FIELDS = 40;
    const MAX_NATIVE = 30;
    const MAX_SET = 80;
    const MAX_SUMMARY = 600;
    const MAX_PURPOSE = 200;
    const MAX_WHEN = 300;
    const MAX_FIELD_KEY = 120;
    const MAX_NOTE = 240;
    const MAX_EXAMPLE_JSON = 4000;
    const MAX_EXAMPLE_DEPTH = 12;
    /** Bytes of JSON all accepted entries of all plugins may take together. */
    const BUDGET = 120000;
    const MAX_NOTES = 30;
    const MAX_IMAGES = 10;
    const MAX_RECIPIENT_FIELDS = 5;
    const NAME = '/^[a-z][a-z0-9_-]*\/[a-z][a-z0-9_-]*$/';
    const FIELD_KEY = '/^[A-Za-z][A-Za-z0-9_.-]*$/';
    const NATIVE_KEY = '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/';
    /** An example that could run script when pasted into a page is refused. */
    const UNSAFE = '/<\s*script|javascript\s*:|<[^>]*\son[a-z]+\s*=|<\s*iframe|<\s*object|<\s*embed/i';
    const SOURCE_PLUGIN = 'plugin';
    const SOURCE_BUILT_IN = 'built_in';

    /**
     * @param mixed $supplied what the filter returned: a list of sets
     * @param array<int, mixed> $builtIn sets shipped with this server; an entry from $supplied wins over them
     * @param callable $isModule fn(string $name): bool, true for a Divi module registered on this site
     * @return array{sets: array<int, array{set: string, summary: string, source: string, modules: string[]}>, modules: array<string, array<string, mixed>>, native_attributes: array<string, array{note: string, set: string, source: string}>, notes: string[]}
     */
    public static function parse($supplied, array $builtIn, callable $isModule): array
    {
        $out = ['sets' => [], 'modules' => [], 'native_attributes' => [], 'notes' => []];
        $used = 0;
        if ($supplied !== null && !is_array($supplied)) {
            self::note($out, 'The filter did not return a list of sets; nothing from plugins was used.');
            $supplied = [];
        }
        $supplied = is_array($supplied) ? array_values($supplied) : [];
        if (count($supplied) > self::MAX_SETS) {
            self::note($out, sprintf('More than %d sets were returned; the rest was ignored.', self::MAX_SETS));
            $supplied = array_slice($supplied, 0, self::MAX_SETS);
        }
        foreach ($supplied as $i => $set) {
            self::addSet($out, $used, $set, self::SOURCE_PLUGIN, 'set ' . ($i + 1), $isModule);
        }
        foreach (array_values($builtIn) as $set) {
            self::addSet($out, $used, $set, self::SOURCE_BUILT_IN, 'built-in set', $isModule);
        }
        return $out;
    }

    /**
     * @param array{sets: array, modules: array, native_attributes: array, notes: string[]} $out
     * @param mixed $set
     */
    private static function addSet(array &$out, int &$used, $set, string $source, string $where, callable $isModule): void
    {
        $quiet = $source === self::SOURCE_BUILT_IN;
        if (!is_array($set)) {
            self::note($out, $where . ': not an array; ignored.');
            return;
        }
        $name = self::text($set['set'] ?? null, self::MAX_SET);
        if ($name === null || $name === '') {
            self::note($out, $where . ': "set" (the name of the module set) is missing; ignored.');
            return;
        }
        $where = '"' . $name . '"';
        if (!isset($set['version']) || !is_int($set['version']) || $set['version'] !== self::VERSION) {
            self::note($out, $where . ': "version" must be the integer ' . self::VERSION . ' (the contract version this server understands); the set was ignored.');
            return;
        }
        $modules = isset($set['modules']) && is_array($set['modules']) ? $set['modules'] : [];
        if (count($modules) > self::MAX_MODULES) {
            self::note($out, sprintf('%s: more than %d modules; the rest was ignored.', $where, self::MAX_MODULES));
            $modules = array_slice($modules, 0, self::MAX_MODULES, true);
        }
        $accepted = [];
        foreach ($modules as $module => $entry) {
            $module = (string) $module;
            if (preg_match(self::NAME, $module) !== 1) {
                self::note($out, $where . ': a module key is not a block name like "acme/gallery"; ignored.');
                continue;
            }
            if (strpos($module, 'divi/') === 0) {
                self::note($out, $where . ': ' . $module . ' is a module of Divi itself and cannot be described by a plugin; ignored.');
                continue;
            }
            if (isset($out['modules'][$module])) {
                if (!$quiet) {
                    self::note($out, $where . ': ' . $module . ' was already described by "' . $out['modules'][$module]['set'] . '"; the first description is kept.');
                }
                continue;
            }
            $registered = false;
            try {
                $registered = (bool) call_user_func($isModule, $module);
            } catch (\Throwable $e) {
                $registered = false;
            }
            if (!$registered) {
                if (!$quiet) {
                    self::note($out, $where . ': ' . $module . ' is not a Divi module registered on this site; ignored.');
                }
                continue;
            }
            $problem = null;
            $clean = self::entry($module, $entry, $isModule, $problem);
            if ($clean === null) {
                self::note($out, $where . ': ' . $module . ' ignored: ' . $problem);
                continue;
            }
            if ($problem !== null) {
                self::note($out, $where . ': ' . $module . ': ' . $problem);
            }
            $size = strlen((string) json_encode($clean, JSON_INVALID_UTF8_SUBSTITUTE));
            if ($used + $size > self::BUDGET) {
                self::note($out, sprintf('%s: %s and what follows were left out: all descriptions together may take %d bytes.', $where, $module, self::BUDGET));
                break;
            }
            $used += $size;
            $out['modules'][$module] = ['set' => $name, 'source' => $source] + $clean;
            $accepted[] = $module;
        }

        $native = isset($set['native_attributes']) && is_array($set['native_attributes']) ? $set['native_attributes'] : [];
        $nativeAccepted = 0;
        $count = 0;
        foreach ($native as $key => $note) {
            if (++$count > self::MAX_NATIVE) {
                self::note($out, sprintf('%s: more than %d native attributes; the rest was ignored.', $where, self::MAX_NATIVE));
                break;
            }
            $key = (string) $key;
            $text = self::text($note, self::MAX_NOTE);
            if (preg_match(self::NATIVE_KEY, $key) !== 1 || $text === null) {
                self::note($out, $where . ': a native attribute is not {attribute key: note}; ignored.');
                continue;
            }
            // The built-in knowledge about attributes on native blocks only applies where its modules exist.
            if (isset($out['native_attributes'][$key]) || ($quiet && count($accepted) === 0)) {
                continue;
            }
            $size = strlen($key) + strlen($text);
            if ($used + $size > self::BUDGET) {
                break;
            }
            $used += $size;
            $out['native_attributes'][$key] = ['note' => $text, 'set' => $name, 'source' => $source];
            $nativeAccepted++;
        }

        if (count($accepted) > 0 || $nativeAccepted > 0) {
            $summary = self::text($set['summary'] ?? '', self::MAX_SUMMARY);
            $out['sets'][] = ['set' => $name, 'summary' => $summary === null ? '' : $summary, 'source' => $source, 'modules' => $accepted];
        }
    }

    /**
     * @param mixed $entry
     * @param string|null $problem why the entry was refused (null result), or what was left out of it
     * @return array<string, mixed>|null
     */
    private static function entry(string $module, $entry, callable $isModule, ?string &$problem): ?array
    {
        $problem = null;
        if (!is_array($entry)) {
            $problem = 'the description is not an array.';
            return null;
        }
        $purpose = self::text($entry['purpose'] ?? null, self::MAX_PURPOSE);
        if ($purpose === null || $purpose === '') {
            $problem = '"purpose" (one line of text) is required.';
            return null;
        }
        $left = [];
        $clean = ['purpose' => $purpose];
        foreach (['use_when', 'avoid_when'] as $key) {
            if (!array_key_exists($key, $entry) || $entry[$key] === null || $entry[$key] === '') {
                continue;
            }
            $text = self::text($entry[$key], self::MAX_WHEN);
            if ($text === null) {
                $left[] = $key . ' (not text)';
            } elseif ($text !== '') {
                $clean[$key] = $text;
            }
        }
        foreach (['child', 'replaced_by'] as $key) {
            if (!array_key_exists($key, $entry) || $entry[$key] === null || $entry[$key] === '') {
                continue;
            }
            $name = $entry[$key];
            $known = false;
            if (is_string($name) && preg_match(self::NAME, $name) === 1) {
                try {
                    $known = strpos($name, 'divi/') === 0 || (bool) call_user_func($isModule, $name);
                } catch (\Throwable $e) {
                    $known = false;
                }
            }
            if ($known) {
                $clean[$key] = $name;
            } else {
                $left[] = $key . ' (not a module registered on this site)';
            }
        }
        if (isset($entry['fields'])) {
            if (!is_array($entry['fields'])) {
                $left[] = 'fields (not {attribute path: note})';
            } else {
                $fields = [];
                $bad = 0;
                foreach ($entry['fields'] as $path => $note) {
                    if (count($fields) >= self::MAX_FIELDS) {
                        $left[] = 'fields after the first ' . self::MAX_FIELDS;
                        break;
                    }
                    $path = (string) $path;
                    $text = self::text($note, self::MAX_NOTE);
                    if ($text === null || $text === '' || strlen($path) > self::MAX_FIELD_KEY || preg_match(self::FIELD_KEY, $path) !== 1) {
                        $bad++;
                        continue;
                    }
                    $fields[$path] = $text;
                }
                if ($bad > 0) {
                    $left[] = $bad . ' field note' . ($bad === 1 ? '' : 's') . ' (not {attribute path: note})';
                }
                if (count($fields) > 0) {
                    $clean['fields'] = $fields;
                }
            }
        }
        if (isset($entry['example'])) {
            $why = null;
            $example = self::example($module, $entry['example'], $why);
            if ($example === null) {
                $left[] = 'example (' . $why . ')';
            } else {
                $clean['example'] = $example;
            }
        }
        if (isset($entry['images'])) {
            $images = [];
            $bad = !is_array($entry['images']);
            foreach ($bad ? [] : $entry['images'] as $pair) {
                if (count($images) >= self::MAX_IMAGES) {
                    $left[] = 'images after the first ' . self::MAX_IMAGES;
                    break;
                }
                if (!is_array($pair) || !self::isPath($pair['src'] ?? null) || !self::isPath($pair['alt'] ?? null)) {
                    $bad = true;
                    continue;
                }
                $images[] = ['src' => $pair['src'], 'alt' => $pair['alt']];
            }
            if ($bad) {
                $left[] = 'images (not a list of {src: attribute path, alt: attribute path})';
            }
            if (count($images) > 0) {
                $clean['images'] = $images;
            }
        }
        if (isset($entry['recipient_fields'])) {
            $paths = [];
            $bad = !is_array($entry['recipient_fields']);
            foreach ($bad ? [] : $entry['recipient_fields'] as $path) {
                if (count($paths) >= self::MAX_RECIPIENT_FIELDS) {
                    $left[] = 'recipient_fields after the first ' . self::MAX_RECIPIENT_FIELDS;
                    break;
                }
                if (!self::isPath($path)) {
                    $bad = true;
                    continue;
                }
                $paths[] = $path;
            }
            if ($bad) {
                $left[] = 'recipient_fields (not a list of attribute paths)';
            }
            if (count($paths) > 0) {
                $clean['recipient_fields'] = array_values(array_unique($paths));
            }
        }
        $clean['legacy'] = isset($entry['legacy']) && $entry['legacy'] === true;
        if (isset($entry['legacy']) && !is_bool($entry['legacy'])) {
            $left[] = 'legacy (not true or false)';
        }
        if (count($left) > 0) {
            $problem = 'left out: ' . implode(', ', $left) . '.';
        }
        return $clean;
    }

    /** @param mixed $path */
    private static function isPath($path): bool
    {
        return is_string($path) && strlen($path) <= self::MAX_FIELD_KEY && preg_match(self::FIELD_KEY, $path) === 1;
    }

    /**
     * One layout node {module, attrs?, children?} as plain data.
     *
     * @param mixed $example
     * @return array<string, mixed>|null
     */
    private static function example(string $module, $example, ?string &$why): ?array
    {
        $json = json_encode($example, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            $why = 'cannot be written as JSON';
            return null;
        }
        if (strlen($json) > self::MAX_EXAMPLE_JSON) {
            $why = 'larger than ' . self::MAX_EXAMPLE_JSON . ' bytes of JSON';
            return null;
        }
        if (preg_match(self::UNSAFE, $json) === 1 || preg_match(self::UNSAFE, stripslashes($json)) === 1) {
            $why = 'contains script, an inline event handler or an embedded frame';
            return null;
        }
        $plain = json_decode($json, true, self::MAX_EXAMPLE_DEPTH + 20);
        if (!is_array($plain) || !self::isNode($plain, 0)) {
            $why = 'not a layout node {module, attrs, children}';
            return null;
        }
        if ($plain['module'] !== $module) {
            $why = 'its "module" is not ' . $module;
            return null;
        }
        return $plain;
    }

    /** @param mixed $node */
    private static function isNode($node, int $depth): bool
    {
        if ($depth > self::MAX_EXAMPLE_DEPTH || !is_array($node) || !isset($node['module']) || !is_string($node['module']) || preg_match(self::NAME, $node['module']) !== 1) {
            return false;
        }
        if (count(array_diff(array_keys($node), ['module', 'attrs', 'children'])) > 0) {
            return false;
        }
        if (isset($node['attrs']) && (!is_array($node['attrs']) || ($node['attrs'] !== [] && array_keys($node['attrs']) === range(0, count($node['attrs']) - 1)))) {
            return false;
        }
        if (isset($node['children'])) {
            if (!is_array($node['children']) || ($node['children'] !== [] && array_keys($node['children']) !== range(0, count($node['children']) - 1))) {
                return false;
            }
            foreach ($node['children'] as $child) {
                if (!self::isNode($child, $depth + 1)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Text from another plugin as plain data: no tags, no control characters, one line, cut to $max characters.
     *
     * @param mixed $value
     * @return string|null null when the value is not text
     */
    public static function text($value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        if (preg_match('//u', $value) !== 1) {
            return null;
        }
        $value = strip_tags($value);
        $value = (string) preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (function_exists('mb_substr')) {
            return mb_strlen($value, 'UTF-8') > $max ? mb_substr($value, 0, $max, 'UTF-8') : $value;
        }
        if (preg_match('/^.{0,' . $max . '}/us', $value, $m) === 1) {
            return $m[0];
        }
        return substr($value, 0, $max);
    }

    /** @param array{notes: string[]} $out */
    private static function note(array &$out, string $text): void
    {
        if (count($out['notes']) < self::MAX_NOTES) {
            $out['notes'][] = $text;
        } elseif (count($out['notes']) === self::MAX_NOTES) {
            $out['notes'][] = 'More problems were found; only the first ' . self::MAX_NOTES . ' are listed.';
        }
    }
}
