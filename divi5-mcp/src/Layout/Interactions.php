<?php
namespace Divi5Mcp\Layout;

/**
 * Divi 5 interactions as they are stored on blocks (Divi 5.18 source: InteractionsScriptData.php, Module.php,
 * OffCanvasHooks.php and the interactions field of the Visual Builder):
 * - the trigger module has module.decoration.interactionTrigger = "<id>" and
 *   module.decoration.interactions.desktop.value.interactions = [{id, trigger, effect, triggerClass:
 *   "et-interaction-trigger-<id>", target: {targetClass: "et-interaction-target-<target id>", label}, ...}];
 * - the target module has module.decoration.interactionTarget = "<target id>".
 * A canvas is put on a page when a module of that page has an interaction whose target lives in the canvas. Pure.
 */
final class Interactions
{
    const TARGET_PREFIX = 'et-interaction-target-';
    const TRIGGER_PREFIX = 'et-interaction-trigger-';
    /** Triggers that need no further setting (breakpointEnter / breakpointExit also need a breakpoint name). */
    const TRIGGERS = ['click', 'mouseEnter', 'mouseExit', 'viewportEnter', 'viewportExit', 'load'];
    /** The effects that show or hide the target. */
    const EFFECTS = ['toggleVisibility', 'addVisibility', 'removeVisibility'];
    const PORTAL = 'divi/canvas-portal';
    const ID_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';
    const ID_LENGTH = 10;

    /** @param callable|null $randomInt function (int $min, int $max): int; random_int when null */
    public static function newId(?callable $randomInt = null): string
    {
        $randomInt = $randomInt ?? static function (int $min, int $max): int {
            return random_int($min, $max);
        };
        $id = '';
        $last = strlen(self::ID_ALPHABET) - 1;
        for ($i = 0; $i < self::ID_LENGTH; $i++) {
            $id .= self::ID_ALPHABET[$randomInt(0, $last)];
        }
        return $id;
    }

    /** The id Divi's own pattern accepts in a target class. */
    public static function isId(string $id): bool
    {
        return preg_match('/^[a-zA-Z0-9][a-zA-Z0-9-]{0,63}$/', $id) === 1;
    }

    public static function targetId(Node $node): string
    {
        $value = self::dig($node, ['module', 'decoration', 'interactionTarget']);
        return is_string($value) ? $value : '';
    }

    public static function triggerId(Node $node): string
    {
        $value = self::dig($node, ['module', 'decoration', 'interactionTrigger']);
        return is_string($value) ? $value : '';
    }

    /** @return array<int, array<string, mixed>> the stored interactions of a module, as arrays */
    public static function listOf(Node $node): array
    {
        $list = self::dig($node, ['module', 'decoration', 'interactions', 'desktop', 'value', 'interactions']);
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $item) {
            $item = json_decode((string) json_encode($item), true);
            if (is_array($item)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /** The target id inside a target class, '' when the class is not one. */
    public static function targetIdOfClass(string $class): string
    {
        return preg_match('/' . self::TARGET_PREFIX . '([a-zA-Z0-9-]+)/', $class, $m) === 1 ? $m[1] : '';
    }

    /**
     * Modules that are interaction targets.
     *
     * @param Node[] $roots
     * @return array<string, string> path => target id
     */
    public static function targets(array $roots): array
    {
        $found = [];
        self::each($roots, '', static function (Node $node, string $path) use (&$found): void {
            $id = self::targetId($node);
            if ($id !== '') {
                $found[$path] = $id;
            }
        });
        return $found;
    }

    /**
     * Interactions in a layout that point at one of the target ids.
     *
     * @param Node[] $roots
     * @param string[] $targetIds
     * @return array<int, array{path: string, module: string, interaction_id: string, trigger: string, effect: string, target_id: string, time_delay: string}>
     */
    public static function openers(array $roots, array $targetIds): array
    {
        $found = [];
        self::each($roots, '', static function (Node $node, string $path) use (&$found, $targetIds): void {
            foreach (self::listOf($node) as $item) {
                $target = self::targetIdOfClass((string) ($item['target']['targetClass'] ?? ''));
                if ($target !== '' && in_array($target, $targetIds, true)) {
                    $found[] = [
                        'path' => $path,
                        'module' => (string) $node->name,
                        'interaction_id' => (string) ($item['id'] ?? ''),
                        'trigger' => (string) ($item['trigger'] ?? ''),
                        'effect' => (string) ($item['effect'] ?? ''),
                        'target_id' => $target,
                        'time_delay' => (string) ($item['timeDelay'] ?? ''),
                    ];
                }
            }
        });
        return $found;
    }

    /**
     * Canvas Portal modules that show the canvas in place (canvas.advanced.canvasId.desktop.value).
     *
     * @param Node[] $roots
     * @return string[] paths
     */
    public static function portals(array $roots, string $canvasId): array
    {
        $found = [];
        self::each($roots, '', static function (Node $node, string $path) use (&$found, $canvasId): void {
            if ($node->name === self::PORTAL && self::dig($node, ['canvas', 'advanced', 'canvasId', 'desktop', 'value']) === $canvasId) {
                $found[] = $path;
            }
        });
        return $found;
    }

    /** One interaction in the stored shape. */
    public static function entry(string $id, string $trigger, string $effect, string $triggerId, string $targetId, string $label, ?string $timeDelay = null): array
    {
        $entry = [
            'id' => $id,
            'enableInteraction' => 'on',
            'trigger' => $trigger,
            'effect' => $effect,
            'target' => ['moduleId' => '', 'targetClass' => self::TARGET_PREFIX . $targetId, 'label' => $label],
            'triggerClass' => self::TRIGGER_PREFIX . $triggerId,
        ];
        if ($timeDelay !== null && $timeDelay !== '') {
            $entry['timeDelay'] = $timeDelay;
        }
        return $entry;
    }

    /**
     * The trigger id a module's interactions use: its interactionTrigger, else the id in the trigger class of its
     * first interaction (how Divi finds it for preset-sourced interactions), else ''.
     */
    public static function effectiveTriggerId(Node $node): string
    {
        $id = self::triggerId($node);
        if ($id !== '') {
            return $id;
        }
        $list = self::listOf($node);
        $class = isset($list[0]['triggerClass']) ? (string) $list[0]['triggerClass'] : '';
        return preg_match('/' . self::TRIGGER_PREFIX . '([a-zA-Z0-9]+)/', $class, $m) === 1 ? $m[1] : '';
    }

    /**
     * Merge patch that adds interactions to a module (and sets its interactionTrigger).
     *
     * @param array<int, array<string, mixed>> $entries from entry()
     */
    public static function addPatch(Node $node, array $entries, string $triggerId): array
    {
        return ['module' => ['decoration' => [
            'interactionTrigger' => $triggerId,
            'interactions' => ['desktop' => ['value' => ['interactions' => array_values(array_merge(self::listOf($node), $entries))]]],
        ]]];
    }

    /**
     * Merge patch that removes interactions by id; null when none of the ids is on the module. Removing the last
     * interaction removes the interactions attribute and the interactionTrigger, as the Visual Builder does.
     *
     * @param string[] $ids
     */
    public static function removePatch(Node $node, array $ids): ?array
    {
        $list = self::listOf($node);
        $kept = array_values(array_filter($list, static function (array $item) use ($ids): bool {
            return !in_array((string) ($item['id'] ?? ''), $ids, true);
        }));
        if (count($kept) === count($list)) {
            return null;
        }
        if (count($kept) === 0) {
            return ['module' => ['decoration' => ['interactions' => null, 'interactionTrigger' => null]]];
        }
        return ['module' => ['decoration' => ['interactions' => ['desktop' => ['value' => ['interactions' => $kept]]]]]];
    }

    /** Merge patch that makes a module an interaction target. */
    public static function targetPatch(string $targetId): array
    {
        return ['module' => ['decoration' => ['interactionTarget' => $targetId]]];
    }

    /**
     * @param Node[] $nodes
     * @param callable $visit function (Node $node, string $path): void, for blocks only
     */
    public static function each(array $nodes, string $prefix, callable $visit): void
    {
        $i = 0;
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix . $i;
            $visit($node, $path);
            self::each($node->children, $path . '.', $visit);
            $i++;
        }
    }

    /**
     * @param string[] $keys
     * @return mixed null when the path does not exist
     */
    private static function dig(Node $node, array $keys)
    {
        $value = $node->attrs;
        foreach ($keys as $key) {
            if (!($value instanceof \stdClass) || !property_exists($value, $key)) {
                return null;
            }
            $value = $value->{$key};
        }
        return $value;
    }
}
