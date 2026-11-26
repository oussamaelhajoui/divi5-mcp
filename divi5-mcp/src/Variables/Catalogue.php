<?php
namespace Divi5Mcp\Variables;

use Divi5Mcp\Design\DesignValues;

/**
 * The merge-and-verify planner for Divi's variable catalogue and global colours. Pure.
 *
 * A state is ['variables' => [group => [id => item]], 'colors' => [id => item]]. Divi's variable setter replaces the
 * whole catalogue and refuses a save that leaves out an existing id (findings 01, section 6.1), so a write is always
 * the full current catalogue with the changes merged in; colours are written as the changed items only (Divi merges
 * them when the second argument of set_global_colors is true).
 */
final class Catalogue
{
    /** Persisted variable groups (gradients are listed but not written by this plugin). */
    const GROUPS = ['numbers', 'strings', 'images', 'links', 'fonts', 'gradients'];
    const WRITABLE = ['numbers', 'fonts', 'strings', 'images', 'links'];
    const CUSTOMIZER_COLORS = ['gcid-primary-color', 'gcid-secondary-color', 'gcid-heading-color', 'gcid-body-color', 'gcid-link-color'];
    const VARIABLE_STATUSES = ['active', 'archived'];
    const COLOR_STATUSES = ['active', 'inactive'];
    const MAX_ITEMS_PER_CALL = 60;

    /**
     * Divi's variables as read (objects per group, customizer fonts, allowedActions) to the persisted shape.
     *
     * @param mixed $raw
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function normalizeVariables($raw): array
    {
        $out = [];
        foreach (self::GROUPS as $group) {
            $out[$group] = [];
        }
        $raw = self::toArray($raw);
        foreach ($raw as $group => $items) {
            if (!in_array($group, self::GROUPS, true)) {
                continue;
            }
            foreach (self::toArray($items) as $id => $item) {
                $id = (string) $id;
                $item = self::toArray($item);
                if (strpos($id, 'gvid-') !== 0) {
                    continue;
                }
                unset($item['allowedActions']);
                $item['id'] = $id;
                $out[$group][$id] = $item;
            }
        }
        return $out;
    }

    /**
     * @param mixed $raw global colours as Divi returns them
     * @return array<string, array<string, mixed>>
     */
    public static function normalizeColors($raw): array
    {
        $out = [];
        foreach (self::toArray($raw) as $id => $item) {
            $id = (string) $id;
            if (strpos($id, 'gcid-') !== 0) {
                continue;
            }
            $out[$id] = self::toArray($item);
        }
        return $out;
    }

    /** A short, stable fingerprint of a state, for expected_state_hash. */
    public static function hash(array $state): string
    {
        return substr(sha1((string) json_encode(self::canonical($state))), 0, 16);
    }

    /** @param mixed $value */
    private static function canonical($value)
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return is_scalar($value) || $value === null ? (string) $value : '';
        }
        // lastUpdated changes on every read of the customizer colours, so it is not part of the fingerprint.
        unset($value['lastUpdated'], $value['allowedActions']);
        ksort($value);
        return array_map([self::class, 'canonical'], $value);
    }

    /**
     * @param mixed $value
     * @return array<mixed>
     */
    public static function toArray($value): array
    {
        if (is_object($value)) {
            return get_object_vars($value);
        }
        return is_array($value) ? $value : [];
    }

    /**
     * Merges requested changes into the current state.
     *
     * @param array{variables: array, colors: array} $state
     * @param array<string, mixed> $changes group => list of {id?, label?, value?, status?} (colours: color or value)
     * @param callable $newId function (string $prefix, string[] $taken): string
     * @return array{variables: array, colors_write: array, items: array<int, array<string, mixed>>}
     * @throws \InvalidArgumentException listing every problem
     */
    public static function plan(array $state, array $changes, callable $newId, string $siteHost = ''): array
    {
        $variables = $state['variables'];
        $colors = $state['colors'];
        $errors = [];
        $items = [];
        $colorsWrite = [];
        $count = 0;
        $taken = array_keys($colors);
        foreach ($variables as $groupItems) {
            $taken = array_merge($taken, array_keys($groupItems));
        }

        foreach ($changes as $group => $list) {
            $group = (string) $group;
            if ($group !== 'colors' && !in_array($group, self::WRITABLE, true)) {
                $errors[] = sprintf('Unknown group "%s". Valid: colors, %s.', $group, implode(', ', self::WRITABLE));
                continue;
            }
            if (!is_array($list) || ($list !== [] && array_keys($list) !== range(0, count($list) - 1))) {
                $errors[] = sprintf('"%s" must be a list of objects, for example [{"label": "Space / Section", "value": "clamp(3rem, 6vw, 6rem)"}].', $group);
                continue;
            }
            foreach ($list as $n => $entry) {
                $where = $group . '[' . $n . ']';
                $count++;
                if (!is_array($entry)) {
                    $errors[] = $where . ' must be an object.';
                    continue;
                }
                if ($group === 'colors') {
                    $result = self::planColor($colors, $entry, $where, $taken, $newId);
                    if (is_string($result)) {
                        $errors[] = $result;
                        continue;
                    }
                    $taken[] = $result['id'];
                    $items[] = $result['report'];
                    if ($result['report']['action'] !== 'unchanged') {
                        $colors[$result['id']] = $result['item'];
                        $colorsWrite[$result['id']] = $result['item'];
                    }
                    continue;
                }
                $result = self::planVariable($variables, $group, $entry, $where, $taken, $newId, $siteHost);
                if (is_string($result)) {
                    $errors[] = $result;
                    continue;
                }
                $taken[] = $result['id'];
                $items[] = $result['report'];
                $variables[$group][$result['id']] = $result['item'];
            }
        }
        if ($count === 0) {
            $errors[] = 'Nothing to save: pass at least one item in colors, numbers, fonts, strings, images or links.';
        }
        if ($count > self::MAX_ITEMS_PER_CALL) {
            $errors[] = sprintf('At most %d items per call (got %d).', self::MAX_ITEMS_PER_CALL, $count);
        }
        if (count($errors) > 0) {
            throw new \InvalidArgumentException("Nothing was saved:\n- " . implode("\n- ", $errors));
        }
        return ['variables' => $variables, 'colors_write' => $colorsWrite, 'items' => $items];
    }

    /**
     * @return array{id: string, item: array, report: array}|string the error text
     */
    private static function planVariable(array $variables, string $group, array $entry, string $where, array $taken, callable $newId, string $siteHost)
    {
        $unknown = array_diff(array_map('strval', array_keys($entry)), ['id', 'label', 'value', 'status']);
        if (count($unknown) > 0) {
            return $where . ': unknown key(s) ' . implode(', ', $unknown) . '. Valid: id, label, value, status.';
        }
        $id = isset($entry['id']) && is_string($entry['id']) && $entry['id'] !== '' ? $entry['id'] : null;
        $existing = null;
        $existingGroup = null;
        if ($id !== null) {
            foreach ($variables as $g => $groupItems) {
                if (isset($groupItems[$id])) {
                    $existing = $groupItems[$id];
                    $existingGroup = $g;
                }
            }
            if ($existing === null) {
                return $where . ': no variable with id "' . $id . '". Leave id out to create a new one (list_variables shows the existing ids).';
            }
            if ($existingGroup !== $group) {
                return $where . ': variable "' . $id . '" is in group "' . $existingGroup . '", not "' . $group . '". A variable cannot change type.';
            }
        }
        $item = $existing !== null ? $existing : ['label' => '', 'value' => '', 'status' => 'active'];
        foreach (['label', 'value', 'status'] as $key) {
            if (array_key_exists($key, $entry) && $entry[$key] !== null) {
                if (!is_string($entry[$key])) {
                    return $where . '.' . $key . ' must be text.';
                }
                $item[$key] = trim($entry[$key]);
            }
        }
        if (!ValueGrammar::isLabel((string) $item['label'])) {
            return $where . ': a label of 1-80 characters is required (role-based, for example "Space / Section").';
        }
        $status = (string) ($item['status'] ?? 'active');
        if (!in_array($status, self::VARIABLE_STATUSES, true)) {
            return $where . '.status must be "active" or "archived" (use archive_variable to archive).';
        }
        $error = self::valueError($group, (string) $item['value'], $siteHost);
        if ($error !== null) {
            return $where . ': ' . $error;
        }
        $action = 'update';
        if ($existing === null) {
            $id = $newId(Ids::VARIABLE, $taken);
            $item['order'] = (string) (count($variables[$group]) + 1);
            $action = 'create';
        } elseif (self::same($existing, $item, ['label', 'value', 'status'])) {
            $action = 'unchanged';
        }
        $item['id'] = $id;
        return ['id' => $id, 'item' => $item, 'report' => [
            'group' => $group, 'id' => $id, 'label' => (string) $item['label'], 'value' => (string) $item['value'], 'status' => $status, 'action' => $action,
        ]];
    }

    /** @return string|null what is wrong with a value of this group */
    public static function valueError(string $group, string $value, string $siteHost = ''): ?string
    {
        if ($value === '') {
            return 'a value is required.';
        }
        switch ($group) {
            case 'numbers':
                return ValueGrammar::isNumber($value) ? null : sprintf('"%s" is not a valid number value. Use one CSS length (px, rem, em, %%, vw, vh) such as "1.5rem", or clamp()/calc()/min()/max() of those such as "clamp(1.25rem, 4vw + 0.5rem, 3.5rem)", at most %d characters.', $value, ValueGrammar::MAX_NUMBER);
            case 'fonts':
                return ValueGrammar::isFont($value) ? null : sprintf('"%s" is not a font family name. Use the name of a Google Font, for example "Rubik".', $value);
            case 'strings':
                return ValueGrammar::isString($value) ? null : 'a string value is plain text of 1-500 characters without tags.';
            case 'images':
            case 'links':
                if (!ValueGrammar::isUrl($value)) {
                    return sprintf('"%s" is not a valid URL. Use a path on this site ("/contact/") or a full http(s) URL.', $value);
                }
                if ($group === 'images' && !ValueGrammar::isSameSite($value, $siteHost)) {
                    return sprintf('"%s" is not on this site. Image variables must point at the media library (import_media first).', $value);
                }
                return null;
        }
        return 'unknown group.';
    }

    /**
     * @return array{id: string, item: array, report: array}|string
     */
    private static function planColor(array $colors, array $entry, string $where, array $taken, callable $newId)
    {
        $unknown = array_diff(array_map('strval', array_keys($entry)), ['id', 'label', 'value', 'color', 'status']);
        if (count($unknown) > 0) {
            return $where . ': unknown key(s) ' . implode(', ', $unknown) . '. Valid: id, label, color (or value), status.';
        }
        $id = isset($entry['id']) && is_string($entry['id']) && $entry['id'] !== '' ? $entry['id'] : null;
        if ($id !== null && !isset($colors[$id])) {
            return $where . ': no global colour with id "' . $id . '". Leave id out to create a new one.';
        }
        $existing = $id !== null ? $colors[$id] : null;
        $item = $existing !== null ? $existing : ['color' => '', 'folder' => '', 'label' => '', 'status' => 'active', 'usedInPosts' => []];
        $color = isset($entry['color']) ? $entry['color'] : (isset($entry['value']) ? $entry['value'] : null);
        if ($color !== null) {
            if (!is_string($color) || !DesignValues::isColor($color)) {
                return $where . ': "' . (is_scalar($color) ? (string) $color : gettype($color)) . '" is not a valid colour. Use ' . DesignValues::COLOR_EXAMPLE . '.';
            }
            $item['color'] = trim($color);
        }
        foreach (['label', 'status'] as $key) {
            if (array_key_exists($key, $entry) && $entry[$key] !== null) {
                if (!is_string($entry[$key])) {
                    return $where . '.' . $key . ' must be text.';
                }
                $item[$key] = trim($entry[$key]);
            }
        }
        $customizer = $id !== null && in_array($id, self::CUSTOMIZER_COLORS, true);
        if ($customizer && (array_key_exists('label', $entry) || array_key_exists('status', $entry))) {
            return $where . ': "' . $id . '" is a Customizer colour; only its color can change (Divi stores it as a theme option).';
        }
        if (!$customizer && !ValueGrammar::isLabel((string) $item['label'])) {
            return $where . ': a label of 1-80 characters is required (role-based, for example "Brand / Primary").';
        }
        if (!in_array((string) $item['status'], self::COLOR_STATUSES, true)) {
            return $where . '.status must be "active" or "inactive".';
        }
        if ((string) $item['color'] === '') {
            return $where . ': a color is required.';
        }
        $action = 'update';
        if ($existing === null) {
            $id = $newId(Ids::COLOR, $taken);
            $action = 'create';
        } elseif (self::same($existing, $item, ['color', 'label', 'status'])) {
            $action = 'unchanged';
        }
        return ['id' => $id, 'item' => $item, 'report' => [
            'group' => 'colors', 'id' => $id, 'label' => (string) $item['label'], 'value' => (string) $item['color'], 'status' => (string) $item['status'], 'action' => $action,
        ]];
    }

    private static function same(array $a, array $b, array $keys): bool
    {
        foreach ($keys as $key) {
            if ((string) ($a[$key] ?? '') !== (string) ($b[$key] ?? '')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Compares the planned items with the state read back after the write.
     *
     * @param array<int, array<string, mixed>> $items from plan()
     * @return array{saved: bool, verified: bool, items: array<int, array<string, mixed>>}
     */
    public static function verify(array $items, array $readBack): array
    {
        $out = [];
        $allVerified = true;
        $anySaved = false;
        foreach ($items as $item) {
            $group = (string) $item['group'];
            $id = (string) $item['id'];
            if ($group === 'colors') {
                $stored = $readBack['colors'][$id] ?? null;
                $storedValue = is_array($stored) ? (string) ($stored['color'] ?? '') : null;
                $customizer = in_array($id, self::CUSTOMIZER_COLORS, true);
                $ok = is_array($stored) && strtolower($storedValue) === strtolower((string) $item['value'])
                    && ($customizer || ((string) ($stored['status'] ?? '') === (string) $item['status'] && (string) ($stored['label'] ?? '') === (string) $item['label']));
            } else {
                $stored = $readBack['variables'][$group][$id] ?? null;
                $storedValue = is_array($stored) ? (string) ($stored['value'] ?? '') : null;
                $ok = is_array($stored) && $storedValue === (string) $item['value']
                    && (string) ($stored['label'] ?? '') === (string) $item['label'] && (string) ($stored['status'] ?? '') === (string) $item['status'];
            }
            $saved = $ok && $item['action'] !== 'unchanged';
            $anySaved = $anySaved || $saved;
            $allVerified = $allVerified && $ok;
            $out[] = $item + ['saved' => $saved, 'verified' => $ok, 'stored_value' => $storedValue];
        }
        return ['saved' => $anySaved, 'verified' => $allVerified, 'items' => $out];
    }

    /**
     * Ids a plan archives (variables) or deactivates (colours): these need the same usage check as archive_variable.
     *
     * @param array<int, array<string, mixed>> $items from plan()
     * @return string[]
     */
    public static function retiring(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (($item['action'] ?? '') !== 'unchanged' && in_array((string) ($item['status'] ?? ''), ['archived', 'inactive'], true)) {
                $out[] = (string) $item['id'];
            }
        }
        return $out;
    }

    /**
     * The colours of a snapshot plus every colour made after it, kept but set inactive (Divi's colour setter replaces
     * the whole list, so leaving them out would delete them).
     *
     * @return array{colors: array<string, array>, kept_inactive: string[]}
     */
    public static function restorableColors(array $snapshotColors, array $currentColors): array
    {
        $out = $snapshotColors;
        $kept = [];
        foreach ($currentColors as $id => $item) {
            $id = (string) $id;
            if (!isset($snapshotColors[$id]) && !in_array($id, self::CUSTOMIZER_COLORS, true) && is_array($item)) {
                $item['status'] = 'inactive';
                $out[$id] = $item;
                $kept[] = $id;
            }
        }
        return ['colors' => $out, 'kept_inactive' => $kept];
    }

    /**
     * Turns a snapshot back into a writable catalogue: ids that exist now but not in the snapshot are kept as
     * archived (Divi refuses a save that drops an id).
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function restorable(array $snapshotVariables, array $currentVariables): array
    {
        $out = $snapshotVariables;
        foreach ($currentVariables as $group => $groupItems) {
            foreach ($groupItems as $id => $item) {
                $inSnapshot = false;
                foreach ($snapshotVariables as $snapItems) {
                    if (isset($snapItems[$id])) {
                        $inSnapshot = true;
                    }
                }
                if (!$inSnapshot) {
                    $item['status'] = 'archived';
                    $out[$group][$id] = $item;
                }
            }
        }
        return $out;
    }
}
