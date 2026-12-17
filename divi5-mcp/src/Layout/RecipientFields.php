<?php
namespace Divi5Mcp\Layout;

use Divi5Mcp\Mcp\ToolException;

/**
 * Module fields that decide where personal data is sent (the address a form mails its entries to). A module declares
 * them through its description ("recipient_fields", see Design\ModuleDescriptors); the resolver set with
 * useResolver() answers for a module name. A write that gives such a field a value it did not have on the page
 * before is refused unless the caller confirms it, so a generic module edit cannot silently redirect that mail.
 * Pure; without a resolver, and for every module that declares nothing, nothing is checked.
 */
final class RecipientFields
{
    const ARGUMENT = 'confirm_recipient_change';
    const ARGUMENT_HELP = 'true: the user agreed to the new recipient address of a form on this page. Only needed when the call is refused for it; the refusal names the old and the new address.';
    const EMPTY = '(empty: the form\'s fallback address, usually the WordPress admin address)';

    /** @var callable|null fn(string $module): string[] attribute paths such as "recipientEmail.innerContent" */
    private static $resolver = null;
    /** @var bool the caller of the write that comes next confirmed a changed recipient (see confirmNextWrite) */
    private static $confirmedNext = false;

    /**
     * A tool that takes the confirmation argument hands its value on right before it saves the layout. The store
     * that saves (PageStore::save) takes it with takeConfirmation(), which also clears it, so it never carries over to
     * another write. Tools without the argument never call this: for them a changed recipient is always refused.
     */
    public static function confirmNextWrite(bool $confirmed): void
    {
        self::$confirmedNext = $confirmed;
    }

    public static function takeConfirmation(): bool
    {
        $confirmed = self::$confirmedNext;
        self::$confirmedNext = false;
        return $confirmed;
    }

    public static function useResolver(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /** @return string[] the declared paths of a module */
    public static function fieldsOf(string $module): array
    {
        if (self::$resolver === null) {
            return [];
        }
        try {
            $fields = call_user_func(self::$resolver, $module);
        } catch (\Throwable $e) {
            return [];
        }
        return is_array($fields) ? array_values(array_filter($fields, 'is_string')) : [];
    }

    /**
     * The recipient values a layout holds.
     *
     * @param Node[] $roots
     * @return array<string, array<int, array{path: string, value: string}>> "module field" => every instance
     */
    public static function collect(array $roots): array
    {
        $out = [];
        self::walk($roots, '', $out);
        return $out;
    }

    /** @param Node[] $nodes @param array<string, array<int, array{path: string, value: string}>> $out */
    private static function walk(array $nodes, string $prefix, array &$out): void
    {
        $i = 0;
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix . $i;
            $i++;
            $name = (string) $node->name;
            $fields = $name === '' ? [] : self::fieldsOf($name);
            if ($fields !== []) {
                $attrs = $node->attrs === null ? [] : json_decode((string) json_encode($node->attrs, JSON_INVALID_UTF8_SUBSTITUTE), true);
                foreach ($fields as $field) {
                    $out[$name . ' ' . $field][] = ['path' => $path, 'value' => self::value(is_array($attrs) ? $attrs : [], $field)];
                }
            }
            self::walk($node->children, $path . '.', $out);
        }
    }

    /** The value at a declared path: every text under it (all breakpoints), lower case, joined. */
    private static function value(array $attrs, string $field): string
    {
        $node = $attrs;
        foreach (explode('.', $field) as $key) {
            if (!is_array($node) || !array_key_exists($key, $node)) {
                return '';
            }
            $node = $node[$key];
        }
        $found = [];
        $collect = static function ($value) use (&$collect, &$found): void {
            if (is_array($value)) {
                foreach ($value as $child) {
                    $collect($child);
                }
            } elseif (is_scalar($value) && trim((string) $value) !== '') {
                $found[strtolower(trim((string) $value))] = true;
            }
        };
        $collect($node);
        $found = array_keys($found);
        sort($found);
        return implode(' | ', $found);
    }

    /**
     * Recipient values of the new layout that the old layout did not have for the same module and field. A form that
     * is new on the page and has no recipient is not a change: nobody chose an address.
     *
     * @param Node[] $before
     * @param Node[] $after
     * @return array<int, array{module: string, field: string, path: string, from: string[], to: string}>
     */
    public static function changes(array $before, array $after): array
    {
        $old = self::collect($before);
        $out = [];
        foreach (self::collect($after) as $key => $instances) {
            $had = array_key_exists($key, $old);
            $known = [];
            foreach ($had ? $old[$key] : [] as $instance) {
                $known[$instance['value']] = true;
            }
            [$module, $field] = explode(' ', $key, 2);
            foreach ($instances as $instance) {
                if (isset($known[$instance['value']]) || ($instance['value'] === '' && !$had)) {
                    continue;
                }
                $from = array_keys($known);
                $out[] = [
                    'module' => $module,
                    'field' => $field,
                    'path' => $instance['path'],
                    'from' => array_values(array_map(static function ($value): string {
                        return (string) $value === '' ? self::EMPTY : (string) $value;
                    }, $from)),
                    'to' => $instance['value'] === '' ? self::EMPTY : $instance['value'],
                ];
            }
        }
        return $out;
    }

    /**
     * @param Node[] $before the layout as stored ([] for a new page)
     * @param Node[] $after the layout about to be saved
     * @throws ToolException when a recipient changes and the caller did not confirm it
     */
    public static function assertConfirmed(array $before, array $after, bool $confirmed): void
    {
        if ($confirmed || self::$resolver === null) {
            return;
        }
        $changes = self::changes($before, $after);
        if ($changes === []) {
            return;
        }
        $lines = [];
        foreach ($changes as $change) {
            $lines[] = sprintf(
                '%s at "%s", field %s: %s -> %s',
                $change['module'],
                $change['path'],
                $change['field'],
                $change['from'] === [] ? '(no such form on the page before)' : implode(' / ', $change['from']),
                $change['to']
            );
        }
        throw new ToolException('Refused, nothing was saved: this would change where a form mails its entries, which hold the visitors\' personal data. '
            . implode('; ', $lines) . '. Only the site owner decides that address. Show the user the old and the new address; after they agreed, repeat the call with '
            . self::ARGUMENT . ': true (update_module, insert_module, replace_page and create_page take it; another tool cannot confirm it: save the form there without the address, then set it with update_module or let the owner set it in the Visual Builder). To leave the address as it is, send the field with its current value or leave it out.');
    }
}
