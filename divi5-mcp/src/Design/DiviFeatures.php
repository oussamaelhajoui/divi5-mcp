<?php
namespace Divi5Mcp\Design;

/**
 * Native Divi 5 options and modules that replace custom CSS or a code module, with the Divi version that added
 * each one. The versions come from Divi's own changelog (up to Divi 5.19.1) and the names from its source
 * (module.json files, *PresetAttrsMap.php of Divi 5.18.2; the 5.19 entries are from the changelog alone); an entry
 * without a version exists in every Divi this plugin supports. Pure: the site's Divi version and module names come in.
 */
final class DiviFeatures
{
    /**
     * [need, what to use, Divi version that added it ('' = every supported version), modules that must exist].
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: string[]}>
     */
    public const FEATURES = [
        ['Fixed aspect ratio of a box, image or video', 'aspectRatio in the sizing group (module.decoration.sizing), on every module', '5.5.0', []],
        ['Crop or focus point of an image', 'the image framing settings objectFit and objectPosition', '5.5.0', []],
        ['Gradient text, image-filled text, outlined text', 'textEffects in the font group of the text element (fillType, gradient, imageFill, strokeWidth, strokeColor)', '5.7.0', []],
        ['A gradient used in several places', 'a gradient variable (made in Divi\'s variable manager), referenced like other variables', '5.7.0', []],
        ['Frosted glass, blur behind a panel', 'backdropBlur, backdropInvert and backdropSepia in the filters group (module.decoration.filters)', '5.11.1', []],
        ['Focus, checked and active styles of form fields', 'the focus, checked and active states next to value and hover in the field groups of form modules', '5.3.0', []],
        ['Drop caps, text columns, hyphenation, variable font weights', 'the body text groups (drop cap tab, columns, hyphenation, wrapping) and flexible fonts', '5.8.1', []],
        ['Collapsible submenus in the mobile menu', 'the Collapsible Mobile Menu option of divi/menu (menuMobile.advanced.collapsible)', '5.16.0', ['divi/menu']],
        ['Visible labels above contact form fields', 'the Show Labels option of divi/contact-form (module.advanced.showLabels)', '5.13.0', ['divi/contact-form']],
        ['Sizes computed from other sizes', 'number variables nested in other number variables and in calc(), clamp(), min(), max(), plus variable math (+ - * /) in number fields; text variables composed of other text variables', '5.18.0', []],
        ['Custom icons (own SVGs or an icon font)', 'the Icon Manager: icon collections that every icon picker offers; pick icons with search_icons when this server lists it', '5.17.0', []],
        ['An element that must stay in the normal flow although a preset or parent positions it', 'the Static option of the position setting, next to Default (position group)', '5.19.1', []],
        ['Video, pattern or mask as the background of menu links', 'the background of the Menu Text element of divi/menu', '5.19.1', ['divi/menu']],
        ['A post list in a Theme Builder template without sticky posts or without the post being shown', 'the sticky-post and current-post exclusion options of the Loop Builder query', '5.19.1', []],
        ['A block reused on many pages with per-page texts', 'Components with Slots: see the components topic when the topic list has one', '5.15.0', []],
        ['Popups, off-canvas panels, mobile menus', 'canvases with interactions: see the canvas topic when the topic list has one', '', []],
        ['Breadcrumb trail', 'divi/breadcrumbs', '5.4.0', ['divi/breadcrumbs']],
        ['Inline SVG that can be coloured and sized', 'divi/svg (not a code module)', '5.5.0', ['divi/svg']],
        ['Timeline, history, roadmap, process with dates', 'divi/timeline with divi/timeline-item children', '5.5.2', ['divi/timeline']],
        ['Table of contents of a long page', 'divi/table-of-contents (built from the page\'s headings)', '5.6.0', ['divi/table-of-contents']],
        ['Instagram feed', 'divi/instagram-feed (needs a connected account in Divi)', '5.6.0', ['divi/instagram-feed']],
        ['Tooltip or hint on hover or click', 'divi/tooltip', '5.8.0', ['divi/tooltip']],
        ['Visitors filter a list of posts', 'divi/post-filter with divi/post-filter-item children, next to a Loop Builder list', '5.10.0', ['divi/post-filter']],
        ['Charts from a table or CSV', 'divi/charts (several chart types)', '5.11.0', ['divi/charts']],
        ['Payment button', 'divi/payment-button', '5.11.0', ['divi/payment-button']],
        ['A Gravity Forms form in the page design', 'divi/gravity-forms', '5.11.0', ['divi/gravity-forms']],
        ['A Contact Form 7 form in the page design', 'divi/contact-form-7', '5.3.0', ['divi/contact-form-7']],
        ['List with an icon per line (checklist, features, opening hours)', 'divi/icon-list with divi/icon-list-item children', '', ['divi/icon-list']],
        ['Lottie animation', 'divi/lottie', '', ['divi/lottie']],
        ['Carousel of cards, logos or any modules', 'divi/group-carousel with divi/group children (each group is one slide and holds modules)', '', ['divi/group-carousel']],
        ['Before and after comparison', 'divi/before-after-image', '', ['divi/before-after-image']],
        ['Modules grouped in one box (card, flex or grid cell)', 'divi/group', '', ['divi/group']],
        ['A text or icon link that is not a button', 'divi/link', '', ['divi/link']],
        ['Dropdown panel', 'divi/dropdown', '', ['divi/dropdown']],
    ];

    /**
     * Every feature with its state on this site.
     *
     * @param string|null $version the site's Divi version, null when unknown (then nothing is ruled out by version)
     * @param string[] $modules module names on this site; empty = unknown (then nothing is ruled out by module)
     * @return array<int, array{need: string, use: string, since: string, modules: string[], state: string}>
     *         state: "available", "needs_update" (the site's Divi is older) or "module_missing"
     */
    public static function rows(?string $version, array $modules): array
    {
        $have = array_flip(array_map('strval', $modules));
        $rows = [];
        foreach (self::FEATURES as $feature) {
            [$need, $use, $since, $needs] = $feature;
            $state = 'available';
            if ($since !== '' && $version !== null && $version !== '' && self::older($version, $since)) {
                $state = 'needs_update';
            } elseif (count($have) > 0 && count($needs) > 0 && count(array_diff($needs, array_keys($have))) > 0) {
                $state = 'module_missing';
            }
            $rows[] = ['need' => $need, 'use' => $use, 'since' => $since, 'modules' => $needs, 'state' => $state];
        }
        return $rows;
    }

    /**
     * The guide topic text. Features of a newer Divi are listed apart, as not available; a module this site does not
     * have is left out.
     *
     * @param string[] $modules
     */
    public static function text(?string $version, array $modules): string
    {
        $known = $version !== null && $version !== '';
        $text = 'Native Divi options and modules to use instead of page CSS or a code module' . ($known ? ', for the Divi ' . $version . ' of this site' : '') . ".\n"
            . "Look up the exact attribute path with get_attribute_reference (options) or start from get_module_starter (modules) before you use one, and check the result in the preview: the names below come from Divi's source and changelog, not from a rendered page.\n";
        $later = [];
        foreach (self::rows($version, $modules) as $row) {
            if ($row['state'] === 'module_missing') {
                continue;
            }
            if ($row['state'] === 'needs_update') {
                $later[] = $row['need'] . ' (Divi ' . self::short($row['since']) . ')';
                continue;
            }
            $text .= '- ' . $row['need'] . ': ' . $row['use'] . ($row['since'] !== '' ? ' (Divi ' . self::short($row['since']) . '+)' : '') . ".\n";
        }
        if (count($later) > 0) {
            $text .= 'NOT on this site until Divi is updated (do not use; fall back to page CSS or tell the user): ' . implode('; ', $later) . ".\n";
        }
        return $text . "\n";
    }

    /** True when Divi $version is older than $than. "5.13" counts as "5.13.0" (PHP alone calls it older). */
    public static function older(string $version, string $than): bool
    {
        $pad = static function (string $v): string {
            if (preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?(.*)$/', trim($v), $m) !== 1) {
                return $v;
            }
            return $m[1] . '.' . (isset($m[2]) && $m[2] !== '' ? $m[2] : '0') . '.' . (isset($m[3]) && $m[3] !== '' ? $m[3] : '0') . $m[4];
        };
        return version_compare($pad($version), $pad($than), '<');
    }

    /** "5.5.0" => "5.5", "5.11.1" stays. */
    private static function short(string $version): string
    {
        return (string) preg_replace('/^(\d+\.\d+)\.0$/', '$1', $version);
    }
}
