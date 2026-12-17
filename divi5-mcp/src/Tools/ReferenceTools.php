<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\AttributeReference;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\AttributeExamples;
use Divi5Mcp\Wp\SiteCatalog;

/** get_attribute_reference: what a module's decoration and advanced groups accept, with real examples from this site. */
final class ReferenceTools extends AbstractToolProvider
{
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
            'get_attribute_reference',
            'Looks up every settable attribute of a Divi module as this site registers them: the design groups (animation, scroll, sticky, transform, transition, filters, boxShadow, position, zIndex, overflow, interactions, border, background, layout, sizing, spacing, dividers, gutter, link, ...) and the module\'s own settings (texts per element such as title.innerContent, e-mail addresses, messages, redirects, switches, field options: kind content/settings). Without "group" it lists the groups per element, for example module.decoration.animation, module.advanced.dividers, button.decoration.boxShadow, title.innerContent, plus settable_paths (value path and label of every non-design setting). A group may be named by its last part when that is unique ("email"); an unknown group answers with the closest groups and paths. With "group" (an entry of that list) it returns the registered settings of that group: every item with label, description, attrName/subName, value_path, component, allowed options and defaults where the metadata has them (clipped at 12000 characters), plus "examples": up to 3 real values of that exact attribute path found in this site\'s content, to copy the shape from. Look a group up here, and copy an example when there is one, BEFORE you use it in a layout; then verify the effect visually. Never fails for a module without metadata: it says so.',
            [
                'module' => ['type' => 'string', 'description' => 'Module block name, for example "divi/section".'],
                'group' => ['type' => 'string', 'description' => 'Optional group from the list, for example "module.decoration.animation" or "button.decoration.boxShadow".'],
            ],
            ['module'],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'attributeReference']
        ));
    }

    public static function attributeReference(array $args): array
    {
        $name = isset($args['module']) && is_string($args['module']) ? trim($args['module']) : '';
        if ($name === '') {
            throw new ToolException('"module" is required, for example "divi/section". Call get_authoring_guide for the list of modules on this site.');
        }
        $catalog = SiteCatalog::instance();
        if (!$catalog->knows($name)) {
            $closest = GuideTools::closestNames($name, $catalog->names());
            throw new ToolException(sprintf('Unknown module "%s".%s Call get_authoring_guide for the list of modules on this site.', $name, count($closest) > 0 ? ' Closest names: ' . implode(', ', $closest) . '.' : ''));
        }

        $attributes = self::attributes($name);
        $groups = $attributes === null ? [] : AttributeReference::groups($attributes);
        $group = isset($args['group']) && is_string($args['group']) ? trim($args['group']) : '';

        $paths = $attributes === null ? [] : AttributeReference::settablePaths($attributes);
        if ($group === '') {
            $out = ['module' => $name, 'groups' => $groups, 'count' => count($groups)];
            if (\Divi5Mcp\Layout\ModuleNames::isThirdParty($name)) {
                $out['third_party_note'] = \Divi5Mcp\Wp\ThirdPartyModules::DERIVED_NOTE;
            }
            $out['breakpoints'] = ['enabled' => \Divi5Mcp\Wp\DiviBreakpoints::enabledNames(), 'all' => \Divi5Mcp\Layout\Breakpoints::names()];
            if (count($groups) === 0) {
                $out['note'] = 'This module has no registered attribute metadata on this site, so no groups can be listed. Use get_module_schema for what it does have.';
            } else {
                $out['settable_paths'] = array_slice($paths, 0, 150);
                if (count($paths) > 150) {
                    $out['settable_paths_note'] = (count($paths) - 150) . ' more paths: look them up per group.';
                }
                $out['next'] = 'groups without "kind" are design groups; kind content/settings are the module\'s own settings (texts, e-mail addresses, switches, field options), whose value paths are listed in settable_paths. Call get_attribute_reference again with module and group to see the settings of one group and real examples from this site.';
            }
            return $out;
        }

        $listed = [];
        foreach ($groups as $entry) {
            $listed[] = $entry['group'];
        }
        $requested = $group;
        $resolved = AttributeReference::resolveGroup($group, $groups);
        if ($resolved !== null) {
            $group = $resolved;
        }
        $parsed = AttributeReference::parseGroup($group);
        if ($parsed === null || !in_array($group, $listed, true)) {
            $closest = AttributeReference::suggest($requested, $groups, $paths);
            throw new ToolException(sprintf(
                'Unknown group "%s" for %s. A group looks like "module.decoration.animation", "module.advanced.dividers" or "title.innerContent". %s%s',
                $requested,
                $name,
                count($closest) > 0 ? 'Closest groups and value paths: ' . implode(', ', $closest) . '. ' : '',
                count($listed) > 0 ? 'Valid groups: ' . implode(', ', $listed) . '.' : 'This module has no registered groups on this site.'
            ));
        }

        $tree = AttributeReference::subtree($attributes, $parsed[0], $parsed[1], $parsed[2]);
        $items = AttributeReference::items($tree, $parsed[0], $parsed[1], $parsed[2]);
        $clip = AttributeReference::clip($items, $tree);

        $out = ['module' => $name, 'group' => $group, 'element' => $parsed[0], 'section' => $parsed[1], 'key' => $parsed[2]];
        if ($requested !== $group) {
            $out['resolved_from'] = $requested;
        }
        $enabled = \Divi5Mcp\Wp\DiviBreakpoints::enabledNames();
        $out['attribute_path'] = $group . ' (values live at ' . $group . '.<device>.<state>..., device desktop|tablet|phone, state value|hover|sticky)';
        $out['breakpoints'] = [
            'enabled' => $enabled,
            'all' => \Divi5Mcp\Layout\Breakpoints::names(),
            'note' => '<device> is a breakpoint name. Divi knows ' . implode(', ', \Divi5Mcp\Layout\Breakpoints::names()) . '; this site has ' . implode(', ', $enabled) . ' enabled (widths in site_info). Values at a breakpoint that is not enabled get a warning and no styles.',
        ];
        $out['items'] = $clip['items'];
        $out['settings'] = $clip['settings'];
        $out['clipped'] = $clip['clipped'];
        if ($clip['note'] !== null) {
            $out['note'] = $clip['note'];
        }
        if (count($items) === 0) {
            $out['metadata_note'] = 'This group is registered without item metadata (Divi builds its settings itself), so the shape cannot be read here. Use an example below when there is one.';
        }

        $examples = AttributeExamples::find(explode('.', $group));
        $builtIn = AttributeReference::builtInExamples($group);
        $out['examples'] = $examples === [] ? [] : $examples;
        $out['examples_note'] = count($examples) > 0
            ? 'Real values of ' . $group . ' from this site\'s content: copy the shape, change the values.'
            : 'Nothing on this site uses ' . $group . ' yet, so there is no real example to copy.' . (count($builtIn) > 0 ? ' Start from built_in_examples.' : ' Set a small value on a draft page, save it, and verify the result visually with get_preview_link before building on it.');
        if (count($builtIn) > 0) {
            $out['built_in_examples'] = $builtIn;
        }
        return $out;
    }

    /** @return mixed registered attributes, or null when the module is not a registered block */
    private static function attributes(string $name)
    {
        try {
            $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
            return $type === null ? null : $type->attributes;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
