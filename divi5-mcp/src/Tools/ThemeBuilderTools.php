<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\ThemeBuilder\Conditions;
use Divi5Mcp\ThemeBuilder\Conflicts;
use Divi5Mcp\ThemeBuilder\PlanToken;
use Divi5Mcp\ThemeBuilder\Snapshots;
use Divi5Mcp\ThemeBuilder\TemplatePlan;
use Divi5Mcp\ThemeBuilder\TemplateView;
use Divi5Mcp\ThemeBuilder\ThemeBuilderException;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\Settings;
use Divi5Mcp\Wp\ThemeBuilderSite;
use Divi5Mcp\Wp\ThemeBuilderStore;

/**
 * Theme Builder tools (group "theme_builder"): templates, their assignment conditions and their header/body/footer
 * layouts. A write here changes every page a template applies to at once, so every write needs the current
 * state_hash and the plan_token of a dry run with the same arguments, and is preceded by a snapshot of the whole
 * Theme Builder.
 */
final class ThemeBuilderTools extends AbstractToolProvider
{
    const GROUP = 'theme_builder';
    const READ_CAP = 'edit_theme_options';
    const WRITE_CAP = 'manage_options';
    const POST_CONTENT_MODULES = ['divi/post-content', 'divi/fullwidth-post-content'];

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP)) {
            return [];
        }
        return [[
            'id' => 'theme_builder',
            'title' => '12b. Theme Builder (headers and footers)',
            'order' => 1250,
            'text' => "- The default template is site-wide (every page no other template matches). A template with use_on conditions (describe_conditions) gives specific targets their own header/body/footer; mode \"global\" reuses the default's layout.\n"
                . "- Start a new header or footer from get_design_example kind header_solid, header_transparent, header_split or footer_columns (logo, divi/menu, call to action; footer with contact details from the business profile), fill the REPLACE: texts and save it as the header/footer layout with save_template (dry_run first); read the example's notes for the menu settings to finish in the Visual Builder.\n"
                . "- Layouts are posts: edit them with get_page / update_module on the layout_id from list_templates (a header: logo image + menu module).\n"
                . '- ' . self::CONFIRM_RULE . "\n",
        ]];
    }

    const CONFIRM_RULE = 'Every Theme Builder write changes live pages at once. Before any write (save_template, set_template_enabled, delete_template, restore_theme_builder_version): 1) call list_templates and use its state_hash; 2) call the tool with dry_run: true; 3) show the plan to the human and STOP; 4) only after an explicit yes in the human\'s next message, make the real call with the same arguments plus the plan_token. Never make the real call in the same turn as the dry run. Changes to the default template affect the whole site.';
    const LIMITS = 'Limits: conflicts are only detected for identical condition strings (wider/narrower conditions are reported as overlaps, not conflicts); which of two equal conditions wins is Divi\'s tie-break and is not verified; there is no lock against a simultaneous edit in the Divi Theme Builder screen (the state_hash only catches changes made before the call).';

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'Required. state_hash from your latest list_templates or get_template call. If the Theme Builder changed since, nothing is written.'];
        $templateId = ['type' => 'integer', 'description' => 'ID of the template (from list_templates).'];
        $dry = ['type' => 'boolean', 'description' => 'true = only report what would change and return a plan_token; nothing is written. Always do this first. Only true or false is accepted.'];
        $token = ['type' => 'string', 'description' => 'Required for the real call: the plan_token from the dry run made with exactly the same arguments. Make the real call only after the human said yes to the plan in a later message.'];
        $area = function (string $name) {
            return [
                'type' => 'object',
                'description' => sprintf('What the %1$s area shows. mode: "keep" (unchanged; default), "custom" (this template\'s own %1$s layout: pass layout to create or replace it), "global" (link the default template\'s %1$s layout), "theme" (no override: the theme\'s own %1$s), "none" (hide the %1$s). enabled: optional, false hides the area.', $name) . ($name === 'body' ? ' A custom body layout MUST contain a divi/post-content module, otherwise the pages show no content.' : ' Header and footer layouts may not contain a Post Content module.'),
                'properties' => [
                    'mode' => ['type' => 'string', 'enum' => TemplatePlan::MODES],
                    'layout' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'For mode "custom": list of top-level modules (divi/section objects), same format as create_page.'],
                    'enabled' => ['type' => 'boolean'],
                ],
            ];
        };

        $registry->register(new Tool(
            'list_templates',
            'Lists the Theme Builder: every template with its conditions (raw strings plus a plain explanation and any problem), whether it is enabled or the default (site-wide) template, and for header/body/footer the layout_id, mode (site-wide, global = same as the default template, custom, shared, theme = not overridden, hidden), content_hash and how to edit it. Also conflicts between templates and state_hash, which every Theme Builder write needs. Call this first.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            self::READ_CAP,
            [self::class, 'listTemplates']
        ));

        $registry->register(new Tool(
            'get_template',
            'Reads one Theme Builder template like list_templates does, plus the module outline of each of its layouts (paths and hashes for update_module on the layout_id).',
            ['template_id' => $templateId],
            ['template_id'],
            self::GROUP,
            Tool::RISK_READ,
            self::READ_CAP,
            [self::class, 'getTemplate']
        ));

        $registry->register(new Tool(
            'describe_conditions',
            'Lists every assignment condition a template can use in use_on / exclude_from on this site (Divi\'s vocabulary, with priority and meaning) and ready-made examples: all pages, one page, children of a page, all posts, a category, the blog, archives, the homepage, search, 404. Use it before save_template so you never guess a condition string.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            self::READ_CAP,
            [self::class, 'describeConditions']
        ));

        $registry->register(new Tool(
            'save_template',
            'Creates (no template_id) or updates one Theme Builder template: title, enabled, use_on / exclude_from conditions, and the header, body and footer areas. LIVE SITE: changes apply immediately to every page the template covers (the default template covers the whole site). ' . self::CONFIRM_RULE . ' The dry run returns exactly what would change (meta rows, layouts created or replaced with their outlines, conflicts, SITE-WIDE warnings) and the plan_token; without the matching plan_token nothing is written. Conditions must come from describe_conditions and point at existing objects. A call that changes nothing returns changed: false. A snapshot of the whole Theme Builder is taken before every write (list_theme_builder_versions / restore_theme_builder_version). ' . self::LIMITS,
            [
                'template_id' => ['type' => 'integer', 'description' => 'Template to change (a positive ID from list_templates). Leave out to create a new template.'],
                'default' => ['type' => 'boolean', 'description' => 'New templates only: true creates THE default (site-wide) template, when there is none yet.'],
                'title' => ['type' => 'string', 'description' => 'Template title shown in the Theme Builder ("" = Divi generates one from the conditions).'],
                'enabled' => ['type' => 'boolean', 'description' => 'false disables the template (the default template cannot be disabled).'],
                'use_on' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Conditions where the template applies (replaces the list). See describe_conditions.'],
                'exclude_from' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Conditions where it never applies (replaces the list).'],
                'header' => $area('header'),
                'body' => $area('body'),
                'footer' => $area('footer'),
                'dry_run' => $dry,
                'plan_token' => $token,
                'expected_state_hash' => $hash,
            ],
            ['expected_state_hash'],
            self::GROUP,
            Tool::RISK_WRITE,
            self::WRITE_CAP,
            [self::class, 'saveTemplate']
        ));

        $registry->register(new Tool(
            'set_template_enabled',
            'Enables or disables one Theme Builder template (live at once on every page it applies to). The default template cannot be disabled here. ' . self::CONFIRM_RULE . ' The dry run says which pages the template applies to and what changes.',
            ['template_id' => $templateId, 'enabled' => ['type' => 'boolean', 'description' => 'true or false (nothing else is accepted).'], 'dry_run' => $dry, 'plan_token' => $token, 'expected_state_hash' => $hash],
            ['template_id', 'enabled', 'expected_state_hash'],
            self::GROUP,
            Tool::RISK_WRITE,
            self::WRITE_CAP,
            [self::class, 'setTemplateEnabled']
        ));

        $registry->register(new Tool(
            'delete_template',
            'Moves a Theme Builder template to the trash and removes it from the Theme Builder; its own layouts go to the trash too, layouts another template still uses are kept. The default template cannot be deleted. Refused when the site\'s trash is switched off (EMPTY_TRASH_DAYS 0), because WordPress would then delete permanently. ' . self::CONFIRM_RULE . ' The dry run lists the pages the template applies to and which layouts are trashed or kept. Undo with restore_theme_builder_version.',
            ['template_id' => $templateId, 'dry_run' => $dry, 'plan_token' => $token, 'expected_state_hash' => $hash],
            ['template_id', 'expected_state_hash'],
            self::GROUP,
            Tool::RISK_WRITE,
            self::WRITE_CAP,
            [self::class, 'deleteTemplate']
        ));

        $registry->register(new Tool(
            'list_theme_builder_versions',
            'Lists the saved states of the whole Theme Builder (newest first, at most 30), one taken before every write by this server: index, time, user_id, the tool that made the change, and the state_hash of that state. Use the index with restore_theme_builder_version.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            self::READ_CAP,
            [self::class, 'listVersions']
        ));

        $registry->register(new Tool(
            'restore_theme_builder_version',
            'Puts the Theme Builder back to a saved state: template list, every template\'s settings and conditions, and the content of their layouts (from the recorded revisions). The current state is saved first, so a restore can be undone. Reports anything that could not be restored; an area whose layout no longer exists (or is not published) is set to "not overridden" and listed under unrestored. Refused when it would trash templates while the site\'s trash is switched off. Call list_theme_builder_versions first. ' . self::CONFIRM_RULE,
            ['index' => ['type' => 'integer', 'description' => 'index from list_theme_builder_versions (0 = the state before the most recent change).'], 'dry_run' => $dry, 'plan_token' => $token, 'expected_state_hash' => $hash],
            ['index', 'expected_state_hash'],
            self::GROUP,
            Tool::RISK_WRITE,
            self::WRITE_CAP,
            [self::class, 'restoreVersion']
        ));
    }

    // ----------------------------------------------------------------- read tools

    public static function listTemplates(array $args): array
    {
        $state = ThemeBuilderStore::state();
        $views = ThemeBuilderStore::views($state);
        $ctx = new ThemeBuilderSite();
        $templates = [];
        foreach ($views as $view) {
            $templates[] = self::describe($view, $views, $state, $ctx, false);
        }
        $out = [
            'container_id' => $state['container_id'] > 0 ? $state['container_id'] : null,
            'state_hash' => ThemeBuilderStore::hashOf($state),
            'template_count' => count($templates),
            'templates' => $templates,
            'conflicts' => self::allConflicts($views),
            'priority_rule' => Conditions::PRIORITY_RULE,
            'warnings' => self::stateWarnings($state),
        ];
        if (count($templates) === 0) {
            $out['note'] = 'There are no Theme Builder templates: the theme\'s own header and footer show everywhere. To create a site-wide header/footer: save_template {default: true, header: {mode: "custom", layout: [...]}, footer: {...}, dry_run: true, expected_state_hash}.';
        }
        return $out;
    }

    public static function getTemplate(array $args): array
    {
        $state = ThemeBuilderStore::state();
        $views = ThemeBuilderStore::views($state);
        $view = self::findView($views, ContentTools::intArg($args, 'template_id', 0));
        $out = self::describe($view, $views, $state, new ThemeBuilderSite(), true);
        $out['state_hash'] = ThemeBuilderStore::hashOf($state);
        $out['conflicts'] = Conflicts::find($views, $view);
        return $out;
    }

    public static function describeConditions(array $args): array
    {
        $vocabulary = [];
        foreach (Conditions::VOCABULARY as $entry) {
            $vocabulary[] = $entry;
        }
        $postTypes = [];
        try {
            foreach (get_post_types(['public' => true], 'objects') as $name => $object) {
                if ($name === 'attachment') {
                    continue;
                }
                $postTypes[] = ['post_type' => (string) $name, 'label' => (string) $object->label, 'hierarchical' => (bool) $object->hierarchical, 'has_archive' => $name === 'post' || !empty($object->has_archive)];
            }
        } catch (\Throwable $e) {
            $postTypes = [];
        }
        $taxonomies = [];
        try {
            foreach (get_taxonomies(['public' => true, 'show_ui' => true], 'objects') as $name => $object) {
                $taxonomies[] = ['taxonomy' => (string) $name, 'label' => (string) $object->label];
            }
        } catch (\Throwable $e) {
            $taxonomies = [];
        }

        return [
            'vocabulary' => $vocabulary,
            'examples' => [
                ['want' => 'all pages', 'condition' => 'singular:post_type:page:all'],
                ['want' => 'one specific page (ID from list_content)', 'condition' => 'singular:post_type:page:id:{page_id}'],
                ['want' => 'all pages under a parent page (not the parent itself; add the parent with a second condition)', 'condition' => 'singular:post_type:page:children:id:{parent_id}'],
                ['want' => 'all blog posts', 'condition' => 'singular:post_type:post:all'],
                ['want' => 'posts in one category', 'condition' => 'singular:taxonomy:category:term:id:{term_id}'],
                ['want' => 'the archive page of one category', 'condition' => 'archive:taxonomy:category:term:id:{term_id}'],
                ['want' => 'the blog (posts page)', 'condition' => 'archive:post_type:post'],
                ['want' => 'every archive', 'condition' => 'archive:all'],
                ['want' => 'the homepage', 'condition' => 'homepage'],
                ['want' => 'search results', 'condition' => 'search'],
                ['want' => 'the 404 page', 'condition' => '404'],
            ],
            'this_site' => ['post_types' => $postTypes, 'taxonomies' => $taxonomies, 'woocommerce_active' => class_exists('WooCommerce')],
            'divi_reported' => self::diviConditionIds(),
            'rules' => [
                'Write IDs as plain numbers; the object must exist (pages/posts not in the trash, terms in that taxonomy).',
                'The default template takes no conditions: it applies wherever no other template matches.',
                'exclude_from beats use_on within one template.',
            ],
            'priority_rule' => Conditions::PRIORITY_RULE,
        ];
    }

    /** Divi's own flat list of setting IDs, when its function exists; ids this tool does not know are listed separately. */
    private static function diviConditionIds(): array
    {
        if (!function_exists('et_theme_builder_get_flat_template_settings_options')) {
            return ['available' => false, 'note' => 'Divi\'s list of conditions could not be read in this request (et_theme_builder_get_flat_template_settings_options does not exist); the vocabulary above is from the Divi 5.18 source.'];
        }
        try {
            $flat = call_user_func('et_theme_builder_get_flat_template_settings_options');
        } catch (\Throwable $e) {
            return ['available' => false, 'note' => 'Divi\'s list of conditions failed to load: ' . $e->getMessage()];
        }
        $ids = [];
        $unknown = [];
        foreach ((array) $flat as $id => $setting) {
            $id = (string) $id;
            $ids[] = $id;
            $probe = substr($id, -1) === ':' ? $id . '1' : $id;
            if (Conditions::parse($probe) === null) {
                $unknown[] = $id;
            }
        }
        return ['available' => true, 'count' => count($ids), 'ids' => array_slice($ids, 0, 100), 'unknown_to_this_tool' => $unknown];
    }

    // ----------------------------------------------------------------- write tools

    public static function saveTemplate(array $args, $raw = null): array
    {
        ThemeBuilderStore::assertCanWrite();
        $state = ThemeBuilderStore::state();
        $stateHash = ThemeBuilderStore::hashOf($state);
        ThemeBuilderStore::assertHash(ContentTools::strArg($args, 'expected_state_hash'), $stateHash);
        $dryRun = self::dryRunArg($args);
        $views = ThemeBuilderStore::views($state);

        $current = null;
        if (array_key_exists('template_id', $args) && $args['template_id'] !== null) {
            $tid = $args['template_id'];
            if (!(is_int($tid) || (is_string($tid) && preg_match('/^[1-9][0-9]*\z/', $tid) === 1)) || (int) $tid <= 0) {
                throw new ToolException(sprintf('"template_id" must be the positive ID of an existing template from list_templates (got %s). Leave it out to create a new template. Nothing was changed.', self::show($tid)));
            }
            $current = self::findView($views, (int) $tid);
            if (array_key_exists('default', $args)) {
                throw new ToolException('"default" can only be given when creating a template. Leave it out to change an existing one.');
            }
        }

        $request = self::request($args, $raw);
        $ctx = new ThemeBuilderSite();
        $problems = [];
        foreach (['use_on', 'exclude_from'] as $key) {
            foreach ((array) (isset($request[$key]) ? $request[$key] : []) as $condition) {
                $problem = Conditions::validate((string) $condition, $ctx);
                if ($problem !== null) {
                    $problems[] = $key . ': ' . $problem;
                }
            }
        }
        if (count($problems) > 0) {
            throw new ToolException("The conditions are not valid:\n- " . implode("\n- ", $problems) . "\nNothing was changed.");
        }

        $layouts = [];
        $warnings = [];
        foreach (TemplateView::AREAS as $area) {
            if (empty($request['areas'][$area]['has_layout'])) {
                continue;
            }
            $layouts[$area] = self::prepareLayout($area, ContentTools::rawArg($raw, $args, $area), $warnings);
        }

        try {
            $plan = TemplatePlan::build($current, $request, $views);
        } catch (ThemeBuilderException $e) {
            throw new ToolException($e->getMessage() . ' Nothing was changed.');
        }

        $needsDefault = $current === null && !$plan['view']['default'] && TemplateView::defaultOf($views) === null;
        $conflicts = Conflicts::find($views, $plan['view']);
        foreach ($conflicts['conflicts'] as $c) {
            $warnings[] = $c['message'];
        }
        $changes = TemplatePlan::diff($current === null ? [] : $state['templates'][(string) $current['id']]['meta'], $plan['meta']);
        $titleChange = $current !== null && (string) $plan['view']['title'] !== (string) $current['title'];
        $writesLayouts = false;
        foreach ($plan['layouts'] as $l) {
            if ($l['action'] === 'create' || $l['action'] === 'update') {
                $writesLayouts = true;
            }
        }
        if ($current !== null && count($changes) === 0 && !$writesLayouts && !$titleChange) {
            return [
                'changed' => false,
                'saved' => false,
                'dry_run' => $dryRun,
                'template_id' => (int) $current['id'],
                'note' => 'Nothing to change: the template already looks like this. Nothing was written and no snapshot was taken.',
                'warnings' => $warnings,
                'state_hash' => $stateHash,
            ];
        }

        // The same checks as the real write, so a dry run never promises what the write would refuse.
        ThemeBuilderStore::assertNoPendingDiviSave($state);
        foreach ($plan['layouts'] as $area => $l) {
            if ($l['action'] === 'update') {
                $post = get_post((int) $l['layout_id']);
                if (!$post || !current_user_can('edit_post', $post->ID)) {
                    throw new ToolException(sprintf('Layout %d (%s) cannot be edited by the connected user. Nothing was changed.', (int) $l['layout_id'], $area));
                }
                PageStore::assertRevisionsKept($post);
            }
        }

        $layoutPlan = [];
        foreach ($plan['layouts'] as $area => $l) {
            $layoutPlan[$area] = ['mode' => $l['mode'], 'action' => $l['action'], 'layout_id' => $l['layout_id'], 'enabled' => $l['enabled']];
            if ($l['action'] === 'update') {
                $lid = (int) $l['layout_id'];
                $layoutPlan[$area]['note'] = sprintf('Layout %d is replaced by the given modules; its current content stays in the snapshot.', $lid);
                $layoutPlan[$area]['current_content_hash'] = isset($state['layouts'][(string) $lid]) ? $state['layouts'][(string) $lid]['hash'] : ThemeBuilderStore::layoutInfo($lid)['hash'];
                $layoutPlan[$area]['current_outline'] = self::outlineOf($lid);
                $layoutPlan[$area]['new_outline'] = $layouts[$area]->outline(false);
            } elseif ($l['action'] === 'create') {
                $layoutPlan[$area]['note'] = 'A new ' . TemplateView::LAYOUT_TYPES[$area] . ' post is created for this template.';
                $layoutPlan[$area]['new_outline'] = $layouts[$area]->outline(false);
                $curId = $current !== null ? (int) $current['layouts'][$area]['id'] : 0;
                $others = $curId > 0 ? TemplateView::referencesTo($views, $curId, (int) $current['id']) : [];
                if (count($others) > 0) {
                    $layoutPlan[$area]['note'] .= sprintf(' Layout %d is shared with template(s) %s, so it is NOT changed: this template gets its own copy (a fork) with the given modules, and the other template(s) keep layout %d.', $curId, implode(', ', $others), $curId);
                }
            } elseif ($l['action'] === 'link') {
                $layoutPlan[$area]['note'] = sprintf('Uses the default template\'s %s layout %d (shared: editing it changes both).', $area, $l['layout_id']);
            }
        }
        if ($plan['view']['default']) {
            $warnings = array_merge($warnings, self::siteWideWarnings($current, $plan['layouts']));
        }
        $planned = [
            'template' => $current === null ? 'new template' : 'template ' . $current['id'],
            'meta_changes' => $changes,
            'layouts' => $layoutPlan,
            'container' => $current === null ? 'the new template is added to the Theme Builder (one _et_template row)' : 'unchanged',
            'applies_to' => self::appliesTo($plan['view'], $ctx),
        ];
        if ($titleChange) {
            $planned['title'] = [
                'from' => (string) $current['title'],
                'to' => (string) $plan['view']['title'],
                'note' => 'Renaming a template: Divi may also retitle the template\'s layouts to the new title (seen in the Divi source; not verified on a live site).',
            ];
        }
        if ($needsDefault) {
            $planned['also'] = 'There is no default template yet: an empty default template (theme header and footer, no change to other pages) is created first, as Divi itself does.';
        }

        if ($dryRun) {
            return [
                'dry_run' => true,
                'saved' => false,
                'planned' => $planned,
                'conflicts' => $conflicts['conflicts'],
                'overlaps' => $conflicts['overlaps'],
                'warnings' => $warnings,
                'state_hash' => $stateHash,
                'plan_token' => PlanToken::of($stateHash, $args),
                'next_step' => self::CONFIRM_RULE,
            ];
        }
        self::assertPlanToken('save_template', $args, $stateHash);

        $staleBackup = ThemeBuilderStore::backupIsStale($state);
        $snap = ThemeBuilderStore::snapshot($state, 'save_template');
        $warnings = array_merge($warnings, $snap['warnings']);

        $done = ['divi_helpers' => []];
        $written = [];
        $layoutReports = [];
        $caches = null;
        try {
            $cid = ThemeBuilderStore::containerId(true);
            if ($needsDefault) {
                $default = TemplatePlan::build(null, ['default' => true], []);
                $stored = ThemeBuilderStore::storeTemplate(null, '', self::resolveNew($default['meta'], []));
                ThemeBuilderStore::attach($cid, $stored['id']);
                $done['created_default_template_id'] = $stored['id'];
                $written[] = 'created default template ' . $stored['id'];
                $warnings = array_merge($warnings, $stored['notes']);
            }

            $title = $plan['view']['title'];
            $newIds = [];
            foreach ($plan['layouts'] as $area => $l) {
                if ($l['action'] === 'create') {
                    $created = ThemeBuilderStore::createLayout($area, ($title !== '' ? $title : 'Theme Builder') . ' ' . ucfirst($area) . ' Layout');
                    $done['divi_helpers']['insert_layout_' . $area] = $created['via'];
                    $post = get_post($created['id']);
                    try {
                        $report = PageStore::save($post, $layouts[$area], Layout::fromContent((string) $post->post_content));
                    } catch (\Throwable $e) {
                        wp_delete_post($created['id'], true);
                        throw new ToolException(sprintf('The %s layout could not be saved (%s); the new empty layout post was removed.', $area, $e->getMessage()));
                    }
                    $newIds[$area] = $created['id'];
                    $written[] = sprintf('created %s layout %d', $area, $created['id']);
                    $layoutReports[$area] = self::layoutReport($area, $created['id'], 'created', $report);
                } elseif ($l['action'] === 'update') {
                    $loaded = PageStore::load((int) $l['layout_id']);
                    $report = PageStore::save($loaded['post'], $layouts[$area], $loaded['layout']);
                    $written[] = sprintf('replaced the content of %s layout %d', $area, (int) $l['layout_id']);
                    ThemeBuilderStore::markDivi5((int) $l['layout_id']);
                    $layoutReports[$area] = self::layoutReport($area, (int) $l['layout_id'], 'replaced', $report);
                }
            }

            $stored = ThemeBuilderStore::storeTemplate($current === null ? null : (int) $current['id'], $title, self::resolveNew($plan['meta'], $newIds));
            $written[] = 'stored template ' . $stored['id'];
            $done['divi_helpers']['store_template'] = $stored['via'];
            $warnings = array_merge($warnings, $stored['notes']);
            ThemeBuilderStore::attach($cid, $stored['id']);
            if ($staleBackup) {
                ThemeBuilderStore::dropBackup($cid);
            }
        } catch (\Throwable $e) {
            $message = $e instanceof ToolException ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage();
            throw new ToolException(sprintf(
                "save_template stopped part-way: %s\nAlready written: %s.\nThe state from before this call is Theme Builder version 0. To undo: call list_templates, then restore_theme_builder_version {index: 0} (dry run first, then with the plan_token).",
                $message,
                count($written) > 0 ? implode('; ', $written) : 'nothing (only the snapshot was taken)'
            ));
        } finally {
            $caches = ThemeBuilderStore::clearCaches();
        }

        $after = ThemeBuilderStore::state();
        return [
            'saved' => true,
            'changed' => true,
            'template_id' => $stored['id'],
            'applied' => $planned,
            'layouts' => $layoutReports,
            'conflicts' => $conflicts['conflicts'],
            'overlaps' => $conflicts['overlaps'],
            'warnings' => $warnings,
            'caches' => $caches,
            'writer' => $done,
            'state_hash' => ThemeBuilderStore::hashOf($after),
            'undo' => 'restore_theme_builder_version {index: 0} brings back the state from before this call (dry run first).',
            'next_step' => 'Open get_preview_link for a page this template applies to and check the header, body and footer at desktop and phone width.',
        ];
    }

    public static function setTemplateEnabled(array $args): array
    {
        ThemeBuilderStore::assertCanWrite();
        $state = ThemeBuilderStore::state();
        $stateHash = ThemeBuilderStore::hashOf($state);
        ThemeBuilderStore::assertHash(ContentTools::strArg($args, 'expected_state_hash'), $stateHash);
        $dryRun = self::dryRunArg($args);
        $enabled = self::strictBool($args, 'enabled', null);
        if ($enabled === null) {
            throw new ToolException('"enabled" is required: true or false.');
        }
        $views = ThemeBuilderStore::views($state);
        $view = self::findView($views, ContentTools::intArg($args, 'template_id', 0));
        if ($view['default'] && !$enabled) {
            throw new ToolException('The default template (site-wide header/footer) cannot be disabled through this tool: that changes every page at once. Change its areas with save_template instead. Nothing was changed.');
        }
        $warnings = [];
        if ($enabled) {
            $candidate = $view;
            $candidate['enabled'] = true;
            foreach (Conflicts::find($views, $candidate)['conflicts'] as $c) {
                $warnings[] = $c['message'];
            }
        }
        $changes = TemplatePlan::diff($state['templates'][(string) $view['id']]['meta'], ['_et_enabled' => [$enabled ? '1' : '0']]);
        if (count($changes) === 0) {
            return ['changed' => false, 'dry_run' => $dryRun, 'template_id' => $view['id'], 'enabled' => $enabled, 'note' => 'The template already is ' . ($enabled ? 'enabled' : 'disabled') . '. Nothing was written.', 'warnings' => $warnings, 'state_hash' => $stateHash];
        }
        ThemeBuilderStore::assertNoPendingDiviSave($state);
        $on = $view;
        $on['enabled'] = true;
        $ctx = new ThemeBuilderSite();
        $planned = [
            'template' => sprintf('template %d "%s"', $view['id'], $view['title']),
            'enabled' => ['from' => !$enabled, 'to' => $enabled],
            'applies_to' => self::appliesTo($on, $ctx),
            'effect' => $enabled
                ? 'These pages get this template\'s header/body/footer again (unless a template with a higher-priority condition matches).'
                : 'These pages fall back to another matching template, or to the default (site-wide) template.',
            'meta_changes' => $changes,
        ];
        if ($dryRun) {
            return [
                'dry_run' => true,
                'changed' => false,
                'planned' => $planned,
                'warnings' => $warnings,
                'state_hash' => $stateHash,
                'plan_token' => PlanToken::of($stateHash, $args),
                'next_step' => self::CONFIRM_RULE,
            ];
        }
        self::assertPlanToken('set_template_enabled', $args, $stateHash);
        $snap = ThemeBuilderStore::snapshot($state, 'set_template_enabled');
        try {
            ThemeBuilderStore::applyChanges((int) $view['id'], $changes);
        } finally {
            $caches = ThemeBuilderStore::clearCaches();
        }
        return [
            'changed' => true,
            'template_id' => $view['id'],
            'enabled' => $enabled,
            'applied' => $planned,
            'meta_changes' => $changes,
            'warnings' => array_merge($warnings, $snap['warnings']),
            'caches' => $caches,
            'state_hash' => ThemeBuilderStore::hashOf(ThemeBuilderStore::state()),
            'undo' => 'restore_theme_builder_version {index: 0} (dry run first)',
        ];
    }

    public static function deleteTemplate(array $args): array
    {
        ThemeBuilderStore::assertCanWrite();
        $state = ThemeBuilderStore::state();
        $stateHash = ThemeBuilderStore::hashOf($state);
        ThemeBuilderStore::assertHash(ContentTools::strArg($args, 'expected_state_hash'), $stateHash);
        $dryRun = self::dryRunArg($args);
        $views = ThemeBuilderStore::views($state);
        $view = self::findView($views, ContentTools::intArg($args, 'template_id', 0));
        if ($view['default']) {
            throw new ToolException('The default template (site-wide header/footer) cannot be deleted through this tool. Change its areas with save_template instead. Nothing was changed.');
        }
        if (!current_user_can('delete_post', (int) $view['id'])) {
            throw new ToolException(sprintf('The connected WordPress user may not delete template %d. Nothing was changed.', $view['id']));
        }
        ThemeBuilderStore::assertNoPendingDiviSave($state);
        ThemeBuilderStore::assertTrashEnabled('delete_template');

        $layoutPlan = [];
        foreach (TemplateView::AREAS as $area) {
            $lid = (int) $view['layouts'][$area]['id'];
            if ($lid <= 0) {
                continue;
            }
            $users = TemplateView::referencesTo($views, $lid, (int) $view['id']);
            if (count($users) > 0) {
                $layoutPlan[$area] = ['layout_id' => $lid, 'action' => 'kept', 'reason' => 'still used by template(s) ' . implode(', ', $users)];
            } elseif (!current_user_can('delete_post', $lid)) {
                $layoutPlan[$area] = ['layout_id' => $lid, 'action' => 'kept', 'reason' => 'the connected user may not delete it'];
            } else {
                $layoutPlan[$area] = ['layout_id' => $lid, 'action' => 'trashed'];
            }
        }
        $planned = [
            'template' => sprintf('template %d "%s" is removed from the Theme Builder and moved to the trash', $view['id'], $view['title']),
            'applies_to' => self::appliesTo($view, new ThemeBuilderSite()),
            'effect' => 'These pages fall back to another matching template, or to the default (site-wide) template.',
            'layouts' => $layoutPlan,
        ];
        if ($dryRun) {
            return [
                'dry_run' => true,
                'deleted' => false,
                'planned' => $planned,
                'state_hash' => $stateHash,
                'plan_token' => PlanToken::of($stateHash, $args),
                'next_step' => self::CONFIRM_RULE,
            ];
        }
        self::assertPlanToken('delete_template', $args, $stateHash);

        $staleBackup = ThemeBuilderStore::backupIsStale($state);
        $snap = ThemeBuilderStore::snapshot($state, 'delete_template');
        $cid = (int) $state['container_id'];
        $layouts = [];
        try {
            ThemeBuilderStore::detach($cid, (int) $view['id']);
            $trashed = wp_trash_post((int) $view['id']);
            foreach ($layoutPlan as $area => $p) {
                if ($p['action'] === 'trashed' && !wp_trash_post((int) $p['layout_id'])) {
                    $p = ['layout_id' => $p['layout_id'], 'action' => 'kept', 'reason' => 'could not be moved to the trash'];
                }
                $layouts[$area] = $p;
            }
            if ($staleBackup) {
                ThemeBuilderStore::dropBackup($cid);
            }
        } finally {
            $caches = ThemeBuilderStore::clearCaches();
        }
        return [
            'deleted' => true,
            'template_id' => $view['id'],
            'template_trashed' => (bool) $trashed,
            'layouts' => $layouts,
            'warnings' => $snap['warnings'],
            'caches' => $caches,
            'state_hash' => ThemeBuilderStore::hashOf(ThemeBuilderStore::state()),
            'undo' => 'restore_theme_builder_version {index: 0} brings the template and its layouts back (dry run first).',
        ];
    }

    public static function listVersions(array $args): array
    {
        $state = ThemeBuilderStore::state();
        return [
            'current_state_hash' => ThemeBuilderStore::hashOf($state),
            'versions' => Snapshots::summary(ThemeBuilderStore::versions()),
            'max' => Snapshots::MAX,
        ];
    }

    public static function restoreVersion(array $args): array
    {
        ThemeBuilderStore::assertCanWrite();
        $state = ThemeBuilderStore::state();
        $stateHash = ThemeBuilderStore::hashOf($state);
        ThemeBuilderStore::assertHash(ContentTools::strArg($args, 'expected_state_hash'), $stateHash);
        $dryRun = self::dryRunArg($args);
        if (!isset($args['index']) || !is_numeric($args['index'])) {
            throw new ToolException('"index" is required: a number from list_theme_builder_versions.');
        }
        try {
            $entry = Snapshots::entry(ThemeBuilderStore::versions(), (int) $args['index']);
        } catch (ThemeBuilderException $e) {
            throw new ToolException($e->getMessage());
        }
        $target = $entry['state'];
        ThemeBuilderStore::assertNoPendingDiviSave($state);

        $cid = (int) $target['container_id'] > 0 ? (int) $target['container_id'] : (int) $state['container_id'];
        $containerGone = $cid > 0 && !get_post($cid);
        $rows = $containerGone ? [] : ThemeBuilderStore::templateRows($cid);
        $removed = array_values(array_diff($rows, $target['template_ids']));
        if (count($removed) > 0) {
            ThemeBuilderStore::assertTrashEnabled('restore_theme_builder_version (it removes templates created after that version)');
        }

        if ($dryRun) {
            return [
                'dry_run' => true,
                'restored' => false,
                'planned' => self::restorePlan($state, $entry, $removed, $containerGone ? $cid : 0),
                'state_hash' => $stateHash,
                'plan_token' => PlanToken::of($stateHash, $args),
                'next_step' => self::CONFIRM_RULE,
            ];
        }
        self::assertPlanToken('restore_theme_builder_version', $args, $stateHash);

        $staleBackup = ThemeBuilderStore::backupIsStale($state);
        $snap = ThemeBuilderStore::snapshot($state, 'restore_theme_builder_version');
        $restored = [];
        $unrestored = [];
        try {
            if ($containerGone) {
                $unrestored[] = sprintf('The Theme Builder container %d no longer exists; a new one is used.', $cid);
                $cid = 0;
            }
            if ($cid <= 0 && count($target['template_ids']) > 0) {
                $cid = ThemeBuilderStore::containerId(true);
            }

            // Template rows added later: removed singly.
            foreach (array_diff(ThemeBuilderStore::templateRows($cid), $target['template_ids']) as $tid) {
                ThemeBuilderStore::detach($cid, (int) $tid);
                if (wp_trash_post((int) $tid)) {
                    $restored[] = sprintf('template %d (created later) removed from the Theme Builder and moved to the trash', $tid);
                } else {
                    $restored[] = sprintf('template %d (created later) removed from the Theme Builder', $tid);
                }
            }

            // Layouts first, so the templates below only point at layouts that exist and are published.
            foreach ($target['layouts'] as $lid => $l) {
                self::restoreLayout((int) $lid, $l, $restored, $unrestored);
            }

            foreach ($target['templates'] as $tid => $t) {
                $tid = (int) $tid;
                if (!empty($t['missing'])) {
                    continue;
                }
                $post = get_post($tid);
                if (!$post) {
                    $unrestored[] = sprintf('template %d no longer exists (deleted permanently); it cannot be brought back', $tid);
                    continue;
                }
                self::restorePostStatus($post, (string) $t['status'], 'template', $restored, $unrestored);
                if ((string) $post->post_title !== (string) $t['title']) {
                    wp_update_post(wp_slash(['ID' => $tid, 'post_title' => (string) $t['title']]));
                }
                self::restoreMeta($tid, self::withoutLostLayouts($tid, $t['meta'], $unrestored));
                $restored[] = sprintf('template %d settings and conditions', $tid);
            }
            foreach (array_diff($target['template_ids'], ThemeBuilderStore::templateRows($cid)) as $tid) {
                if (get_post((int) $tid)) {
                    ThemeBuilderStore::attach($cid, (int) $tid);
                }
            }
            if ($staleBackup) {
                ThemeBuilderStore::dropBackup($cid);
            }
        } catch (\Throwable $e) {
            throw new ToolException(sprintf(
                "restore_theme_builder_version stopped part-way: %s\nAlready restored: %s.\nThe state from before this restore is Theme Builder version 0.",
                $e->getMessage(),
                count($restored) > 0 ? implode('; ', $restored) : 'nothing'
            ));
        } finally {
            $caches = ThemeBuilderStore::clearCaches();
        }

        $after = ThemeBuilderStore::state();
        $afterHash = ThemeBuilderStore::hashOf($after);
        return [
            'restored_index' => (int) $args['index'],
            'restored' => $restored,
            'unrestored' => $unrestored,
            // An empty Theme Builder may come back with its (now empty) container still present.
            'complete' => count($unrestored) === 0 && ($afterHash === $entry['state_hash'] || (count($target['template_ids']) === 0 && count($after['template_ids']) === 0)),
            'state_hash' => $afterHash,
            'target_state_hash' => $entry['state_hash'],
            'warnings' => $snap['warnings'],
            'caches' => $caches,
            'undo' => 'The state from before this restore is now version 0.',
        ];
    }

    /**
     * What a restore would do, without writing.
     *
     * @param int[] $removed template IDs that the restore removes
     */
    private static function restorePlan(array $state, array $entry, array $removed, int $goneContainer): array
    {
        $target = $entry['state'];
        $ctx = new ThemeBuilderSite();
        $templates = [];
        foreach ($removed as $tid) {
            $post = get_post((int) $tid);
            $templates[] = ['template_id' => (int) $tid, 'title' => $post ? (string) $post->post_title : '', 'action' => 'removed from the Theme Builder and moved to the trash (it was created after that version)'];
        }
        $areasReset = [];
        foreach ($target['templates'] as $tid => $t) {
            $tid = (int) $tid;
            if (!empty($t['missing'])) {
                continue;
            }
            $post = get_post($tid);
            if (!$post) {
                $templates[] = ['template_id' => $tid, 'title' => (string) $t['title'], 'action' => 'cannot be brought back (deleted permanently)'];
                continue;
            }
            $now = isset($state['templates'][(string) $tid]) && empty($state['templates'][(string) $tid]['missing']) ? $state['templates'][(string) $tid]['meta'] : ThemeBuilderStore::etMeta($tid);
            $item = [
                'template_id' => $tid,
                'title' => (string) $t['title'],
                'action' => in_array($tid, $state['template_ids'], true) ? 'settings put back' : 'brought back into the Theme Builder',
                'applies_to' => self::appliesTo(TemplateView::fromMeta($tid, (string) $t['title'], (string) $t['status'], $t['meta']), $ctx),
                'meta_changes' => TemplatePlan::diff($now, $t['meta']),
            ];
            if ((string) $post->post_status !== (string) $t['status']) {
                $item['status'] = ['from' => (string) $post->post_status, 'to' => (string) $t['status']];
            }
            if ((string) $post->post_title !== (string) $t['title']) {
                $item['title_change'] = ['from' => (string) $post->post_title, 'to' => (string) $t['title']];
            }
            $templates[] = $item;
            foreach (TemplateView::AREAS as $area) {
                $lid = (int) (isset($t['meta']['_et_' . $area . '_layout_id'][0]) ? $t['meta']['_et_' . $area . '_layout_id'][0] : 0);
                if ($lid <= 0) {
                    continue;
                }
                $lp = get_post($lid);
                $willPublish = $lp && (string) $lp->post_type === TemplateView::LAYOUT_TYPES[$area]
                    && ((string) $lp->post_status === 'publish' || (isset($target['layouts'][(string) $lid]['status']) && $target['layouts'][(string) $lid]['status'] === 'publish'));
                if (!$willPublish) {
                    $areasReset[] = sprintf('template %d %s: layout %d no longer exists or is not published; the area will be set to "not overridden" (the theme\'s own %s shows there) and reported under unrestored', $tid, $area, $lid, $area);
                }
            }
        }
        $layouts = [];
        foreach ($target['layouts'] as $lid => $l) {
            $lid = (int) $lid;
            if ($l['status'] === 'missing') {
                continue;
            }
            $now = ThemeBuilderStore::layoutInfo($lid);
            if ($now['status'] === 'missing') {
                $layouts[] = ['layout_id' => $lid, 'action' => 'cannot be restored (deleted permanently)'];
                continue;
            }
            $item = ['layout_id' => $lid];
            if ($now['status'] !== $l['status']) {
                $item['status'] = ['from' => $now['status'], 'to' => $l['status']];
            }
            if ($now['hash'] !== $l['hash']) {
                $item['content'] = ['from_content_hash' => $now['hash'], 'to_content_hash' => $l['hash'], 'from_revision' => isset($l['revision_id']) ? $l['revision_id'] : null];
            }
            if (count($item) > 1) {
                $layouts[] = $item;
            }
        }
        $out = [
            'version' => ['time' => $entry['time'], 'reason' => $entry['reason'], 'state_hash' => $entry['state_hash']],
            'templates' => $templates,
            'layouts' => $layouts,
            'areas_reset' => $areasReset,
        ];
        if ($goneContainer > 0) {
            $out['container'] = sprintf('The Theme Builder container %d no longer exists; a new one is used.', $goneContainer);
        }
        return $out;
    }

    /**
     * Brings one layout back to its recorded status and content (from the recorded revision).
     *
     * @param string[] $restored
     * @param string[] $unrestored
     */
    private static function restoreLayout(int $lid, array $l, array &$restored, array &$unrestored): void
    {
        if ($l['status'] === 'missing') {
            return;
        }
        $post = get_post($lid);
        if (!$post) {
            $unrestored[] = sprintf('layout %d no longer exists (deleted permanently)', $lid);
            return;
        }
        self::restorePostStatus($post, (string) $l['status'], 'layout', $restored, $unrestored);
        $now = ThemeBuilderStore::layoutInfo($lid);
        if ($now['hash'] === $l['hash']) {
            return;
        }
        $rev = isset($l['revision_id']) ? (int) $l['revision_id'] : 0;
        $revision = $rev > 0 ? get_post($rev) : null;
        if (!$revision || (int) $revision->post_parent !== $lid || ThemeBuilderStore::contentHash((string) $revision->post_content) !== $l['hash']) {
            $unrestored[] = sprintf('layout %d content: no matching revision was recorded or it was removed (content_hash should be %s, is %s)', $lid, $l['hash'], $now['hash']);
            return;
        }
        try {
            PageStore::restorePoint(get_post($lid));
        } catch (\Throwable $e) {
            // the snapshot already holds the current state
        }
        wp_restore_post_revision($rev);
        clean_post_cache($lid);
        if (ThemeBuilderStore::layoutInfo($lid)['hash'] === $l['hash']) {
            $restored[] = sprintf('layout %d content', $lid);
        } else {
            $unrestored[] = sprintf('layout %d content: WordPress stored different content than the revision', $lid);
        }
    }

    /**
     * A template area that points at a layout that is gone or not published is set to id 0, enabled 1 (not
     * overridden), instead of writing an ID Divi would ignore.
     *
     * @param string[] $unrestored
     */
    private static function withoutLostLayouts(int $tid, array $meta, array &$unrestored): array
    {
        foreach (TemplateView::AREAS as $area) {
            $key = '_et_' . $area . '_layout_id';
            $lid = (int) (isset($meta[$key][0]) ? $meta[$key][0] : 0);
            if ($lid <= 0) {
                continue;
            }
            $post = get_post($lid);
            if ($post && (string) $post->post_type === TemplateView::LAYOUT_TYPES[$area] && (string) $post->post_status === 'publish') {
                continue;
            }
            $meta[$key] = ['0'];
            $meta['_et_' . $area . '_layout_enabled'] = ['1'];
            $unrestored[] = sprintf(
                'template %d %s: layout %d %s, so the area was set to "not overridden" (layout id 0, enabled): the theme\'s own %s shows there. Give the template a %s again with save_template if needed.',
                $tid,
                $area,
                $lid,
                $post ? 'is not published (status "' . $post->post_status . '")' : 'no longer exists',
                $area,
                $area
            );
        }
        return $meta;
    }

    /**
     * SITE-WIDE warnings for every changed area of the default template.
     *
     * @param array|null $current
     * @param array[]    $layouts TemplatePlan layouts
     * @return string[]
     */
    private static function siteWideWarnings(?array $current, array $layouts): array
    {
        $out = [];
        foreach ($layouts as $area => $l) {
            $before = $current !== null ? $current['layouts'][$area] : ['id' => 0, 'enabled' => true];
            $changed = $l['action'] === 'create' || $l['action'] === 'update'
                || (int) $l['layout_id'] !== (int) $before['id'] || (bool) $l['enabled'] !== (bool) $before['enabled'];
            if (!$changed) {
                continue;
            }
            if ($l['mode'] === 'none') {
                $out[] = sprintf('SITE-WIDE: %s mode "none" removes the %s from every page that uses the default template (every page without a template of its own, and templates linked to it).', $area, $area);
            } elseif ($l['mode'] === 'theme') {
                $out[] = sprintf('SITE-WIDE: the default template\'s %s goes back to the theme\'s own %s on every page that uses the default template.', $area, $area);
            } elseif (!$l['enabled']) {
                $out[] = sprintf('SITE-WIDE: the default template\'s %s is hidden on every page that uses the default template.', $area);
            } else {
                $out[] = sprintf('SITE-WIDE: the default template\'s %s changes (%s); every page that uses the default template (every page without a template of its own, and templates linked to it with mode "global") shows the new %s.', $area, $l['action'], $area);
            }
        }
        return $out;
    }

    private static function outlineOf(int $layoutId): array
    {
        $post = get_post($layoutId);
        try {
            return Layout::fromContent($post ? (string) $post->post_content : '')->outline(false);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function dryRunArg(array $args): bool
    {
        return (bool) self::strictBool($args, 'dry_run', false);
    }

    /** A real boolean or "true"/"false"; anything else is refused, never guessed. */
    private static function strictBool(array $args, string $key, ?bool $default): ?bool
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        $value = PlanToken::flag($args[$key]);
        if ($value === null) {
            throw new ToolException(sprintf('"%s" must be true or false (got %s). Nothing was changed.', $key, self::show($args[$key])));
        }
        return $value;
    }

    /** @param mixed $value */
    private static function show($value): string
    {
        $json = json_encode($value);
        return is_string($json) ? (strlen($json) > 40 ? substr($json, 0, 40) . '...' : $json) : gettype($value);
    }

    /** @throws ToolException unless the call carries the plan_token of a dry run with the same arguments and state */
    private static function assertPlanToken(string $tool, array $args, string $stateHash): void
    {
        $given = ContentTools::strArg($args, 'plan_token');
        if ($given === null || $given === '') {
            throw new ToolException(sprintf('%1$s needs a plan_token: dry-run first. Call %1$s with the same arguments and dry_run: true, show the plan to the human and STOP; only after an explicit yes in the human\'s next message repeat the call with the same arguments plus the plan_token from the dry run. Nothing was changed.', $tool));
        }
        if (!PlanToken::matches($given, $stateHash, $args)) {
            throw new ToolException(sprintf('The plan_token does not match this call: the arguments differ from the dry run, or the Theme Builder changed since. Dry-run again: call list_templates, then %s with dry_run: true, show the new plan to the human and wait for a yes. Nothing was changed.', $tool));
        }
    }

    // ----------------------------------------------------------------- helpers

    private static function findView(array $views, int $id): array
    {
        foreach ($views as $view) {
            if ((int) $view['id'] === $id) {
                return $view;
            }
        }
        $ids = array_map(function ($v) {
            return (int) $v['id'];
        }, $views);
        throw new ToolException(sprintf('Template %d is not part of the Theme Builder. Templates: %s. Call list_templates.', $id, count($ids) > 0 ? implode(', ', $ids) : 'none'));
    }

    /** Normalised save_template request (see TemplatePlan). */
    private static function request(array $args, $raw): array
    {
        $request = ['areas' => []];
        if (array_key_exists('title', $args)) {
            if (!is_string($args['title'])) {
                throw new ToolException('"title" must be a string.');
            }
            $request['title'] = sanitize_text_field($args['title']);
        }
        foreach (['enabled', 'default'] as $key) {
            $flag = self::strictBool($args, $key, null);
            if ($flag !== null) {
                $request[$key] = $flag;
            }
        }
        foreach (['use_on', 'exclude_from'] as $key) {
            if (!array_key_exists($key, $args) || $args[$key] === null) {
                continue;
            }
            if (!is_array($args[$key])) {
                throw new ToolException(sprintf('"%s" must be a list of condition strings (see describe_conditions).', $key));
            }
            $list = [];
            foreach ($args[$key] as $condition) {
                if (!is_string($condition) || trim($condition) === '') {
                    throw new ToolException(sprintf('"%s" may only hold non-empty condition strings.', $key));
                }
                $list[] = trim($condition);
            }
            $request[$key] = $list;
        }
        foreach (TemplateView::AREAS as $area) {
            if (!array_key_exists($area, $args) || $args[$area] === null) {
                continue;
            }
            if (!is_array($args[$area])) {
                throw new ToolException(sprintf('"%s" must be an object like {"mode": "custom", "layout": [...]}.', $area));
            }
            $a = $args[$area];
            $request['areas'][$area] = [
                'mode' => isset($a['mode']) && is_string($a['mode']) ? $a['mode'] : 'keep',
                'has_layout' => array_key_exists('layout', $a) && $a['layout'] !== null,
            ];
            $flag = self::strictBool($a, 'enabled', null);
            if ($flag !== null) {
                $request['areas'][$area]['enabled'] = $flag;
            }
        }
        return $request;
    }

    /**
     * Parses and validates one area's layout before anything is written.
     *
     * @param mixed    $rawArea the area object (object-decoded when available)
     * @param string[] $warnings
     */
    private static function prepareLayout(string $area, $rawArea, array &$warnings): Layout
    {
        $spec = $rawArea instanceof \stdClass ? (property_exists($rawArea, 'layout') ? $rawArea->layout : null) : (is_array($rawArea) && isset($rawArea['layout']) ? $rawArea['layout'] : null);
        try {
            $nodes = NodeFactory::listFromSpec($spec);
        } catch (LayoutException $e) {
            throw new ToolException($area . '.layout: ' . $e->getMessage() . ' Nothing was changed.');
        }
        if (count($nodes) === 0) {
            throw new ToolException($area . '.layout is empty. Use mode "none" to hide the area, or "theme" for the theme\'s own one. Nothing was changed.');
        }
        ContentTools::stampBuilderVersion($nodes);
        $layout = Layout::fromContent('');
        $layout->replaceRoots($nodes, true);

        $found = TemplateView::modulesIn($layout->roots(), self::POST_CONTENT_MODULES);
        if ($area === 'body') {
            $registered = self::registeredPostContentModules();
            if (count($registered) === 0) {
                throw new ToolException('A body layout must contain a Post Content module, but this site has none registered (' . implode(', ', self::POST_CONTENT_MODULES) . '). Pages using this template would show no content. Nothing was changed.');
            }
            if (count(array_intersect($found, $registered)) === 0) {
                throw new ToolException('The body layout has no Post Content module (' . implode(' or ', $registered) . '). Pages using this template would show no content of their own, only this layout. Add {"module": "' . $registered[0] . '"} inside a column. Nothing was changed.');
            }
        } elseif (count($found) > 0) {
            throw new ToolException(sprintf('The %s layout contains a Post Content module (%s); Divi only renders it in body layouts. Remove it. Nothing was changed.', $area, implode(', ', $found)));
        }

        $check = PageStore::dryRun($layout, null);
        if (count($check['errors']) > 0) {
            throw new ToolException('The ' . $area . " layout is not valid:\n- " . implode("\n- ", $check['errors']) . "\nNothing was changed.");
        }
        foreach ($check['warnings'] as $w) {
            $warnings[] = $area . ' layout: ' . $w;
        }
        return $layout;
    }

    /** @return string[] */
    private static function registeredPostContentModules(): array
    {
        $out = [];
        try {
            $registry = \WP_Block_Type_Registry::get_instance();
            foreach (self::POST_CONTENT_MODULES as $name) {
                if ($registry->is_registered($name)) {
                    $out[] = $name;
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /** Replaces the "new layout" placeholders with the created IDs. */
    private static function resolveNew(array $meta, array $newIds): array
    {
        foreach (TemplateView::AREAS as $area) {
            $key = '_et_' . $area . '_layout_id';
            if ($meta[$key][0] === TemplatePlan::NEW_LAYOUT) {
                if (!isset($newIds[$area])) {
                    throw new ToolException('Internal error: the new ' . $area . ' layout was not created.');
                }
                $meta[$key] = [(string) $newIds[$area]];
            }
        }
        return $meta;
    }

    private static function layoutReport(string $area, int $id, string $action, array $report): array
    {
        return [
            'layout_id' => $id,
            'action' => $action,
            'content_hash' => $report['content_hash'],
            'restore_revision_id' => $report['restore_revision_id'],
            'stored_identical' => $report['stored_identical'],
            'warnings' => $report['warnings'],
            'edit_with' => sprintf('get_page / update_module with post_id %d', $id),
        ];
    }

    private static function describe(array $view, array $views, array $state, ThemeBuilderSite $ctx, bool $outline): array
    {
        $areas = [];
        foreach (TemplateView::AREAS as $area) {
            $l = $view['layouts'][$area];
            $mode = TemplateView::areaMode($views, $view, $area);
            $entry = [
                'layout_id' => $l['id'] > 0 ? $l['id'] : null,
                'enabled' => $l['enabled'],
                'mode' => $mode,
                'meaning' => self::modeMeaning($mode, $area),
            ];
            if ($l['id'] > 0) {
                $info = isset($state['layouts'][(string) $l['id']]) ? $state['layouts'][(string) $l['id']] : ThemeBuilderStore::layoutInfo($l['id']);
                $users = TemplateView::referencesTo($views, $l['id']);
                $entry['layout_title'] = $info['title'];
                $entry['layout_status'] = $info['status'];
                $entry['content_hash'] = $info['hash'];
                $entry['used_by_templates'] = $users;
                $entry['editable_with'] = sprintf(
                    'get_page / update_module / insert_module / replace_page with post_id %d. Changes are live at once on every page that uses %s.',
                    $l['id'],
                    count($users) > 1 ? 'templates ' . implode(', ', $users) : 'this template'
                );
                if ($info['status'] !== 'publish') {
                    $entry['problem'] = sprintf('Layout %d has status "%s"; Divi stores layout IDs only for published layouts.', $l['id'], $info['status']);
                }
                if ($outline && $info['status'] !== 'missing') {
                    $post = get_post($l['id']);
                    try {
                        $entry['outline'] = Layout::fromContent($post ? (string) $post->post_content : '')->outline(false);
                    } catch (\Throwable $e) {
                        $entry['outline'] = [];
                        $entry['outline_error'] = $e->getMessage();
                    }
                }
            } else {
                $entry['editable_with'] = null;
            }
            $areas[$area] = $entry;
        }
        $conds = function (array $list) use ($ctx) {
            $out = [];
            foreach ($list as $c) {
                $out[] = ['condition' => $c, 'explanation' => Conditions::explain($c, $ctx), 'problem' => Conditions::validate($c, $ctx)];
            }
            return $out;
        };
        return [
            'id' => $view['id'],
            'title' => $view['title'],
            'title_is_generated' => $view['autogenerated_title'],
            'default' => $view['default'],
            'enabled' => $view['enabled'],
            'applies_to' => self::appliesTo($view, $ctx),
            'use_on' => $conds($view['use_on']),
            'exclude_from' => $conds($view['exclude_from']),
            'header' => $areas['header'],
            'body' => $areas['body'],
            'footer' => $areas['footer'],
        ];
    }

    private static function appliesTo(array $view, ThemeBuilderSite $ctx): string
    {
        if (!$view['enabled']) {
            return 'Nothing: the template is disabled.';
        }
        if ($view['default']) {
            return 'Site-wide: every page, post and archive that no other enabled template matches.';
        }
        $parts = [];
        foreach ($view['use_on'] as $c) {
            $parts[] = rtrim(Conditions::explain($c, $ctx), '.');
        }
        $text = count($parts) > 0 ? implode('; ', $parts) . '.' : 'Nothing: the template has no use_on condition.';
        if (count($view['exclude_from']) > 0) {
            $ex = [];
            foreach ($view['exclude_from'] as $c) {
                $ex[] = rtrim(Conditions::explain($c, $ctx), '.');
            }
            $text .= ' Except: ' . implode('; ', $ex) . '.';
        }
        return $text;
    }

    private static function modeMeaning(string $mode, string $area): string
    {
        switch ($mode) {
            case 'theme':
                return 'Not overridden: the theme\'s own ' . $area . ' shows.';
            case 'hidden':
                return 'Hidden: no ' . $area . ' at all where this template applies.';
            case 'site-wide':
                return 'The site-wide ' . $area . ': shown on every page without a template of its own and by templates linked to it.';
            case 'global':
                return 'Linked to the default template\'s ' . $area . ' layout: the same ' . $area . ' as the rest of the site.';
            case 'shared':
                return 'A layout shared with another template: editing it changes both.';
        }
        return 'This template\'s own ' . $area . ' layout.';
    }

    /** @param array[] $views */
    private static function allConflicts(array $views): array
    {
        $out = [];
        $seen = [];
        foreach ($views as $view) {
            foreach (Conflicts::find($views, $view)['conflicts'] as $c) {
                $pair = [(int) $view['id'], (int) $c['template_id']];
                sort($pair);
                $key = implode('-', $pair) . '|' . $c['condition'];
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $out[] = ['templates' => $pair, 'condition' => $c['condition'], 'message' => $c['message']];
                }
            }
        }
        return $out;
    }

    private static function stateWarnings(array $state): array
    {
        $warnings = [];
        if ($state['backup_option']) {
            $warnings[] = 'Divi has a Theme Builder save backup option for this container; while it exists Divi may read the template list from it. Writes are refused while it lists other templates.';
        }
        foreach ($state['templates'] as $tid => $t) {
            if (!empty($t['missing'])) {
                $warnings[] = sprintf('The Theme Builder lists template %s, but that post does not exist (or is not a template).', $tid);
            } elseif ($t['status'] !== 'publish') {
                $warnings[] = sprintf('Template %s has status "%s".', $tid, $t['status']);
            }
        }
        return $warnings;
    }

    /**
     * Brings a post back to the recorded status (untrash and publish).
     *
     * @param string[] $restored
     * @param string[] $unrestored
     */
    private static function restorePostStatus(\WP_Post $post, string $status, string $what, array &$restored, array &$unrestored): void
    {
        if ((string) $post->post_status === $status) {
            return;
        }
        if ((string) $post->post_status === 'trash') {
            wp_untrash_post((int) $post->ID);
        }
        if ($status === 'publish' || $status === 'draft' || $status === 'private') {
            wp_update_post(['ID' => (int) $post->ID, 'post_status' => $status]);
        }
        clean_post_cache((int) $post->ID);
        $now = get_post((int) $post->ID);
        if ($now && (string) $now->post_status === $status) {
            $restored[] = sprintf('%s %d status "%s"', $what, $post->ID, $status);
        } else {
            $unrestored[] = sprintf('%s %d status: should be "%s", is "%s"', $what, $post->ID, $status, $now ? $now->post_status : 'missing');
        }
    }

    /** Puts a template's _et_ meta back: single rows removed or added, scalars updated, keys added later removed. */
    private static function restoreMeta(int $id, array $meta): void
    {
        $now = ThemeBuilderStore::etMeta($id);
        foreach ($now as $key => $values) {
            if (!array_key_exists($key, $meta)) {
                delete_post_meta($id, $key);
            }
        }
        foreach ($meta as $key => $values) {
            $have = isset($now[$key]) ? $now[$key] : [];
            if (count($values) === 1 && count($have) <= 1) {
                if ($have !== $values) {
                    update_post_meta($id, $key, wp_slash((string) $values[0]));
                }
                continue;
            }
            foreach (array_diff($have, $values) as $v) {
                delete_post_meta($id, $key, wp_slash((string) $v));
            }
            foreach (array_diff($values, $have) as $v) {
                add_post_meta($id, $key, wp_slash((string) $v));
            }
        }
    }
}
