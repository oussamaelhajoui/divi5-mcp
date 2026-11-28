<?php
namespace Divi5Mcp\Layout;

/**
 * Divi 5's responsive breakpoints: the seven it knows, their default widths, which are on by default, and what a
 * site stored. Read from Divi 5.18.2 (server/Framework/Breakpoint/Breakpoint.php): the option
 * "et_divi_builder_breakpoints" holds {items: {<name>: {enable, maxWidth|minWidth: {value: "767px"}}}}; an empty
 * option means the defaults. Pure: the stored option comes in as an array.
 */
final class Breakpoints
{
    public const OPTION = 'et_divi_builder_breakpoints';
    public const BASE = 'desktop';
    /**
     * Attribute states that sit directly under a breakpoint key. value, hover and sticky are Divi's long-standing
     * states; focus is read in FormFieldStyle.php, checked and active are named with it in the 5.3.0 changelog.
     */
    public const STATES = ['value', 'hover', 'sticky', 'focus', 'checked', 'active'];

    /**
     * name => [order, edge ("max", "min" or "" for the base), default width in px, on by default].
     * Smallest screen first, as Divi orders them.
     */
    public const DEFAULTS = [
        'phone' => [10, 'max', 767, true],
        'phoneWide' => [20, 'max', 860, false],
        'tablet' => [30, 'max', 980, true],
        'tabletWide' => [40, 'max', 1024, false],
        'desktop' => [50, '', 0, true],
        'widescreen' => [60, 'min', 1280, false],
        'ultraWide' => [70, 'min', 1440, false],
    ];

    /** @return string[] every breakpoint name Divi knows, smallest screen first */
    public static function names(): array
    {
        return array_keys(self::DEFAULTS);
    }

    public static function isKnown(string $name): bool
    {
        return isset(self::DEFAULTS[$name]);
    }

    /**
     * The breakpoints of a site, smallest screen first.
     *
     * @param mixed $stored the value of the option (anything but an array with "items" counts as "not stored")
     * @return array<int, array{name: string, enabled: bool, base: bool, edge: string, width: ?int, default_width: ?int, custom_width: bool}>
     */
    public static function resolve($stored): array
    {
        $items = is_array($stored) && isset($stored['items']) && is_array($stored['items']) ? $stored['items'] : [];
        $out = [];
        foreach (self::DEFAULTS as $name => $default) {
            [, $edge, $width, $on] = $default;
            $base = $name === self::BASE;
            $item = isset($items[$name]) && is_array($items[$name]) ? $items[$name] : [];
            $enabled = $base || (array_key_exists('enable', $item) ? (bool) $item['enable'] : $on);
            $own = $base ? null : self::px($item[$edge . 'Width']['value'] ?? null);
            $out[] = [
                'name' => $name,
                'enabled' => $enabled,
                'base' => $base,
                'edge' => $edge,
                'width' => $base ? null : ($own === null ? $width : $own),
                'default_width' => $base ? null : $width,
                'custom_width' => $own !== null && $own !== $width,
            ];
        }
        return $out;
    }

    /**
     * @param mixed $stored
     * @return string[] names of the enabled breakpoints, smallest screen first
     */
    public static function enabledNames($stored): array
    {
        $names = [];
        foreach (self::resolve($stored) as $item) {
            if ($item['enabled']) {
                $names[] = $item['name'];
            }
        }
        return $names;
    }

    /**
     * The viewport range each enabled breakpoint covers, as Divi builds its media queries
     * (Breakpoint::get_style_breakpoint_settings): "0-767px", "768-980px", "981px and up".
     *
     * @param array<int, array<string, mixed>> $items the result of resolve()
     * @return array<string, string> name => range
     */
    public static function ranges(array $items): array
    {
        $enabled = array_values(array_filter($items, static function (array $item): bool {
            return !empty($item['enabled']);
        }));
        $out = [];
        foreach ($enabled as $i => $item) {
            $previous = $i > 0 ? $enabled[$i - 1] : null;
            $next = isset($enabled[$i + 1]) ? $enabled[$i + 1] : null;
            if ($item['edge'] === 'max') {
                $from = $previous !== null ? (int) $previous['width'] + 1 : 0;
                $to = (int) $item['width'];
            } elseif ($item['edge'] === 'min') {
                $from = (int) $item['width'];
                $to = $next !== null ? (int) $next['width'] - 1 : null;
            } else {
                $from = $previous !== null ? (int) $previous['width'] + 1 : 0;
                $to = $next !== null ? (int) $next['width'] - 1 : null;
            }
            $out[(string) $item['name']] = $to === null ? $from . 'px and up' : $from . '-' . $to . 'px';
        }
        return $out;
    }

    /**
     * The breakpoint names an attribute tree gives values for: a key that is a breakpoint name and holds an object
     * with a state key (value, hover, sticky). A text field that happens to be called "phone" is not one.
     *
     * @param mixed $attrs stdClass, array or anything else (ignored)
     * @return string[] in Divi's order, smallest screen first
     */
    public static function usedIn($attrs): array
    {
        $found = [];
        self::collect($attrs, $found);
        return array_values(array_filter(self::names(), static function (string $name) use ($found): bool {
            return isset($found[$name]);
        }));
    }

    /**
     * One line for humans and for the guide: "phone (up to 767px), tablet (up to 980px), desktop".
     *
     * @param array<int, array<string, mixed>> $items the result of resolve()
     */
    public static function describe(array $items, bool $enabledOnly = true): string
    {
        $parts = [];
        foreach ($items as $item) {
            if ($enabledOnly && empty($item['enabled'])) {
                continue;
            }
            $parts[] = $item['name'] . self::edgeText($item);
        }
        return implode(', ', $parts);
    }

    /** @param array<string, mixed> $item */
    private static function edgeText(array $item): string
    {
        if ($item['edge'] === 'max') {
            return ' (up to ' . $item['width'] . 'px)';
        }
        return $item['edge'] === 'min' ? ' (from ' . $item['width'] . 'px)' : '';
    }

    /**
     * @param mixed $value
     * @param array<string, bool> $found
     */
    private static function collect($value, array &$found): void
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $key => $child) {
            if ($child instanceof \stdClass) {
                $child = get_object_vars($child);
            }
            if (!is_array($child)) {
                continue;
            }
            if (isset(self::DEFAULTS[(string) $key]) && count(array_intersect(self::STATES, array_map('strval', array_keys($child)))) > 0) {
                $found[(string) $key] = true;
            }
            self::collect($child, $found);
        }
    }

    /** @param mixed $value "767px" or 767 */
    private static function px($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\s*(\d{2,5})\s*(?:px)?\s*$/', $value, $m) === 1) {
            return (int) $m[1];
        }
        return null;
    }
}
