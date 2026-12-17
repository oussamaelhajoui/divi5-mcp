<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\Interactions;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\ModuleClone;
use Divi5Mcp\Layout\ModuleLock;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\CanvasStore;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\Settings;

/**
 * Divi's canvases (group "pages"): the separate layouts Divi keeps next to a page for off-canvas panels, popups and
 * mobile menus, and the interactions that open them. Storage: see CanvasStore; interactions: see Layout\Interactions.
 */
final class CanvasTools extends AbstractToolProvider
{
    const GROUP = 'pages';
    const LIVE_WARNING = 'This canvas is appended to published content: the change is live now.';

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
            'id' => 'canvas',
            'title' => 'Canvases: popups, side panels and mobile menus',
            'order' => 260,
            'text' => "Divi's canvases: separate layouts next to a page for popups, off-canvas panels and mobile menus, and the interactions that open them.\n"
                . "- What a canvas is: its own layout (sections, rows, modules) stored apart from the page. A local canvas belongs to one page; a global canvas can be used on every page (it needs an administrator). A canvas does nothing until something shows it.\n"
                . "- Three ways to show one: (1) an interaction on a module of the page that targets a module inside the canvas (a button that opens a popup); (2) append_to_main \"above\" or \"below\": the canvas is always printed before or after the page content; (3) a Canvas Portal module (divi/canvas-portal) that shows the canvas where it stands.\n"
                . "- Check first: list_canvases {post_id} for what the page already has, get_canvas for one canvas with its modules, what opens it (opened_by, portals) and its versions.\n"
                . "- Build a popup: create_canvas {post_id, name, layout} (a layout like create_page: sections at the top level; style the section as the panel: position, size, background, z-index). Then set_canvas_interaction {canvas_post_id, trigger_path: the button on the page, expected_content_hash of the page}. By default it adds two interactions to the button: hide the canvas section when the page loads, and toggle it on click. Add a close button inside the canvas in the Visual Builder, or let the same button toggle it.\n"
                . "- Change one: update_canvas (new layout, name, append_to_main, z_index or status) with expected_content_hash from get_canvas; duplicate_canvas for a copy (the copy gets new interaction targets, so nothing opens it yet); trash_canvas and restore_canvas to remove one and bring it back; restore_canvas with a revision_id for an earlier layout. remove_canvas_interaction takes an opener off a module.\n"
                . "- Limits: a local canvas is opened from its own page only. Canvases of archive contexts are listed but not written. status \"draft\" keeps a canvas off the front end (Divi only prints published canvases) until a change to it is saved in the Visual Builder. Modules inside a canvas are changed by sending update_canvas a whole new layout; update_module works on pages only. These tools were tested against Divi's stored format, not against every rendering of it: look at get_preview_link after you wire an opener, and say what you could not check.\n\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $canvas = ['type' => 'integer', 'description' => 'canvas_post_id from list_canvases.'];
        $layoutSchema = [
            'type' => 'array',
            'description' => 'The canvas content, like the layout of create_page: [{"module": "divi/section", "attrs": {...}, "children": [...]}].',
            'items' => ['type' => 'object'],
        ];
        $append = ['type' => 'string', 'enum' => ['above', 'below', 'none'], 'description' => '"above" or "below": always print the canvas before or after the main content. "none" (default): show it only through an interaction or a Canvas Portal module.'];
        $zIndex = ['type' => 'integer', 'description' => 'Optional z-index of the canvas wrapper (0-2147483647). -1 clears it.'];
        $status = ['type' => 'string', 'enum' => CanvasStore::STATUSES, 'description' => '"publish" (default): Divi can show it. "draft": kept off the front end, until someone saves a change to it in the Visual Builder (Divi then publishes it).'];
        $expected = ['type' => 'string', 'description' => 'content_hash of the canvas from get_canvas or the previous write. Required.'];

        $registry->register(new Tool(
            'list_canvases',
            'Lists Divi canvases (off-canvas panels, popups, mobile menus stored next to pages): with post_id the local canvases of that page, without it every canvas of the site. Returns per canvas its canvas_post_id, name, scope (local, global, context), owner, append position, status and where it is shown. Use get_canvas to read one.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'Only canvases of this page or layout.'],
                'scope' => ['type' => 'string', 'enum' => ['all', 'local', 'global'], 'description' => 'Default "local" with post_id (use "all" to add the global ones), else "all".'],
                'include_trashed' => ['type' => 'boolean', 'description' => 'true: also list canvases in the trash. Default false.'],
                'search' => ['type' => 'string', 'description' => 'Optional search text.'],
                'per_page' => ['type' => 'integer', 'description' => 'Items per page, default 20, maximum 100.'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'listCanvases']
        ));

        $registry->register(new Tool(
            'get_canvas',
            'Reads one canvas: name, owner, settings, content_hash and the outline of its modules (paths, hashes, attributes), plus what shows it: opened_by (interactions that target a module inside it, with post, module path and interaction id), portals (Canvas Portal modules), targets and its saved versions. Call it before update_canvas or set_canvas_interaction.',
            [
                'canvas_post_id' => $canvas,
                'with_attrs' => ['type' => 'boolean', 'description' => 'Include each module\'s attributes. Default true.'],
                'max_depth' => ['type' => 'integer', 'description' => 'Maximum depth of the outline. Default: everything.'],
            ],
            ['canvas_post_id'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getCanvas']
        ));

        $registry->register(new Tool(
            'create_canvas',
            'Creates a canvas from a layout: with post_id a local canvas of that page, without it a global canvas (needs manage_options). The layout is validated like a page. A new canvas is not visible until an interaction, a Canvas Portal module or append_to_main shows it; set_canvas_interaction wires a button to it. Returns canvas_post_id and content_hash. Undo: trash_canvas.',
            [
                'name' => ['type' => 'string', 'description' => 'Name of the canvas, as the Visual Builder lists it.'],
                'layout' => $layoutSchema,
                'post_id' => ['type' => 'integer', 'description' => 'The page or layout that owns the canvas. Leave out for a global canvas.'],
                'append_to_main' => $append,
                'z_index' => $zIndex,
                'status' => $status,
            ],
            ['name', 'layout'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'createCanvas']
        ));

        $registry->register(new Tool(
            'update_canvas',
            'Changes a canvas: a new layout (replaces its whole content), its name, append_to_main, z_index or status; pass at least one. expected_content_hash from get_canvas is required. A revision of the previous content is kept (restore_revision_id); restore_canvas brings it back. A canvas appended to published content changes for visitors at once.',
            [
                'canvas_post_id' => $canvas,
                'layout' => $layoutSchema,
                'name' => ['type' => 'string', 'description' => 'New name.'],
                'append_to_main' => $append,
                'z_index' => $zIndex,
                'status' => $status,
                'expected_content_hash' => $expected,
            ],
            ['canvas_post_id', 'expected_content_hash'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'updateCanvas']
        ));

        $registry->register(new Tool(
            'duplicate_canvas',
            'Copies a canvas, by default for the same owner; post_id gives the copy to another page, to_global: true makes a global copy. Interaction targets inside the copy get new ids and the copy is not appended, so nothing shows it until you wire it (set_canvas_interaction, update_canvas). Returns the new canvas_post_id. Undo: trash_canvas.',
            [
                'canvas_post_id' => $canvas,
                'name' => ['type' => 'string', 'description' => 'Name of the copy (default: "<name> (copy)").'],
                'post_id' => ['type' => 'integer', 'description' => 'Owner of the copy. Default: the owner of the original.'],
                'to_global' => ['type' => 'boolean', 'description' => 'true: the copy is a global canvas (needs manage_options).'],
            ],
            ['canvas_post_id'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'duplicateCanvas']
        ));

        $registry->register(new Tool(
            'trash_canvas',
            'Moves a canvas to the WordPress trash: Divi no longer shows or lists it, and interactions or Canvas Portal modules that pointed at it do nothing (the answer names them). It is not deleted: restore_canvas brings it back, until WordPress empties the trash (30 days by default).',
            ['canvas_post_id' => $canvas],
            ['canvas_post_id'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'trashCanvas']
        ));

        $registry->register(new Tool(
            'restore_canvas',
            'Brings a canvas back: without revision_id it takes a trashed canvas out of the trash with its previous status; with revision_id (from get_canvas versions) it restores the canvas content and name to that revision, after saving the current state as a revision.',
            [
                'canvas_post_id' => $canvas,
                'revision_id' => ['type' => 'integer', 'description' => 'A revision_id from get_canvas versions. Leave out to take the canvas out of the trash.'],
            ],
            ['canvas_post_id'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'restoreCanvas']
        ));

        $registry->register(new Tool(
            'set_canvas_interaction',
            'Makes a module of a page open a canvas: adds a Divi interaction to the module at trigger_path (default: click toggles visibility) that targets a module inside the canvas (target_path, default "0": its first section), and by default one that hides that target when the page loads. For a local canvas the page is its owner; for a global canvas pass post_id. Call get_page first: expected_content_hash of the page is required. Both the page and (when the target gets its id) the canvas keep a revision. Returns the interaction ids.',
            [
                'canvas_post_id' => $canvas,
                'trigger_path' => ['type' => 'string', 'description' => 'Path of the module on the page that opens the canvas, from get_page, for example "0.0.0.1".'],
                'post_id' => ['type' => 'integer', 'description' => 'The page that holds the trigger. Default: the owner of a local canvas. Required for a global canvas.'],
                'trigger' => ['type' => 'string', 'enum' => Interactions::TRIGGERS, 'description' => 'Default "click".'],
                'effect' => ['type' => 'string', 'enum' => Interactions::EFFECTS, 'description' => 'toggleVisibility (default), addVisibility (show) or removeVisibility (hide).'],
                'target_path' => ['type' => 'string', 'description' => 'Path of the module inside the canvas that is shown or hidden, from get_canvas. Default "0".'],
                'hidden_on_load' => ['type' => 'boolean', 'description' => 'Also add a "load" interaction that hides the target, so the canvas starts closed. Default true for toggleVisibility and addVisibility.'],
                'time_delay' => ['type' => 'string', 'description' => 'Optional delay, for example "300ms" or "1s".'],
                'expected_content_hash' => ['type' => 'string', 'description' => 'content_hash of the page from get_page. Required.'],
                'force' => ['type' => 'boolean', 'description' => 'true: go ahead although the trigger module is locked in Divi. Default false.'],
            ],
            ['canvas_post_id', 'trigger_path', 'expected_content_hash'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'setInteraction']
        ));

        $registry->register(new Tool(
            'remove_canvas_interaction',
            'Removes from one module of a page the interactions that target a canvas (all of them, or only interaction_id from get_canvas opened_by). The canvas itself is not changed. Call get_page first: expected_content_hash of the page is required.',
            [
                'canvas_post_id' => $canvas,
                'post_id' => ['type' => 'integer', 'description' => 'The page that holds the trigger. Default: the owner of a local canvas.'],
                'path' => ['type' => 'string', 'description' => 'Path of the module with the interaction, from get_canvas opened_by.'],
                'interaction_id' => ['type' => 'string', 'description' => 'Only this interaction. Default: every interaction of the module that targets the canvas.'],
                'expected_content_hash' => ['type' => 'string', 'description' => 'content_hash of the page from get_page. Required.'],
                'force' => ['type' => 'boolean', 'description' => 'true: go ahead although the module is locked in Divi. Default false.'],
            ],
            ['canvas_post_id', 'path', 'expected_content_hash'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'removeInteraction']
        ));
    }

    // ----------------------------------------------------------------- reading

    public static function listCanvases(array $args): array
    {
        $postId = ContentTools::intArg($args, 'post_id', 0);
        if ($postId > 0) {
            $post = get_post($postId);
            if (!$post) {
                throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $postId));
            }
            if (!current_user_can('edit_post', $postId)) {
                throw new ToolException(sprintf('You may not edit post %d, so its canvases cannot be listed.', $postId));
            }
        }
        $out = CanvasStore::query([
            'post_id' => $postId,
            'scope' => (string) ContentTools::strArg($args, 'scope'),
            'include_trashed' => ContentTools::boolArg($args, 'include_trashed', false),
            'search' => (string) ContentTools::strArg($args, 'search'),
            'per_page' => ContentTools::intArg($args, 'per_page', 20),
            'page' => ContentTools::intArg($args, 'page', 1),
        ]);
        $out['note'] = 'A page\'s main canvas is the page content itself (get_page); only its extra canvases are listed here.';
        return $out;
    }

    public static function getCanvas(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $canvas = CanvasStore::get(ContentTools::intArg($args, 'canvas_post_id', 0), true);
            $layout = CanvasStore::layout($canvas, false);
            $facts = CanvasStore::describe($canvas);
            $out = $facts + ['shown' => CanvasStore::visibility($facts), 'editable' => $layout->isComplete(), 'wrapped' => $layout->isWrapped()];
            if (!$layout->isComplete()) {
                $out['warning'] = 'This canvas could not be parsed completely (' . (string) $layout->incompleteReason() . '). The outline may be partial and it cannot be edited through these tools.';
            }
            $out['content_hash'] = $layout->contentHash();
            $out['outline'] = $layout->outline(ContentTools::boolArg($args, 'with_attrs', true), max(1, ContentTools::intArg($args, 'max_depth', 99)));
            $out += CanvasStore::openers($canvas, $layout);
            $out['locked_paths'] = ModuleLock::lockedPaths($layout->roots());
            if ($out['truncated']) {
                $out['openers_note'] = 'More than ' . CanvasStore::MAX_SCAN_POSTS . ' posts mention this canvas; only the newest were read.';
            }
            unset($out['truncated']);
            $out['versions'] = CanvasStore::versions($canvas);
            return $out;
        });
    }

    // ----------------------------------------------------------------- writing

    public static function createCanvas(array $args, $raw = null): array
    {
        return ContentTools::guard(function () use ($args, $raw) {
            CanvasStore::requireAvailable();
            $name = self::nameArg($args, true);
            $owner = CanvasStore::owner(ContentTools::intArg($args, 'post_id', 0));
            $status = self::statusArg($args) ?? 'publish';
            $append = self::appendArg($args);
            $z = self::zArg($args);

            $nodes = ContentTools::nodesFrom($args, $raw);
            if (count($nodes) === 0) {
                throw new ToolException('The layout is empty. A canvas needs at least one section; Divi does not store empty canvases.');
            }
            $layout = Layout::fromContent('');
            $layout->replaceRoots($nodes, true);
            $check = self::validated($layout, null);
            // A new canvas cannot bring a form with a recipient address: this tool has no way to confirm one.
            \Divi5Mcp\Layout\RecipientFields::assertConfirmed([], $layout->roots(), false);

            $id = CanvasStore::insert([
                'name' => $name,
                'status' => $status,
                'parent' => $owner['parent'],
                'append' => $append['set'] ? $append['value'] : null,
                'z_index' => $z['set'] ? $z['value'] : null,
            ], $layout->toContent());

            return self::created($id, $check['warnings'], 'Nothing shows this canvas yet. Wire it with set_canvas_interaction (a button that opens it), or put a Canvas Portal module on the page.');
        });
    }

    public static function updateCanvas(array $args, $raw = null): array
    {
        return ContentTools::guard(function () use ($args, $raw) {
            $canvas = CanvasStore::get(ContentTools::intArg($args, 'canvas_post_id', 0));
            CanvasStore::assertWritable($canvas, 'changed');
            $layout = CanvasStore::layout($canvas);
            $before = CanvasStore::layout($canvas);
            ContentTools::assertExpected($args, $layout, null, false);

            $fields = [];
            $name = self::nameArg($args, false);
            if ($name !== null) {
                $fields['post_title'] = $name;
            }
            $status = self::statusArg($args);
            if ($status !== null) {
                $fields['post_status'] = $status;
            }
            $append = self::appendArg($args);
            $z = self::zArg($args);
            $hasLayout = array_key_exists('layout', $args);
            if (!$hasLayout && $fields === [] && !$append['set'] && !$z['set']) {
                throw new ToolException('Nothing to change: pass at least one of layout, name, append_to_main, z_index or status.');
            }
            if ($hasLayout) {
                $nodes = ContentTools::nodesFrom($args, $raw);
                if (count($nodes) === 0) {
                    throw new ToolException('The new layout is empty. To remove a canvas use trash_canvas.');
                }
                $layout->replaceRoots($nodes, true);
            }

            CanvasStore::enableRevisions();
            $report = PageStore::save($canvas, $layout, $before, $fields);
            CanvasStore::writeSettings((int) $canvas->ID, $append['value'], $append['set'], $z['value'], $z['set']);
            CanvasStore::flushDivi(CanvasStore::ownerKey($canvas));
            return self::canvasReport($report, (int) $canvas->ID);
        });
    }

    public static function duplicateCanvas(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $canvas = CanvasStore::get(ContentTools::intArg($args, 'canvas_post_id', 0));
            $source = CanvasStore::layout($canvas);
            if (count($source->roots()) === 0) {
                throw new ToolException(sprintf('Canvas %d is empty, so there is nothing to copy.', $canvas->ID));
            }
            if (ContentTools::boolArg($args, 'to_global', false)) {
                $owner = CanvasStore::owner(0);
            } elseif (ContentTools::intArg($args, 'post_id', 0) > 0) {
                $owner = CanvasStore::owner(ContentTools::intArg($args, 'post_id', 0));
            } elseif (CanvasStore::scope($canvas) === 'local') {
                $owner = CanvasStore::owner(CanvasStore::parentId($canvas));
            } elseif (CanvasStore::scope($canvas) === 'global') {
                $owner = CanvasStore::owner(0);
            } else {
                throw new ToolException(sprintf('Canvas %d belongs to an archive context. Pass post_id (the page that gets the copy) or to_global: true.', $canvas->ID));
            }
            $name = self::nameArg($args, false);
            $name = $name !== null ? $name : sanitize_text_field((string) $canvas->post_title . ' (copy)');

            $copied = ModuleClone::copy($source->roots(), [Interactions::class, 'newId']);
            $layout = Layout::fromContent('');
            $layout->replaceRoots($copied['nodes'], true);
            $check = self::validated($layout, $source);

            $z = get_post_meta($canvas->ID, CanvasStore::META_Z, true);
            $id = CanvasStore::insert([
                'name' => $name,
                'status' => in_array((string) $canvas->post_status, CanvasStore::STATUSES, true) ? (string) $canvas->post_status : 'draft',
                'parent' => $owner['parent'],
                'append' => null,
                'z_index' => is_scalar($z) && (string) $z !== '' ? (string) $z : null,
            ], $layout->toContent());

            $out = self::created($id, $check['warnings'], 'The copy has new interaction targets and is not appended, so nothing shows it yet: wire it with set_canvas_interaction or update_canvas.');
            $out['source_canvas_post_id'] = (int) $canvas->ID;
            $out['new_interaction_targets'] = count($copied['targets']);
            return $out;
        });
    }

    public static function trashCanvas(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $canvas = CanvasStore::get(ContentTools::intArg($args, 'canvas_post_id', 0), true);
            if ((string) $canvas->post_status === 'trash') {
                throw new ToolException(sprintf('Canvas %d is already in the trash.', $canvas->ID));
            }
            CanvasStore::assertWritable($canvas, 'trashed');
            // wp_trash_post deletes permanently when the trash is switched off.
            if (defined('EMPTY_TRASH_DAYS') && !EMPTY_TRASH_DAYS) {
                throw new ToolException('This site has the trash switched off (EMPTY_TRASH_DAYS is 0 in wp-config.php), so WordPress would delete the canvas permanently and it could not be restored. Nothing was changed. Enable the trash first, or set the canvas to status "draft" with update_canvas to take it off the front end.');
            }
            $facts = CanvasStore::describe($canvas);
            $used = CanvasStore::openers($canvas, CanvasStore::layout($canvas, false));
            $dangling = array_values(array_filter($used['opened_by'], static function (array $row): bool {
                return !$row['inside_canvas'];
            }));

            if (!wp_trash_post($canvas->ID)) {
                throw new ToolException(sprintf('WordPress could not move canvas %d to the trash.', $canvas->ID));
            }
            CanvasStore::flushDivi(CanvasStore::ownerKey($canvas));

            $warnings = [];
            if (CanvasStore::isLive($facts)) {
                $warnings[] = 'This canvas was appended to published content: it is gone from the front end now.';
            }
            if (count($dangling) > 0 || count($used['portals']) > 0) {
                $warnings[] = sprintf('%d interaction(s) and %d Canvas Portal module(s) still point at this canvas and do nothing now. Remove them (remove_canvas_interaction, delete_module) or restore the canvas.', count($dangling), count($used['portals']));
            }
            return [
                'canvas_post_id' => (int) $canvas->ID,
                'name' => (string) $canvas->post_title,
                'status' => 'trash',
                'warnings' => $warnings,
                'left_pointing_at_it' => ['interactions' => $dangling, 'portals' => $used['portals']],
                'message' => 'The canvas was moved to the trash. It is not deleted: restore_canvas {canvas_post_id: ' . (int) $canvas->ID . '} brings it back, until WordPress empties the trash.',
            ];
        });
    }

    public static function restoreCanvas(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $canvas = CanvasStore::get(ContentTools::intArg($args, 'canvas_post_id', 0), true);
            $revisionId = ContentTools::intArg($args, 'revision_id', 0);
            $trashed = (string) $canvas->post_status === 'trash';

            if ($revisionId <= 0) {
                if (!$trashed) {
                    throw new ToolException(sprintf('Canvas %d is not in the trash. To bring back an earlier layout pass revision_id (see get_canvas versions).', $canvas->ID));
                }
                CanvasStore::assertWritable($canvas, 'trashed');
                // WordPress restores a trashed post as a draft unless asked for its previous status.
                $keepStatus = function_exists('wp_untrash_post_set_previous_status');
                if ($keepStatus) {
                    add_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3);
                }
                try {
                    $done = wp_untrash_post($canvas->ID);
                } finally {
                    if ($keepStatus) {
                        remove_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10);
                    }
                }
                if (!$done) {
                    throw new ToolException(sprintf('WordPress could not take canvas %d out of the trash.', $canvas->ID));
                }
                CanvasStore::flushDivi(CanvasStore::ownerKey($canvas));
                $facts = CanvasStore::describe(get_post($canvas->ID));
                return $facts + [
                    'restored' => true,
                    'shown' => CanvasStore::visibility($facts),
                    'warnings' => CanvasStore::isLive($facts) ? [self::LIVE_WARNING] : [],
                ];
            }

            if ($trashed) {
                throw new ToolException(sprintf('Canvas %d is in the trash. Take it out first (restore_canvas without revision_id), then restore a revision.', $canvas->ID));
            }
            CanvasStore::assertWritable($canvas, 'changed');
            $revision = wp_get_post_revision($revisionId);
            if (!$revision || (int) $revision->post_parent !== (int) $canvas->ID) {
                throw new ToolException(sprintf('Revision %d does not belong to canvas %d. get_canvas lists its versions.', $revisionId, $canvas->ID));
            }
            CanvasStore::enableRevisions();
            PageStore::assertRevisionsKept($canvas);
            $restorePoint = PageStore::restorePoint($canvas);
            if (!wp_restore_post_revision($revision->ID)) {
                throw new ToolException(sprintf('WordPress could not restore revision %d of canvas %d. Nothing was changed.', $revisionId, $canvas->ID));
            }
            CanvasStore::flushDivi(CanvasStore::ownerKey($canvas));
            $facts = CanvasStore::describe(get_post($canvas->ID));
            return $facts + [
                'restored' => true,
                'restored_revision_id' => (int) $revision->ID,
                'restore_revision_id' => $restorePoint,
                'shown' => CanvasStore::visibility($facts),
                'warnings' => CanvasStore::isLive($facts) ? [self::LIVE_WARNING] : [],
            ];
        });
    }

    // ----------------------------------------------------------------- interactions

    public static function setInteraction(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $canvas = CanvasStore::get(ContentTools::intArg($args, 'canvas_post_id', 0));
            $canvasLayout = CanvasStore::layout($canvas);
            $page = self::triggerPage($args, $canvas);
            $post = $page['post'];
            $layout = $page['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);

            $trigger = (string) ContentTools::strArg($args, 'trigger');
            $trigger = $trigger === '' ? 'click' : $trigger;
            if (!in_array($trigger, Interactions::TRIGGERS, true)) {
                throw new ToolException(sprintf('Unknown trigger "%s". Use one of: %s.', $trigger, implode(', ', Interactions::TRIGGERS)));
            }
            $effect = (string) ContentTools::strArg($args, 'effect');
            $effect = $effect === '' ? 'toggleVisibility' : $effect;
            if (!in_array($effect, Interactions::EFFECTS, true)) {
                throw new ToolException(sprintf('Unknown effect "%s". Use one of: %s. Other Divi effects (presets, attributes, cookies, scrolling) are set in the Visual Builder.', $effect, implode(', ', Interactions::EFFECTS)));
            }
            $delay = ContentTools::strArg($args, 'time_delay');
            if ($delay !== null && $delay !== '' && preg_match('/^[0-9]{1,5}(ms|s)$/', $delay) !== 1) {
                throw new ToolException('"time_delay" must be a time such as "300ms" or "1s".');
            }
            $hide = ContentTools::boolArg($args, 'hidden_on_load', $effect !== 'removeVisibility' && $trigger !== 'load');
            if ($hide && $trigger === 'load') {
                throw new ToolException('hidden_on_load adds its own "load" interaction, so it cannot be combined with trigger "load". Pass hidden_on_load: false.');
            }

            $triggerPath = self::pathArg($args, 'trigger_path', 'the module on the page that opens the canvas (from get_page)');
            ContentTools::assertExpected($args, $layout, null, false);
            $triggerNode = $layout->find($triggerPath);
            if (!ModuleNames::isModule($triggerNode->name)) {
                throw new ToolException(sprintf('Only Divi modules can carry an interaction; "%s" at path "%s" is not one.', (string) $triggerNode->name, $triggerPath));
            }
            $locked = ModuleLock::lockedOnPath($layout->roots(), $triggerPath);
            if ($locked !== null && !ContentTools::boolArg($args, 'force', false)) {
                throw new ToolException(ModuleLock::refusal('changed', $triggerPath, $locked));
            }

            $targetPath = (string) ContentTools::strArg($args, 'target_path');
            $targetPath = $targetPath === '' ? '0' : $targetPath;
            $targetNode = $canvasLayout->find($targetPath);
            if (!ModuleNames::isModule($targetNode->name)) {
                throw new ToolException(sprintf('Only Divi modules can be an interaction target; "%s" at path "%s" of the canvas is not one.', (string) $targetNode->name, $targetPath));
            }
            $targetId = Interactions::targetId($targetNode);
            $newTarget = $targetId === '' || !Interactions::isId($targetId);
            if ($newTarget) {
                $targetId = Interactions::newId();
            }

            $triggerId = Interactions::effectiveTriggerId($triggerNode);
            $triggerId = $triggerId !== '' ? $triggerId : Interactions::newId();
            $label = sanitize_text_field((string) $canvas->post_title);
            $wanted = [[$trigger, $effect, $delay]];
            if ($hide) {
                array_unshift($wanted, ['load', 'removeVisibility', null]);
            }
            $entries = [];
            $existing = Interactions::listOf($triggerNode);
            foreach ($wanted as [$wantTrigger, $wantEffect, $wantDelay]) {
                $already = false;
                foreach ($existing as $item) {
                    if ((string) ($item['trigger'] ?? '') === $wantTrigger && (string) ($item['effect'] ?? '') === $wantEffect
                        && Interactions::targetIdOfClass((string) ($item['target']['targetClass'] ?? '')) === $targetId) {
                        $already = true;
                    }
                }
                if (!$already) {
                    $entries[] = Interactions::entry(Interactions::newId(), $wantTrigger, $wantEffect, $triggerId, $targetId, $label, $wantDelay);
                }
            }
            if (count($entries) === 0) {
                return [
                    'post_id' => (int) $post->ID,
                    'canvas_post_id' => (int) $canvas->ID,
                    'saved' => false,
                    'path' => $triggerPath,
                    'target_id' => $targetId,
                    'content_hash' => $layout->contentHash(),
                    'message' => 'This module already has these interactions for this canvas target. Nothing was changed.',
                ];
            }

            // The canvas first: a target id nothing points at yet changes nothing for visitors.
            $canvasReport = null;
            if ($newTarget) {
                CanvasStore::assertWritable($canvas, 'changed');
                $canvasBefore = CanvasStore::layout($canvas);
                $canvasLayout->updateAttrs($targetPath, Interactions::targetPatch($targetId));
                CanvasStore::enableRevisions();
                $canvasReport = PageStore::save($canvas, $canvasLayout, $canvasBefore);
                CanvasStore::flushDivi(CanvasStore::ownerKey($canvas));
            }

            $layout->updateAttrs($triggerPath, Interactions::addPatch($triggerNode, $entries, $triggerId));
            $report = PageStore::save($post, $layout, $before);
            $report['path'] = $triggerPath;
            $report['hash'] = $layout->hashOf($triggerPath);
            $report['canvas_post_id'] = (int) $canvas->ID;
            $report['target_path'] = $targetPath;
            $report['target_id'] = $targetId;
            $report['interactions'] = array_map(static function (array $entry): array {
                return ['interaction_id' => $entry['id'], 'trigger' => $entry['trigger'], 'effect' => $entry['effect']];
            }, $entries);
            $report['canvas'] = [
                'changed' => $canvasReport !== null,
                'content_hash' => $canvasLayout->contentHash(),
                'restore_revision_id' => $canvasReport !== null ? $canvasReport['restore_revision_id'] : null,
            ];
            if ((string) $canvas->post_status !== 'publish') {
                $report['warnings'][] = 'The canvas has status "' . (string) $canvas->post_status . '": Divi only prints published canvases, so the interaction does nothing on the front end until update_canvas sets status "publish".';
            }
            $report['next_step'] = 'Open get_preview_link for this post and try the trigger: the canvas should start closed and open on ' . $trigger . '. This plugin did not render it with Divi\'s scripts; say so if you cannot check it.';
            return $report;
        });
    }

    public static function removeInteraction(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $canvas = CanvasStore::get(ContentTools::intArg($args, 'canvas_post_id', 0), true);
            $targetIds = array_values(Interactions::targets(CanvasStore::layout($canvas, false)->roots()));
            $page = self::triggerPage($args, $canvas);
            $post = $page['post'];
            $layout = $page['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);

            $path = self::pathArg($args, 'path', 'the module with the interaction (from get_canvas opened_by)');
            ContentTools::assertExpected($args, $layout, null, false);
            $node = $layout->find($path);
            $locked = ModuleLock::lockedOnPath($layout->roots(), $path);
            if ($locked !== null && !ContentTools::boolArg($args, 'force', false)) {
                throw new ToolException(ModuleLock::refusal('changed', $path, $locked));
            }

            $only = trim((string) ContentTools::strArg($args, 'interaction_id'));
            $remove = [];
            foreach (Interactions::listOf($node) as $item) {
                $id = (string) ($item['id'] ?? '');
                $target = Interactions::targetIdOfClass((string) ($item['target']['targetClass'] ?? ''));
                if ($id !== '' && in_array($target, $targetIds, true) && ($only === '' || $only === $id)) {
                    $remove[] = $id;
                }
            }
            if (count($remove) === 0) {
                throw new ToolException(sprintf('The module at "%s" of post %d has no %s that targets canvas %d. get_canvas lists what opens it (opened_by).', $path, $post->ID, $only === '' ? 'interaction' : 'interaction "' . $only . '"', $canvas->ID));
            }
            $patch = Interactions::removePatch($node, $remove);
            if ($patch === null) {
                throw new ToolException('The interactions could not be found on the module any more. Call get_page again and retry.');
            }
            $layout->updateAttrs($path, $patch);
            $report = PageStore::save($post, $layout, $before);
            $report['path'] = $path;
            $report['hash'] = $layout->hashOf($path);
            $report['canvas_post_id'] = (int) $canvas->ID;
            $report['removed_interactions'] = $remove;
            return $report;
        });
    }

    // ----------------------------------------------------------------- helpers

    /**
     * The page that holds (or gets) the trigger: the owner of a local canvas, or post_id for a global one.
     *
     * @return array{post: \WP_Post, layout: Layout}
     */
    private static function triggerPage(array $args, \WP_Post $canvas): array
    {
        $postId = ContentTools::intArg($args, 'post_id', 0);
        $scope = CanvasStore::scope($canvas);
        $parent = CanvasStore::parentId($canvas);
        if ($scope === 'local') {
            if ($postId > 0 && $postId !== $parent) {
                throw new ToolException(sprintf('Canvas %d is a local canvas of post %d: Divi only loads it on that post, so a module of post %d cannot open it. Leave post_id out, or use duplicate_canvas with post_id %d (or to_global: true) first.', $canvas->ID, $parent, $postId, $postId));
            }
            $postId = $parent;
        } elseif ($postId <= 0) {
            throw new ToolException(sprintf('Canvas %d is not a local canvas of one page, so "post_id" is required: the page whose module opens it.', $canvas->ID));
        }
        return PageStore::load($postId);
    }

    /** @return array{warnings: string[]} @throws ToolException when the layout has errors */
    private static function validated(Layout $layout, ?Layout $before): array
    {
        $check = PageStore::dryRun($layout, $before);
        if (count($check['errors']) > 0) {
            $lines = [];
            foreach ($check['errors'] as $message) {
                $lines[] = (count($lines) + 1) . '. ' . $message;
            }
            foreach ($check['warnings'] as $message) {
                $lines[] = (count($lines) + 1) . '. (warning) ' . $message;
            }
            throw new ToolException('The layout is not valid:' . "\n" . implode("\n", $lines) . "\n" . 'Nothing was saved.');
        }
        return ['warnings' => $check['warnings']];
    }

    /** The answer of create_canvas and duplicate_canvas. */
    private static function created(int $id, array $warnings, string $nextStep): array
    {
        $canvas = get_post($id);
        $facts = CanvasStore::describe($canvas);
        if (CanvasStore::isLive($facts)) {
            array_unshift($warnings, self::LIVE_WARNING);
        }
        $stored = Layout::fromContent((string) $canvas->post_content);
        return $facts + [
            'saved' => true,
            'content_hash' => $stored->contentHash(),
            'shown' => CanvasStore::visibility($facts),
            'warnings' => $warnings,
            'next_step' => $facts['append_to_main'] !== null ? 'Look at the page with get_preview_link.' : $nextStep,
        ];
    }

    /** A PageStore report turned into the answer of a canvas write. */
    private static function canvasReport(array $report, int $canvasPostId): array
    {
        unset($report['post_id'], $report['edit_url'], $report['preview_url'], $report['visual_builder_url'], $report['live']);
        $facts = CanvasStore::describe(get_post($canvasPostId));
        $warnings = array_values(array_filter((array) $report['warnings'], static function ($warning): bool {
            return $warning !== PageStore::LIVE_WARNING;
        }));
        if (CanvasStore::isLive($facts)) {
            array_unshift($warnings, self::LIVE_WARNING);
        }
        $report['warnings'] = $warnings;
        unset($report['status'], $report['content_hash']);
        return $facts + ['shown' => CanvasStore::visibility($facts)] + $report;
    }

    private static function nameArg(array $args, bool $required): ?string
    {
        $name = ContentTools::strArg($args, 'name');
        if ($name === null) {
            if ($required) {
                throw new ToolException('"name" is required: the name of the canvas, for example "Mobile menu".');
            }
            return null;
        }
        $name = sanitize_text_field($name);
        if ($name === '' || strlen($name) > 120) {
            throw new ToolException('"name" must be 1-120 characters of plain text.');
        }
        return $name;
    }

    private static function statusArg(array $args): ?string
    {
        $status = ContentTools::strArg($args, 'status');
        if ($status === null || $status === '') {
            return null;
        }
        if (!in_array($status, CanvasStore::STATUSES, true)) {
            throw new ToolException(sprintf('Status "%s" is not allowed for a canvas. Use "publish" or "draft"; trash_canvas moves it to the trash.', $status));
        }
        return $status;
    }

    /** @return array{set: bool, value: ?string} */
    private static function appendArg(array $args): array
    {
        $append = ContentTools::strArg($args, 'append_to_main');
        if ($append === null || $append === '') {
            return ['set' => false, 'value' => null];
        }
        if ($append === 'none') {
            return ['set' => true, 'value' => null];
        }
        if (!in_array($append, CanvasStore::APPEND, true)) {
            throw new ToolException('"append_to_main" must be "above", "below" or "none".');
        }
        return ['set' => true, 'value' => $append];
    }

    /** @return array{set: bool, value: ?string} */
    private static function zArg(array $args): array
    {
        if (!isset($args['z_index']) || !is_numeric($args['z_index'])) {
            return ['set' => false, 'value' => null];
        }
        $z = (int) $args['z_index'];
        if ($z === -1) {
            return ['set' => true, 'value' => null];
        }
        if ($z < 0 || $z > 2147483647) {
            throw new ToolException('"z_index" must be between 0 and 2147483647, or -1 to clear it.');
        }
        return ['set' => true, 'value' => (string) $z];
    }

    private static function pathArg(array $args, string $key, string $what): string
    {
        $path = ContentTools::strArg($args, $key);
        if ($path === null || $path === '') {
            throw new ToolException(sprintf('"%s" is required: the path of %s, for example "0.0.0.1".', $key, $what));
        }
        return $path;
    }
}
