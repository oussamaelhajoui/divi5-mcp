<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\Components;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\ComponentStore;
use Divi5Mcp\Wp\PageStore;

/**
 * Divi Components (Divi 5.15+): reusable library items with fields and slots, and their instances on pages.
 * Storage was read from the Divi 5.18.2 source (see Layout\Components); it was not run against a real Divi here.
 */
final class ComponentTools extends AbstractToolProvider
{
    const GROUP = 'pages';
    const FORCE_HINT = 'Slot content (the modules inside a divi/global-slot of an instance) can be edited freely; everything else of an instance comes from the component and is changed in the component itself (get_component), and a slot of a component may only go when no instance fills it. Pass force: true to do it anyway. Nothing was saved.';
    const BREAKS = [
        'Trashing, unpublishing or deleting the library item: Divi only expands a published component, so every instance stops showing.',
        'Removing a slot from the component or changing its slotId: the content instances put in that slot no longer shows.',
        'Editing an instance outside its slots: Divi overwrites it with the component on the next render or save (only fields the component lists may differ).',
        'Removing the "global" scope of the library item: its instances are no longer synchronized.',
        'Placing a component inside itself (directly or through another component): Divi leaves such a reference unexpanded.',
    ];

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
        return [[
            'id' => 'components',
            'title' => 'Components and slots',
            'order' => 46,
            'text' => "Components and slots (Divi 5.15+): a component is a library item with scope \"global\" that pages reuse; what may differ per page are its fields and its slots.\n"
                . "- On a page an instance is a divi/global-layout block. get_page lists them under \"components\" (component id and title, fields this instance overrides, what each slot holds); the block's raw attrs are Divi's snapshot, do not write them by hand.\n"
                . "- list_components: the components with their slots (slot_id, label) and fields. get_component: one component with its outline, where it is used and what would break it. Check used_on before you change or trash a component.\n"
                . "- insert_component {post_id, component_id, parent_path, slots: {slot id or label: [modules]}, fields: {\"content.innerContent.desktop.value\": ...}}: adds an instance. Only fields of the component's root module can be set; nested fields are set in the Visual Builder.\n"
                . "- Editing: modules inside a slot of an instance are yours (update_module, insert_module, delete_module work as usual). Everything else of an instance is synchronized: change the component (it is a library item: get_page on its id) and every instance follows. update_module, insert_module, move_module, delete_module and replace_page refuse a change that would alter or remove an instance, or remove a slot from a component, unless you pass force: true; trash_content refuses a component that still has instances, unless force: true.\n"
                . "- A slot holds modules (no sections or columns). An empty slot renders nothing.\n"
                . "- Unverified at runtime: these tools follow the Divi 5.18.2 source; look at get_preview_link after inserting an instance.",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'list_components',
            'Lists the Divi components of this site (library items with scope "global", Divi 5.15+): id, title, status, root module, slots (slot_id, label) and the fields an instance may override. Paged; only items you may edit.',
            [
                'search' => ['type' => 'string', 'description' => 'Search in title and content.'],
                'per_page' => ['type' => 'integer', 'description' => '1-50, default 20.'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'listComponents']
        ));

        $registry->register(new Tool(
            'get_component',
            'Reads one Divi component: its slots and fields (with the component\'s own values), its module outline, the pages that hold an instance (used_on, with paths) and what would break it. Call it before insert_component and before changing or trashing a component.',
            [
                'component_id' => ['type' => 'integer', 'description' => 'Library ID of the component (from list_components).'],
                'with_attrs' => ['type' => 'boolean', 'description' => 'true: include the attributes in the outline. Default false.'],
            ],
            ['component_id'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getComponent']
        ));

        $registry->register(new Tool(
            'insert_component',
            'Adds an instance of a published Divi component to a page, with content for its slots and values for the fields of its root module. Same rules as insert_module: expected_content_hash from get_page is required, the page is validated and gets a restore point. The instance is written in the shape Divi 5.18.2 stores (unverified against a running Divi): check get_preview_link afterwards.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'Target page.'],
                'component_id' => ['type' => 'integer', 'description' => 'Library ID of the component.'],
                'parent_path' => ['type' => 'string', 'description' => 'Path of the parent module; omit for the top level (only when the component is a section).'],
                'index' => ['type' => 'integer', 'description' => 'Position among the parent\'s children, -1 (default) = last.'],
                'slots' => ['type' => 'object', 'description' => 'Slot content: {slot id or slot label: [{"module": "divi/text", "attrs": {...}}, ...]}. Slots you leave out stay empty.', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'object']]],
                'fields' => ['type' => 'object', 'description' => 'Field values of the root module: {dot path: value}, for example {"content.innerContent.desktop.value": "<p>Text</p>"}. Only paths under a field that get_component lists with on "root".'],
                'expected_content_hash' => ['type' => 'string', 'description' => 'content_hash from your latest get_page.'],
            ],
            ['post_id', 'component_id', 'expected_content_hash'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'insertComponent']
        ));
    }

    public static function listComponents(array $args): array
    {
        $reason = ComponentStore::unavailable();
        if ($reason !== null) {
            return ['available' => false, 'components' => [], 'total' => 0, 'note' => $reason];
        }
        $per = max(1, min(50, ContentTools::intArg($args, 'per_page', 20)));
        $page = max(1, ContentTools::intArg($args, 'page', 1));
        $found = ComponentStore::query($per, $page, ContentTools::strArg($args, 'search'));
        $items = [];
        foreach ($found['posts'] as $post) {
            if (!current_user_can('edit_post', (int) $post->ID)) {
                continue;
            }
            $info = self::describe($post);
            $items[] = [
                'id' => (int) $post->ID,
                'title' => (string) $post->post_title,
                'status' => (string) $post->post_status,
                'type' => ComponentStore::term((int) $post->ID, 'layout_type'),
                'root_module' => $info['root_module'],
                'slots' => array_map(static function (array $slot): array {
                    return ['slot_id' => $slot['slot_id'], 'label' => $slot['label']];
                }, $info['slots']),
                'fields' => array_map(static function (array $field): array {
                    return ['on' => $field['on'], 'module' => $field['module'], 'attr' => $field['attr'], 'sub' => $field['sub']];
                }, $info['fields']),
                'uses_components' => $info['uses_components'],
                'modified' => (string) $post->post_modified_gmt,
            ];
        }
        $out = ['available' => true, 'components' => $items, 'total' => $found['total'], 'page' => $page, 'per_page' => $per];
        if (!taxonomy_exists('scope')) {
            $out['note'] = 'The library taxonomy "scope" does not exist on this site, so no component can be told apart from a plain library item.';
        } elseif ($found['total'] === 0) {
            $out['note'] = 'No components yet. A component is made in the Visual Builder (save a section, row or module to the library as a component); list_library shows the plain library items.';
        }
        return $out;
    }

    public static function getComponent(array $args): array
    {
        $reason = ComponentStore::unavailable();
        if ($reason !== null) {
            throw new ToolException($reason);
        }
        $post = self::componentPost(ContentTools::intArg($args, 'component_id', 0));
        $layout = Layout::fromContent((string) $post->post_content);
        $info = Components::describeTemplate($layout->roots());
        $root = $layout->roots()[0] ?? null;
        foreach ($info['fields'] as $n => $field) {
            if ($field['on'] === 'root' && $root !== null) {
                $info['fields'][$n]['component_value'] = self::valueAt($root->attrs, explode('.', $field['attr']));
            }
        }
        $usage = ComponentStore::usage((int) $post->ID);
        $insertable = (string) $post->post_status === 'publish' && $layout->isComplete() && $info['root_module'] !== null;
        return [
            'id' => (int) $post->ID,
            'title' => (string) $post->post_title,
            'status' => (string) $post->post_status,
            'type' => ComponentStore::term((int) $post->ID, 'layout_type'),
            'content_hash' => $layout->contentHash(),
            'root_module' => $info['root_module'],
            'children_are_per_instance' => $info['local_children'],
            'slots' => $info['slots'],
            'fields' => $info['fields'],
            'uses_components' => $info['uses_components'],
            'outline' => $layout->outline(ContentTools::boolArg($args, 'with_attrs', false)),
            'used_on' => $usage['posts'],
            'used_on_truncated' => $usage['truncated'],
            'insertable' => $insertable,
            'insertable_note' => $insertable ? 'insert_component can add an instance.' : 'Not insertable: a component must be published, parsable and not empty before Divi shows its instances.',
            'breaks_when' => self::BREAKS,
            'how_to_edit' => 'The component is a library item: get_page / update_module on its id change every instance. Slot content belongs to each page.',
        ];
    }

    public static function insertComponent(array $args, $raw = null): array
    {
        return ContentTools::guard(function () use ($args, $raw) {
            $reason = ComponentStore::unavailable();
            if ($reason !== null) {
                throw new ToolException($reason . ' Nothing was saved.');
            }
            $component = self::componentPost(ContentTools::intArg($args, 'component_id', 0));
            if ((string) $component->post_status !== 'publish') {
                throw new ToolException(sprintf('Component %d is not published (status "%s"); Divi only shows instances of a published component. Nothing was saved.', $component->ID, (string) $component->post_status));
            }
            $source = Layout::fromContent((string) $component->post_content);
            if (!$source->isComplete()) {
                throw new ToolException(sprintf('Component %d could not be parsed completely, so it cannot be inserted.', $component->ID));
            }

            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);
            ContentTools::assertExpected($args, $layout, null, false);
            if ((string) $post->post_type === ComponentStore::POST_TYPE && ComponentStore::reaches((int) $component->ID, (int) $post->ID)) {
                throw new ToolException(sprintf('Component %d contains library item %d (or is that item), so an instance there would reference itself. Nothing was saved.', $component->ID, $post->ID));
            }

            $slots = [];
            $given = ContentTools::rawArg($raw, $args, 'slots');
            $given = $given instanceof \stdClass ? get_object_vars($given) : $given;
            if ($given !== null && !is_array($given)) {
                throw new ToolException('"slots" must be an object: {slot id or label: [modules]}.');
            }
            foreach ((array) $given as $key => $specs) {
                $nodes = NodeFactory::listFromSpec($specs);
                ContentTools::stampBuilderVersion($nodes);
                $slots[(string) $key] = $nodes;
            }
            $fields = ContentTools::rawArg($raw, $args, 'fields');
            $fields = $fields instanceof \stdClass ? get_object_vars($fields) : $fields;
            if ($fields !== null && !is_array($fields)) {
                throw new ToolException('"fields" must be an object: {dot path: value}.');
            }

            $node = Components::buildInstance((int) $component->ID, $source->roots(), $slots, (array) $fields, ContentTools::diviVersion());
            $parent = ContentTools::strArg($args, 'parent_path');
            $parent = $parent === '' ? null : $parent;
            if ($parent === null && !$layout->isWrapped() && ContentTools::conventionWrap((string) $post->post_type)) {
                throw new ToolException(sprintf('Cannot insert at the top level of post %d: it is not wrapped in divi/placeholder, which this site\'s Divi pages are. Pass parent_path, or rebuild the page with replace_page first.', $post->ID));
            }
            $path = $layout->insert($parent, ContentTools::intArg($args, 'index', -1), $node);
            self::assertIntact($before, $layout, $args);

            $report = PageStore::save($post, $layout, $before);
            $report['path'] = $path;
            $report['hash'] = $layout->hashOf($path);
            $report['component'] = ['id' => (int) $component->ID, 'title' => (string) $component->post_title];
            foreach (Components::instances($layout->roots()) as $instance) {
                if ($instance['path'] === $path) {
                    $report['instance'] = ['overrides' => $instance['overrides'], 'slots' => $instance['slots']];
                }
            }
            $report['note'] = 'Written in the shape Divi 5.18.2 stores for an instance; not verified against a running Divi here.';
            $report['next_step'] = ContentTools::NEXT_STEP;
            return $report;
        });
    }

    /**
     * Refuses an edit that would change or remove a component instance outside its slots, or remove a slot from a
     * component, unless the caller passed force: true. Called by the page-writing tools before they save.
     */
    public static function assertIntact(Layout $before, Layout $after, array $args): void
    {
        if (ContentTools::boolArg($args, 'force', false)) {
            return;
        }
        $problems = Components::brokenBy($before->roots(), $after->roots());
        if (count($problems) > 0) {
            throw new ToolException('This change would break a Divi component: ' . implode('; ', $problems) . '. ' . self::FORCE_HINT);
        }
    }

    /**
     * Refuses to trash a component that pages still hold instances of, unless the caller passed force: true.
     * Called by trash_content.
     */
    public static function assertUnused(\WP_Post $post, array $args): void
    {
        if ((string) $post->post_type !== ComponentStore::POST_TYPE || ContentTools::boolArg($args, 'force', false) || !ComponentStore::isComponent((int) $post->ID)) {
            return;
        }
        $usage = ComponentStore::usage((int) $post->ID);
        if (count($usage['posts']) === 0) {
            return;
        }
        $where = [];
        foreach (array_slice($usage['posts'], 0, 10) as $used) {
            $where[] = sprintf('post %d ("%s") at %s', $used['post_id'], $used['title'], implode(', ', $used['paths']));
        }
        throw new ToolException(sprintf(
            'Library item %d is a Divi component with instances on %d post(s): %s. In the trash it is no longer published, so those instances show nothing. Remove the instances first, or pass force: true. Nothing was changed.',
            $post->ID,
            count($usage['posts']),
            implode('; ', $where)
        ));
    }

    /**
     * For get_page: the component instances of a page in plain words. Empty when the page has none.
     *
     * @return array<string, mixed>
     */
    public static function pageNote(Layout $layout): array
    {
        try {
            $instances = Components::instances($layout->roots());
            $shells = Components::shellIds($layout->roots());
        } catch (\Throwable $e) {
            return [];
        }
        if (count($instances) === 0 && count($shells) === 0) {
            return [];
        }
        $out = [];
        $known = [];
        foreach ($instances as $instance) {
            $id = $instance['component_id'];
            if (!isset($known[$id])) {
                $post = $id > 0 ? get_post($id) : null;
                $known[$id] = ['title' => '', 'state' => 'missing: no library item with this ID, the instance shows nothing', 'labels' => []];
                if ($post && (string) $post->post_type === ComponentStore::POST_TYPE) {
                    $known[$id]['title'] = (string) $post->post_title;
                    $known[$id]['state'] = (string) $post->post_status === 'publish' ? 'ok' : 'not published (status "' . (string) $post->post_status . '"): the instance shows nothing';
                    try {
                        foreach (Components::describeTemplate(Layout::fromContent((string) $post->post_content)->roots())['slots'] as $slot) {
                            $known[$id]['labels'][$slot['slot_id']] = $slot['label'];
                        }
                    } catch (\Throwable $e) {
                        $known[$id]['labels'] = [];
                    }
                }
            }
            $slots = [];
            foreach ($instance['slots'] as $slot) {
                $slots[] = [
                    'slot_id' => $slot['slot_id'],
                    'label' => $known[$id]['labels'][$slot['slot_id']] ?? '',
                    'path' => $slot['path'],
                    'filled_with' => count($slot['modules']) > 0 ? $slot['modules'] : 'nothing (the slot renders nothing)',
                ];
            }
            $out[] = [
                'path' => $instance['path'],
                'component_id' => $id,
                'component_title' => $known[$id]['title'],
                'component_state' => $known[$id]['state'],
                'stands_for' => $instance['module'],
                'overridden_fields' => $instance['overrides'],
                'slots' => $slots,
            ];
        }
        $note = ['components' => $out, 'components_note' => 'Each entry is an instance of a Divi component (a divi/global-layout block). Edit modules inside its slots freely; the rest is synchronized from the component (get_component). See get_authoring_guide {topic: "components"}.'];
        if (count($shells) > 0) {
            $note['component_slots'] = $shells;
            $note['components_note'] .= ' This layout defines slots itself (component_slots): removing one drops the content every instance put in it.';
        }
        if (count($out) === 0) {
            unset($note['components']);
        }
        return $note;
    }

    private static function componentPost(int $id): \WP_Post
    {
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || (string) $post->post_type !== ComponentStore::POST_TYPE) {
            throw new ToolException(sprintf('No library item with ID %d. Use list_components.', $id));
        }
        if (!current_user_can('read_post', $post->ID) || ((string) $post->post_status !== 'publish' && !current_user_can('edit_post', $post->ID))) {
            throw new ToolException(sprintf('You may not read library item %d.', $post->ID));
        }
        if (!ComponentStore::isComponent((int) $post->ID)) {
            throw new ToolException(sprintf('Library item %d is not a component (its scope is not "global"); use insert_from_library for a plain library item, or list_components.', $post->ID));
        }
        return $post;
    }

    /** @return array<string, mixed> */
    private static function describe(\WP_Post $post): array
    {
        try {
            return Components::describeTemplate(Layout::fromContent((string) $post->post_content)->roots());
        } catch (\Throwable $e) {
            return ['root_module' => null, 'local_children' => false, 'fields' => [], 'slots' => [], 'uses_components' => []];
        }
    }

    /**
     * @param mixed $value
     * @param string[] $path
     * @return mixed the value at the path, capped; null when absent
     */
    private static function valueAt($value, array $path)
    {
        foreach ($path as $key) {
            if (!($value instanceof \stdClass) || !property_exists($value, $key)) {
                return null;
            }
            $value = $value->{$key};
        }
        $json = json_encode($value);
        if (is_string($json) && strlen($json) > 2000) {
            return '(more than 2000 characters; read it with get_component with_attrs: true)';
        }
        return $value;
    }
}
