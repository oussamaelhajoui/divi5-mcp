<?php
namespace Divi5Mcp\Layout;

/**
 * Checks a layout tree against Divi's structure rules and the module catalog.
 * Messages start with the node path and are written for an AI client that has
 * to correct its input: what is wrong and what would be valid.
 */
final class Validator
{
    private const SECTION = 'divi/section';
    private const ROW = 'divi/row';
    private const COLUMN = 'divi/column';
    private const ROW_INNER = 'divi/row-inner';
    private const COLUMN_INNER = 'divi/column-inner';
    private const FULLWIDTH = 'divi/fullwidth-';
    /** Stand-in written into design examples where an imported image url belongs; it must not be saved. */
    public const PLACEHOLDER_URL = 'REPLACE_WITH_IMPORTED_MEDIA_URL';
    /** example.com as the host of a value that is a URL, or of an href/src/url() inside HTML or CSS. Plain text that mentions example.com is fine. */
    private const EXAMPLE_URL = '~^\s*(?:https?:)?//(?:[a-z0-9-]+\.)*example\.com(?![a-z0-9.-])~i';
    private const EXAMPLE_ATTRIBUTE = '~(?:\b(?:href|src|srcset|poster|data-src)\s*=\s*|url\(\s*)["\']?\s*(?:https?:)?//(?:[a-z0-9-]+\.)*example\.com(?![a-z0-9.-])~i';
    /** Text (a whole value, or the text after a tag) that starts with the "REPLACE:" instruction of a design example. */
    private const REPLACE_TEXT = '~(?:^|>)\s*REPLACE:~';
    private const ALWAYS_KNOWN = ['builderVersion', 'locked'];
    private const AGAIN = ' (already present before this edit)';
    const CLASS_NAME_HINT = 'a top-level "className" attribute has no effect on a Divi 5 module. Put the CSS class in module.decoration.attributes (look up its shape with get_attribute_reference, group module.decoration.attributes) and remove className.';

    /** @var ColorResolver|null used when validate() gets none (set once per request by the design tools) */
    private static $defaultColors = null;
    /** @var ColorResolver|null the resolver of the running validation */
    private static $colors = null;

    /** @var callable|null fn(string $module): ?string, an extra warning for a module (see useModuleNotes) */
    private static $moduleNotes = null;

    /** @var callable|string[]|null the breakpoints enabled on this site (or a callable returning them); null = not checked */
    private static $enabledBreakpoints = null;

    /**
     * Tells the validator which breakpoints are enabled on this site, so a value at another breakpoint gets a warning.
     * Every breakpoint Divi knows is accepted; without this call nothing is warned about.
     *
     * @param callable|string[]|null $enabled names, or a callable returning them (called once, on first use)
     */
    public static function useBreakpoints($enabled): void
    {
        self::$enabledBreakpoints = $enabled;
    }

    /** @return string[]|null */
    private static function enabledBreakpoints(): ?array
    {
        if (is_callable(self::$enabledBreakpoints)) {
            try {
                $names = call_user_func(self::$enabledBreakpoints);
            } catch (\Throwable $e) {
                $names = null;
            }
            self::$enabledBreakpoints = is_array($names) ? array_values(array_map('strval', $names)) : null;
        }
        return is_array(self::$enabledBreakpoints) ? self::$enabledBreakpoints : null;
    }

    /** Sets the resolver for colour variable references that validate() uses when it is not given one. */
    public static function useColorResolver(?ColorResolver $resolver): void
    {
        self::$defaultColors = $resolver;
    }

    /**
     * @param Node[] $roots
     * @param Node[]|null $before roots before the edit; errors that already existed there are only warned about
     * @param ColorResolver|null $colors resolves colour variable references for the contrast warnings; default: the one
     *        set with useColorResolver(); without any, a referenced background counts as "unknown" (no warning)
     */
    public static function validate(array $roots, Catalog $catalog, ?array $before = null, ?ColorResolver $colors = null): ValidationResult
    {
        $previous = self::$colors;
        self::$colors = $colors ?? self::$defaultColors;
        try {
            return self::run($roots, $catalog, $before);
        } finally {
            self::$colors = $previous;
        }
    }

    /**
     * @param Node[] $roots
     * @param Node[]|null $before
     */
    private static function run(array $roots, Catalog $catalog, ?array $before): ValidationResult
    {
        $found = self::collect($roots, $catalog);

        // Pre-existing errors excuse new ones as a multiset: N old occurrences excuse at most N new ones.
        // Pass 1 pairs identical (path, body); pass 2 pairs the rest by body alone (the node may have moved).
        $old = $before === null ? [] : self::collect($before, $catalog)['errors'];
        $excused = [];
        foreach ($found['errors'] as $n => $issue) {
            foreach ($old as $o => $oldIssue) {
                if ($oldIssue === $issue) {
                    $excused[$n] = true;
                    unset($old[$o]);
                    break;
                }
            }
        }
        foreach ($found['errors'] as $n => $issue) {
            if (isset($excused[$n])) {
                continue;
            }
            foreach ($old as $o => $oldIssue) {
                if ($oldIssue[1] === $issue[1]) {
                    $excused[$n] = true;
                    unset($old[$o]);
                    break;
                }
            }
        }

        $result = new ValidationResult();
        foreach ($found['errors'] as $n => $issue) {
            $message = self::message($issue);
            if (isset($excused[$n])) {
                $result->warnings[] = $message . self::AGAIN;
            } else {
                $result->errors[] = $message;
            }
        }
        foreach ($found['warnings'] as $issue) {
            $result->warnings[] = self::message($issue);
        }
        return $result;
    }

    /**
     * @param Node[] $roots
     * @return array{errors: array<int, array{0:string,1:string}>, warnings: array<int, array{0:string,1:string}>}
     *         issues as [path, text without path]
     */
    private static function collect(array $roots, Catalog $catalog): array
    {
        $out = ['errors' => [], 'warnings' => []];
        if ($catalog->isEmpty()) {
            $out['warnings'][] = ['layout', 'The module catalog is empty, so module names and attribute keys were not checked; only the structure was.'];
        }
        self::walk(self::blocks($roots), null, '', $catalog, $out);
        return $out;
    }

    /**
     * @param Node[] $nodes block nodes
     * @param array{errors: array, warnings: array} $out
     */
    private static function walk(array $nodes, ?Node $parent, string $prefix, Catalog $catalog, array &$out, ?array $bg = null): void
    {
        $parentName = $parent === null ? null : (string) $parent->name;
        foreach ($nodes as $i => $node) {
            $path = $prefix . $i;
            $name = (string) $node->name;
            $label = '(' . $name . '): ';

            // A component instance stands for the module it references; Divi owns its snapshot, only the slot
            // content is the page's own and is checked like any other module.
            if ($name === Components::REF) {
                $problem = Components::referenceError($node);
                $stands = Components::referencedModule($node);
                if ($problem === null && $stands !== null) {
                    $problem = self::structureError($stands, $parentName, $catalog, $parent);
                }
                if ($problem !== null) {
                    $out['errors'][] = [$path, $label . $problem];
                }
                foreach (Components::filledSlots($node, $path) as $slot) {
                    self::walk(self::blocks($slot['node']->children), $slot['node'], $slot['path'] . '.', $catalog, $out, $bg);
                }
                continue;
            }

            $structure = self::structureError($name, $parentName, $catalog, $parent);
            if ($structure !== null) {
                $out['errors'][] = [$path, $label . $structure];
            }
            if ($parentName === self::SECTION && $name === self::ROW && self::isFullwidthSection($parent)) {
                $out['warnings'][] = [$path, $label . 'a fullwidth section (module.advanced.type.desktop.value "fullwidth") is meant for divi/fullwidth-* modules only, not divi/row; the row may not render as intended. Remove the type from the section to use rows, or use a regular divi/section for this band.'];
            }
            $itemError = self::itemError($name, $parentName, $catalog);
            if ($itemError !== null) {
                $out['errors'][] = [$path, $label . $itemError];
            }
            self::checkCatalog($node, $path, $label, $catalog, $out);
            if ($node->attrs instanceof \stdClass && property_exists($node->attrs, 'className')) {
                $out['warnings'][] = [$path, $label . self::CLASS_NAME_HINT];
            }
            $enabled = self::enabledBreakpoints();
            if ($enabled !== null && $node->attrs !== null) {
                $off = array_values(array_diff(Breakpoints::usedIn($node->attrs), $enabled));
                if (count($off) > 0) {
                    $out['warnings'][] = [$path, $label . 'has values for the breakpoint' . (count($off) === 1 ? ' ' : 's ') . implode(', ', $off)
                        . ', which ' . (count($off) === 1 ? 'is' : 'are') . ' not enabled on this site, so Divi prints no styles for ' . (count($off) === 1 ? 'it' : 'them')
                        . '. Enabled here: ' . implode(', ', $enabled) . ' (see breakpoints in site_info). Use an enabled breakpoint, or ask the site owner to switch the breakpoint on in the Visual Builder.'];
                }
            }
            $leftover = self::placeholderIn($node->attrs, '');
            if ($leftover !== null) {
                $out['errors'][] = [$path, $label . $leftover];
            }

            // The nearest background that is set (own or inherited) decides which text scheme is readable.
            $here = self::ownBackground($node);
            if ($here === null) {
                $here = $bg === null ? ['type' => 'none'] : $bg;
            }
            $scheme = self::textScheme($node);
            if ($scheme !== null) {
                $warning = self::schemeWarning($scheme, $here);
                if ($warning !== null) {
                    $out['warnings'][] = [$path, $label . $warning];
                }
            }

            $children = self::blocks($node->children);
            if (count($children) === 0 && $name === self::SECTION) {
                $out['warnings'][] = [$path, $label . 'the section has no rows; add a divi/row (containing a divi/column) or delete the section.'];
            } elseif (count($children) === 0 && $name === self::ROW) {
                $out['warnings'][] = [$path, $label . 'the row has no columns; add a divi/column or delete the row.'];
            } elseif (count($children) === 0 && $name === self::ROW_INNER) {
                $out['warnings'][] = [$path, $label . 'the row has no columns; add a divi/column-inner or delete the row.'];
            }

            self::walk($children, $node, $path . '.', $catalog, $out, $here);
        }
    }

    /**
     * The section type lives at module.advanced.type.desktop.value; "fullwidth" is Divi's legacy fullwidth section for
     * divi/fullwidth-* modules (SectionModule::module_classnames). A regular section is already viewport-wide.
     */
    private static function isFullwidthSection(?Node $section): bool
    {
        if ($section === null || $section->attrs === null) {
            return false;
        }
        return self::dig($section->attrs, ['module', 'advanced', 'type', 'desktop', 'value']) === 'fullwidth';
    }

    /**
     * The first attribute value that is still the image placeholder or an example.com address, as an error text.
     *
     * @param mixed $value
     */
    private static function placeholderIn($value, string $where): ?string
    {
        if (is_string($value)) {
            if (strpos($value, self::PLACEHOLDER_URL) !== false) {
                return 'the attribute ' . $where . ' still contains the placeholder ' . self::PLACEHOLDER_URL . '. Import a real image with import_media and use its url (and attachment id) instead.';
            }
            if (preg_match(self::REPLACE_TEXT, $value) === 1) {
                return 'the attribute ' . $where . ' still contains a text that starts with "REPLACE:". That is an instruction from a design example, not copy. Write the real text instead.';
            }
            if (preg_match(self::EXAMPLE_URL, $value) === 1 || preg_match(self::EXAMPLE_ATTRIBUTE, $value) === 1) {
                return 'the attribute ' . $where . ' still points to example.com, which is a placeholder address. Import a real image with import_media and use its url instead, or remove the attribute.';
            }
            return null;
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $found = self::placeholderIn($child, $where === '' ? (string) $key : $where . '.' . $key);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /** @return string|null "dark" or "light" when the node sets module.advanced.text.text.desktop.value.color */
    private static function textScheme(Node $node): ?string
    {
        $value = self::dig($node->attrs, ['module', 'advanced', 'text', 'text', 'desktop', 'value', 'color']);
        return $value === 'dark' || $value === 'light' ? $value : null;
    }

    /**
     * The background this node itself sets, from module.decoration.background.desktop.value:
     * a plain colour (type plain, with hex and luminance), something we cannot judge
     * (an image, a gradient or an unparsable colour: type unknown), or null when it sets none.
     *
     * @return array{type: string, hex?: string, lum?: float}|null
     */
    private static function ownBackground(Node $node): ?array
    {
        $bg = self::dig($node->attrs, ['module', 'decoration', 'background', 'desktop', 'value']);
        if (!is_object($bg) && !is_array($bg)) {
            return null;
        }
        $image = self::dig($bg, ['image', 'url']);
        $gradient = self::dig($bg, ['gradient', 'enabled']);
        $color = self::dig($bg, ['color']);
        if (is_string($color) && self::$colors !== null && strpos($color, 'gcid-') !== false) {
            try {
                $resolved = self::$colors->resolve($color);
            } catch (\Throwable $e) {
                $resolved = null;
            }
            if ($resolved !== null) {
                $color = $resolved;
            }
        }
        $lum = is_string($color) && trim($color) !== '' ? self::luminance($color) : null;
        if ((is_string($image) && $image !== '') || $gradient === 'on') {
            // A photo without any base colour: its brightness is unknown whatever the scheme says.
            if (is_string($image) && $image !== '' && (!is_string($color) || trim($color) === '')) {
                return ['type' => 'photo'];
            }
            // A photo or gradient: only a clearly dark base colour lets us judge ("light" text on it is a mistake).
            return $lum !== null && $lum < 0.3 ? ['type' => 'image', 'hex' => trim((string) $color), 'lum' => $lum] : ['type' => 'unknown'];
        }
        if (!is_string($color) || trim($color) === '') {
            return null;
        }
        return $lum === null ? ['type' => 'unknown'] : ['type' => 'plain', 'hex' => trim($color), 'lum' => $lum];
    }

    /** @param array{type: string, hex?: string, lum?: float} $bg */
    private static function schemeWarning(string $scheme, array $bg): ?string
    {
        if ($bg['type'] === 'unknown') {
            return null;
        }
        if ($bg['type'] === 'photo') {
            return 'the text sits on a photo background without a base colour (background brightness unknown): make sure an overlay guarantees contrast, and set a base colour on the section (a dark one for light text) so the colour scheme can be checked.';
        }
        if ($bg['type'] === 'image') {
            return $scheme === 'light'
                ? 'text colour scheme "light" means DARK text, but the background is a photo or gradient over a dark base colour (' . $bg['hex'] . ') - the text will be hard to read. Use "dark" (light text) on photos with a dark overlay.'
                : null;
        }
        $lum = $bg['type'] === 'plain' ? (float) $bg['lum'] : 1.0;
        $what = $bg['type'] === 'plain' ? $bg['hex'] : 'white, the page default';
        if ($scheme === 'dark' && $lum > 0.6) {
            return 'text colour scheme "dark" means LIGHT text, but the surrounding background (' . $what . ') is light - the text will be invisible. Use "light" (dark text) on light backgrounds, or leave the setting out.';
        }
        if ($scheme === 'light' && $lum < 0.3) {
            return 'text colour scheme "light" means DARK text, but the surrounding background (' . $what . ') is dark - the text will be invisible. Use "dark" (light text) on dark backgrounds.';
        }
        return null;
    }

    /** WCAG relative luminance (0 = black, 1 = white) of a #rgb, #rrggbb or opaque rgb()/rgba() colour; null otherwise. */
    private static function luminance(string $color): ?float
    {
        $color = strtolower(trim($color));
        if (preg_match('/^#([0-9a-f]{3})$/', $color, $m) === 1) {
            $c = [hexdec($m[1][0] . $m[1][0]), hexdec($m[1][1] . $m[1][1]), hexdec($m[1][2] . $m[1][2])];
        } elseif (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/', $color, $m) === 1) {
            $c = [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])];
        } elseif (preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*([0-9.]+)\s*)?\)$/', $color, $m) === 1) {
            if (isset($m[4]) && (float) $m[4] < 1 || (int) $m[1] > 255 || (int) $m[2] > 255 || (int) $m[3] > 255) {
                return null;
            }
            $c = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }
        $lin = array_map(static function ($v): float {
            $v = $v / 255;
            return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
        }, $c);
        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    }

    /**
     * @param mixed $root stdClass, array or null
     * @param string[] $keys
     * @return mixed null when the path does not exist
     */
    private static function dig($root, array $keys)
    {
        $cur = $root;
        foreach ($keys as $key) {
            if (is_object($cur) && property_exists($cur, $key)) {
                $cur = $cur->{$key};
            } elseif (is_array($cur) && array_key_exists($key, $cur)) {
                $cur = $cur[$key];
            } else {
                return null;
            }
        }
        return $cur;
    }

    private static function structureError(string $name, ?string $parent, Catalog $catalog, ?Node $parentNode = null): ?string
    {
        // Observed pairs are deliberately not consulted: one bad existing page must not make a bad pair valid.
        if ($parent === null) {
            return $name === self::SECTION ? null
                : 'a top-level node must be divi/section, found ' . $name . '; wrap it in divi/section > divi/row > divi/column.';
        }
        $isColumn = $parent === self::COLUMN || $parent === self::COLUMN_INNER;
        if ($parent === self::SECTION && strpos($name, self::FULLWIDTH) === 0 && !self::isFullwidthSection($parentNode)) {
            return 'fullwidth modules only work inside a fullwidth section (module.advanced.type.desktop.value "fullwidth" on the section), the legacy section type for divi/fullwidth-* modules. A regular section is already full width: build the band with a regular divi/section (put the background on the section) > divi/row > divi/column > divi/text / divi/button instead.';
        }
        if ($parent === self::SECTION && $name !== self::ROW && strpos($name, self::FULLWIDTH) !== 0) {
            return $name . ' cannot be a direct child of divi/section; a divi/section may only contain divi/row or a divi/fullwidth-* module. Wrap it in divi/row > divi/column.';
        }
        if ($parent === self::ROW && $name !== self::COLUMN) {
            return $name . ' cannot be a direct child of divi/row; a divi/row may only contain divi/column. Put it inside a divi/column.';
        }
        if ($parent === self::ROW_INNER && $name !== self::COLUMN_INNER) {
            return $name . ' cannot be a direct child of divi/row-inner; a divi/row-inner may only contain divi/column-inner. Put it inside a divi/column-inner.';
        }
        if ($isColumn && ($name === self::SECTION || $name === self::COLUMN || $name === self::COLUMN_INNER)) {
            return $name . ' cannot be placed inside ' . $parent . '; it may contain modules, divi/row and divi/row-inner, but not divi/section, divi/column or divi/column-inner.';
        }
        if ($name === self::SECTION) {
            return 'divi/section is only allowed at the top level, not inside ' . $parent . '.';
        }
        if ($name === self::ROW && $parent !== self::SECTION && !$isColumn) {
            return 'divi/row is only allowed inside divi/section, divi/column or divi/column-inner, not inside ' . $parent . '.';
        }
        if ($name === self::ROW_INNER && !$isColumn) {
            return 'divi/row-inner is only allowed inside divi/column or divi/column-inner, not inside ' . $parent . '.';
        }
        if ($name === self::COLUMN && $parent !== self::ROW) {
            return 'divi/column is only allowed inside divi/row, not inside ' . $parent . '.';
        }
        if ($name === self::COLUMN_INNER && $parent !== self::ROW_INNER) {
            return 'divi/column-inner is only allowed inside divi/row-inner, not inside ' . $parent . '.';
        }
        if (strpos($name, self::FULLWIDTH) === 0 && $parent !== self::SECTION) {
            return $name . ' is a full-width module and is only allowed directly inside divi/section, not inside ' . $parent . '.';
        }
        return null;
    }

    /**
     * Container and item modules (accordion > accordion-item, icon-list > icon-list-item, ...): the pairs come from the
     * module metadata (childrenName) through the catalog. An item outside its container, or a container holding
     * anything but its items, does not render as intended.
     */
    private static function itemError(string $name, ?string $parent, Catalog $catalog): ?string
    {
        if ($parent === null || $catalog->isEmpty()) {
            return null;
        }
        $containers = $catalog->containersOf($name);
        if (count($containers) > 0 && !in_array($parent, $containers, true)) {
            $list = implode(' or ', $containers);
            return $name . ' is an item module: it only works directly inside ' . $list . ', not inside ' . $parent . '. Put it in a ' . $containers[0] . ' module (get_module_starter ' . $containers[0] . ' returns one with its items), and add the ' . $containers[0] . ' to the column.';
        }
        $items = $catalog->itemsOf($parent);
        if (count($items) > 0 && !in_array($name, $items, true)) {
            return $name . ' cannot be placed inside ' . $parent . '; a ' . $parent . ' may only contain ' . implode(' or ', $items) . '. Put ' . $name . ' next to the ' . $parent . ' in the column instead.';
        }
        return null;
    }

    /** @param array{errors: array, warnings: array} $out */
    private static function checkCatalog(Node $node, string $path, string $label, Catalog $catalog, array &$out): void
    {
        if ($catalog->isEmpty()) {
            return;
        }
        $name = (string) $node->name;
        if (!$catalog->knows($name)) {
            // A name in a namespace that has Divi modules on this site is a misspelt module, not a block of another kind.
            if (strpos($name, 'divi/') === 0 || self::inModuleNamespace($name, $catalog)) {
                $out['errors'][] = [$path, $label . 'unknown module "' . $name . '". Closest known modules: ' . implode(', ', self::closest($name, $catalog->names())) . '.'];
            }
            return;
        }
        $advice = self::moduleNote($name);
        if ($advice !== null) {
            $out['warnings'][] = [$path, $label . $advice];
        }
        $known = $catalog->attrKeys($name);
        if (count($known) === 0 || $node->attrs === null) {
            return;
        }
        // builderVersion and locked sit next to the elements on every Divi block; they are never unknown.
        // className gets its own warning (see walk).
        $unknown = array_values(array_diff(array_map('strval', array_keys(get_object_vars($node->attrs))), $known, self::ALWAYS_KNOWN, ['className']));
        if (count($unknown) > 0) {
            $out['warnings'][] = [$path, $label . 'unknown attribute key' . (count($unknown) === 1 ? '' : 's') . ' ' . implode(', ', $unknown)
                . ' (they may have no effect). Known keys for ' . $name . ': ' . implode(', ', $known) . '.'];
        }
    }

    /** True when another module of this (non-Divi) namespace is known on the site. */
    private static function inModuleNamespace(string $name, Catalog $catalog): bool
    {
        $namespace = ModuleNames::namespaceOf($name);
        if ($namespace === '' || $namespace === 'core') {
            return false;
        }
        foreach ($catalog->names() as $known) {
            if (strpos($known, $namespace . '/') === 0 && ModuleNames::isThirdParty($known)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lets the site add one warning per module name, for example that a module of another plugin is kept only for
     * stored layouts and must not be used for new content.
     *
     * @param callable|null $notes fn(string $module): ?string
     */
    public static function useModuleNotes(?callable $notes): void
    {
        self::$moduleNotes = $notes;
    }

    private static function moduleNote(string $name): ?string
    {
        if (self::$moduleNotes === null) {
            return null;
        }
        try {
            $note = call_user_func(self::$moduleNotes, $name);
        } catch (\Throwable $e) {
            return null;
        }
        return is_string($note) && $note !== '' ? $note : null;
    }

    /**
     * @param string[] $names
     * @return string[] at most three
     */
    private static function closest(string $name, array $names): array
    {
        $distance = [];
        foreach ($names as $candidate) {
            $distance[$candidate] = levenshtein(substr($name, 0, 255), substr($candidate, 0, 255));
        }
        uksort($distance, static function (string $a, string $b) use ($distance): int {
            return $distance[$a] <=> $distance[$b] ?: strcmp($a, $b);
        });
        return array_slice(array_map('strval', array_keys($distance)), 0, 3);
    }

    /**
     * @param Node[] $nodes
     * @return Node[]
     */
    private static function blocks(array $nodes): array
    {
        return array_values(array_filter($nodes, static function (Node $node): bool {
            return $node->isBlock();
        }));
    }

    /** @param array{0:string,1:string} $issue */
    private static function message(array $issue): string
    {
        return $issue[0] . ' ' . $issue[1];
    }
}
