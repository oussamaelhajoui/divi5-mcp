<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Design\DiviFeatures;
use Divi5Mcp\Design\DiviKnownBugs;
use Divi5Mcp\Layout\Breakpoints;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\DiviBreakpoints;
use Divi5Mcp\Wp\SiteCatalog;

/**
 * Divi knowledge for the authoring guide, fitted to this site: its breakpoints, the native features of its Divi
 * version and the known bugs of that version. Adds no tools; it tells the layout validator which breakpoints
 * are enabled.
 */
final class KnowledgeTools extends AbstractToolProvider
{
    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function register(ToolRegistry $registry): void
    {
        // Values at a breakpoint this site has not enabled get a warning (never an error).
        Validator::useBreakpoints([DiviBreakpoints::class, 'enabledNames']);
    }

    public static function guideSections(): array
    {
        $version = ContentTools::diviVersion();
        try {
            $modules = SiteCatalog::instance()->names();
        } catch (\Throwable $e) {
            $modules = [];
        }
        $sections = [
            ['id' => 'breakpoints', 'title' => 'Breakpoints', 'order' => 1460, 'text' => self::breakpointsText()],
            ['id' => 'divi_features', 'title' => 'Native Divi features', 'order' => 1470, 'text' => DiviFeatures::text($version, $modules)],
        ];
        $bugs = DiviKnownBugs::text($version, $modules);
        if ($bugs !== '') {
            $sections[] = ['id' => 'divi_bugs', 'title' => 'Known Divi bugs', 'order' => 1480, 'text' => $bugs];
        }
        return $sections;
    }

    private static function breakpointsText(): string
    {
        $items = DiviBreakpoints::items();
        $ranges = Breakpoints::ranges($items);
        $lines = '';
        foreach ($items as $item) {
            if ($item['enabled']) {
                $lines .= '- ' . $item['name'] . ': ' . $ranges[$item['name']] . ($item['base'] ? ' (the base: every value needs it)' : '') . "\n";
            }
        }
        $off = [];
        foreach ($items as $item) {
            if (!$item['enabled']) {
                $off[] = $item['name'];
            }
        }
        return 'Divi 5 has seven breakpoints (' . implode(', ', Breakpoints::names()) . "); a site enables some of them. Enabled on this site:\n"
            . $lines
            . (count($off) > 0 ? 'Not enabled here: ' . implode(', ', $off) . ". Values at these are saved but Divi prints no styles for them, and the server warns about them. Do not use them; a site owner switches a breakpoint on in the Visual Builder (this server cannot).\n" : '')
            . "- Attribute values are keyed by breakpoint name, then state: {\"desktop\": {\"value\": ...}, \"phone\": {\"value\": ...}}. desktop is the base; a breakpoint without a value inherits (a smaller one from the next larger one), so only write what differs.\n"
            . "- Always give phone values for paddings, font sizes and column widths; give tablet values where the desktop layout does not fit " . (isset($ranges['tablet']) ? $ranges['tablet'] : 'a tablet') . ".\n"
            . "- The design system (type_scale, section_padding) has desktop, tablet and phone sizes only; at other enabled breakpoints write the values on the module.\n"
            . "- site_info lists the breakpoints with their widths; check the page at one width inside each enabled range.\n\n";
    }
}
