<?php
namespace Divi5Mcp\Layout;

/**
 * Builds new Nodes from client input of the form
 * {"module": "divi/text", "attrs": {...}, "children": [...]}.
 */
final class NodeFactory
{
    private const MODULE_PATTERN = '/^[a-z][a-z0-9_-]*\/[a-z][a-z0-9_-]*$/';

    /**
     * @param mixed $spec array or \stdClass
     */
    public static function fromSpec($spec, string $at = 'layout'): Node
    {
        if ($spec instanceof \stdClass) {
            $spec = get_object_vars($spec);
        }
        if (!is_array($spec) || (count($spec) > 0 && array_keys($spec) === range(0, count($spec) - 1))) {
            throw new LayoutException($at . ': expected an object like {"module": "divi/text", "attrs": {...}, "children": [...]}.');
        }

        if (!isset($spec['module']) || !is_string($spec['module']) || $spec['module'] === '') {
            throw new LayoutException($at . ': "module" is required, for example "divi/text".');
        }
        $module = $spec['module'];
        if (!preg_match(self::MODULE_PATTERN, $module)) {
            throw new LayoutException($at . '.module: "' . $module . '" is not a valid module name; use lowercase "namespace/name", for example "divi/text".');
        }

        $attrs = null;
        if (array_key_exists('attrs', $spec) && $spec['attrs'] !== null) {
            $attrs = self::attrsFrom($spec['attrs'], $at);
        }

        $children = [];
        if (array_key_exists('children', $spec) && $spec['children'] !== null) {
            $children = self::childrenFrom($spec['children'], $at);
        }

        return Node::block($module, $attrs, $children);
    }

    /**
     * @param mixed $specs
     * @return Node[]
     */
    public static function listFromSpec($specs): array
    {
        return self::nodesFrom($specs, 'layout', 'layout');
    }

    /**
     * @param mixed $attrs
     */
    private static function attrsFrom($attrs, string $at): \stdClass
    {
        $isObject = $attrs instanceof \stdClass
            || (is_array($attrs) && (count($attrs) === 0 || array_keys($attrs) !== range(0, count($attrs) - 1)));
        if (!$isObject) {
            throw new LayoutException($at . '.attrs: "attrs" must be an object (key/value pairs), not a list or a single value.');
        }
        $object = Values::normalize($attrs);
        return $object;
    }

    /**
     * @param mixed $children
     * @return Node[]
     */
    private static function childrenFrom($children, string $at): array
    {
        return self::nodesFrom($children, $at . '.children', $at . '.children');
    }

    /**
     * @param mixed $list
     * @return Node[]
     */
    private static function nodesFrom($list, string $listPath, string $itemPrefix): array
    {
        if (!is_array($list) || (count($list) > 0 && array_keys($list) !== range(0, count($list) - 1))) {
            throw new LayoutException($listPath . ': expected a list of module objects, for example [{"module": "divi/text"}].');
        }
        $nodes = [];
        foreach ($list as $i => $item) {
            $nodes[] = self::fromSpec($item, $itemPrefix . '[' . $i . ']');
        }
        return $nodes;
    }
}
