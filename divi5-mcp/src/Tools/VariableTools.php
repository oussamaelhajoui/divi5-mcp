<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Design\DiviTokens;
use Divi5Mcp\Design\Effects;
use Divi5Mcp\Wp\Settings;
use Divi5Mcp\Design\FluidSize;
use Divi5Mcp\Design\VariableRefs;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Variables\Catalogue;
use Divi5Mcp\Variables\Reference;
use Divi5Mcp\Variables\Usage;
use Divi5Mcp\Wp\DesignSystem;
use Divi5Mcp\Wp\DiviColorResolver;
use Divi5Mcp\Wp\DiviGlobals;
use Divi5Mcp\Wp\PageStore;

/**
 * Divi's own design system (group "design"): design variables and global colours in Divi, the sync of this plugin's
 * design system into them, and effect recipes.
 */
final class VariableTools extends AbstractToolProvider
{
    const GROUP = 'design';
    const HASH_ARG = ['type' => 'string', 'description' => 'state_hash from your latest list_variables call (required unless dry_run).'];

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable() && DiviGlobals::available();
    }

    /** Continues the advanced design toolbox (core section 2b). Left out while the design group is off. */
    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP)) {
            return [];
        }
        return [[
            'id' => 'divi_design_system',
            'title' => '2c. Divi\'s own design system and effects',
            'order' => 230,
            'text' => self::GUIDE_TEXT,
        ]];
    }

    const GUIDE_TEXT = "- Follow Divi's method: design variables first, then option group presets, then element presets, then pages. After set_design_system call list_variables and apply_design_system_to_divi: colours become Divi global colours, fonts font variables, sizes fluid clamp() number variables with role-based names (Brand / Primary, Font / Heading, Size / H1, Space / Section). get_design_example and get_module_starter then reference them; variable_reference gives the string for any other attribute.\n"
                . "- Colours: use the reference strings from apply_design_system_to_divi (color_references) for EVERY colour attribute, never a hard-coded hex, so a later palette change updates all pages. Primary, secondary, heading and body colours are Divi's built-in slots.\n"
                . "- Presets (list_presets, create_starter_presets, apply_preset) are new on this site: try them on a draft first.\n"
                . "- Effects (animation, scroll_effects, sticky, transform, hover_lift, box_shadow, image_shadow, image_border, section_divider): call get_effect_recipe for the attribute path and a minimal example, apply it with update_module on a draft and check get_preview_link; the recipes come from Divi's source and were not rendered yet. Use motion sparingly.\n"
                . "- A regular section is already full width; module.advanced.type \"fullwidth\" is only for divi/fullwidth-* modules.\n\n";

    public static function register(ToolRegistry $registry): void
    {
        // The validator's contrast warnings resolve colour references with Divi's global colours.
        Validator::useColorResolver(new DiviColorResolver());

        $item = ['type' => 'array', 'items' => ['type' => 'object']];

        $registry->register(new Tool(
            'apply_design_system_to_divi',
            'Puts this site\'s design system (get_design_system) into Divi itself, Divi\'s own method: colours become Divi global colours (primary, secondary, dark and text go into Divi\'s built-in Primary, Secondary, Heading Text and Body Text colour slots; accent, light and muted become custom colours "Brand / Accent", "Neutral / Light", "Text / Muted"), returned as color_references (the exact string to use instead of each hex), fonts become font variables ("Font / Heading", "Font / Body"), and the type scale, section padding, content width and radius become number variables ("Size / H1" as a fluid clamp() from the phone to the desktop size, "Space / Section", "Width / Content", "Radius / Base"). Existing ones are updated through a stable role => id mapping kept with the design system, never duplicated. Afterwards get_design_example and get_module_starter point colours and font families at these variables (switch: use_divi_variables in set_design_system), so one change in Divi updates every page. Run it after every set_design_system. Returns the mapping and per item saved/verified. Call list_variables first for expected_state_hash.',
            ['dry_run' => ['type' => 'boolean', 'description' => 'true: show the plan, save nothing.'], 'expected_state_hash' => self::HASH_ARG],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'applyDesignSystem']
        ));

        $registry->register(new Tool(
            'get_effect_recipe',
            'Returns a recipe for a Divi 5 effect: the attribute path, a minimal example in the attrs format of update_module, the allowed values and notes. Effects: ' . implode(', ', Effects::names()) . '. Recipes are derived from Divi\'s source and were not rendered yet: apply one to a draft and check get_preview_link before using it widely.',
            ['effect' => ['type' => 'string', 'enum' => Effects::names(), 'description' => 'One of: ' . implode(', ', Effects::names()) . '.']],
            ['effect'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'effectRecipe']
        ));

        $registry->register(new Tool(
            'list_variables',
            'Lists Divi\'s own design system: global colours (id gcid-..., label, color, status, folder) and every design variable type (numbers, fonts, strings, images, links, gradients: id gvid-..., label, value, status), the two Customizer fonts (read-only here), a usage count per id from a bounded scan of stored content and presets, the snapshots you can restore, and state_hash (pass it as expected_state_hash to every write). Call this first before save_variables, archive_variable, restore_variables or apply_design_system_to_divi.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'listVariables']
        ));

        $registry->register(new Tool(
            'save_variables',
            'Creates or updates Divi design variables and global colours (Divi\'s Variable Manager), so pages can point at them and one change updates the whole site. Each group is a list of {id?, label, value, status?}: with an existing id the item is updated, without one it is created with a new id. Labels are role-based ("Brand / Primary", "Space / Section", "Size / H1"). colors: color is hex or rgb()/rgba(). numbers: one CSS length (px, rem, em, %, vw, vh) or clamp()/calc()/min()/max(), for example "clamp(1.25rem, 4vw + 0.5rem, 3.5rem)". fonts: a Google Font family name. strings: plain text. images: a URL on this site (media library). links: a path or http(s) URL. Divi replaces the whole catalogue on save, so this tool reads it, merges, writes the full set through Divi\'s own setter, reads it back and reports saved and verified per item. A snapshot is taken first (restore_variables). Use dry_run to see the plan. To remove a variable use archive_variable.',
            [
                'colors' => $item + ['description' => 'Global colours: [{id?, label, color, status? active|inactive}].'],
                'numbers' => $item + ['description' => 'Number variables: [{id?, label, value, status?}].'],
                'fonts' => $item + ['description' => 'Font variables: [{id?, label, value: Google Font family}].'],
                'strings' => $item + ['description' => 'Text variables: [{id?, label, value}].'],
                'images' => $item + ['description' => 'Image variables: [{id?, label, value: URL on this site}].'],
                'links' => $item + ['description' => 'Link variables: [{id?, label, value: path or http(s) URL}].'],
                'dry_run' => ['type' => 'boolean', 'description' => 'true: validate and show the plan, save nothing.'],
                'force' => ['type' => 'boolean', 'description' => 'true: archive or deactivate items even when the usage scan could not read all content. References that were found always refuse.'],
                'expected_state_hash' => self::HASH_ARG,
            ],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'saveVariables']
        ));

        $registry->register(new Tool(
            'archive_variable',
            'Archives a Divi design variable (status archived) or deactivates a global colour (status inactive): Divi never deletes variables. Refused while find_variable_usage still finds references in pages, layouts, page CSS, presets or other variables (it lists where), and when that scan could not read all content unless force is true. A snapshot is taken first.',
            ['id' => ['type' => 'string', 'description' => 'gvid-... or gcid-... id from list_variables.'], 'expected_state_hash' => self::HASH_ARG, 'force' => ['type' => 'boolean', 'description' => 'true: archive even when the usage scan could not read all content.']],
            ['id'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'archiveVariable']
        ));

        $registry->register(new Tool(
            'find_variable_usage',
            'Finds where a design variable or global colour is referenced: post IDs, titles and node paths (as get_page shows them), plus presets. Bounded scan; "truncated" says when not everything was read.',
            ['id' => ['type' => 'string', 'description' => 'gvid-... or gcid-... id.']],
            ['id'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'findUsage']
        ));

        $registry->register(new Tool(
            'restore_variables',
            'Restores Divi\'s variables and global colours to a snapshot from list_variables (snapshots, newest first; each write keeps one, ring of 10). Variables created after the snapshot are kept as archived (Divi refuses to drop ids). The state before the restore is snapshotted too.',
            ['index' => ['type' => 'integer', 'description' => 'Snapshot index from list_variables.'], 'expected_state_hash' => self::HASH_ARG],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'restoreVariables']
        ));

        $registry->register(new Tool(
            'variable_reference',
            'Returns the exact string to put in a module attribute so it points at a Divi variable or global colour (for example a font colour or a section background colour), with the caveats per type. Use it instead of a literal value when the design system has been applied to Divi.',
            ['id' => ['type' => 'string', 'description' => 'gvid-... or gcid-... id from list_variables.']],
            ['id'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'variableReference']
        ));
    }

    // ------------------------------------------------------------------ handlers

    public static function listVariables(array $args): array
    {
        $state = DiviGlobals::state();
        $scan = DiviGlobals::usageScan();
        $count = static function (string $id) use ($scan): int {
            return isset($scan['counts'][$id]) ? (int) array_sum($scan['counts'][$id]) : 0;
        };
        $colors = [];
        foreach ($state['colors'] as $id => $c) {
            $colors[] = ['id' => $id, 'label' => (string) ($c['label'] ?? ''), 'color' => (string) ($c['color'] ?? ''), 'status' => (string) ($c['status'] ?? ''), 'folder' => (string) ($c['folder'] ?? ''), 'usage' => $count($id), 'reference' => Reference::color($id)];
        }
        $variables = [];
        foreach ($state['variables'] as $group => $items) {
            $variables[$group] = [];
            foreach ($items as $id => $v) {
                $variables[$group][] = ['id' => $id, 'label' => (string) ($v['label'] ?? ''), 'value' => is_scalar($v['value'] ?? '') ? (string) ($v['value'] ?? '') : json_encode($v['value']), 'status' => (string) ($v['status'] ?? ''), 'usage' => $count($id)];
            }
        }
        return [
            'state_hash' => DiviGlobals::hash($state),
            'colors' => $colors,
            'variables' => $variables,
            'customizer_fonts' => array_values($state['customizer_fonts']),
            'usage_scan' => ['posts_scanned' => $scan['posts_scanned'], 'truncated' => $scan['truncated'], 'note' => 'usage counts occurrences in stored pages, layouts, Theme Builder templates and presets.'],
            'snapshots' => DiviGlobals::snapshotList(),
            'note' => 'Customizer colours (gcid-primary-color ...) are Divi theme options: only their color can change. Customizer fonts are changed in the Theme Customizer, not here.',
        ];
    }

    public static function saveVariables(array $args): array
    {
        $changes = [];
        foreach (['colors', 'numbers', 'fonts', 'strings', 'images', 'links'] as $group) {
            if (array_key_exists($group, $args) && $args[$group] !== null) {
                $changes[$group] = $args[$group];
            }
        }
        return self::applyChanges($changes, ContentTools::boolArg($args, 'dry_run', false), ContentTools::strArg($args, 'expected_state_hash'), 'save_variables', ContentTools::boolArg($args, 'force', false));
    }

    /**
     * The shared write path of save_variables, archive_variable and apply_design_system_to_divi. Items that become
     * archived or inactive pass the same usage check as archive_variable.
     *
     * @return array<string, mixed>
     */
    public static function applyChanges(array $changes, bool $dryRun, ?string $expected, string $reason, bool $force = false, bool $pin = false): array
    {
        $state = DiviGlobals::state();
        if (!$dryRun) {
            DiviGlobals::assertHash($expected, $state);
        }
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        try {
            $plan = Catalogue::plan($state, $changes, [DiviGlobals::class, 'newId'], is_string($host) ? $host : '');
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $changed = array_filter($plan['items'], static function (array $i): bool {
            return $i['action'] !== 'unchanged';
        });
        $variablesChanged = count(array_filter($changed, static function (array $i): bool {
            return $i['group'] !== 'colors';
        })) > 0;
        $warnings = self::assertUnused(Catalogue::retiring($plan['items']), $state, $force);
        if ($dryRun) {
            return ['dry_run' => true, 'saved' => false, 'state_hash' => DiviGlobals::hash($state), 'items' => $plan['items'], 'warnings' => $warnings, 'summary' => count($changed) . ' item(s) would change. Nothing was saved.'];
        }
        if (count($changed) === 0) {
            return ['saved' => false, 'verified' => true, 'state_hash' => DiviGlobals::hash($state), 'items' => Catalogue::verify($plan['items'], $state)['items'], 'summary' => 'Nothing changed: every item already has these values.'];
        }
        $refusal = DiviGlobals::canWrite();
        if ($refusal !== null) {
            throw new ToolException($refusal . ' Nothing was saved.');
        }
        DiviGlobals::snapshot($state, $reason, $pin);
        $written = DiviGlobals::write($plan['variables'], $plan['colors_write'], $variablesChanged, $state['variables']);
        $check = Catalogue::verify($plan['items'], $written['state']);
        $colorsChanged = count($plan['colors_write']) > 0;
        $out = [
            'saved' => $check['saved'],
            'verified' => $check['verified'],
            'saved_variables' => $variablesChanged ? $written['saved_variables'] : null,
            'saved_colors' => $colorsChanged ? $written['saved_colors'] : null,
            'state_hash' => DiviGlobals::hash($written['state']),
            'items' => $check['items'],
            'errors' => $written['errors'],
            'warnings' => $warnings,
            'snapshot' => 'The state before this write was snapshotted; restore it with restore_variables.',
        ];
        if ($check['verified']) {
            $out['summary'] = count($changed) . ' item(s) saved and verified by reading them back from Divi.';
        } elseif ($variablesChanged && !$written['saved_variables']) {
            $out['summary'] = 'Divi did not save the variables, so nothing was written (the colours were not written either). Read errors.';
        } else {
            $out['summary'] = 'Not every item was stored as intended (partial write: see saved_variables, saved_colors and items with verified false). Divi skips a write silently when the user lacks its own permissions.';
        }
        return $out;
    }

    /**
     * Refuses to archive or deactivate ids that pages, page CSS, presets or other variables still reference, and
     * refuses when the usage scan could not read everything, unless $force.
     *
     * @param string[] $ids
     * @return string[] warnings
     */
    private static function assertUnused(array $ids, array $state, bool $force): array
    {
        if ($ids === []) {
            return [];
        }
        $scan = DiviGlobals::usageScan();
        $warnings = [];
        foreach ($ids as $id) {
            $usage = self::usageOf($id, $scan, $state);
            $where = [];
            foreach ($usage['posts'] as $p) {
                $where[] = 'post ' . $p['post_id'] . ($p['title'] !== '' ? ' ("' . $p['title'] . '")' : '') . (count($p['paths']) > 0 ? ' at ' . implode(', ', $p['paths']) : '');
            }
            if ($usage['presets'] > 0) {
                $where[] = 'presets';
            }
            foreach ($usage['aliases'] as $alias) {
                $where[] = 'the value of ' . $alias;
            }
            if (count($where) > 0) {
                throw new ToolException(sprintf('"%s" is still referenced in %s. Replace those references first (update_module, set_page_css, save_preset, save_variables), then archive it. Nothing was saved.', $id, implode('; ', $where)));
            }
        }
        if ($scan['truncated']) {
            if (!$force) {
                throw new ToolException('The usage scan could not read all content (more than ' . DiviGlobals::SCAN_POSTS . ' posts or too many bytes), so a reference may have been missed. Nothing was saved. Pass force: true to archive anyway (Divi still prints archived variables that pages reference).');
            }
            $warnings[] = 'The usage scan was truncated and force was used: a reference in content that was not scanned may remain.';
        }
        return $warnings;
    }

    public static function archiveVariable(array $args): array
    {
        $id = self::idArg($args);
        $state = DiviGlobals::state();
        DiviGlobals::assertHash(ContentTools::strArg($args, 'expected_state_hash'), $state);
        if (strpos($id, 'gcid-') === 0) {
            if (!isset($state['colors'][$id])) {
                throw new ToolException(sprintf('No global colour "%s". Use list_variables.', $id));
            }
            if (in_array($id, Catalogue::CUSTOMIZER_COLORS, true)) {
                throw new ToolException(sprintf('"%s" is a Customizer colour and cannot be deactivated.', $id));
            }
            $changes = ['colors' => [['id' => $id, 'status' => 'inactive']]];
        } else {
            $group = null;
            foreach ($state['variables'] as $g => $items) {
                if (isset($items[$id])) {
                    $group = $g;
                }
            }
            if ($group === null || !in_array($group, Catalogue::WRITABLE, true)) {
                throw new ToolException(sprintf('No writable variable "%s". Use list_variables.', $id));
            }
            $changes = [$group => [['id' => $id, 'status' => 'archived']]];
        }
        return self::applyChanges($changes, false, DiviGlobals::hash($state), 'archive_variable', ContentTools::boolArg($args, 'force', false));
    }

    public static function findUsage(array $args): array
    {
        $id = self::idArg($args);
        return ['id' => $id] + self::usageOf($id, DiviGlobals::usageScan(), DiviGlobals::state());
    }

    /**
     * @return array{posts: array<int, array<string, mixed>>, presets: int, aliases: string[], posts_scanned: int, truncated: bool}
     */
    private static function usageOf(string $id, array $scan, array $state): array
    {
        $posts = [];
        $presets = 0;
        foreach ($scan['counts'][$id] ?? [] as $postId => $n) {
            if ($postId === 0) {
                $presets = $n;
                continue;
            }
            $post = get_post($postId);
            $readable = $post && current_user_can('read_post', (int) $postId);
            $paths = [];
            if ($readable && PageStore::isAllowedType((string) $post->post_type)) {
                try {
                    $paths = Usage::pathsIn(ContentTools::parseContent((string) $post->post_content)->roots(), [$id])[$id] ?? [];
                } catch (\Throwable $e) {
                    $paths = [];
                }
            }
            // titles and paths only for posts the connected user may read
            $posts[] = ['post_id' => (int) $postId, 'title' => $readable ? (string) $post->post_title : '', 'type' => $readable ? (string) $post->post_type : '', 'count' => (int) $n, 'paths' => $paths];
        }
        return ['posts' => $posts, 'presets' => $presets, 'aliases' => Usage::aliasesOf($state, $id), 'posts_scanned' => $scan['posts_scanned'], 'truncated' => $scan['truncated']];
    }

    public static function restoreVariables(array $args): array
    {
        $snapshots = DiviGlobals::snapshots();
        $index = ContentTools::intArg($args, 'index', -1);
        if (!isset($snapshots[$index])) {
            throw new ToolException(sprintf('No snapshot with index %d. list_variables lists them (%d kept).', $index, count($snapshots)));
        }
        $state = DiviGlobals::state();
        DiviGlobals::assertHash(ContentTools::strArg($args, 'expected_state_hash'), $state);
        $refusal = DiviGlobals::canWrite();
        if ($refusal !== null) {
            throw new ToolException($refusal . ' Nothing was restored.');
        }
        $snap = $snapshots[$index];
        $variables = Catalogue::restorable((array) $snap['variables'], $state['variables']);
        $colors = Catalogue::restorableColors((array) $snap['colors'], $state['colors']);
        DiviGlobals::snapshot($state, 'before restore_variables ' . $index);
        $written = DiviGlobals::write($variables, [], true, $state['variables']);
        $errors = $written['errors'];
        if ($written['saved_variables']) {
            $colorError = DiviGlobals::replaceColors($colors['colors']);
            if ($colorError !== null) {
                $errors[] = $colorError;
            }
        } else {
            $errors[] = 'The global colours were not restored because the variables could not be written.';
        }
        $after = DiviGlobals::state();
        $mismatch = [];
        foreach ($variables as $group => $items) {
            foreach ($items as $id => $item) {
                $now = $after['variables'][$group][$id] ?? null;
                if (!is_array($now) || (string) ($now['value'] ?? '') !== (string) ($item['value'] ?? '') || (string) ($now['status'] ?? '') !== (string) ($item['status'] ?? '')) {
                    $mismatch[] = $id;
                }
            }
        }
        foreach ($colors['colors'] as $id => $c) {
            if (strtolower((string) ($after['colors'][$id]['color'] ?? '')) !== strtolower((string) ($c['color'] ?? ''))) {
                $mismatch[] = $id;
            }
        }
        return [
            'restored' => count($mismatch) === 0 && count($errors) === 0,
            'verified' => count($mismatch) === 0,
            'not_restored' => $mismatch,
            'kept_inactive_colors' => $colors['kept_inactive'],
            'errors' => $errors,
            'state_hash' => DiviGlobals::hash($after),
            'note' => 'Variables created after the snapshot were kept as archived (Divi never drops variable ids); colours created after it were kept as inactive (listed in kept_inactive_colors).',
        ];
    }

    public static function variableReference(array $args): array
    {
        $id = self::idArg($args);
        $state = DiviGlobals::state();
        if (isset($state['colors'][$id])) {
            return ['id' => $id, 'type' => 'colors', 'label' => (string) ($state['colors'][$id]['label'] ?? ''), 'value' => (string) ($state['colors'][$id]['color'] ?? ''), 'reference' => Reference::color($id), 'css' => 'var(--' . $id . ')', 'caveats' => Reference::caveats('colors')];
        }
        foreach ($state['variables'] as $group => $items) {
            if (isset($items[$id])) {
                if ($group === 'gradients') {
                    throw new ToolException('Gradient variables are listed but not supported by variable_reference: their token carries the whole gradient and its exact stored form was not verified.');
                }
                $out = ['id' => $id, 'type' => $group, 'label' => (string) ($items[$id]['label'] ?? ''), 'value' => (string) ($items[$id]['value'] ?? ''), 'reference' => Reference::forGroup($group, $id)];
                if (in_array($group, ['numbers', 'fonts', 'images'], true)) {
                    $out['css'] = 'var(--' . $id . ')';
                }
                return $out + ['caveats' => Reference::caveats($group)];
            }
        }
        throw new ToolException(sprintf('No variable or global colour "%s". Use list_variables.', $id));
    }

    public static function effectRecipe(array $args): array
    {
        $name = trim((string) ContentTools::strArg($args, 'effect'));
        $recipe = Effects::get($name);
        if ($recipe === null) {
            throw new ToolException(sprintf('Unknown effect "%s". Valid: %s.', $name, implode(', ', Effects::names())));
        }
        $recipe['example_json'] = (string) json_encode($recipe['example'], JSON_UNESCAPED_SLASHES);
        $recipe['next_step'] = 'Merge the example into the module with update_module (mode merge) on a draft, adjust the values, and look at get_preview_link.';
        return $recipe;
    }

    public static function applyDesignSystem(array $args): array
    {
        $ds = DesignSystem::values();
        if (count(DiviTokens::values($ds)) === 0) {
            throw new ToolException('No design system is stored (or it sets no colours, fonts or sizes). Call get_design_system and set_design_system first.');
        }
        $dryRun = ContentTools::boolArg($args, 'dry_run', false);
        $state = DiviGlobals::state();
        $plan = DiviTokens::plan($ds, DesignSystem::diviMap(), $state);
        $out = self::applyChanges($plan['changes'], $dryRun, ContentTools::strArg($args, 'expected_state_hash'), 'apply_design_system_to_divi', false, true);
        $mapping = DiviTokens::mapping($plan['roles'], $out['items']);
        if (!$dryRun) {
            $verified = [];
            foreach ($out['items'] as $item) {
                if (!empty($item['verified'])) {
                    $verified[] = $item['id'];
                }
            }
            $keep = array_filter($mapping, static function (string $id) use ($verified): bool {
                return in_array($id, $verified, true);
            });
            DesignSystem::saveDiviMap($keep);
        }
        $out['mapping'] = count($mapping) > 0 ? $mapping : new \stdClass();
        // per colour: the exact string a page uses instead of the hex value
        $colorRefs = [];
        foreach ($mapping as $role => $id) {
            if (strpos($role, 'colors.') === 0) {
                $colorRefs[$role] = ['id' => $id, 'color' => (string) ($ds['colors'][substr($role, 7)] ?? ''), 'built_in' => isset(DiviTokens::BUILT_IN_COLORS[$role]), 'reference' => Reference::color($id)];
            }
        }
        $out['color_references'] = count($colorRefs) > 0 ? $colorRefs : new \stdClass();
        $out['color_rule'] = 'Use these references for every colour in page attributes, never the hex value, so a later palette change in Divi updates all pages. primary, secondary, dark (headings) and text (body) are Divi\'s built-in colour slots (Primary, Secondary, Heading Text and Body Text colour in the Theme Customizer); the other colours are custom global colours.';
        $out['use_divi_variables'] = $dryRun ? null : VariableRefs::enabled(DesignSystem::stored());
        $out['note'] = 'Sizes are fluid clamp() values from the phone to the desktop size of the type scale (viewports ' . FluidSize::PHONE_VW . '-' . FluidSize::DESKTOP_VW . 'px). Examples and starters reference colours and font families only; sizes, spacing and radius stay literal in pages because a number reference in those attributes is not verified (use variable_reference and check on a draft).';
        return $out;
    }

    private static function idArg(array $args): string
    {
        $id = trim((string) ContentTools::strArg($args, 'id'));
        if (preg_match('/^g[cv]id-[A-Za-z0-9_-]{1,80}$/', $id) !== 1) {
            throw new ToolException('"id" must be a gvid-... or gcid-... id from list_variables.');
        }
        return $id;
    }
}
