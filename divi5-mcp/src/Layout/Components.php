<?php
namespace Divi5Mcp\Layout;

/**
 * Divi Components (5.15+): a library item with scope "global" is the component, a page holds a reference block
 * divi/global-layout {"globalModule": <library id>, "blockName": <root module>, "localAttrs": {...},
 * "localAttrOverridePaths": [...]} whose children are a snapshot of the component's children. Fields an instance may
 * override are listed in "localAttrsMap" on the component's nodes; a divi/global-slot {"slotId"} inside the component
 * is a placeholder that every instance fills with its own modules (the slot block with the same slotId in its
 * snapshot). Shapes from Divi 5.18.2: FrontEnd/BlockParser/BlockParserStore.php (get_global_layout_content),
 * Packages/ModuleLibrary/GlobalSlot/GlobalSlotUtils.php, Packages/ModuleUtils/ComponentLocalAttrsUtils.php and
 * visual-builder/build/serialized-post.js. Pure.
 */
final class Components
{
    const REF = 'divi/global-layout';
    const SLOT = 'divi/global-slot';
    /** Component metadata the builder leaves out of an instance snapshot (serialized-post.js). */
    const META_KEYS = ['globalModule', 'localAttrs', 'localAttrOverridePaths', 'localAttrsMap', 'localChildren', 'globalParent', 'blockName', 'globalModuleTemplate'];
    const PATH_PATTERN = '/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*\z/';
    const MAX_FIELDS = 40;

    /** The library id a reference block points at, 0 when it has none. */
    public static function referenceId(Node $node): int
    {
        $id = $node->attrs !== null && property_exists($node->attrs, 'globalModule') ? $node->attrs->globalModule : null;
        if (is_int($id)) {
            return max(0, $id);
        }
        return is_string($id) && preg_match('/^[1-9][0-9]{0,15}\z/', $id) === 1 ? (int) $id : 0;
    }

    /** The module a reference block stands for ("blockName"), null when the reference does not say. */
    public static function referencedModule(Node $node): ?string
    {
        $name = $node->attrs !== null && property_exists($node->attrs, 'blockName') ? $node->attrs->blockName : null;
        return is_string($name) && $name !== '' ? $name : null;
    }

    /** What is wrong with a reference block, null when it is well formed. */
    public static function referenceError(Node $node): ?string
    {
        if (self::referenceId($node) <= 0) {
            return 'a divi/global-layout block must point at a component with "globalModule" (the ID of a library item); build it with insert_component instead of by hand.';
        }
        return null;
    }

    /**
     * The slots a reference block fills, with their paths: slot blocks in its snapshot, not those of a nested reference.
     *
     * @return array<int, array{path: string, node: Node}>
     */
    public static function filledSlots(Node $reference, string $path): array
    {
        $out = [];
        self::collectSlots($reference->children, $path === '' ? '' : $path . '.', $out);
        return $out;
    }

    /** @param Node[] $nodes */
    private static function collectSlots(array $nodes, string $prefix, array &$out): void
    {
        $i = 0;
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix . $i;
            $i++;
            if ($node->name === self::SLOT) {
                $out[] = ['path' => $path, 'node' => $node];
            } elseif ($node->name !== self::REF) {
                self::collectSlots($node->children, $path . '.', $out);
            }
        }
    }

    public static function slotId(Node $slot): string
    {
        $id = $slot->attrs !== null && property_exists($slot->attrs, 'slotId') ? $slot->attrs->slotId : '';
        return is_string($id) ? $id : '';
    }

    /**
     * A component read from the roots of its library item.
     *
     * @param Node[] $roots
     * @return array{root_module: ?string, local_children: bool, fields: array, slots: array, uses_components: int[]}
     */
    public static function describeTemplate(array $roots): array
    {
        $root = self::firstBlock($roots);
        $out = ['root_module' => $root === null ? null : (string) $root->name, 'local_children' => false, 'fields' => [], 'slots' => [], 'uses_components' => []];
        if ($root === null) {
            return $out;
        }
        $out['local_children'] = $root->attrs !== null && property_exists($root->attrs, 'localChildren') && $root->attrs->localChildren === true;
        self::describeNode($root, '0', true, $out);
        $out['uses_components'] = array_values(array_unique($out['uses_components']));
        return $out;
    }

    private static function describeNode(Node $node, string $path, bool $isRoot, array &$out): void
    {
        if ($node->name === self::REF) {
            $id = self::referenceId($node);
            if ($id > 0) {
                $out['uses_components'][] = $id;
            }
            return;
        }
        if ($node->name === self::SLOT) {
            $names = [];
            foreach ($node->children as $child) {
                if ($child->isBlock()) {
                    $names[] = (string) $child->name;
                }
            }
            $out['slots'][] = ['slot_id' => self::slotId($node), 'label' => self::adminLabel($node), 'path' => $path, 'placeholder_modules' => $names];
            return;
        }
        foreach (self::fieldMap($node) as $entry) {
            if (count($out['fields']) >= self::MAX_FIELDS) {
                break;
            }
            $out['fields'][] = [
                'on' => $isRoot ? 'root' : 'nested',
                'path' => $path,
                'module' => (string) $node->name,
                'attr' => $entry['attrName'],
                'sub' => $entry['subName'],
                'settable_by_insert_component' => $isRoot,
            ];
        }
        $i = 0;
        foreach ($node->children as $child) {
            if ($child->isBlock()) {
                self::describeNode($child, $path . '.' . $i, false, $out);
                $i++;
            }
        }
    }

    /**
     * The localAttrsMap of a node as a clean list.
     *
     * @return array<int, array{attrName: string, subName: string}>
     */
    public static function fieldMap(Node $node): array
    {
        $map = $node->attrs !== null && property_exists($node->attrs, 'localAttrsMap') ? $node->attrs->localAttrsMap : null;
        $out = [];
        foreach (is_array($map) ? $map : [] as $entry) {
            $entry = $entry instanceof \stdClass ? get_object_vars($entry) : $entry;
            if (!is_array($entry) || !isset($entry['attrName']) || !is_string($entry['attrName']) || $entry['attrName'] === '') {
                continue;
            }
            $out[] = ['attrName' => $entry['attrName'], 'subName' => isset($entry['subName']) && is_string($entry['subName']) ? $entry['subName'] : ''];
        }
        return $out;
    }

    /**
     * Whether an exact dot path may be overridden by an instance (Divi's
     * ComponentLocalAttrsUtils::is_local_attr_override_path_authorized).
     *
     * @param array<int, array{attrName: string, subName: string}> $map
     */
    public static function pathAuthorized(string $path, array $map): bool
    {
        $parts = explode('.', $path);
        if (in_array('', $parts, true)) {
            return false;
        }
        foreach ($map as $entry) {
            $attr = explode('.', $entry['attrName']);
            if (array_slice($parts, 0, count($attr)) !== $attr) {
                continue;
            }
            if ($entry['subName'] === '') {
                return true;
            }
            $sub = explode('.', $entry['subName']);
            if (in_array('', $sub, true)) {
                continue;
            }
            $direct = array_merge($attr, $sub);
            if (array_slice($parts, 0, count($direct)) === $direct) {
                return true;
            }
            // attr.<breakpoint>.<state>.sub
            $offset = count($attr) + 2;
            if ($offset + count($sub) <= count($parts) && array_slice($parts, $offset, count($sub)) === $sub) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every component instance in a tree.
     *
     * @param Node[] $roots
     * @return array<int, array{path: string, component_id: int, module: ?string, overrides: string[], has_snapshot: bool, slots: array}>
     */
    public static function instances(array $roots): array
    {
        $out = [];
        self::findInstances($roots, '', $out);
        return $out;
    }

    /** @param Node[] $nodes */
    private static function findInstances(array $nodes, string $prefix, array &$out): void
    {
        $i = 0;
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix . $i;
            $i++;
            if ($node->name === self::REF) {
                $overrides = [];
                $paths = $node->attrs !== null && property_exists($node->attrs, 'localAttrOverridePaths') ? $node->attrs->localAttrOverridePaths : null;
                foreach (is_array($paths) ? $paths : [] as $p) {
                    if (is_string($p) && $p !== '') {
                        $overrides[] = $p;
                    }
                }
                $slots = [];
                foreach (self::filledSlots($node, $path) as $slot) {
                    $names = [];
                    foreach ($slot['node']->children as $child) {
                        if ($child->isBlock()) {
                            $names[] = (string) $child->name;
                        }
                    }
                    $slots[] = ['slot_id' => self::slotId($slot['node']), 'path' => $slot['path'], 'modules' => $names];
                }
                $out[] = [
                    'path' => $path,
                    'component_id' => self::referenceId($node),
                    'module' => self::referencedModule($node),
                    'overrides' => $overrides,
                    'has_snapshot' => count($node->children) > 0,
                    'slots' => $slots,
                ];
            }
            self::findInstances($node->children, $path . '.', $out);
        }
    }

    /**
     * What an edit would break: instances that changed outside their slot content or disappeared, and slot
     * placeholders of a component that disappeared (their content on every instance would no longer show).
     *
     * @param Node[] $before
     * @param Node[] $after
     * @return string[] one sentence per problem, empty when nothing breaks
     */
    public static function brokenBy(array $before, array $after): array
    {
        $problems = [];
        $left = [];
        foreach (self::signatures($after) as $entry) {
            $left[$entry['signature']] = ($left[$entry['signature']] ?? 0) + 1;
        }
        foreach (self::signatures($before) as $entry) {
            if (($left[$entry['signature']] ?? 0) > 0) {
                $left[$entry['signature']]--;
                continue;
            }
            $problems[] = sprintf('the instance of component %d at path "%s" would be changed outside its slots or removed', $entry['component_id'], $entry['path']);
        }
        $kept = self::shellIds($after);
        foreach (self::shellIds($before) as $id) {
            if (!in_array($id, $kept, true)) {
                $problems[] = sprintf('the slot "%s" of this component would disappear, and with it the content every instance put in it', $id);
            }
        }
        return $problems;
    }

    /**
     * @param Node[] $roots
     * @return array<int, array{path: string, component_id: int, signature: string}>
     */
    private static function signatures(array $roots): array
    {
        $out = [];
        self::collectSignatures($roots, '', $out);
        return $out;
    }

    /** @param Node[] $nodes */
    private static function collectSignatures(array $nodes, string $prefix, array &$out): void
    {
        $i = 0;
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix . $i;
            $i++;
            if ($node->name === self::REF) {
                $out[] = ['path' => $path, 'component_id' => self::referenceId($node), 'signature' => sha1(self::signature($node, true))];
            }
            self::collectSignatures($node->children, $path . '.', $out);
        }
    }

    /** A node as text, without the content of the slots an instance fills. */
    private static function signature(Node $node, bool $isInstanceRoot = false): string
    {
        $text = (string) $node->name . json_encode($node->attrs);
        if ($node->name === self::SLOT && !$isInstanceRoot) {
            return $text;
        }
        $text .= '[';
        foreach ($node->children as $child) {
            if ($child->isBlock()) {
                $text .= self::signature($child) . ',';
            }
        }
        return $text . ']';
    }

    /**
     * Slot ids of slot placeholders that are not part of an instance (the slots a component defines).
     *
     * @param Node[] $nodes
     * @return string[]
     */
    public static function shellIds(array $nodes): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            if (!$node->isBlock() || $node->name === self::REF) {
                continue;
            }
            if ($node->name === self::SLOT) {
                $id = self::slotId($node);
                if ($id !== '') {
                    $ids[] = $id;
                }
                continue;
            }
            $ids = array_merge($ids, self::shellIds($node->children));
        }
        return array_values(array_unique($ids));
    }

    /**
     * A new instance of a component, in the shape the Visual Builder writes: the reference block with a full snapshot
     * of the root attributes, and a snapshot of the component's children with the given slot content.
     *
     * @param Node[] $templateRoots roots of the component's library item
     * @param array<string, Node[]> $slotContent slot id or slot label => modules
     * @param array<string, mixed> $fields dot path into the root attributes => value (only paths the component allows)
     * @throws LayoutException
     */
    public static function buildInstance(int $componentId, array $templateRoots, array $slotContent, array $fields, ?string $builderVersion): Node
    {
        $root = self::firstBlock($templateRoots);
        if ($root === null) {
            throw new LayoutException(sprintf('Component %d is empty, so it cannot be inserted.', $componentId));
        }
        if ($root->name === self::REF) {
            throw new LayoutException(sprintf('Component %d only wraps another component; insert that one instead.', $componentId));
        }
        $info = self::describeTemplate($templateRoots);
        $bySlot = self::resolveSlots($componentId, $info['slots'], $slotContent);

        $snapshot = new \stdClass();
        foreach ($root->attrs !== null ? get_object_vars($root->attrs) : [] as $key => $value) {
            if (!in_array((string) $key, self::META_KEYS, true) && (string) $key !== 'syncNodeId') {
                $snapshot->{(string) $key} = Values::fromJson($value);
            }
        }
        $map = self::fieldMap($root);
        $paths = [];
        foreach ($fields as $path => $value) {
            $path = (string) $path;
            if (preg_match(self::PATH_PATTERN, $path) !== 1 || !self::pathAuthorized($path, $map)) {
                $allowed = [];
                foreach ($map as $entry) {
                    $allowed[] = $entry['attrName'] . ($entry['subName'] !== '' ? ' (' . $entry['subName'] . ')' : '');
                }
                throw new LayoutException(sprintf(
                    'fields: "%s" is not a field of component %d. %s',
                    $path,
                    $componentId,
                    count($allowed) > 0 ? 'Its fields start with: ' . implode(', ', $allowed) . ' (for example "' . $map[0]['attrName'] . '.desktop.value").' : 'This component has no fields; only its slots can differ per instance.'
                ));
            }
            self::setPath($snapshot, explode('.', $path), Values::normalize($value));
            $paths[] = $path;
        }
        sort($paths, SORT_STRING);

        $attrs = new \stdClass();
        $attrs->globalModule = (string) $componentId;
        $attrs->blockName = (string) $root->name;
        if ($builderVersion !== null && $builderVersion !== '') {
            $attrs->builderVersion = $builderVersion;
        }
        if ($root->attrs !== null && property_exists($root->attrs, 'syncNodeId') && is_string($root->attrs->syncNodeId) && $root->attrs->syncNodeId !== '') {
            $attrs->syncNodeId = $root->attrs->syncNodeId;
        }
        $attrs->localAttrs = $snapshot;
        $attrs->localAttrOverridePaths = array_values(array_unique($paths));

        $children = [];
        foreach ($root->children as $child) {
            if ($child->isBlock()) {
                // A component whose root keeps its own children per instance starts with a plain copy of them.
                $children[] = $info['local_children'] ? self::copy($child) : self::snapshotNode($child, $bySlot);
            }
        }
        $node = Node::block(self::REF, $attrs, $children);
        $node->void = false;
        return $node;
    }

    /**
     * @param array<int, array{slot_id: string, label: string}> $slots
     * @param array<string, Node[]> $content
     * @return array<string, Node[]> slot id => modules
     */
    private static function resolveSlots(int $componentId, array $slots, array $content): array
    {
        $ids = [];
        $labels = [];
        foreach ($slots as $slot) {
            if ($slot['slot_id'] === '') {
                continue;
            }
            $ids[$slot['slot_id']] = true;
            if ($slot['label'] !== '') {
                $key = strtolower($slot['label']);
                $labels[$key] = isset($labels[$key]) ? '' : $slot['slot_id'];
            }
        }
        $out = [];
        foreach ($content as $key => $nodes) {
            $key = (string) $key;
            $id = isset($ids[$key]) ? $key : ($labels[strtolower($key)] ?? '');
            if ($id === '') {
                $known = [];
                foreach ($slots as $slot) {
                    $known[] = '"' . $slot['slot_id'] . '"' . ($slot['label'] !== '' ? ' (' . $slot['label'] . ')' : '');
                }
                throw new LayoutException(sprintf(
                    'slots: component %d has no slot "%s". %s',
                    $componentId,
                    $key,
                    count($known) > 0 ? 'Its slots: ' . implode(', ', $known) . '.' : 'It has no slots.'
                ));
            }
            if (isset($out[$id])) {
                throw new LayoutException(sprintf('slots: slot "%s" is filled twice (once by id, once by label).', $id));
            }
            foreach ($nodes as $node) {
                if ($node->name === 'divi/section' || $node->name === 'divi/column' || $node->name === self::SLOT) {
                    throw new LayoutException(sprintf('slots: a slot holds modules; %s cannot be placed in slot "%s".', (string) $node->name, $id));
                }
            }
            $out[$id] = array_values($nodes);
        }
        return $out;
    }

    /** @param array<string, Node[]> $bySlot */
    private static function snapshotNode(Node $source, array $bySlot): Node
    {
        if ($source->name === self::REF) {
            $copy = Node::block(self::REF, $source->attrs !== null ? Values::fromJson($source->attrs) : null, self::copies($source->children));
            $copy->void = $source->void;
            return $copy;
        }
        $attrs = new \stdClass();
        foreach ($source->attrs !== null ? get_object_vars($source->attrs) : [] as $key => $value) {
            if (!in_array((string) $key, self::META_KEYS, true)) {
                $attrs->{(string) $key} = Values::fromJson($value);
            }
        }
        if ($source->name === self::SLOT) {
            $id = self::slotId($source);
            $slot = Node::block(self::SLOT, $attrs, $id !== '' && isset($bySlot[$id]) ? $bySlot[$id] : []);
            $slot->void = false;
            return $slot;
        }
        $attrs->localAttrOverridePaths = [];
        $children = [];
        $ownChildren = $source->attrs !== null && property_exists($source->attrs, 'localChildren') && $source->attrs->localChildren === true;
        foreach ($source->children as $child) {
            if ($child->isBlock()) {
                $children[] = $ownChildren ? self::copy($child) : self::snapshotNode($child, $bySlot);
            }
        }
        $copy = Node::block((string) $source->name, $attrs, $children);
        $copy->void = $source->void && count($children) === 0;
        return $copy;
    }

    /**
     * @param Node[] $nodes
     * @return Node[]
     */
    private static function copies(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node->isBlock()) {
                $out[] = self::copy($node);
            }
        }
        return $out;
    }

    private static function copy(Node $node): Node
    {
        $copy = Node::block((string) $node->name, $node->attrs !== null ? Values::fromJson($node->attrs) : null, self::copies($node->children));
        $copy->void = $node->void && count($copy->children) === 0;
        return $copy;
    }

    /**
     * @param string[] $parts
     * @param mixed $value
     */
    private static function setPath(\stdClass $target, array $parts, $value): void
    {
        $last = array_pop($parts);
        foreach ($parts as $part) {
            if (!property_exists($target, $part) || !($target->{$part} instanceof \stdClass)) {
                $target->{$part} = new \stdClass();
            }
            $target = $target->{$part};
        }
        $target->{(string) $last} = $value;
    }

    /** @param Node[] $nodes */
    private static function firstBlock(array $nodes): ?Node
    {
        foreach ($nodes as $node) {
            if ($node->isBlock()) {
                return $node;
            }
        }
        return null;
    }

    /** The admin label of a module (module.meta.adminLabel.desktop.value), '' when it has none. */
    public static function adminLabel(Node $node): string
    {
        $value = $node->attrs;
        foreach (['module', 'meta', 'adminLabel', 'desktop', 'value'] as $key) {
            if (!($value instanceof \stdClass) || !property_exists($value, $key)) {
                return '';
            }
            $value = $value->{$key};
        }
        return is_string($value) ? trim($value) : '';
    }
}
