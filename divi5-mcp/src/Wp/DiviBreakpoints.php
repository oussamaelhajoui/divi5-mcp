<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Breakpoints;

/** This site's Divi breakpoints, read from Divi's option. Read-only and guarded: a failure gives Divi's defaults. */
final class DiviBreakpoints
{
    /** @var array<int, array<string, mixed>>|null */
    private static $cache = null;

    /** @return array<int, array<string, mixed>> the result of Breakpoints::resolve() for this site */
    public static function items(): array
    {
        if (self::$cache === null) {
            try {
                $stored = get_option(Breakpoints::OPTION, []);
            } catch (\Throwable $e) {
                $stored = [];
            }
            self::$cache = Breakpoints::resolve($stored);
        }
        return self::$cache;
    }

    /** @return string[] */
    public static function enabledNames(): array
    {
        $names = [];
        foreach (self::items() as $item) {
            if ($item['enabled']) {
                $names[] = (string) $item['name'];
            }
        }
        return $names;
    }

    /** The additive "breakpoints" field of site_info and get_attribute_reference. */
    public static function report(): array
    {
        $items = self::items();
        $ranges = Breakpoints::ranges($items);
        $list = [];
        $disabled = [];
        foreach ($items as $item) {
            $row = ['name' => $item['name'], 'enabled' => $item['enabled']];
            if ($item['base']) {
                $row['base'] = true;
            } else {
                $row[$item['edge'] === 'max' ? 'max_width' : 'min_width'] = $item['width'] . 'px';
                if ($item['custom_width']) {
                    $row['default'] = $item['default_width'] . 'px';
                }
            }
            if (isset($ranges[$item['name']])) {
                $row['applies_to'] = $ranges[$item['name']];
            }
            if (!$item['enabled']) {
                $disabled[] = $item['name'];
            }
            $list[] = $row;
        }
        return [
            'enabled' => self::enabledNames(),
            'disabled' => $disabled,
            'items' => $list,
            'note' => 'Attribute values are keyed by these names (desktop is the base). Values at a disabled breakpoint are stored but Divi prints no CSS for them; a site owner switches breakpoints on in the Visual Builder, this server only reports them.',
        ];
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}
