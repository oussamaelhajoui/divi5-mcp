<?php
namespace Divi5Mcp\Site;

/**
 * Pure helpers for nav menus. A node is
 * {type, db_type, object, object_id, url, title, target, classes[], description, attr_title, xfn, children[]}
 * where type is page|post|category|custom|other. title, target, classes, description, attr_title and xfn are null when
 * the caller did not pass them (an update in place keeps the stored value; a new item gets an empty one).
 */
final class MenuTree
{
    const MAX_ITEMS = 200;
    const MAX_DEPTH = 5;
    const TYPES = ['page' => ['post_type', 'page'], 'post' => ['post_type', 'post'], 'category' => ['taxonomy', 'category'], 'custom' => ['custom', 'custom']];

    /** @return string|null why a custom URL is refused */
    public static function urlProblem(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return 'a custom link needs a non-empty "url"';
        }
        // No backslash (browsers read "/\host" as "//host"), no control, format or space characters of any kind, and the
        // text must be valid UTF-8 (a failing pattern counts as a refusal).
        if (preg_match('/[\p{Cc}\p{Cf}\p{Z}\\\\]/u', $url) !== 0) {
            return 'this URL is not allowed: a custom link "url" may not contain backslashes, spaces, control characters or invisible characters';
        }
        if ($url[0] === '#' || preg_match('#^/(?![/\\\\])#', $url) === 1) {
            return null;
        }
        if (preg_match('#^(mailto|tel):.+$#i', $url) === 1) {
            return null;
        }
        if (preg_match('#^https?://[^/?\\#]+#i', $url) === 1) {
            return null;
        }
        return 'URL "' . $url . '" is not allowed; use http(s), a "/relative" path, "#anchor", "mailto:" or "tel:"';
    }

    /**
     * Validates and normalises the "items" argument.
     *
     * @param mixed $items
     * @return array<int, array<string, mixed>>
     * @throws \InvalidArgumentException
     */
    public static function fromSpec($items): array
    {
        $count = 0;
        return self::spec($items, 1, $count, 'items');
    }

    /** @param mixed $items */
    private static function spec($items, int $depth, int &$count, string $where): array
    {
        if (!is_array($items) || ($items !== [] && array_keys($items) !== range(0, count($items) - 1))) {
            throw new \InvalidArgumentException('"' . $where . '" must be a list of items.');
        }
        if ($depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException('Menus can be at most ' . self::MAX_DEPTH . ' levels deep.');
        }
        $out = [];
        foreach ($items as $i => $item) {
            $at = $where . '[' . $i . ']';
            if (++$count > self::MAX_ITEMS) {
                throw new \InvalidArgumentException('A menu can have at most ' . self::MAX_ITEMS . ' items.');
            }
            if (!is_array($item)) {
                throw new \InvalidArgumentException($at . ' must be an object {type, object_id|url, title, children}.');
            }
            $type = isset($item['type']) && is_string($item['type']) ? strtolower($item['type']) : '';
            if (!isset(self::TYPES[$type])) {
                throw new \InvalidArgumentException($at . ': "type" must be one of page, post, custom, category.');
            }
            $objectId = 0;
            $url = '';
            // Optional fields are null when the caller did not pass them: an update in place then keeps what is stored.
            $title = isset($item['title']) && is_string($item['title']) && trim($item['title']) !== '' ? trim($item['title']) : null;
            if ($type === 'custom') {
                $url = isset($item['url']) && is_string($item['url']) ? trim($item['url']) : '';
                $problem = self::urlProblem($url);
                if ($problem !== null) {
                    throw new \InvalidArgumentException($at . ': ' . $problem . '.');
                }
                if ($title === null) {
                    throw new \InvalidArgumentException($at . ': a custom link needs a "title".');
                }
            } else {
                $objectId = isset($item['object_id']) && is_numeric($item['object_id']) ? (int) $item['object_id'] : 0;
                if ($objectId <= 0) {
                    throw new \InvalidArgumentException($at . ': "object_id" (the ID of the ' . $type . ') is required.');
                }
            }
            $target = null;
            if (isset($item['target'])) {
                $target = is_string($item['target']) ? trim($item['target']) : '?';
                if ($target !== '' && $target !== '_blank') {
                    throw new \InvalidArgumentException($at . ': "target" must be empty or "_blank".');
                }
            }
            $texts = ['description' => null, 'attr_title' => null, 'xfn' => null];
            foreach (['description' => 2000, 'attr_title' => 255, 'xfn' => 100] as $field => $max) {
                if (isset($item[$field])) {
                    if (!is_string($item[$field]) || strlen($item[$field]) > $max) {
                        throw new \InvalidArgumentException($at . ': "' . $field . '" must be text of at most ' . $max . ' characters.');
                    }
                    $texts[$field] = trim($item[$field]);
                }
            }
            if ($texts['xfn'] !== null && preg_match('/^[A-Za-z0-9 _-]*$/', $texts['xfn']) !== 1) {
                throw new \InvalidArgumentException($at . ': "xfn" must be link relationship words such as "nofollow" or "friend met".');
            }
            $classes = null;
            if (isset($item['classes'])) {
                $classes = [];
                $raw = is_array($item['classes']) ? $item['classes'] : preg_split('/\s+/', (string) $item['classes']);
                foreach ((array) $raw as $c) {
                    if (is_string($c) && preg_match('/^[A-Za-z0-9_-]+$/', $c) === 1) {
                        $classes[] = $c;
                    } elseif (is_string($c) && trim($c) !== '') {
                        throw new \InvalidArgumentException($at . ': class "' . $c . '" is not a valid CSS class name.');
                    }
                }
            }
            $children = isset($item['children']) ? self::spec($item['children'], $depth + 1, $count, $at . '.children') : [];
            $out[] = [
                'type' => $type,
                'db_type' => self::TYPES[$type][0],
                'object' => self::TYPES[$type][1],
                'object_id' => $objectId,
                'url' => $url,
                'title' => $title,
                'target' => $target,
                'classes' => $classes,
                'description' => $texts['description'],
                'attr_title' => $texts['attr_title'],
                'xfn' => $texts['xfn'],
                'children' => $children,
            ];
        }
        return $out;
    }

    /** Key used to match a wanted node with an existing one. */
    public static function key(array $node): string
    {
        $db = (string) ($node['db_type'] ?? '');
        if ($db === 'custom') {
            return 'custom:' . (string) ($node['url'] ?? '');
        }
        return $db . ':' . (string) ($node['object'] ?? '') . ':' . (int) ($node['object_id'] ?? 0);
    }

    /**
     * @param array<int, array{id: int, parent: int, position: int}> $flat
     * @param array<int, array<string, mixed>> $flat items with id, parent (item id or 0), position and any node fields
     * @return array<int, array<string, mixed>> nested nodes (each keeps "id"), ordered by position
     */
    public static function buildTree(array $flat): array
    {
        usort($flat, static function (array $a, array $b): int {
            return ((int) $a['position'] <=> (int) $b['position']) ?: ((int) $a['id'] <=> (int) $b['id']);
        });
        $ids = [];
        foreach ($flat as $item) {
            $ids[(int) $item['id']] = true;
        }
        $byParent = [];
        foreach ($flat as $item) {
            $parent = (int) $item['parent'];
            $byParent[isset($ids[$parent]) && $parent !== (int) $item['id'] ? $parent : 0][] = $item;
        }
        $build = static function (int $parent, int $depth) use (&$build, $byParent): array {
            $out = [];
            foreach ($byParent[$parent] ?? [] as $item) {
                $item['children'] = $depth > 20 ? [] : $build((int) $item['id'], $depth + 1);
                $out[] = $item;
            }
            return $out;
        };
        return $build(0, 0);
    }

    /**
     * Which existing item serves which wanted node (depth-first order), and which existing items go.
     *
     * @param array<int, array{id: int, key: string}> $existing
     * @param array<int, array<string, mixed>> $wanted tree of nodes
     * @return array{matches: array<string, int>, delete: int[], create: int} matches: path ("0", "0.1") => item id
     */
    public static function plan(array $existing, array $wanted): array
    {
        $pool = [];
        foreach ($existing as $e) {
            $pool[$e['key']][] = (int) $e['id'];
        }
        $matches = [];
        $used = [];
        $create = 0;
        $walk = static function (array $nodes, string $prefix) use (&$walk, &$pool, &$matches, &$used, &$create): void {
            foreach (array_values($nodes) as $i => $node) {
                $path = $prefix . $i;
                $key = self::key($node);
                if (!empty($pool[$key])) {
                    $id = array_shift($pool[$key]);
                    $matches[$path] = $id;
                    $used[$id] = true;
                } else {
                    $create++;
                }
                $walk($node['children'] ?? [], $path . '.');
            }
        };
        $walk($wanted, '');
        $delete = [];
        foreach ($existing as $e) {
            if (!isset($used[(int) $e['id']])) {
                $delete[] = (int) $e['id'];
            }
        }
        return ['matches' => $matches, 'delete' => $delete, 'create' => $create];
    }
}
