<?php
namespace Divi5Mcp\Wp\Transfer;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\ThemeBuilder\Conditions;
use Divi5Mcp\ThemeBuilder\TemplateView;
use Divi5Mcp\Tools\ContentTools;
use Divi5Mcp\Tools\DesignTools;
use Divi5Mcp\Tools\PresetTools;
use Divi5Mcp\Tools\ThemeBuilderTools;
use Divi5Mcp\Tools\VariableTools;
use Divi5Mcp\Transfer\Bundle;
use Divi5Mcp\Variables\Catalogue;
use Divi5Mcp\Wp\Acf\Acf;
use Divi5Mcp\Wp\ComponentStore;
use Divi5Mcp\Wp\DesignSystem;
use Divi5Mcp\Wp\DiviGlobals;
use Divi5Mcp\Wp\DiviPresets;
use Divi5Mcp\Wp\ThemeBuilderSite;
use Divi5Mcp\Wp\ThemeBuilderStore;

/**
 * Brings the parts of a checked bundle into this site. Every part goes through the write path of its own tool
 * (save_variables, save_preset, create_page / replace_page, save_template, set_design_system, save_field_group), so
 * the same validation runs and the same snapshots and restore points are taken. Ids of the other site are mapped to
 * ids of this one as the parts are written, in the order of Bundle::PARTS.
 */
final class Importer
{
    /** Part name => method. A new part (for example "canvases") is added here and in Exporter::PARTS. */
    const PARTS = [
        'variables' => 'variables',
        'presets' => 'presets',
        'library' => 'library',
        'theme_builder' => 'themeBuilder',
        'design_system' => 'designSystem',
        'acf_field_groups' => 'fieldGroups',
    ];
    const RESTORE = [
        'variables' => 'restore_variables (list_variables lists the snapshots)',
        'presets' => 'restore_presets (list_presets lists the snapshots)',
        'library' => 'restore_version on a replaced library item; trash_content for an added one',
        'theme_builder' => 'restore_theme_builder_version (list_theme_builder_versions)',
        'design_system' => 'set_design_system with previous_design_system from this answer',
        'acf_field_groups' => 'restore_field_group (list_field_groups lists the snapshots)',
    ];

    /** @var bool */
    private $replace;
    /** @var bool */
    private $dryRun;
    /** @var array<string, string> */
    private $mediaMap;
    /** @var array<string, string> old variable or colour id => id on this site */
    private $variableMap = [];
    /** @var array<string, string> old preset id => id on this site */
    private $presetMap = [];
    /** @var array<string, string> old library id => id on this site ("new" ids only exist after a real import) */
    private $componentMap = [];
    /** @var array<int, array<string, mixed>> */
    private $rows = [];
    /** @var array<string, mixed> */
    private $extra = [];

    /** @param array<string, string> $mediaMap */
    private function __construct(bool $replace, bool $dryRun, array $mediaMap)
    {
        $this->replace = $replace;
        $this->dryRun = $dryRun;
        $this->mediaMap = $mediaMap;
    }

    /**
     * @param string[] $parts the parts to import (known names present in the bundle)
     * @param array<string, string> $mediaMap bundle media reference => URL on this site
     * @return array{items: array, counts: array<string, int>, extra: array}
     */
    public static function run(\stdClass $payload, array $parts, bool $replace, bool $dryRun, array $mediaMap): array
    {
        $import = new self($replace, $dryRun, $mediaMap);
        foreach (self::PARTS as $name => $method) {
            if (!in_array($name, $parts, true) || !isset($payload->parts->{$name})) {
                continue;
            }
            try {
                $import->{$method}($payload->parts->{$name}->data);
            } catch (ToolException $e) {
                $import->row($name, '(whole part)', 'failed', $e->getMessage());
            }
        }
        $counts = ['add' => 0, 'replace' => 0, 'skip' => 0, 'failed' => 0];
        foreach ($import->rows as $row) {
            $counts[$row['action']] = ($counts[$row['action']] ?? 0) + 1;
        }
        return ['items' => $import->rows, 'counts' => $counts, 'extra' => $import->extra];
    }

    /**
     * What the selected parts look like on this site right now, for the state hash.
     *
     * @param string[] $parts
     */
    public static function stateOf(array $parts): array
    {
        $state = [];
        foreach ($parts as $name) {
            try {
                switch ($name) {
                    case 'variables':
                        $state[$name] = DiviGlobals::available() ? DiviGlobals::hash(DiviGlobals::state()) : 'unavailable';
                        break;
                    case 'presets':
                        $state[$name] = DiviPresets::available() ? DiviPresets::hash(DiviPresets::data()) : 'unavailable';
                        break;
                    case 'library':
                        global $wpdb;
                        $state[$name] = $wpdb->get_results($wpdb->prepare("SELECT ID, post_title, post_status, post_modified_gmt FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'auto-draft' ORDER BY ID", ComponentStore::POST_TYPE), ARRAY_N);
                        break;
                    case 'theme_builder':
                        $state[$name] = ThemeBuilderStore::hashOf(ThemeBuilderStore::state());
                        break;
                    case 'design_system':
                        $state[$name] = DesignSystem::values();
                        break;
                    case 'acf_field_groups':
                        $state[$name] = Acf::stateForHash();
                        break;
                }
            } catch (\Throwable $e) {
                $state[$name] = 'unreadable';
            }
        }
        return $state;
    }

    private function row(string $part, string $item, string $action, string $reason = '', array $more = []): void
    {
        $row = ['part' => $part, 'item' => $item, 'action' => $action];
        if ($reason !== '') {
            $row['reason'] = strlen($reason) > 600 ? substr($reason, 0, 600) . '...' : $reason;
        }
        $this->rows[] = $row + $more;
    }

    /** Placeholders and ids of the other site replaced by those of this one. */
    private function local($value)
    {
        return Bundle::rewriteIds(Bundle::resolve($value, home_url(), $this->mediaMap), $this->variableMap, $this->presetMap, $this->componentMap);
    }

    private static function firstLine(string $message): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $message))));
        return count($lines) > 1 && substr($lines[0], -1) === ':' ? $lines[0] . ' ' . ltrim($lines[1], '- ') : ($lines[0] ?? '');
    }

    // ------------------------------------------------------------------ variables and colours

    private function variables(\stdClass $data): void
    {
        if (!DiviGlobals::available()) {
            $this->row('variables', '(whole part)', 'skip', 'Divi\'s global data is not available on this site.');
            return;
        }
        $state = DiviGlobals::state();
        $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        $queue = [];
        $claimed = [];
        $lists = ['colors' => $data->colors] + get_object_vars($data->variables);
        foreach ($lists as $group => $items) {
            $existing = $group === 'colors' ? $state['colors'] : ($state['variables'][$group] ?? []);
            foreach ($items as $item) {
                $oldId = (string) $item->id;
                $label = trim((string) $item->label);
                // Ids inside a value are mapped as far as they are known here; a reference to a variable this import still has to make is not.
                $value = (string) $this->local($group === 'colors' ? $item->color : $item->value);
                $name = $group . ' "' . $label . '" (' . $oldId . ')';
                $match = isset($existing[$oldId]) ? $oldId : null;
                if ($match === null) {
                    foreach ($existing as $id => $current) {
                        if (!isset($claimed[$id]) && (string) ($current['label'] ?? '') === $label && $label !== '') {
                            $match = (string) $id;
                            break;
                        }
                    }
                }
                if ($match !== null) {
                    $claimed[$match] = true;
                    $this->variableMap[$oldId] = $match;
                    if (!$this->replace) {
                        $this->row('variables', $name, 'skip', $match === $oldId ? 'this id exists here' : 'an item with this label exists here (' . $match . ')');
                        continue;
                    }
                    $entry = ['id' => $match];
                    if (!in_array($match, Catalogue::CUSTOMIZER_COLORS, true)) {
                        $entry['label'] = $label;
                    }
                } else {
                    $entry = ['label' => $label];
                }
                $entry[$group === 'colors' ? 'color' : 'value'] = $value;
                try {
                    Catalogue::plan($state, [$group => [$entry]], [DiviGlobals::class, 'newId'], $host);
                } catch (\InvalidArgumentException $e) {
                    $this->row('variables', $name, 'skip', self::firstLine($e->getMessage()));
                    continue;
                }
                $queue[] = ['group' => $group, 'entry' => $entry, 'old' => $oldId, 'name' => $name, 'action' => $match !== null ? 'replace' : 'add'];
            }
        }
        foreach (array_chunk($queue, Catalogue::MAX_ITEMS_PER_CALL) as $batch) {
            $changes = [];
            foreach ($batch as $job) {
                $changes[$job['group']][] = $job['entry'];
            }
            // applyChanges reports its items group by group, in the order the groups were given.
            $ordered = [];
            foreach (array_keys($changes) as $group) {
                foreach ($batch as $job) {
                    if ($job['group'] === $group) {
                        $ordered[] = $job;
                    }
                }
            }
            $result = VariableTools::applyChanges($changes, $this->dryRun, $this->dryRun ? null : DiviGlobals::hash(DiviGlobals::state()), 'import_design_bundle');
            foreach ($ordered as $n => $job) {
                $item = $result['items'][$n] ?? [];
                $more = [];
                if ($this->dryRun) {
                    $more['new_id'] = $job['action'] === 'add' ? 'made on import' : (string) ($item['id'] ?? '');
                } else {
                    $more['new_id'] = (string) ($item['id'] ?? '');
                    $more['verified'] = !empty($item['verified']) || ($item['action'] ?? '') === 'unchanged';
                    if ($more['new_id'] !== '') {
                        $this->variableMap[$job['old']] = $more['new_id'];
                    }
                }
                $this->row('variables', $job['name'], ($item['action'] ?? '') === 'unchanged' ? 'skip' : $job['action'], ($item['action'] ?? '') === 'unchanged' ? 'already has these values' : '', $more);
            }
        }
    }

    // ------------------------------------------------------------------ presets

    private function presets(array $data): void
    {
        if (!DiviPresets::available()) {
            $this->row('presets', '(whole part)', 'skip', 'Divi\'s presets are not available on this site.');
            return;
        }
        // Option group presets first, in a write of their own: element presets nest them and are checked against the stored ones.
        foreach (['group', 'element'] as $kind) {
            $stored = DiviPresets::data();
            $writes = [];
            $jobs = [];
            foreach ($data as $item) {
                if ($item->kind !== $kind) {
                    continue;
                }
                $oldId = (string) $item->id;
                $sub = (string) $item->module_or_group;
                $name = $kind . ' preset "' . (string) $item->name . '" of ' . $sub;
                $found = PresetShapes::find($stored, $oldId);
                $existing = null;
                $id = $oldId;
                if ($found !== null && ($found['kind'] !== $kind || $found['sub'] !== $sub)) {
                    $this->row('presets', $name, 'skip', 'the id ' . $oldId . ' belongs to another preset here');
                    continue;
                }
                if ($found !== null) {
                    $existing = $found['item'];
                } else {
                    $existing = PresetShapes::findByName($stored, $kind, $sub, trim((string) $item->name));
                    if ($existing !== null) {
                        $id = (string) $existing['id'];
                    }
                }
                $this->presetMap[$oldId] = $id;
                if ($existing !== null && !$this->replace) {
                    $this->row('presets', $name, 'skip', $id === $oldId ? 'this id exists here' : 'a preset with this name exists here (' . $id . ')');
                    continue;
                }
                $args = [
                    'kind' => $kind,
                    'module_or_group' => $sub,
                    'name' => (string) $item->name,
                    'attrs' => Bundle::toArray($this->local($item->attrs)),
                    'group_id' => isset($item->group_id) ? (string) $item->group_id : '',
                    'module_name' => isset($item->module_name) ? (string) $item->module_name : '',
                ];
                $note = '';
                if ($kind === 'element' && isset($item->group_presets)) {
                    $nested = [];
                    $pending = false;
                    foreach (get_object_vars($item->group_presets) as $groupId => $presetId) {
                        $mapped = $this->presetMap[(string) $presetId] ?? (string) $presetId;
                        if (PresetShapes::find($stored, $mapped) === null) {
                            $pending = true;
                        }
                        $nested[(string) $groupId] = $mapped;
                    }
                    if ($pending && $this->dryRun) {
                        $note = 'nests option group presets that are made by this import; that link is checked when it is written';
                    } elseif ($pending) {
                        $this->row('presets', $name, 'skip', 'it nests an option group preset that is not in the bundle and not on this site');
                        continue;
                    } else {
                        $args['group_presets'] = $nested;
                    }
                }
                try {
                    $parsed = PresetTools::spec($args);
                } catch (ToolException $e) {
                    $this->row('presets', $name, 'skip', $e->getMessage());
                    continue;
                }
                $default = !empty($item->default) && ($this->replace || (string) ($stored[PresetShapes::bucket($kind)][$sub]['default'] ?? '') === '');
                $writes[] = [$kind, $sub, PresetShapes::item($parsed['spec'], $id, time(), DiviPresets::version(), $existing), $default, $existing === null ? 'create' : 'update'];
                $jobs[] = ['name' => $name, 'action' => $existing === null ? 'add' : 'replace', 'id' => $id, 'note' => $note];
            }
            if ($writes === []) {
                continue;
            }
            try {
                $result = PresetTools::commit($stored, $writes, $this->dryRun, DiviPresets::hash($stored), 'import_design_bundle');
            } catch (ToolException $e) {
                foreach ($jobs as $job) {
                    $this->row('presets', $job['name'], 'failed', $e->getMessage());
                }
                continue;
            }
            foreach ($jobs as $n => $job) {
                $more = ['new_id' => $job['id']];
                if (!$this->dryRun) {
                    $more['verified'] = !empty($result['items'][$n]['verified']);
                }
                $this->row('presets', $job['name'], $job['action'], $job['note'], $more);
            }
        }
    }

    // ------------------------------------------------------------------ library items (components included)

    private function library(array $data): void
    {
        $byRef = [];
        foreach ($data as $item) {
            $byRef[(string) $item->ref] = $item;
        }
        // Items other items reference as a component come first.
        $ordered = [];
        $visit = function (string $ref, array $trail) use (&$visit, &$ordered, $byRef): void {
            if (isset($ordered[$ref]) || !isset($byRef[$ref]) || isset($trail[$ref])) {
                return;
            }
            $trail[$ref] = true;
            foreach (Bundle::componentRefs($byRef[$ref]->layout) as $dependency) {
                $visit($dependency, $trail);
            }
            $ordered[$ref] = $byRef[$ref];
        };
        foreach (array_keys($byRef) as $ref) {
            $visit((string) $ref, []);
        }

        foreach ($ordered as $ref => $item) {
            $ref = (string) $ref;
            $title = sanitize_text_field((string) $item->title);
            $name = 'library item "' . $title . '" (' . $item->type . ($item->scope === 'global' ? ', component' : '') . ')';
            $existing = $this->libraryItem($title, (string) $item->type);
            if ($existing !== null) {
                $this->componentMap[$ref] = (string) $existing->ID;
                if (!$this->replace) {
                    $this->row('library', $name, 'skip', 'a library item with this title exists here (ID ' . $existing->ID . ')');
                    continue;
                }
            }
            $missing = array_values(array_diff(Bundle::componentRefs($item->layout), array_map('strval', array_keys($this->componentMap)), [$ref]));
            if (count($missing) > 0) {
                $this->row('library', $name, 'skip', 'it holds an instance of a component that is not in the bundle (library ID ' . implode(', ', $missing) . ' on the other site)');
                continue;
            }
            $layout = $this->local($item->layout);
            $raw = new \stdClass();
            $raw->layout = $layout;
            $args = ['layout' => Bundle::toArray($layout)];
            try {
                if ($this->dryRun) {
                    $report = ContentTools::validateLayout($args, $raw);
                    if (count($report['errors']) > 0) {
                        $this->row('library', $name, 'skip', 'the layout is not valid here: ' . implode(' | ', array_slice($report['errors'], 0, 3)));
                        continue;
                    }
                    // Later items that use this one as a component are checked against a stand-in id.
                    $this->componentMap[$ref] = $this->componentMap[$ref] ?? $ref;
                    $this->row('library', $name, $existing !== null ? 'replace' : 'add', '', $existing !== null ? ['post_id' => (int) $existing->ID] : []);
                    continue;
                }
                if ($existing !== null) {
                    $hash = \Divi5Mcp\Layout\Layout::fromContent((string) $existing->post_content)->contentHash();
                    $report = ContentTools::replacePage(['post_id' => (int) $existing->ID, 'expected_content_hash' => $hash, 'force' => true] + $args, self::with($raw, ['post_id' => (int) $existing->ID, 'expected_content_hash' => $hash, 'force' => true]));
                    $id = (int) $existing->ID;
                } else {
                    $create = ['title' => $title, 'post_type' => ComponentStore::POST_TYPE, 'status' => 'publish'];
                    $report = ContentTools::createPage($create + $args, self::with($raw, $create));
                    $id = (int) ($report['post_id'] ?? 0);
                }
            } catch (ToolException $e) {
                $this->row('library', $name, 'skip', self::firstLine($e->getMessage()));
                continue;
            }
            $notes = [];
            if ($id > 0) {
                // The same taxonomy writes save_to_library makes.
                foreach (['layout_type' => (string) $item->type, 'scope' => (string) $item->scope] as $taxonomy => $term) {
                    if (taxonomy_exists($taxonomy)) {
                        wp_set_object_terms($id, [$term], $taxonomy);
                    } else {
                        $notes[] = 'the ' . $taxonomy . ' taxonomy does not exist here, so "' . $term . '" was not stored';
                    }
                }
                $this->componentMap[$ref] = (string) $id;
            }
            $this->row('library', $name, $existing !== null ? 'replace' : 'add', implode('; ', $notes), ['post_id' => $id, 'restore_revision_id' => $report['restore_revision_id'] ?? null]);
        }
    }

    private static function with(\stdClass $raw, array $more): \stdClass
    {
        $copy = clone $raw;
        foreach ($more as $key => $value) {
            $copy->{$key} = $value;
        }
        return $copy;
    }

    private function libraryItem(string $title, string $type): ?\WP_Post
    {
        $query = new \WP_Query([
            'post_type' => ComponentStore::POST_TYPE,
            'post_status' => ['publish', 'draft', 'private', 'pending', 'future'],
            'title' => $title,
            'posts_per_page' => 20,
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
        ]);
        foreach ($query->posts as $post) {
            $stored = ComponentStore::term((int) $post->ID, 'layout_type');
            if ($stored === '' || $stored === $type) {
                return $post;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ Theme Builder templates

    private function themeBuilder(array $data): void
    {
        $ctx = new ThemeBuilderSite();
        $addsDefault = false;
        foreach ($data as $item) {
            $state = ThemeBuilderStore::state();
            $views = ThemeBuilderStore::views($state);
            $title = sanitize_text_field((string) $item->title);
            $name = ($item->default ? 'default template' : 'template') . ' "' . $title . '"';
            $current = null;
            foreach ($views as $view) {
                if ($item->default ? $view['default'] : (!$view['default'] && (string) $view['title'] === $title && $title !== '')) {
                    $current = $view;
                    break;
                }
            }
            if ($current !== null && !$this->replace) {
                $this->row('theme_builder', $name, 'skip', $item->default ? 'this site has a default template (ID ' . $current['id'] . ')' : 'a template with this title exists here (ID ' . $current['id'] . ')');
                continue;
            }
            $args = ['title' => $title];
            $raw = new \stdClass();
            if ($current !== null) {
                $args['template_id'] = (int) $current['id'];
            } elseif ($item->default) {
                $args['default'] = true;
            }
            if (!$item->default) {
                $args['enabled'] = (bool) $item->enabled;
            }
            $dropped = [];
            foreach (['use_on', 'exclude_from'] as $key) {
                $args[$key] = [];
                foreach ($item->{$key} as $condition) {
                    if (Conditions::validate((string) $condition, $ctx) === null) {
                        $args[$key][] = (string) $condition;
                    } else {
                        $dropped[] = (string) $condition;
                    }
                }
            }
            if ($item->default) {
                unset($args['use_on'], $args['exclude_from']);
            }
            $unresolved = [];
            foreach (TemplateView::AREAS as $area) {
                $spec = isset($item->areas->{$area}) ? $item->areas->{$area} : null;
                if ($spec === null) {
                    continue;
                }
                $areaArgs = ['mode' => (string) $spec->mode];
                $areaRaw = new \stdClass();
                $areaRaw->mode = (string) $spec->mode;
                if (isset($spec->enabled) && $spec->mode !== 'none' && $spec->mode !== 'theme') {
                    $areaArgs['enabled'] = (bool) $spec->enabled;
                    $areaRaw->enabled = (bool) $spec->enabled;
                }
                if ($spec->mode === 'custom') {
                    $unresolved = array_merge($unresolved, array_diff(Bundle::componentRefs($spec->layout), array_map('strval', array_keys($this->componentMap))));
                    $layout = $this->local($spec->layout);
                    $areaArgs['layout'] = Bundle::toArray($layout);
                    $areaRaw->layout = $layout;
                }
                $args[$area] = $areaArgs;
                $raw->{$area} = $areaRaw;
            }
            if (count($unresolved) > 0) {
                $this->row('theme_builder', $name, 'skip', 'a layout holds an instance of a component that is not in the bundle (library ID ' . implode(', ', array_unique($unresolved)) . ' on the other site)');
                continue;
            }
            $more = count($dropped) > 0 ? ['conditions_dropped' => $dropped] : [];
            if (!$item->default && count($args['use_on']) === 0) {
                $this->row('theme_builder', $name, 'skip', 'none of its use_on conditions exists on this site (they point at content by ID), and a template without one never applies. Make it here with save_template and conditions from describe_conditions.', $more);
                continue;
            }
            $action = $current !== null ? 'replace' : 'add';
            try {
                $args['expected_state_hash'] = ThemeBuilderStore::hashOf($state);
                $plan = ThemeBuilderTools::saveTemplate(['dry_run' => true] + $args, $raw);
                if (array_key_exists('changed', $plan) && $plan['changed'] === false) {
                    $this->row('theme_builder', $name, 'skip', 'already looks like this', $more);
                    continue;
                }
                if ($this->dryRun) {
                    $this->row('theme_builder', $name, $action, '', $more + ['warnings' => $plan['warnings'] ?? []]);
                    $addsDefault = $addsDefault || ($item->default && $current === null);
                    continue;
                }
                $saved = ThemeBuilderTools::saveTemplate(['plan_token' => (string) ($plan['plan_token'] ?? '')] + $args, $raw);
                $this->row('theme_builder', $name, $action, '', $more + ['template_id' => $saved['template_id'] ?? null, 'verified' => !empty($saved['saved'])]);
            } catch (ToolException $e) {
                $reason = self::firstLine($e->getMessage());
                if ($this->dryRun && $addsDefault) {
                    $this->row('theme_builder', $name, $action, 'could not be checked before the default template of this import exists: ' . $reason, $more);
                } else {
                    $this->row('theme_builder', $name, 'skip', $reason, $more);
                }
            }
        }
    }

    // ------------------------------------------------------------------ design system

    private function designSystem(\stdClass $data): void
    {
        $previous = DesignSystem::values();
        if (count($previous) > 0 && !$this->replace) {
            $this->row('design_system', 'design system', 'skip', 'this site has a design system');
            return;
        }
        $values = Bundle::toArray(Bundle::resolve($data, home_url(), $this->mediaMap));
        unset($values['reset'], $values['use_divi_variables']);
        $action = count($previous) > 0 ? 'replace' : 'add';
        if ($this->dryRun) {
            $this->row('design_system', 'design system', $action, '', ['keys' => array_keys($values)]);
            return;
        }
        $result = DesignTools::setDesignSystem($values);
        if (count($previous) > 0) {
            $this->extra['previous_design_system'] = $previous;
        }
        $this->row('design_system', 'design system', $action, 'run apply_design_system_to_divi to link it to Divi variables', ['verified' => !empty($result['configured'])]);
    }

    // ------------------------------------------------------------------ ACF / SCF field groups

    private function fieldGroups(array $data): void
    {
        if (Acf::plugin() === null) {
            $this->row('acf_field_groups', '(whole part)', 'skip', 'no custom fields plugin (Advanced Custom Fields or Secure Custom Fields) is active on this site');
            return;
        }
        foreach ($data as $definition) {
            $result = Acf::importDefinition(Bundle::toArray($definition), $this->replace, $this->dryRun);
            $this->row('acf_field_groups', 'field group "' . $result['title'] . '" (' . $result['key'] . ')', $result['action'], isset($result['reason']) ? self::firstLine((string) $result['reason']) : '');
        }
    }
}
