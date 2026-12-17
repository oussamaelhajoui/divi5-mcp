<?php
namespace Divi5Mcp\Design;

/**
 * The "Choose the right module" table of the authoring guide: which kind of content belongs in which Divi module.
 * Only modules that exist on the site are listed (a row with no existing module is left out). Pure.
 */
final class ModuleChooser
{
    /**
     * content => options; an option is [modules (joined with " + "), hint].
     *
     * @var array<int, array{0: string, 1: array<int, array{0: string[], 1: string}>}>
     */
    const ROWS = [
        ['Questions and answers (FAQ)', [[['divi/accordion'], ''], [['divi/toggle'], 'a single question']]],
        ['Steps, process, how it works', [[['divi/icon-list'], ''], [['divi/timeline'], ''], [['divi/blurb'], 'numbered 1, 2, 3']]],
        ['Services or features with an icon', [[['divi/blurb'], '']]],
        ['Customer quotes (real ones only, never invented)', [[['divi/testimonial'], '']]],
        ['Numbers and facts (real ones only)', [[['divi/number-counter'], ''], [['divi/circle-counter'], ''], [['divi/counters'], 'several together']]],
        ['Photo sets', [[['divi/gallery'], '']]],
        ['Before and after work', [[['divi/before-after-image'], '']]],
        ['Headings', [[['divi/heading'], '']]],
        ['Call to action', [[['divi/cta'], ''], [['divi/button'], 'a single link']]],
        ['Prices', [[['divi/pricing-tables'], '']]],
        ['Contact', [[['divi/contact-form', 'divi/map'], '']]],
        ['Opening hours, checklists', [[['divi/icon-list'], '']]],
        ['Alternatives or categories side by side', [[['divi/tabs'], '']]],
        ['Video', [[['divi/video'], '']]],
        ['People, team', [[['divi/team-member'], '']]],
        ['Social media links', [[['divi/social-media-follow'], '']]],
        ['Logos, sliding content', [[['divi/slider'], ''], [['divi/group-carousel'], '']]],
        ['Table of contents on a long page', [[['divi/table-of-contents'], '']]],
        ['Breadcrumbs', [[['divi/breadcrumbs'], '']]],
    ];

    /**
     * The table rows for the modules that exist.
     *
     * @param string[] $available module names on this site
     * @return array<int, array{0: string, 1: string}> [content, modules text]
     */
    public static function rows(array $available): array
    {
        $have = array_flip(array_map('strval', $available));
        $rows = [];
        foreach (self::ROWS as $row) {
            $parts = [];
            foreach ($row[1] as $option) {
                $present = array_values(array_filter($option[0], static function (string $m) use ($have): bool {
                    return isset($have[$m]);
                }));
                if (count($present) === 0) {
                    continue;
                }
                $parts[] = implode(' + ', $present) . ($option[1] !== '' ? ' (' . $option[1] . ')' : '');
            }
            if (count($parts) > 0) {
                $rows[] = [$row[0], implode(' or ', $parts)];
            }
        }
        return $rows;
    }

    /**
     * The same kind of table for the modules of other plugins, from what their plugin says each is for. Child modules
     * and modules that are kept for stored layouts only are left out: they are never chosen on their own.
     *
     * @param array<int, array<string, mixed>> $modules rows with name, purpose and optionally is_child, legacy
     * @return string "" when no module has a purpose
     */
    public static function thirdPartyText(array $modules): string
    {
        $text = '';
        foreach ($modules as $row) {
            if (!isset($row['name'], $row['purpose']) || !is_string($row['purpose']) || $row['purpose'] === '' || !empty($row['is_child']) || !empty($row['legacy'])) {
                continue;
            }
            $text .= '| ' . str_replace('|', '/', $row['purpose']) . ' | ' . $row['name'] . " |\n";
        }
        return $text === '' ? '' : "| Content (as described for the module, not checked here) | Module |\n|---|---|\n" . $text;
    }

    /**
     * The guide section body (without its heading). Empty when none of the modules exists.
     *
     * @param string[] $available module names on this site
     */
    public static function text(array $available): string
    {
        $rows = self::rows($available);
        if (count($rows) === 0) {
            return '';
        }
        $text = "Content that has a purpose-built Divi module goes in that module. Only modules that exist on this site are listed.\n"
            . "| Content | Module |\n|---|---|\n";
        foreach ($rows as $row) {
            $text .= '| ' . $row[0] . ' | ' . $row[1] . " |\n";
        }
        return $text . "Never write this kind of content as a plain text module. Call get_module_starter for the module, fill the fields, style it from the design system, and verify it in the preview. divi/text is for running prose only.\n";
    }
}
