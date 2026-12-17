<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Layout\RecipientFields;
use Divi5Mcp\Layout\TextExtractor;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Conventions;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\PreviewLink;
use Divi5Mcp\Wp\SiteCatalog;

/**
 * Tools that list, read, create, replace and describe whole pages. Also holds
 * the small helpers the other page tool classes share.
 */
final class ContentTools extends AbstractToolProvider
{
    const STATUSES = ['draft', 'pending', 'private', 'publish'];
    const LIST_STATUSES = ['any', 'publish', 'draft', 'pending', 'private', 'future'];
    const MAX_PER_PAGE = 100;

    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    /** Continuations of the core sections 1 (workflow) and 4 (structure rules). */
    public static function guideSections(): array
    {
        return [[
            'id' => 'call_size',
            'core' => true,
            'title' => '',
            'order' => 150,
            'text' => "- Keep every call under about 5 KB: one section per call; slides, accordion items and other items one per call. A longer call can be cut off and arrives as invalid JSON.\n\n",
        ], [
            'id' => 'section_gap_and_class',
            'core' => true,
            'title' => '',
            'order' => 450,
            'text' => "S6. A section puts 40px between its rows unless its module.decoration.layout sets rowGap ({\"display\":\"flex\",\"flexDirection\":\"column\",\"rowGap\":\"24px\"}).\n"
                . "S7. A top-level \"className\" does nothing; a CSS class goes in module.decoration.attributes.\n\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $layoutSchema = [
            'type' => 'array',
            'description' => 'List of top-level modules, normally divi/section objects: [{"module": "divi/section", "attrs": {...}, "children": [...]}]. See get_authoring_guide for the format and a full example.',
            'items' => ['type' => 'object'],
        ];
        $statusSchema = ['type' => 'string', 'enum' => self::STATUSES, 'description' => 'draft, pending, private or publish. "private" and "publish" need the publish capability of the connected user.'];

        $registry->register(new Tool(
            'validate_layout',
            'Checks a layout against the structure rules and this site\'s modules without saving anything, and returns errors, warnings and the content hash. Use it when you are unsure whether a layout is valid, before create_page or replace_page. Pass post_id to check it as a replacement for that page (errors that page already has are then only warnings).',
            [
                'layout' => $layoutSchema,
                'post_id' => ['type' => 'integer', 'description' => 'Optional: an existing page to compare against.'],
            ],
            ['layout'],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'validateLayout']
        ));

        $registry->register(new Tool(
            'list_content',
            'Lists pages, posts or Divi layout posts (post types "page", "post", "et_pb_layout", "et_header_layout", "et_body_layout", "et_footer_layout") that the connected user may edit, newest modification first. Use it to find a post_id. Then call get_page to read one.',
            [
                'post_type' => ['type' => 'string', 'description' => 'Post type. Default "page".'],
                'status' => ['type' => 'string', 'enum' => self::LIST_STATUSES, 'description' => 'Post status filter. Default "any" (everything except the trash).'],
                'search' => ['type' => 'string', 'description' => 'Optional search text.'],
                'per_page' => ['type' => 'integer', 'description' => 'Items per page, default 20, maximum 100.'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1.'],
            ],
            [],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'listContent']
        ));

        $registry->register(new Tool(
            'get_page',
            'Reads a page: title, status, slug, template, content_hash, editable and an outline of its modules, each with its path, hash and (optionally) attributes. If editable is false the page could not be parsed completely (see warning): it can be read but no editing tool will change it. Call this before every edit: update_module, insert_module, move_module, delete_module and replace_page need the paths and hashes it returns. For a big page use with_attrs=false or max_depth to keep the answer small, then read one part with path.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the page or post.'],
                'with_attrs' => ['type' => 'boolean', 'description' => 'Include each module\'s attributes. Default true.'],
                'path' => ['type' => 'string', 'description' => 'Only return the outline of this module and its descendants, for example "0.1".'],
                'max_depth' => ['type' => 'integer', 'description' => 'Maximum depth of the outline (1 = top level only). Default: everything.'],
            ],
            ['post_id'],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getPage']
        ));

        $registry->register(new Tool(
            'create_page',
            'Creates a new page (or post, or et_* post) from a layout. It is saved as a draft unless you pass another status, using this site\'s storage conventions, and the response gives next_step: call get_preview_link to look at the result. Call get_authoring_guide and get_module_schema first, and validate_layout if unsure.',
            [
                'title' => ['type' => 'string', 'description' => 'Title of the new page.'],
                'layout' => $layoutSchema,
                'post_type' => ['type' => 'string', 'description' => 'Post type, default "page".'],
                'status' => $statusSchema,
                'slug' => ['type' => 'string', 'description' => 'Optional URL slug.'],
                'parent' => ['type' => 'integer', 'description' => 'Optional ID of the parent page.'],
                'template' => ['type' => 'string', 'description' => 'Optional page template file, for example "page-template-blank.php", or "default".'],
                'reference_post_id' => ['type' => 'integer', 'description' => 'Optional existing Divi page whose storage conventions (wrapper, builder meta) should be copied.'],
                RecipientFields::ARGUMENT => ['type' => 'boolean', 'description' => RecipientFields::ARGUMENT_HELP],
            ],
            ['title', 'layout'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'createPage']
        ));

        $registry->register(new Tool(
            'replace_page',
            'Replaces the whole layout of an existing page with a new one, keeping its title, status and other settings. Call get_page first (for the post_id and content_hash); expected_content_hash is required, and the response returns the new content_hash. An empty layout is refused unless allow_empty is true. The response lists dropped_texts: texts that were on the old page (Divi modules, core blocks and plain HTML) and are not in the new layout. A page that was not a Divi layout is converted: the builder flags are set and a warning is given. For smaller changes use update_module, insert_module, move_module or delete_module instead.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the page.'],
                'layout' => $layoutSchema,
                'expected_content_hash' => ['type' => 'string', 'description' => 'Required. The content_hash from your latest get_page call (or from the previous write response). If the page changed since, nothing is saved.'],
                'allow_empty' => ['type' => 'boolean', 'description' => 'Set true to allow an empty layout (removes all content). Default false: an empty layout is refused.'],
                'force' => ['type' => 'boolean', 'description' => 'true: replace the page even though that removes or alters a Divi component instance, or removes a slot from a component. Default false: refused.'],
                RecipientFields::ARGUMENT => ['type' => 'boolean', 'description' => RecipientFields::ARGUMENT_HELP],
            ],
            ['post_id', 'layout', 'expected_content_hash'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'replacePage']
        ));

        $registry->register(new Tool(
            'set_page_meta',
            'Changes the title, slug, status, template, parent or excerpt of a page without touching its content. At least one field is required. Publishing needs the publish capability of the connected user. To move a page to the trash use trash_content.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the page.'],
                'title' => ['type' => 'string', 'description' => 'New title.'],
                'slug' => ['type' => 'string', 'description' => 'New URL slug.'],
                'status' => $statusSchema,
                'template' => ['type' => 'string', 'description' => 'Page template file, or "default".'],
                'parent' => ['type' => 'integer', 'description' => 'ID of the parent page, 0 for none.'],
                'excerpt' => ['type' => 'string', 'description' => 'New excerpt.'],
            ],
            ['post_id'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'setPageMeta']
        ));

        $registry->register(new Tool(
            'get_preview_link',
            'Returns a link to look at a page or post (also a draft) without logging in: it holds a random token, is valid for 30 minutes, shows only that one post, is read-only and is not indexed or cached. Use it after you build or change a page: open the url at desktop and phone width, look at the result and fix what is wrong before you report success. Treat the link as private.',
            ['post_id' => ['type' => 'integer', 'description' => 'ID of the page or post.']],
            ['post_id'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'getPreviewLink']
        ));

        $registry->register(new Tool(
            'trash_content',
            'Moves a page or post to the WordPress trash. It is not deleted permanently and can be restored from the trash in the WordPress admin. Use list_content first to make sure you have the right post_id.',
            ['post_id' => ['type' => 'integer', 'description' => 'ID of the page or post.'], 'force' => ['type' => 'boolean', 'description' => 'true: trash a Divi component although pages still hold instances of it (they then show nothing). Default false: refused.']],
            ['post_id'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'trashContent']
        ));
    }

    // ----------------------------------------------------------------- tools

    public static function validateLayout(array $args, $raw = null): array
    {
        return self::guard(function () use ($args, $raw) {
            $nodes = self::nodesFrom($args, $raw);
            $before = null;
            if (isset($args['post_id']) && (int) $args['post_id'] > 0) {
                $loaded = PageStore::load((int) $args['post_id']);
                $before = self::parseContent((string) $loaded['post']->post_content);
                $wrap = $before->isWrapped();
            } else {
                $wrap = self::conventionWrap('page');
            }
            $layout = Layout::fromContent('');
            $layout->replaceRoots($nodes, $wrap);
            return PageStore::dryRun($layout, $before);
        });
    }

    public static function listContent(array $args): array
    {
        $type = self::strArg($args, 'post_type');
        $type = $type === null || $type === '' ? 'page' : $type;
        $typeObject = PageStore::isAllowedType($type) ? get_post_type_object($type) : null;
        if ($typeObject === null) {
            throw new ToolException(sprintf('Post type "%s" is not available. Allowed: "%s". %s', $type, implode('", "', PageStore::EDIT_TYPES), PageStore::TYPES_REFUSED));
        }
        if (!current_user_can($typeObject->cap->edit_posts)) {
            throw new ToolException(sprintf('The connected WordPress user may not edit posts of type "%s".', $type));
        }

        $status = self::strArg($args, 'status');
        $status = $status === null || $status === '' ? 'any' : $status;
        if (!in_array($status, self::LIST_STATUSES, true)) {
            throw new ToolException(sprintf('Unknown status "%s". Use one of: %s.', $status, implode(', ', self::LIST_STATUSES)));
        }
        $perPage = max(1, min(self::MAX_PER_PAGE, self::intArg($args, 'per_page', 20)));
        $page = max(1, self::intArg($args, 'page', 1));

        $query = [
            'post_type' => $type,
            'post_status' => $status,
            'posts_per_page' => $perPage,
            'paged' => $page,
            'orderby' => 'modified',
            'order' => 'DESC',
            'perm' => 'editable',
            'ignore_sticky_posts' => true,
        ];
        $search = self::strArg($args, 'search');
        if ($search !== null && trim($search) !== '') {
            $query['s'] = $search;
        }
        if (!current_user_can($typeObject->cap->edit_others_posts)) {
            // Without this, total and total_pages would also count other users' posts.
            $query['author'] = get_current_user_id();
        }
        $result = new \WP_Query($query);

        $items = [];
        foreach ($result->posts as $post) {
            if (!current_user_can('edit_post', $post->ID)) {
                continue;
            }
            $link = get_permalink($post->ID);
            $items[] = [
                'id' => (int) $post->ID,
                'title' => (string) $post->post_title,
                'status' => (string) $post->post_status,
                'post_type' => (string) $post->post_type,
                'slug' => (string) $post->post_name,
                'modified' => self::modifiedText($post),
                'link' => is_string($link) ? $link : null,
                'is_divi' => self::isDivi($post),
            ];
        }

        return [
            'items' => $items,
            'total' => (int) $result->found_posts,
            'total_pages' => (int) $result->max_num_pages,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    public static function getPage(array $args): array
    {
        return self::guard(function () use ($args) {
            $loaded = PageStore::load(self::intArg($args, 'post_id', 0), false);
            $post = $loaded['post'];
            $layout = $loaded['layout'];

            $path = self::strArg($args, 'path');
            $maxDepth = max(1, self::intArg($args, 'max_depth', 99));
            $outline = $layout->outline(self::boolArg($args, 'with_attrs', true), $maxDepth, $path === '' ? null : $path);

            $state = ['editable' => $layout->isComplete()];
            if (!$layout->isComplete()) {
                $state['warning'] = 'This page could not be parsed completely (' . (string) $layout->incompleteReason()
                    . '). The outline below may be partial, and the page cannot be edited through this tool; edit it in the Visual Builder.';
            }

            return $state + [
                'id' => (int) $post->ID,
                'title' => (string) $post->post_title,
                'slug' => (string) $post->post_name,
                'status' => (string) $post->post_status,
                'post_type' => (string) $post->post_type,
                'template' => self::templateOf((int) $post->ID),
                'modified' => self::modifiedText($post),
                'content_hash' => $layout->contentHash(),
                'wrapped' => $layout->isWrapped(),
                'outline' => $outline,
            ] + ComponentTools::pageNote($layout) + PageStore::urls((int) $post->ID);
        });
    }

    public static function createPage(array $args, $raw = null): array
    {
        return self::guard(function () use ($args, $raw) {
            $title = trim((string) self::strArg($args, 'title'));
            if ($title === '') {
                throw new ToolException('"title" is required.');
            }
            $type = self::strArg($args, 'post_type');
            $type = $type === null || $type === '' ? 'page' : $type;
            PageStore::postTypeObject($type);
            $status = self::strArg($args, 'status');
            $status = $status === null || $status === '' ? 'draft' : $status;
            self::assertStatus($type, $status);
            $template = self::strArg($args, 'template');
            if ($template !== null) {
                PageStore::checkTemplate($template, $type);
            }

            $reference = isset($args['reference_post_id']) && (int) $args['reference_post_id'] > 0 ? (int) $args['reference_post_id'] : null;
            $conventions = Conventions::forNewPost($type, $reference);

            $nodes = self::nodesFrom($args, $raw);
            $layout = Layout::fromContent('');
            $layout->replaceRoots($nodes, $conventions['wrap']);
            RecipientFields::assertConfirmed([], $layout->roots(), StrictFlag::arg($args, RecipientFields::ARGUMENT));

            $fields = [
                'post_type' => $type,
                'post_title' => sanitize_text_field($title),
                'post_status' => $status,
            ];
            $slug = self::strArg($args, 'slug');
            if ($slug !== null && $slug !== '') {
                $fields['post_name'] = sanitize_title($slug);
            }
            if (isset($args['parent']) && (int) $args['parent'] > 0) {
                self::assertParent((int) $args['parent'], 0);
                $fields['post_parent'] = (int) $args['parent'];
            }

            $report = PageStore::create($fields, $layout, $conventions['meta'], $template);
            $report['conventions_source'] = $conventions['source'];
            $report['next_step'] = self::NEXT_STEP;
            SeoTools::attachCheck($report, $layout, (int) $report['post_id']);
            return $report;
        });
    }

    public static function replacePage(array $args, $raw = null): array
    {
        return self::guard(function () use ($args, $raw) {
            $loaded = PageStore::load(self::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = self::parseContent((string) $post->post_content);

            self::assertExpected($args, $layout, null, false);
            $nodes = self::nodesFrom($args, $raw);
            if (count($nodes) === 0 && !self::boolArg($args, 'allow_empty', false)) {
                throw new ToolException('The new layout is empty, which would remove everything from the page. Pass allow_empty: true if you really want an empty page; the previous state stays available through restore_version.');
            }

            $warnings = [];
            $wrap = $before->isWrapped() || self::conventionWrap((string) $post->post_type);
            if (self::hasNonDiviTopLevel($before)) {
                $warnings[] = 'The previous content was not a Divi 5 layout and has been replaced entirely.';
            }
            $layout->replaceRoots($nodes, $wrap);
            ComponentTools::assertIntact($before, $layout, $args);
            RecipientFields::assertConfirmed($before->roots(), $layout->roots(), StrictFlag::arg($args, RecipientFields::ARGUMENT));

            $report = PageStore::save($post, $layout, $before);

            if (self::containsDivi($layout)) {
                foreach (Conventions::FORCED_META as $key => $value) {
                    if (get_post_meta($post->ID, $key, true) !== $value) {
                        update_post_meta($post->ID, $key, $value);
                    }
                }
            }

            $report['warnings'] = array_merge($report['warnings'], $warnings);
            $report['dropped_texts'] = TextExtractor::dropped($before->topNodes(), $layout->topNodes());
            $report['next_step'] = self::NEXT_STEP;
            SeoTools::attachCheck($report, $layout, (int) $post->ID);
            return $report;
        });
    }

    public static function setPageMeta(array $args): array
    {
        return self::guard(function () use ($args) {
            $loaded = PageStore::load(self::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];

            $fields = [];
            $title = self::strArg($args, 'title');
            if ($title !== null) {
                if (trim($title) === '') {
                    throw new ToolException('"title" may not be empty.');
                }
                $fields['post_title'] = sanitize_text_field($title);
            }
            $slug = self::strArg($args, 'slug');
            if ($slug !== null) {
                if (sanitize_title($slug) === '') {
                    throw new ToolException('"slug" may not be empty.');
                }
                $fields['post_name'] = sanitize_title($slug);
            }
            $status = self::strArg($args, 'status');
            if ($status !== null) {
                if ($status === 'trash') {
                    throw new ToolException('The status "trash" cannot be set here. Use trash_content to move a page to the trash.');
                }
                self::assertStatus((string) $post->post_type, $status);
                $fields['post_status'] = $status;
            }
            $template = self::strArg($args, 'template');
            if ($template !== null) {
                PageStore::checkTemplate($template, (string) $post->post_type);
            }
            if (isset($args['parent']) && is_numeric($args['parent'])) {
                $parent = (int) $args['parent'];
                if ($parent > 0) {
                    self::assertParent($parent, (int) $post->ID);
                }
                $fields['post_parent'] = max(0, $parent);
            }
            $excerpt = self::strArg($args, 'excerpt');
            if ($excerpt !== null) {
                $fields['post_excerpt'] = sanitize_textarea_field($excerpt);
            }
            if (count($fields) === 0 && $template === null) {
                throw new ToolException('Nothing to change: pass at least one of title, slug, status, template, parent or excerpt.');
            }

            return PageStore::save($post, $layout, $layout, $fields, $template);
        });
    }

    public static function getPreviewLink(array $args): array
    {
        $id = self::intArg($args, 'post_id', 0);
        $post = $id > 0 ? get_post($id) : null;
        if (!$post) {
            throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $id));
        }
        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf('You may not edit post %d, so no preview link can be made for it.', $post->ID));
        }
        return PreviewLink::create($post);
    }

    public static function trashContent(array $args): array
    {
        $id = self::intArg($args, 'post_id', 0);
        $post = $id > 0 ? get_post($id) : null;
        if (!$post) {
            throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $id));
        }
        if (!PageStore::canCreateType((string) $post->post_type)) {
            throw new ToolException(sprintf('Post %d: ', $post->ID) . PageStore::typeRefusal((string) $post->post_type, 'trashed', true));
        }
        if (!current_user_can('delete_post', $post->ID)) {
            throw new ToolException(sprintf('The connected WordPress user may not delete post %d.', $post->ID));
        }
        if ($post->post_status === 'trash') {
            throw new ToolException(sprintf('Post %d is already in the trash.', $post->ID));
        }
        ComponentTools::assertUnused($post, $args);

        $typeObject = get_post_type_object((string) $post->post_type);
        $singular = $typeObject && isset($typeObject->labels->singular_name) ? strtolower((string) $typeObject->labels->singular_name) : 'post';
        $plural = $typeObject && isset($typeObject->labels->name) ? (string) $typeObject->labels->name : 'content';

        $result = wp_trash_post($post->ID);
        if (!$result) {
            throw new ToolException(sprintf('WordPress could not move post %d to the trash.', $post->ID));
        }
        SiteCatalog::flush();

        return [
            'post_id' => (int) $post->ID,
            'title' => (string) $post->post_title,
            'status' => 'trash',
            'message' => sprintf('The %s was moved to the trash. It is not deleted: restore it from the Trash view of "%s" in the WordPress admin.', $singular, $plural),
        ];
    }

    // --------------------------------------------- helpers shared with other tool classes

    /** Runs a handler body and turns a layout failure into a tool error with the same text. */
    public static function guard(callable $body)
    {
        try {
            return $body();
        } catch (LayoutException $e) {
            throw new ToolException($e->getMessage());
        }
    }

    public static function intArg(array $args, string $key, int $default): int
    {
        return isset($args[$key]) && is_numeric($args[$key]) ? (int) $args[$key] : $default;
    }

    public static function strArg(array $args, string $key): ?string
    {
        return isset($args[$key]) && is_scalar($args[$key]) ? (string) $args[$key] : null;
    }

    public static function boolArg(array $args, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        $value = filter_var($args[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $value === null ? $default : $value;
    }

    const NEXT_STEP = 'Open get_preview_link for this post and look at it on desktop and phone width before reporting to the user.';
    const HASH_REQUIRED_PAGE = 'Pass expected_content_hash from your latest get_page call, so an outdated view of the page cannot overwrite newer content.';
    const HASH_REQUIRED_MODULE = 'Pass expected_hash (the module\'s hash) or expected_content_hash from your latest get_page call, so an outdated view of the page cannot overwrite newer content.';

    /**
     * Every content edit must say which state of the page it was based on.
     * With $path (a module edit) the module hash expected_hash is accepted as well;
     * otherwise only expected_content_hash counts.
     *
     * @throws ToolException when no hash was passed, or one differs from the current state
     */
    public static function assertExpected(array $args, Layout $layout, ?string $path, bool $allowNodeHash = true): void
    {
        $content = self::strArg($args, 'expected_content_hash');
        $node = self::strArg($args, 'expected_hash');
        $hasContent = $content !== null && $content !== '';
        $hasNode = $allowNodeHash && $path !== null && $node !== null && $node !== '';
        if (!$hasContent && !$hasNode) {
            // Name only the parameters this tool accepts.
            throw new ToolException($allowNodeHash && $path !== null ? self::HASH_REQUIRED_MODULE : self::HASH_REQUIRED_PAGE);
        }
        if ($hasContent) {
            self::assertHash($content, $layout->contentHash());
        }
        if ($hasNode) {
            self::assertHash($node, $layout->hashOf((string) $path));
        }
    }

    /**
     * The argument from the object-decoded form when there is one (keeps [] and {} apart), else from the arrays.
     *
     * @param \stdClass|null $raw
     * @return mixed null when absent
     */
    public static function rawArg($raw, array $args, string $key)
    {
        if ($raw instanceof \stdClass && property_exists($raw, $key)) {
            return $raw->{$key};
        }
        return array_key_exists($key, $args) ? $args[$key] : null;
    }

    /** @throws ToolException when a hash was given and differs from the current one */
    public static function assertHash(?string $expected, string $actual): void
    {
        if ($expected !== null && $expected !== '' && $expected !== $actual) {
            throw new ToolException(sprintf('The page changed since you read it (expected %s, now %s). Call get_page again and retry.', $expected, $actual));
        }
    }

    public static function parseContent(string $content): Layout
    {
        return Layout::fromContent($content);
    }

    /**
     * Parses the "layout" argument into nodes carrying the site's builderVersion.
     *
     * @return Node[]
     */
    public static function nodesFrom(array $args, $raw = null): array
    {
        if (!array_key_exists('layout', $args)) {
            throw new ToolException('"layout" is required: a list of module objects. See get_authoring_guide for the format.');
        }
        $nodes = NodeFactory::listFromSpec(self::rawArg($raw, $args, 'layout'));
        self::stampBuilderVersion($nodes);
        return $nodes;
    }

    /**
     * Gives every Divi module node (divi/*, or a module of another plugin) that lacks a top-level builderVersion the site's Divi version.
     * Without a known version nothing is added.
     *
     * @param Node[] $nodes
     */
    public static function stampBuilderVersion(array $nodes): void
    {
        $version = self::diviVersion();
        if ($version !== null) {
            self::stamp($nodes, $version);
        }
    }

    public static function diviVersion(): ?string
    {
        if (defined('ET_BUILDER_VERSION') && (string) constant('ET_BUILDER_VERSION') !== '') {
            return (string) constant('ET_BUILDER_VERSION');
        }
        try {
            $theme = wp_get_theme();
            $parent = $theme->parent();
            if ($parent) {
                $version = $parent->get('Version');
            } elseif (strtolower((string) $theme->get_template()) === 'divi') {
                $version = $theme->get('Version');
            } else {
                $version = false;
            }
            return is_string($version) && $version !== '' ? $version : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @param Node[] $nodes */
    private static function stamp(array $nodes, string $version): void
    {
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            if (ModuleNames::isModule($node->name)) {
                if ($node->attrs === null) {
                    $node->attrs = new \stdClass();
                }
                if (!property_exists($node->attrs, 'builderVersion')) {
                    $node->attrs->builderVersion = $version;
                }
            }
            self::stamp($node->children, $version);
        }
    }

    /** Draft, pending, private or publish; the last two need the publish capability of the type. */
    public static function assertStatus(string $postType, string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new ToolException(sprintf('Status "%s" is not allowed. Use one of: %s.', $status, implode(', ', self::STATUSES)));
        }
        if ($status === 'publish' || $status === 'private') {
            $typeObject = get_post_type_object($postType);
            if ($typeObject === null || !current_user_can($typeObject->cap->publish_posts)) {
                throw new ToolException(sprintf('The connected WordPress user may not publish posts of type "%s". Use status "draft" or "pending" instead.', $postType));
            }
        }
    }

    private static function assertParent(int $parent, int $self): void
    {
        $post = get_post($parent);
        if (!$post || $parent === $self) {
            throw new ToolException(sprintf('No page with ID %d to use as parent. Use list_content to find valid IDs.', $parent));
        }
        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf('You may not edit post %d, so it cannot be used as parent.', $post->ID));
        }
    }

    /** GMT modification time; drafts can carry the zero date there, then the site-local time is given. */
    private static function modifiedText(\WP_Post $post): string
    {
        $gmt = (string) $post->post_modified_gmt;
        if ($gmt !== '' && strpos($gmt, '0000-00-00') !== 0) {
            return $gmt . ' UTC';
        }
        return (string) $post->post_modified . ' (site time)';
    }

    private static function templateOf(int $postId): string
    {
        $template = get_post_meta($postId, '_wp_page_template', true);
        return is_string($template) && $template !== '' ? $template : 'default';
    }

    private static function isDivi(\WP_Post $post): bool
    {
        return strpos((string) $post->post_content, '<!-- wp:divi/') !== false
            || get_post_meta($post->ID, '_et_pb_use_divi_5', true) === 'on';
    }

    /** True when the layout has any top-level block that is not a Divi block, or any non-blank free HTML at the top level. */
    public static function hasNonDiviTopLevel(Layout $layout): bool
    {
        foreach ($layout->topNodes() as $node) {
            if ($node->isBlock()) {
                if (!ModuleNames::isModule($node->name)) {
                    return true;
                }
            } elseif (trim($node->raw) !== '') {
                return true;
            }
        }
        return false;
    }

    private static function containsDivi(Layout $layout): bool
    {
        foreach ($layout->roots() as $node) {
            if (ModuleNames::isModule($node->name)) {
                return true;
            }
        }
        return false;
    }

    public static function conventionWrap(string $postType): bool
    {
        try {
            return (bool) Conventions::forNewPost($postType)['wrap'];
        } catch (\Throwable $e) {
            return true;
        }
    }
}
