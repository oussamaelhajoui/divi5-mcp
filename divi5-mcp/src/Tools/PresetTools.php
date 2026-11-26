<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\Presets\Starter;
use Divi5Mcp\Wp\DesignSystem;
use Divi5Mcp\Wp\DiviPresets;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\SiteCatalog;

/** Divi presets (group "design"): element presets and option group presets, through Divi's GlobalPreset class. */
final class PresetTools extends AbstractToolProvider
{
    const GROUP = 'design';
    const DRAFT_FIRST = ' Presets made by this plugin were never compared with a preset made in the Visual Builder (the site had none): verify on a draft first.';
    const HASH_ARG = ['type' => 'string', 'description' => 'state_hash from your latest list_presets call (required unless dry_run).'];

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable() && DiviPresets::available();
    }

    public static function register(ToolRegistry $registry): void
    {
        $presetId = ['type' => 'string', 'description' => 'Preset id from list_presets.'];

        $registry->register(new Tool(
            'list_presets',
            'Lists Divi\'s presets: element presets per module (divi/button, divi/heading, ...) and option group presets per group (divi/font, divi/spacing, ...), with id, name, default flag, group_id and module of group presets, nested group presets and clipped attrs, plus the snapshots restore_presets can bring back and state_hash for writes. Call this first.',
            ['module' => ['type' => 'string', 'description' => 'Only presets of this module or group name.']],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'listPresets']
        ));

        $registry->register(new Tool(
            'save_preset',
            'Creates or updates one Divi preset. kind "element": a preset for a module (module_or_group = "divi/button"), optionally nesting option group presets (group_presets: {group id: preset id}). kind "group": an option group preset (module_or_group = group name such as "divi/font", "divi/spacing", "divi/background"), with group_id (the attribute path of the group, e.g. "title.decoration.font") and module_name (the module it was designed on). attrs is the module attribute tree the preset sets (the same shape as update_module attrs, at most 20,000 characters). Without preset_id a new id is created (UUID, as Divi does); a preset with the same name in the same module or group is updated instead. The whole preset store is snapshotted, written through Divi\'s GlobalPreset::save_data() and read back (saved/verified).' . self::DRAFT_FIRST,
            [
                'kind' => ['type' => 'string', 'enum' => ['element', 'group']],
                'module_or_group' => ['type' => 'string', 'description' => 'Module name (element) or option group name (group).'],
                'preset_id' => ['type' => 'string', 'description' => 'Existing preset to update.'],
                'name' => ['type' => 'string', 'description' => 'Role-based name, e.g. "Button / Primary".'],
                'attrs' => ['type' => 'object', 'description' => 'Attribute tree of the preset.'],
                'group_id' => ['type' => 'string', 'description' => 'group presets: attribute path of the group, e.g. "title.decoration.font".'],
                'module_name' => ['type' => 'string', 'description' => 'group presets: module the group belongs to, e.g. "divi/heading".'],
                'group_presets' => ['type' => 'object', 'description' => 'element presets: nested option group presets {group id: group preset id}.'],
                'make_default' => ['type' => 'boolean', 'description' => 'true: every module (or group) without its own preset uses this one.'],
                'overwrite' => ['type' => 'boolean', 'description' => 'true: replace a preset of the same name in the same module or group (without preset_id this is refused otherwise).'],
                'dry_run' => ['type' => 'boolean'],
                'expected_state_hash' => self::HASH_ARG,
            ],
            ['kind', 'module_or_group', 'name', 'attrs'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'savePreset']
        ));

        $registry->register(new Tool(
            'delete_preset',
            'Deletes a Divi preset. Refused while find_preset_usage finds it on a page or nested in another preset. A snapshot is taken first (restore_presets).',
            ['preset_id' => $presetId, 'expected_state_hash' => self::HASH_ARG, 'force' => ['type' => 'boolean', 'description' => 'true: delete even when the usage scan could not read all content.']],
            ['preset_id'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'deletePreset']
        ));

        $registry->register(new Tool(
            'find_preset_usage',
            'Finds where a preset is used: pages and layouts (post id, title, node paths) whose modules reference it, and presets that nest it. Bounded scan.',
            ['preset_id' => $presetId],
            ['preset_id'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'findUsage']
        ));

        $registry->register(new Tool(
            'apply_preset',
            'Applies presets to one module of a page: preset_id sets the element preset (modulePreset: [id]); group_presets {group id: group preset id} sets option group presets (groupPreset). The module keeps its own attributes, which override the preset. Saved like update_module (revision, read back, render check).' . self::DRAFT_FIRST,
            [
                'post_id' => ['type' => 'integer'],
                'path' => ['type' => 'string', 'description' => 'Node path from get_page.'],
                'preset_id' => ['type' => 'string', 'description' => 'Element preset of the same module.'],
                'group_presets' => ['type' => 'object', 'description' => '{group id: group preset id}, e.g. {"title.decoration.font": "<id>"}.'],
                'expected_hash' => ['type' => 'string', 'description' => 'The module\'s hash from get_page.'],
                'expected_content_hash' => ['type' => 'string'],
            ],
            ['post_id', 'path'],
            self::GROUP,
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'applyPreset']
        ));

        $registry->register(new Tool(
            'restore_presets',
            'Restores Divi\'s whole preset store to a snapshot from list_presets (newest first; ring of 10). The state before the restore is snapshotted too.',
            ['index' => ['type' => 'integer'], 'expected_state_hash' => self::HASH_ARG],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'restorePresets']
        ));

        $registry->register(new Tool(
            'create_starter_presets',
            'Creates (or updates, matched by name) a small coherent preset set from the design system, as Elegant Themes recommends: option group presets for heading typography H1/H2/H3, body text, card background, radius and padding, and section spacing; element presets for divi/button (Primary, Secondary; Primary becomes the default only with make_default: true) and for divi/heading and divi/text that nest the typography group presets. Colours and fonts reference the Divi variables when the design system was applied (apply_design_system_to_divi). Only attribute shapes verified in this plugin are used; skipped parts are listed.' . self::DRAFT_FIRST,
            ['dry_run' => ['type' => 'boolean'], 'make_default' => ['type' => 'boolean', 'description' => 'true: Button / Primary becomes the default divi/button preset (every button without its own preset). Default false.'], 'overwrite' => ['type' => 'boolean', 'description' => 'true: replace presets that already have these names (refused otherwise).'], 'expected_state_hash' => self::HASH_ARG],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'createStarterPresets']
        ));
    }

    public static function listPresets(array $args): array
    {
        DiviPresets::requireAvailable();
        $data = DiviPresets::data();
        return [
            'state_hash' => DiviPresets::hash($data),
            'presets' => PresetShapes::summary($data, ContentTools::strArg($args, 'module')),
            'snapshots' => DiviPresets::snapshotList(),
            'note' => 'Element presets style a whole module; option group presets style one group (typography, spacing, ...) and can be nested in element presets.' . self::DRAFT_FIRST,
        ];
    }

    /**
     * @return array{kind: string, sub: string, spec: array}
     */
    private static function spec(array $args): array
    {
        $kind = (string) ContentTools::strArg($args, 'kind');
        if ($kind !== 'element' && $kind !== 'group') {
            throw new ToolException('"kind" must be "element" or "group".');
        }
        $sub = trim((string) ContentTools::strArg($args, 'module_or_group'));
        $name = trim((string) ContentTools::strArg($args, 'name'));
        if ($name === '' || strlen($name) > 80 || strip_tags($name) !== $name) {
            throw new ToolException('"name" is required: 1-80 characters without tags, role-based (e.g. "Button / Primary").');
        }
        try {
            $attrs = PresetShapes::checkAttrs($args['attrs'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $catalog = SiteCatalog::instance();
        $spec = ['kind' => $kind, 'sub' => $sub, 'name' => $name, 'attrs' => $attrs];
        if ($kind === 'element') {
            if (!$catalog->isEmpty() && !$catalog->knows($sub)) {
                throw new ToolException(sprintf('"%s" is not a registered module on this site. Use a module name from get_authoring_guide, e.g. "divi/button".', $sub));
            }
            $nested = $args['group_presets'] ?? null;
            if (is_array($nested) && $nested !== []) {
                try {
                    $spec['group_presets'] = PresetShapes::groupPresetPatch(DiviPresets::data(), array_map('strval', $nested))['groupPreset'];
                } catch (\InvalidArgumentException $e) {
                    throw new ToolException($e->getMessage());
                }
            }
        } else {
            if (!in_array($sub, PresetShapes::GROUP_NAMES, true)) {
                throw new ToolException(sprintf('"%s" is not an option group name. Valid: %s.', $sub, implode(', ', PresetShapes::GROUP_NAMES)));
            }
            $groupId = trim((string) ContentTools::strArg($args, 'group_id'));
            $module = trim((string) ContentTools::strArg($args, 'module_name'));
            if (preg_match('/^[A-Za-z0-9]+(\.[A-Za-z0-9]+)*$/', $groupId) !== 1) {
                throw new ToolException('"group_id" is required for a group preset: the attribute path of the group, e.g. "title.decoration.font" or "module.decoration.spacing".');
            }
            if ($module === '' || (!$catalog->isEmpty() && !$catalog->knows($module))) {
                throw new ToolException('"module_name" is required for a group preset: a registered module the group belongs to, e.g. "divi/heading".');
            }
            $root = (string) strtok($groupId, '.');
            if (!isset($attrs[$root])) {
                throw new ToolException(sprintf('The attrs of a group preset for "%s" must start with the element "%s" (the first part of group_id).', $groupId, $root));
            }
            $spec['group_id'] = $groupId;
            $spec['module_name'] = $module;
        }
        return ['kind' => $kind, 'sub' => $sub, 'spec' => $spec];
    }

    public static function savePreset(array $args): array
    {
        DiviPresets::requireAvailable();
        $parsed = self::spec($args);
        $spec = $parsed['spec'];
        $data = DiviPresets::data();
        $id = trim((string) ContentTools::strArg($args, 'preset_id'));
        $existing = null;
        if ($id !== '') {
            $found = PresetShapes::find($data, $id);
            if ($found === null) {
                throw new ToolException(sprintf('No preset "%s". Leave preset_id out to create one; list_presets shows the ids.', $id));
            }
            if ($found['kind'] !== $parsed['kind'] || $found['sub'] !== $parsed['sub']) {
                throw new ToolException(sprintf('Preset "%s" is a %s preset of "%s"; it cannot move to %s "%s".', $id, $found['kind'], $found['sub'], $parsed['kind'], $parsed['sub']));
            }
            $existing = $found['item'];
        } else {
            $existing = PresetShapes::findByName($data, $parsed['kind'], $parsed['sub'], $spec['name']);
            if ($existing !== null && !ContentTools::boolArg($args, 'overwrite', false)) {
                throw new ToolException(sprintf('A %s preset named "%s" already exists in "%s" (id %s). Pass its preset_id, or overwrite: true to replace it, or choose another name. Nothing was saved.', $parsed['kind'], $spec['name'], $parsed['sub'], (string) $existing['id']));
            }
            $id = $existing !== null ? (string) $existing['id'] : PresetShapes::uuid();
        }
        $makeDefault = ContentTools::boolArg($args, 'make_default', false);
        $item = PresetShapes::item($spec, $id, time(), DiviPresets::version(), $existing);
        return self::commit($data, [[$parsed['kind'], $parsed['sub'], $item, $makeDefault, $existing === null ? 'create' : 'update']], ContentTools::boolArg($args, 'dry_run', false), ContentTools::strArg($args, 'expected_state_hash'), 'save_preset');
    }

    /**
     * Sanitises every preset with Divi's own sanitiser plus this plugin's value checks, then snapshots, writes the
     * whole store (refused when it changed after it was read) and reads back.
     *
     * @param array<int, array{0: string, 1: string, 2: array, 3: bool, 4: string}> $writes kind, sub, item, make default, action
     */
    private static function commit(array $data, array $writes, bool $dryRun, ?string $expected, string $reason, array $extra = [], bool $pin = false): array
    {
        foreach ($writes as $n => [$kind, $sub, $item]) {
            $clean = DiviPresets::sanitize($kind, $sub, (array) $item['attrs']);
            try {
                PresetShapes::checkValues($clean, 'attrs');
            } catch (\InvalidArgumentException $e) {
                throw new ToolException($e->getMessage() . ' Nothing was saved.');
            }
            $writes[$n][2]['attrs'] = $clean;
            $writes[$n][2]['styleAttrs'] = $clean;
        }
        $planned = $data;
        $items = [];
        foreach ($writes as [$kind, $sub, $item, $default, $action]) {
            $planned = PresetShapes::upsert($planned, $kind, $sub, $item, $default);
            $items[] = ['id' => (string) $item['id'], 'kind' => $kind, 'module_or_group' => $sub, 'name' => (string) $item['name'], 'action' => $action, 'default' => $default];
        }
        if ($dryRun) {
            return $extra + ['dry_run' => true, 'saved' => false, 'state_hash' => DiviPresets::hash($data), 'items' => $items, 'summary' => count($items) . ' preset(s) would be written. Nothing was saved.'];
        }
        DiviPresets::assertHash($expected, $data);
        $refusal = DiviPresets::canWrite();
        if ($refusal !== null) {
            throw new ToolException($refusal . ' Nothing was saved.');
        }
        DiviPresets::snapshot($data, $reason, $pin);
        $saved = DiviPresets::save($planned, DiviPresets::hash($data));
        $all = true;
        foreach ($writes as $n => [$kind, $sub, $item, $default]) {
            $ok = PresetShapes::verify($saved['data'], $item, $kind, $sub, $default);
            $items[$n]['saved'] = $ok;
            $items[$n]['verified'] = $ok;
            $all = $all && $ok;
        }
        return $extra + [
            'saved' => $all,
            'verified' => $all,
            'state_hash' => DiviPresets::hash($saved['data']),
            'items' => $items,
            'errors' => $saved['error'] !== null ? [$saved['error']] : [],
            'summary' => $all ? count($items) . ' preset(s) saved and verified by reading them back from Divi. Apply them on a draft first (apply_preset) and check get_preview_link.' : 'Not every preset was stored as intended: check items and errors.',
        ];
    }

    public static function deletePreset(array $args): array
    {
        DiviPresets::requireAvailable();
        $id = self::presetIdArg($args);
        $data = DiviPresets::data();
        if (PresetShapes::find($data, $id) === null) {
            throw new ToolException(sprintf('No preset "%s". Use list_presets.', $id));
        }
        DiviPresets::assertHash(ContentTools::strArg($args, 'expected_state_hash'), $data);
        $usage = DiviPresets::usage($id);
        if (count($usage['posts']) > 0 || count($usage['presets']) > 0) {
            $where = [];
            foreach ($usage['posts'] as $p) {
                $where[] = 'post ' . $p['post_id'] . ($p['title'] !== '' ? ' ("' . $p['title'] . '")' : '') . (count($p['paths']) > 0 ? ' at ' . implode(', ', $p['paths']) : '');
            }
            foreach ($usage['presets'] as $owner) {
                $where[] = 'nested in preset ' . $owner;
            }
            throw new ToolException(sprintf('Preset "%s" is still used: %s. Remove those references first.', $id, implode('; ', $where)));
        }
        if ($usage['truncated'] && !ContentTools::boolArg($args, 'force', false)) {
            throw new ToolException('The usage scan could not read all content, so a page using this preset may have been missed. Nothing was deleted. Pass force: true to delete anyway.');
        }
        $refusal = DiviPresets::canWrite();
        if ($refusal !== null) {
            throw new ToolException($refusal . ' Nothing was deleted.');
        }
        DiviPresets::snapshot($data, 'delete_preset ' . $id);
        $saved = DiviPresets::save(PresetShapes::remove($data, $id), DiviPresets::hash($data));
        $gone = PresetShapes::find($saved['data'], $id) === null;
        return ['deleted' => $gone, 'verified' => $gone, 'state_hash' => DiviPresets::hash($saved['data']), 'errors' => $saved['error'] !== null ? [$saved['error']] : [], 'note' => 'Restore it with restore_presets if needed.' . ($usage['truncated'] ? ' The usage scan was truncated and force was used.' : '')];
    }

    public static function findUsage(array $args): array
    {
        DiviPresets::requireAvailable();
        $id = self::presetIdArg($args);
        return ['preset_id' => $id] + DiviPresets::usage($id);
    }

    public static function applyPreset(array $args): array
    {
        DiviPresets::requireAvailable();
        $data = DiviPresets::data();
        $presetId = trim((string) ContentTools::strArg($args, 'preset_id'));
        $groups = $args['group_presets'] ?? null;
        if ($presetId === '' && (!is_array($groups) || $groups === [])) {
            throw new ToolException('Pass preset_id (an element preset) and/or group_presets ({group id: group preset id}).');
        }
        return ContentTools::guard(function () use ($args, $data, $presetId, $groups) {
            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);
            $path = trim((string) ContentTools::strArg($args, 'path'));
            if ($path === '') {
                throw new ToolException('"path" is required: the node path from get_page.');
            }
            ContentTools::assertExpected($args, $layout, $path);
            $node = $layout->find($path);
            $patch = [];
            if ($presetId !== '') {
                $found = PresetShapes::find($data, $presetId);
                if ($found === null || $found['kind'] !== 'element') {
                    throw new ToolException(sprintf('"%s" is not an element preset. list_presets shows them.', $presetId));
                }
                if ($found['sub'] !== (string) $node->name) {
                    throw new ToolException(sprintf('Preset "%s" belongs to %s, but the node at %s is %s.', $presetId, $found['sub'], $path, (string) $node->name));
                }
                $patch += PresetShapes::modulePresetPatch($presetId);
            }
            if (is_array($groups) && $groups !== []) {
                try {
                    $patch += PresetShapes::groupPresetPatch($data, array_map('strval', $groups));
                } catch (\InvalidArgumentException $e) {
                    throw new ToolException($e->getMessage());
                }
            }
            $layout->updateAttrs($path, $patch);
            $report = PageStore::save($post, $layout, $before);
            $report['path'] = $path;
            $report['hash'] = $layout->hashOf($path);
            $report['applied'] = $patch;
            $report['next_step'] = 'Presets set by this plugin are new on this site: ' . ContentTools::NEXT_STEP;
            return $report;
        });
    }


    /**
     * Restores a snapshot of the whole store. Presets made after the snapshot that pages or other presets still use
     * are kept (and reported); unused ones are removed (and reported).
     */
    public static function restorePresets(array $args): array
    {
        DiviPresets::requireAvailable();
        $snapshots = DiviPresets::snapshots();
        $index = ContentTools::intArg($args, 'index', -1);
        if (!isset($snapshots[$index])) {
            throw new ToolException(sprintf('No snapshot with index %d. list_presets lists them (%d kept).', $index, count($snapshots)));
        }
        $data = DiviPresets::data();
        DiviPresets::assertHash(ContentTools::strArg($args, 'expected_state_hash'), $data);
        $refusal = DiviPresets::canWrite();
        if ($refusal !== null) {
            throw new ToolException($refusal . ' Nothing was restored.');
        }
        $target = (array) ($snapshots[$index]['data'] ?? []);
        $kept = [];
        $removed = [];
        $warnings = [];
        foreach (PresetShapes::summary($data) as $row) {
            if (PresetShapes::find($target, $row['id']) !== null) {
                continue;
            }
            $usage = DiviPresets::usage($row['id']);
            if (count($usage['posts']) > 0 || count($usage['presets']) > 0) {
                $found = PresetShapes::find($data, $row['id']);
                $target = PresetShapes::upsert($target, $found['kind'], $found['sub'], $found['item'], false);
                $kept[] = $row['id'];
            } else {
                $removed[] = $row['id'];
                if ($usage['truncated']) {
                    $warnings[] = 'The usage scan was truncated, so preset ' . $row['id'] . ' may still be used somewhere that was not scanned; restore_presets can bring it back from the snapshot taken now.';
                }
            }
        }
        DiviPresets::snapshot($data, 'before restore_presets ' . $index);
        $saved = DiviPresets::save($target, DiviPresets::hash($data));
        $ok = DiviPresets::hash($saved['data']) === DiviPresets::hash($target);
        return [
            'restored' => $ok,
            'verified' => $ok,
            'kept_in_use' => $kept,
            'removed' => $removed,
            'warnings' => $warnings,
            'state_hash' => DiviPresets::hash($saved['data']),
            'errors' => $saved['error'] !== null ? [$saved['error']] : [],
            'note' => 'Presets created after the snapshot that pages or other presets still use were kept (kept_in_use); unused ones were removed.',
        ];
    }

    public static function createStarterPresets(array $args): array
    {
        DiviPresets::requireAvailable();
        $ds = DesignSystem::stored();
        if (!DesignSystem::isConfigured()) {
            throw new ToolException('No design system is stored. Call get_design_system and set_design_system first (and apply_design_system_to_divi to let the presets use Divi variables).');
        }
        $data = DiviPresets::data();
        $specs = Starter::specs($ds, ContentTools::boolArg($args, 'make_default', false));
        $overwrite = ContentTools::boolArg($args, 'overwrite', false);
        $catalog = SiteCatalog::instance();
        $writes = [];
        $ids = [];
        $existingNames = [];
        $skipped = Starter::SKIPPED;
        $time = time();
        foreach ($specs as $spec) {
            $module = $spec['kind'] === 'element' ? $spec['sub'] : $spec['module_name'];
            if (!$catalog->isEmpty() && !$catalog->knows($module)) {
                $skipped[] = $spec['name'] . ': ' . $module . ' is not registered on this site.';
                continue;
            }
            if (isset($spec['nests'])) {
                $spec['group_presets'] = Starter::nest($specs, $spec, $ids);
            }
            $existing = PresetShapes::findByName($data, $spec['kind'], $spec['sub'], $spec['name']);
            if ($existing !== null) {
                $existingNames[] = $spec['name'] . ' (' . $spec['sub'] . ')';
            }
            $id = $existing !== null ? (string) $existing['id'] : PresetShapes::uuid();
            $ids[$spec['key']] = $id;
            $writes[] = [$spec['kind'], $spec['sub'], PresetShapes::item($spec, $id, $time, DiviPresets::version(), $existing), (bool) $spec['make_default'], $existing === null ? 'create' : 'update'];
        }
        $dryRun = ContentTools::boolArg($args, 'dry_run', false);
        $extra = ['skipped' => $skipped, 'existing_names' => $existingNames];
        if (count($existingNames) > 0) {
            $extra['warning'] = 'Presets with these names already exist and would be replaced: ' . implode(', ', $existingNames) . '. Pass overwrite: true to replace them.';
            if (!$dryRun && !$overwrite) {
                throw new ToolException($extra['warning'] . ' Nothing was saved.');
            }
        }
        return self::commit($data, $writes, $dryRun, ContentTools::strArg($args, 'expected_state_hash'), 'create_starter_presets', $extra, true);
    }

    private static function presetIdArg(array $args): string
    {
        $id = trim((string) ContentTools::strArg($args, 'preset_id'));
        if (!PresetShapes::isValidId($id)) {
            throw new ToolException('"preset_id" must be a preset id from list_presets.');
        }
        return $id;
    }
}
