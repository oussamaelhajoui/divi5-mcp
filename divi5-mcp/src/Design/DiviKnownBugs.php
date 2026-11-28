<?php
namespace Divi5Mcp\Design;

/**
 * Divi 5 bugs that Divi's own changelog (changelog.txt of Divi 5.18.2) names as fixed in a version, and what to do
 * on a site that still runs an older Divi. Only entries that affect what this server writes. Pure.
 */
final class DiviKnownBugs
{
    /**
     * [fixed in, what goes wrong before that version, what to do, modules it is about ([] = any page)].
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: string[]}>
     */
    public const BUGS = [
        ['5.6.0', 'styles at custom breakpoints below desktop (phoneWide, tabletWide) get the wrong media queries', 'give responsive values at tablet and phone only', []],
        ['5.10.0', 'the front end can fail with a fatal error when a border radius is stored as one value instead of the four corners, or the logo url of a menu module is not a plain string', 'always write the full radius object (sync, topLeft, topRight, bottomRight, bottomLeft) and a plain url', []],
        ['5.11.0', 'divi/link shows its url as visible text when the link text is empty', 'always give a link text', ['divi/link']],
        ['5.12.0', 'divi/timeline-item content at tablet or phone shows the desktop version on the front end', 'give timeline items one content for all breakpoints', ['divi/timeline']],
        ['5.12.0', 'a background gradient on a module can print invalid CSS and fail to override the gradient of an element preset', 'check gradients in the preview, or put the gradient in the preset', []],
        ['5.12.1', 'the CSS class of an element or attributes preset replaces the module\'s own CSS class on the front end', 'do not target a module by its own class in page CSS when it also has such a preset', []],
        ['5.14.0', 'divi/tabs titles can be printed as unescaped HTML (a security fix)', 'keep tab titles plain text and advise a Divi update', ['divi/tabs']],
        ['5.15.0', 'a custom z-index is ignored while an element is sticky, and background patterns or masks from a preset are not rendered', 'check sticky stacking and preset patterns in the preview', []],
        ['5.15.1', 'stroke colours and widths of inline SVG (SVG and code modules) are not rendered, and background blend modes from presets are not applied', 'check SVG strokes in the preview (use an uploaded image when they are missing) and set blend modes on the module itself', []],
        ['5.18.1', 'a background image disappears when a global (variable) gradient lies above it', 'use a plain gradient over images, not a gradient variable', []],
        ['5.18.1', 'a user who may only edit posts could publish a Theme Builder layout from the Visual Builder (a security fix)', 'advise a Divi update', []],
        ['5.18.2', 'gradient directions that use a number variable are not applied', 'write the gradient direction as a plain value', []],
    ];

    /**
     * The bugs a Divi version still has.
     *
     * @param string|null $version null or '' (unknown) gives none: nothing is claimed about an unknown version
     * @param string[] $modules module names on this site; a bug about a module the site does not have is left out
     *        (empty = unknown, nothing is left out)
     * @return array<int, array{fixed_in: string, problem: string, do: string}>
     */
    public static function affecting(?string $version, array $modules = []): array
    {
        if ($version === null || $version === '') {
            return [];
        }
        $out = [];
        foreach (self::BUGS as $bug) {
            if (count($modules) > 0 && count($bug[3]) > 0 && count(array_intersect($bug[3], $modules)) === 0) {
                continue;
            }
            if (DiviFeatures::older($version, $bug[0])) {
                $out[] = ['fixed_in' => $bug[0], 'problem' => $bug[1], 'do' => $bug[2]];
            }
        }
        return $out;
    }

    /** The guide topic text, or '' when the version has none of the listed bugs. */
    /** @param string[] $modules */
    public static function text(?string $version, array $modules = []): string
    {
        $bugs = self::affecting($version, $modules);
        if (count($bugs) === 0) {
            return '';
        }
        $text = 'Bugs of the Divi ' . $version . " on this site that a newer Divi fixed (from Divi's changelog). Work around them, and tell the user that updating Divi removes them.\n";
        foreach ($bugs as $bug) {
            $text .= '- Before ' . $bug['fixed_in'] . ': ' . $bug['problem'] . ', so ' . $bug['do'] . ".\n";
        }
        return $text . "\n";
    }
}
