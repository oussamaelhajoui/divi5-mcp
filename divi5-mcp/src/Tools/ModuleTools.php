<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\ModuleLock;
use Divi5Mcp\Layout\RecipientFields;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Layout\Values;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\PageStore;

/**
 * Tools that change one module of an existing page. Each one needs the path
 * (and, to detect concurrent edits, the hash) that get_page returns.
 */
final class ModuleTools extends AbstractToolProvider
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
        $postId = ['type' => 'integer', 'description' => 'ID of the page.'];
        $path = ['type' => 'string', 'description' => 'Path of the module as returned by get_page, for example "0.0.1".'];
        $expectedContent = ['type' => 'string', 'description' => 'The content_hash from your latest get_page call or the previous write response. Required (for module edits expected_hash may be passed instead).'];
        $expectedHash = ['type' => 'string', 'description' => 'The module\'s hash from get_page or a previous write response. Required unless expected_content_hash is passed.'];
        $index = ['type' => 'integer', 'description' => 'Position among the siblings, 0 = first. -1 (default) = last.'];
        $force = ['type' => 'boolean', 'description' => 'true: go ahead although the module (or a module around it) is locked in Divi, or although the change alters or removes a Divi component instance outside its slots or removes a slot from a component (see get_authoring_guide topic "components"). Default false: such a change is refused.'];

        $registry->register(new Tool(
            'update_module',
            'Changes the attributes of one module on a page. Call get_page first to get the path and hash, and get_module_schema to see what the module accepts. By default the attrs are merged into the existing ones (only the keys you send change; null removes a key); with mode "replace" they replace all attributes. Pass expected_hash (the hash of the module) or expected_content_hash from get_page: it is required, so nothing is overwritten if the page changed in the meantime. The response gives the new hash and content_hash, so you can chain edits without reading the page again.',
            [
                'post_id' => $postId,
                'path' => $path,
                'attrs' => ['type' => 'object', 'description' => 'Attributes to merge or set, shaped like the attrs of get_page, for example {"content": {"innerContent": {"desktop": {"value": "<p>New</p>"}}}}.'],
                'mode' => ['type' => 'string', 'enum' => ['merge', 'replace'], 'description' => 'merge (default) or replace.'],
                'expected_hash' => $expectedHash,
                'expected_content_hash' => $expectedContent,
                'force' => $force,
                RecipientFields::ARGUMENT => ['type' => 'boolean', 'description' => RecipientFields::ARGUMENT_HELP],
            ],
            ['post_id', 'path', 'attrs'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'updateModule']
        ));

        $registry->register(new Tool(
            'insert_module',
            'Adds a new module, with its children, to a page. Call get_page first to find the parent path; use get_module_schema for the module you add. Without parent_path the node is added at the top level (it must then be a divi/section). Paths of the siblings after the new node shift by one: use the path in the response. expected_content_hash (from get_page) is required; the response returns the new content_hash and the hash of the inserted module. Insertion at the top level only works on pages that are wrapped Divi layouts; otherwise use replace_page.',
            [
                'post_id' => $postId,
                'node' => ['type' => 'object', 'description' => 'The module: {"module": "divi/text", "attrs": {...}, "children": [...]}.'],
                'parent_path' => ['type' => 'string', 'description' => 'Path of the parent module. Omit for the top level.'],
                'index' => $index,
                'expected_content_hash' => $expectedContent,
                'force' => $force,
                RecipientFields::ARGUMENT => ['type' => 'boolean', 'description' => RecipientFields::ARGUMENT_HELP],
            ],
            ['post_id', 'node', 'expected_content_hash'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'insertModule']
        ));

        $registry->register(new Tool(
            'move_module',
            'Moves a module (with everything inside it) to another place on the same page. Call get_page first to get the paths. The destination must be allowed by the structure rules. Pass expected_hash or expected_content_hash (required). The response gives the module\'s new path, hash and the new content_hash; other paths may shift, so use them or call get_page again before further edits.',
            [
                'post_id' => $postId,
                'path' => $path,
                'to_parent_path' => ['type' => 'string', 'description' => 'Path of the new parent, read from the page as it is now. Omit for the top level.'],
                'index' => ['type' => 'integer', 'description' => 'Position among the destination\'s children after the module was taken out; -1 (default) = last.'],
                'expected_hash' => $expectedHash,
                'expected_content_hash' => $expectedContent,
                'force' => $force,
            ],
            ['post_id', 'path'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'moveModule']
        ));

        $registry->register(new Tool(
            'delete_module',
            'Removes a module and everything inside it from a page. Call get_page first to get the path and hash; expected_hash or expected_content_hash is required. The response returns the new content_hash. The page revision from before the change can be brought back with restore_version. Paths of later siblings shift; call get_page again before further edits.',
            [
                'post_id' => $postId,
                'path' => $path,
                'expected_hash' => $expectedHash,
                'expected_content_hash' => $expectedContent,
                'force' => $force,
            ],
            ['post_id', 'path'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'deleteModule']
        ));
    }

    public static function updateModule(array $args, $raw = null): array
    {
        return ContentTools::guard(function () use ($args, $raw) {
            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);

            $path = self::pathArg($args);
            $attrs = ContentTools::rawArg($raw, $args, 'attrs');
            if (!($attrs instanceof \stdClass) && !is_array($attrs)) {
                throw new ToolException('"attrs" is required: an object of attributes, for example {"content": {"innerContent": {"desktop": {"value": "<p>New</p>"}}}}.');
            }
            $mode = ContentTools::strArg($args, 'mode');
            $mode = $mode === null || $mode === '' ? 'merge' : $mode;
            if ($mode !== 'merge' && $mode !== 'replace') {
                throw new ToolException('"mode" must be "merge" or "replace".');
            }

            ContentTools::assertExpected($args, $layout, $path);
            self::assertUnlocked($args, $layout, $path, 'changed');

            if ($mode === 'replace') {
                // Replacing must not silently drop the module's builderVersion.
                $old = $layout->find($path)->attrs;
                if ($old !== null && property_exists($old, 'builderVersion')) {
                    if ($attrs instanceof \stdClass) {
                        if (!property_exists($attrs, 'builderVersion')) {
                            $attrs = Values::fromJson($attrs);
                            $attrs->builderVersion = $old->builderVersion;
                        }
                    } elseif (!array_key_exists('builderVersion', $attrs)) {
                        $attrs['builderVersion'] = $old->builderVersion;
                    }
                }
            }
            $layout->updateAttrs($path, $attrs, $mode === 'replace');
            ComponentTools::assertIntact($before, $layout, $args);
            RecipientFields::assertConfirmed($before->roots(), $layout->roots(), StrictFlag::arg($args, RecipientFields::ARGUMENT));

            $report = PageStore::save($post, $layout, $before);
            $report['path'] = $path;
            $report['hash'] = $layout->hashOf($path);
            $report['next_step'] = ContentTools::NEXT_STEP;
            SeoTools::attachCheck($report, $layout, (int) $post->ID);
            return $report;
        });
    }

    public static function insertModule(array $args, $raw = null): array
    {
        return ContentTools::guard(function () use ($args, $raw) {
            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);

            ContentTools::assertExpected($args, $layout, null, false);
            if (!array_key_exists('node', $args)) {
                throw new ToolException('"node" is required: {"module": "divi/text", "attrs": {...}, "children": [...]}.');
            }
            $node = NodeFactory::fromSpec(ContentTools::rawArg($raw, $args, 'node'), 'node');
            ContentTools::stampBuilderVersion([$node]);

            $parent = ContentTools::strArg($args, 'parent_path');
            if ($parent === null || $parent === '') {
                self::assertWrappedDiviPage($post, $layout);
            } else {
                self::assertUnlocked($args, $layout, $parent, 'given a new module');
            }
            $newPath = $layout->insert($parent === '' ? null : $parent, ContentTools::intArg($args, 'index', -1), $node);
            ComponentTools::assertIntact($before, $layout, $args);
            RecipientFields::assertConfirmed($before->roots(), $layout->roots(), StrictFlag::arg($args, RecipientFields::ARGUMENT));

            $report = PageStore::save($post, $layout, $before);
            $report['path'] = $newPath;
            $report['hash'] = $layout->hashOf($newPath);
            $report['next_step'] = ContentTools::NEXT_STEP;
            SeoTools::attachCheck($report, $layout, (int) $post->ID);
            return $report;
        });
    }

    public static function moveModule(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);

            $path = self::pathArg($args);
            ContentTools::assertExpected($args, $layout, $path);
            $to = ContentTools::strArg($args, 'to_parent_path');
            self::assertUnlocked($args, $layout, $path, 'moved');
            if ($to !== null && $to !== '') {
                self::assertUnlocked($args, $layout, $to, 'given the moved module');
            }
            $newPath = $layout->move($path, $to === '' ? null : $to, ContentTools::intArg($args, 'index', -1));
            ComponentTools::assertIntact($before, $layout, $args);

            $report = PageStore::save($post, $layout, $before);
            $report['path'] = $newPath;
            $report['hash'] = $layout->hashOf($newPath);
            $report['next_step'] = ContentTools::NEXT_STEP;
            SeoTools::attachCheck($report, $layout, (int) $post->ID);
            return $report;
        });
    }

    public static function deleteModule(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);

            $path = self::pathArg($args);
            $hash = $layout->hashOf($path);
            ContentTools::assertExpected($args, $layout, $path);
            self::assertUnlocked($args, $layout, $path, 'deleted', true);
            $node = $layout->find($path);
            $deleted = ['path' => $path, 'module' => (string) $node->name, 'hash' => $hash];

            $layout->delete($path);
            ComponentTools::assertIntact($before, $layout, $args);

            $report = PageStore::save($post, $layout, $before);
            $report['deleted_module'] = $deleted;
            $report['next_step'] = ContentTools::NEXT_STEP;
            SeoTools::attachCheck($report, $layout, (int) $post->ID);
            return $report;
        });
    }

    /** Adding a section at the top level is only safe on a page that is a (wrapped) Divi layout. */
    private static function assertWrappedDiviPage(\WP_Post $post, Layout $layout): void
    {
        $reason = null;
        if (ContentTools::hasNonDiviTopLevel($layout)) {
            $reason = 'it has content at the top level that is not a Divi layout';
        } elseif (!$layout->isWrapped() && ContentTools::conventionWrap((string) $post->post_type)) {
            $reason = 'it is not wrapped in divi/placeholder, which this site\'s Divi pages are';
        }
        if ($reason !== null) {
            throw new ToolException(sprintf('Cannot insert at the top level of post %d: %s. Use replace_page with the complete layout instead, which converts the page properly.', $post->ID, $reason));
        }
    }

    /**
     * Divi's element lock: a module that is locked, or sits inside a locked module, is only changed with force: true.
     * With $below (delete) a locked module inside the target counts too. Pages without locks are not affected.
     */
    private static function assertUnlocked(array $args, Layout $layout, string $path, string $action, bool $below = false): void
    {
        if (ContentTools::boolArg($args, 'force', false)) {
            return;
        }
        $roots = $layout->roots();
        $locked = ModuleLock::lockedOnPath($roots, $path);
        if ($locked === null && $below) {
            $inside = ModuleLock::lockedBelow($roots, $path);
            $locked = count($inside) > 0 ? $inside[0] : null;
            if ($locked !== null) {
                throw new ToolException(sprintf('The module at "%s" contains the locked module at "%s", so it was not %s. Someone locked it in the Visual Builder to protect it from changes. Ask the user first; then call unlock_module, or repeat this call with force: true. Nothing was saved.', $path, $locked, $action));
            }
        }
        if ($locked !== null) {
            throw new ToolException(ModuleLock::refusal($action, $path, $locked));
        }
    }

    private static function pathArg(array $args): string
    {
        $path = ContentTools::strArg($args, 'path');
        if ($path === null || $path === '') {
            throw new ToolException('"path" is required. Call get_page to find the path of the module, for example "0.0.1".');
        }
        return $path;
    }
}
