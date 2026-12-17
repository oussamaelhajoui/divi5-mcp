<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Design\ModuleStarter;
use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\DesignSystem;
use Divi5Mcp\Wp\ModuleMeta;
use Divi5Mcp\Wp\SiteCatalog;
use Divi5Mcp\Wp\ThirdPartyModules;

/** get_module_starter: a minimal, valid layout node for any registered Divi module, ready to adapt and insert. */
final class StarterTools extends AbstractToolProvider
{
    const SITE_EXAMPLES = 2;

    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_module_starter',
            'Returns a minimal, valid layout node {module, attrs, children?} for any registered Divi module (accordion, icon list, tabs, testimonial, gallery, blurb, ...), built from this site\'s own module metadata: Divi\'s default attributes plus a marked placeholder "REPLACE: <field label>" at every text field (and REPLACE_WITH_IMPORTED_MEDIA_URL where the module is a picture), with the fonts of the design system where the module has the same font groups as the text module. A container module comes with its item children (accordion with accordion-item, icon-list with icon-list-item, tabs with tab, slider with slide, pricing-tables, contact-form, counters, timeline, map and more; "items" sets how many, 1-12, default 3). Also returns content_fields (the paths to fill, from the same field walker as get_module_schema), children_module and child_content_fields, optional_fields (what the starter did not fill), notes and warnings, and up to 2 real attribute sets of that module from this site under site_examples: prefer modelling on those. Use it for every kind of content that has a purpose-built module (FAQ in an accordion, steps in an icon list or timeline, quotes in testimonials, photo sets in a gallery): never write that content as plain text. Fill the fields, put the node in a column (insert_module or create_page), and verify it with get_preview_link. Structure modules (section, row, column, fullwidth) are refused: use get_design_example for those.',
            [
                'module' => ['type' => 'string', 'description' => 'Module block name, for example "divi/accordion". The guide section "Choose the right module" maps content to modules.'],
                'items' => ['type' => 'integer', 'description' => 'Containers only: the number of item children, 1 to 12. Default 3.'],
            ],
            ['module'],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'moduleStarter']
        ));
    }

    public static function moduleStarter(array $args): array
    {
        $name = isset($args['module']) && is_string($args['module']) ? trim($args['module']) : '';
        if ($name === '') {
            throw new ToolException('"module" is required, for example "divi/accordion". The guide section "Choose the right module" maps content to modules; get_authoring_guide lists every module on this site.');
        }
        $catalog = SiteCatalog::instance();
        if (!$catalog->knows($name) || $name === SiteCatalog::WRAPPER) {
            $closest = GuideTools::closestNames($name, $catalog->names());
            throw new ToolException(sprintf('Unknown module "%s".%s Call get_authoring_guide for the list of modules on this site.', $name, count($closest) > 0 ? ' Closest names: ' . implode(', ', $closest) . '.' : ''));
        }

        $items = null;
        if (array_key_exists('items', $args) && $args['items'] !== null && $args['items'] !== '') {
            $raw = $args['items'];
            $items = is_int($raw) ? $raw : (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1 ? (int) trim($raw) : null);
            if ($items === null) {
                throw new ToolException(sprintf('"items" must be a whole number from %d to %d.', ModuleStarter::MIN_ITEMS, ModuleStarter::MAX_ITEMS));
            }
        }

        $bundle = ModuleMeta::bundle($name);
        $missing = $bundle === null;
        if ($bundle === null) {
            $bundle = ['settings' => [], 'attributes' => [], 'default_attrs' => []];
        }
        $thirdParty = ModuleNames::isThirdParty($name);
        $preferred = $thirdParty ? ThirdPartyModules::preferredChild($name) : null;
        $avoid = [];
        if ($thirdParty) {
            foreach (ModuleStarter::childModule($name, $bundle['settings'])['others'] as $other) {
                if (ThirdPartyModules::isLegacy($other)) {
                    $avoid[] = $other;
                }
            }
            $first = ModuleStarter::childModule($name, $bundle['settings'])['name'];
            if ($first !== null && ThirdPartyModules::isLegacy($first)) {
                $avoid[] = $first;
            }
        }
        $child = ModuleStarter::childModule($name, $bundle['settings'], $preferred, $avoid);
        $childMeta = $child['name'] === null ? null : ModuleMeta::bundle($child['name']);

        try {
            $design = DesignSystem::stored();
        } catch (\Throwable $e) {
            $design = [];
        }

        try {
            $out = ModuleStarter::build($name, $bundle, [
                'items' => $items,
                'design' => $design,
                'child_meta' => $childMeta,
                'containers' => $catalog->containersOf($name),
                'child' => $preferred,
                'avoid_children' => $avoid,
            ]);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        if ($missing) {
            $out['warnings'][] = $name . ' is not a registered block type on this site (it was only seen in existing pages): there are no default attributes to start from.';
        }

        if ($thirdParty) {
            $out['third_party'] = ['namespace' => ModuleNames::namespaceOf($name), 'note' => ThirdPartyModules::DERIVED_NOTE];
            $notes = ThirdPartyModules::notesFor($name);
            if ($notes !== null) {
                $out['plugin_notes'] = $notes;
                if (!empty($notes['legacy'])) {
                    $out['warnings'][] = $name . ' is kept by its plugin only so that stored layouts stay readable: do not use it for new content.' . (isset($notes['replaced_by']) ? ' Use ' . $notes['replaced_by'] . ' instead.' : '');
                }
            }
        }

        $examples = array_slice($catalog->examples($name), 0, self::SITE_EXAMPLES);
        $out['site_examples'] = $examples;
        $out['site_examples_note'] = count($examples) > 0
            ? 'Real attribute sets of ' . $name . ' from this site\'s published content: prefer modelling on these (their groups, values and shape), and take the content fields from the node above.'
            : 'No page on this site uses ' . $name . ' yet, so there is no real example. Insert the node on a draft page, check it with get_preview_link and read it back with get_page before you build on it.';
        $out['next_step'] = 'Fill every field in content_fields (and the item children), insert the node into a column with insert_module (parent_path = the column) or in a create_page layout, then look at get_preview_link.';
        return $out;
    }
}
