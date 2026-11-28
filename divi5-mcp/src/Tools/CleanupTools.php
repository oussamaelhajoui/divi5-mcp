<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Design\DesignCleanup;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Presets\PresetShapes;
use Divi5Mcp\Wp\DesignCleanupService;
use Divi5Mcp\Wp\DiviGlobals;
use Divi5Mcp\Wp\DiviPresets;
use Divi5Mcp\Wp\Settings;

/**
 * Cleaning up Divi's presets, design variables and global colours (group "design"): a site-wide report of what is
 * unused or orphaned, and the removal of a named list. Usage comes from the scans of the preset and variable tools.
 */
final class CleanupTools extends AbstractToolProvider
{
    const GROUP = 'design';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable() && (DesignCleanupService::presetsAvailable() || DesignCleanupService::variablesAvailable());
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP)) {
            return [];
        }
        return [[
            'id' => 'cleanup',
            'title' => 'Cleaning up presets and variables',
            'order' => 235,
            'text' => "Finding and removing Divi presets, design variables and global colours that nothing uses.\n"
                . "- Read first: find_unused_design_data lists every preset, variable and global colour that is unused, every preset of a module this site no longer registers (orphaned), and ids that pages still reference although they are not stored (missing). It searches pages, posts, Theme Builder layouts, library items, canvases, page CSS, presets and the values of other variables, with the same scans as find_preset_usage and find_variable_usage. Use those two for the details of one id.\n"
                . "- Show the list to the user and let them choose. Unused does not mean unwanted: a preset may be kept for later.\n"
                . "- Remove: cleanup_design_data with preset_ids and/or variable_ids. The first call (dry_run, the default) only shows what would go and returns state_hash; the second call needs dry_run: false and that hash as expected_state_hash. Anything still in use, a default preset or a Customizer colour is refused, and then nothing is removed.\n"
                . "- What removal means: presets are deleted; variables become archived and global colours inactive, because Divi never deletes those.\n"
                . "- Undo: restore_presets and restore_variables with the snapshot index from the answer.\n"
                . "- If the scan was truncated (a very large site), nothing is removed unless force is true; say so to the user before using it.\n\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'find_unused_design_data',
            'Reports for the whole site which Divi presets, design variables and global colours are unused, which presets belong to a module that is no longer registered (orphaned), and which ids content still references although they are not stored (missing). Searches pages, posts, Theme Builder layouts, library items, canvases, page CSS, presets and other variables. Returns the rows with removable true/false and a reason, and state_hash; presets are checked 100 per call (offset, limit). Changes nothing.',
            [
                'kind' => ['type' => 'string', 'enum' => ['all', 'presets', 'variables'], 'description' => 'What to report. Default "all".'],
                'include_used' => ['type' => 'boolean', 'description' => 'true: also list what is in use, with where. Default false.'],
                'offset' => ['type' => 'integer', 'description' => 'Presets: start at this position (next_offset of the previous answer). Default 0.'],
                'limit' => ['type' => 'integer', 'description' => 'Presets checked per call, default 100, maximum 200.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'findUnused']
        ));

        $registry->register(new Tool(
            'cleanup_design_data',
            'Removes a named list of unused presets (deleted) and unused design variables or global colours (archived or set inactive: Divi never deletes those). Call it first with dry_run (the default) for a preview and state_hash, then with dry_run: false and expected_state_hash. Refused as a whole when one id is still in use, is a default preset or a Customizer colour, or when the data changed since the preview. A snapshot is taken first: restore_presets / restore_variables bring everything back.',
            [
                'preset_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Preset ids from find_unused_design_data (at most 60).'],
                'variable_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'gvid-... and gcid-... ids from find_unused_design_data (at most 60).'],
                'dry_run' => ['type' => 'boolean', 'description' => 'Default true: show what would be removed, change nothing. false: remove.'],
                'expected_state_hash' => ['type' => 'string', 'description' => 'state_hash from the dry run. Required when dry_run is false.'],
                'force' => ['type' => 'boolean', 'description' => 'true: remove even when the usage scan could not read all content. Ids found in use are always refused.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'cleanup']
        ));
    }

    public static function findUnused(array $args): array
    {
        $kind = (string) ContentTools::strArg($args, 'kind');
        $kind = $kind === '' ? 'all' : $kind;
        if (!in_array($kind, ['all', 'presets', 'variables'], true)) {
            throw new ToolException('"kind" must be "all", "presets" or "variables".');
        }
        $withUsed = ContentTools::boolArg($args, 'include_used', false);
        $keep = static function (array $rows) use ($withUsed): array {
            return array_values(array_filter($rows, static function (array $row) use ($withUsed): bool {
                return $withUsed || !in_array((string) $row['state'], ['in_use', 'built_in', 'retired'], true) || !empty($row['orphaned']);
            }));
        };
        $count = static function (array $rows): array {
            $counts = [];
            foreach ($rows as $row) {
                $counts[(string) $row['state']] = ($counts[(string) $row['state']] ?? 0) + 1;
            }
            return $counts === [] ? [] : $counts;
        };

        $out = ['state_hash' => DesignCleanupService::stateHash()];
        $notes = [];
        if ($kind !== 'variables') {
            if (DesignCleanupService::presetsAvailable()) {
                $report = DesignCleanupService::presetReport(ContentTools::intArg($args, 'offset', 0), ContentTools::intArg($args, 'limit', DesignCleanupService::DEFAULT_LIMIT));
                $checked = array_values(array_filter($report['rows'], static function (array $row): bool {
                    return $row['state'] !== 'not_checked';
                }));
                $out['presets'] = [
                    'total' => $report['total'],
                    'checked' => $report['checked'],
                    'offset' => $report['offset'],
                    'next_offset' => $report['next_offset'],
                    'counts' => (object) $count($checked),
                    'items' => $keep($checked),
                    'missing_references' => $report['missing'],
                    'scan_truncated' => $report['truncated'],
                ];
                if ($report['next_offset'] !== null) {
                    $notes[] = 'Not every preset was checked: call again with offset ' . $report['next_offset'] . '.';
                }
                if ($report['truncated']) {
                    $notes[] = 'The preset usage scan could not read all content, so a preset listed as unused may still be used on a page that was not scanned.';
                }
            } else {
                $notes[] = 'Divi\'s GlobalPreset class is not available on this site, so presets were not checked.';
            }
        }
        if ($kind !== 'presets') {
            if (DesignCleanupService::variablesAvailable()) {
                $report = DesignCleanupService::variableReport();
                $out['variables'] = [
                    'total' => count($report['rows']),
                    'counts' => (object) $count($report['rows']),
                    'items' => $keep($report['rows']),
                    'missing_references' => $report['missing'],
                    'posts_scanned' => $report['posts_scanned'],
                    'scan_truncated' => $report['truncated'],
                ];
                if ($report['truncated']) {
                    $notes[] = 'The variable usage scan could not read all content, so a variable listed as unused may still be referenced in content that was not scanned.';
                }
            } else {
                $notes[] = 'Divi\'s GlobalData class is not available on this site, so variables and global colours were not checked.';
            }
        }
        $out['notes'] = $notes;
        $out['next_step'] = 'Show the unused items to the user. To remove some, call cleanup_design_data with their ids: first as a dry run, then with dry_run: false and the state_hash it returned. find_preset_usage and find_variable_usage show where one id is used.';
        return $out;
    }

    public static function cleanup(array $args): array
    {
        try {
            $presetIds = DesignCleanup::idList($args['preset_ids'] ?? null, 'preset_ids');
            $variableIds = DesignCleanup::idList($args['variable_ids'] ?? null, 'variable_ids');
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        if ($presetIds === [] && $variableIds === []) {
            throw new ToolException('Pass preset_ids and/or variable_ids: the ids to remove, from find_unused_design_data.');
        }
        foreach ($presetIds as $id) {
            if (!PresetShapes::isValidId($id)) {
                throw new ToolException(sprintf('"%s" is not a preset id. Use the ids from find_unused_design_data.', $id));
            }
        }
        foreach ($variableIds as $id) {
            if (preg_match('/^g[cv]id-[A-Za-z0-9_-]{1,80}$/', $id) !== 1) {
                throw new ToolException(sprintf('"%s" is not a gvid-... or gcid-... id. Use the ids from find_unused_design_data.', $id));
            }
        }
        if ($presetIds !== [] && !DesignCleanupService::presetsAvailable()) {
            throw new ToolException('Divi\'s GlobalPreset class is not available on this site, so presets cannot be removed.');
        }
        if ($variableIds !== [] && !DesignCleanupService::variablesAvailable()) {
            throw new ToolException('Divi\'s GlobalData class is not available on this site, so variables cannot be archived.');
        }
        $force = ContentTools::boolArg($args, 'force', false);
        $dryRun = ContentTools::boolArg($args, 'dry_run', true);

        $refused = [];
        $truncated = false;
        $presets = [];
        if ($presetIds !== []) {
            $report = DesignCleanupService::presetReport(0, DesignCleanupService::MAX_LIMIT, $presetIds);
            $plan = DesignCleanup::plan($presetIds, $report['rows'], 'preset');
            $presets = $plan['items'];
            $refused = array_merge($refused, $plan['refused']);
            $truncated = $truncated || $report['truncated'];
        }
        $variables = [];
        if ($variableIds !== []) {
            $report = DesignCleanupService::variableReport();
            $plan = DesignCleanup::plan($variableIds, $report['rows'], 'variable');
            $variables = $plan['items'];
            $refused = array_merge($refused, $plan['refused']);
            $truncated = $truncated || $report['truncated'];
        }
        if (count($refused) > 0) {
            throw new ToolException('Nothing was removed, because not every id may be removed: ' . implode(' ', $refused) . ' Take those ids out of the list (find_unused_design_data shows what is removable) and try again.');
        }
        if ($truncated && !$force) {
            throw new ToolException('The usage scan could not read all content, so a page using one of these may have been missed. Nothing was removed. Pass force: true to remove them anyway; restore_presets and restore_variables can bring them back.');
        }

        $hash = DesignCleanupService::stateHash();
        $summary = static function (array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $out[] = ['id' => (string) $row['id'], 'name' => (string) ($row['name'] ?? $row['label'] ?? ''), 'type' => (string) ($row['kind'] ?? $row['type'] ?? '')];
            }
            return $out;
        };
        if ($dryRun) {
            return [
                'dry_run' => true,
                'removed' => false,
                'state_hash' => $hash,
                'would_delete_presets' => $summary($presets),
                'would_retire_variables' => $summary($variables),
                'scan_truncated' => $truncated,
                'summary' => sprintf('%d preset(s) would be deleted and %d variable(s) or colour(s) would be archived or set inactive. Nothing was changed.', count($presets), count($variables)),
                'next_step' => 'Show this list to the user. After their go-ahead call cleanup_design_data again with the same ids, dry_run: false and expected_state_hash: "' . $hash . '".',
            ];
        }

        $expected = ContentTools::strArg($args, 'expected_state_hash');
        if ($expected === null || $expected === '') {
            throw new ToolException('Pass expected_state_hash: the state_hash of a dry run of this call (dry_run is the default), so only what was previewed is removed. Nothing was removed.');
        }
        if ($expected !== $hash) {
            throw new ToolException(sprintf('The presets or variables changed since the dry run (expected %s, now %s). Run the dry run again and retry. Nothing was removed.', $expected, $hash));
        }
        foreach ([$presets !== [] ? DiviPresets::canWrite() : null, $variables !== [] ? DiviGlobals::canWrite() : null] as $refusal) {
            if ($refusal !== null) {
                throw new ToolException($refusal . ' Nothing was removed.');
            }
        }

        $out = ['removed' => true, 'verified' => true, 'errors' => [], 'warnings' => $truncated ? ['The usage scan was truncated and force was used: a reference in content that was not scanned may remain.'] : []];
        if ($presets !== []) {
            $data = DiviPresets::data();
            DiviPresets::snapshot($data, 'cleanup_design_data');
            $planned = $data;
            foreach ($presets as $row) {
                $planned = PresetShapes::remove($planned, (string) $row['id']);
            }
            $saved = DiviPresets::save($planned, DiviPresets::hash($data));
            $gone = [];
            $left = [];
            foreach ($presets as $row) {
                if (PresetShapes::find($saved['data'], (string) $row['id']) === null) {
                    $gone[] = $row;
                } else {
                    $left[] = (string) $row['id'];
                }
            }
            $list = DiviPresets::snapshotList();
            $out['deleted_presets'] = $summary($gone);
            $out['restore_presets'] = 'restore_presets {index: ' . (isset($list[0]['index']) ? (int) $list[0]['index'] : 0) . '} brings the deleted presets back.';
            if ($saved['error'] !== null) {
                $out['errors'][] = $saved['error'];
            }
            if (count($left) > 0) {
                $out['removed'] = false;
                $out['verified'] = false;
                $out['errors'][] = 'Divi still returns these presets after the save: ' . implode(', ', $left) . '. The variables were not touched.';
                $out['state_hash'] = DesignCleanupService::stateHash();
                $out['summary'] = 'The presets were not removed as intended; nothing else was changed.';
                return $out;
            }
        }
        if ($variables !== []) {
            $state = DiviGlobals::state();
            $written = VariableTools::applyChanges(DesignCleanup::variableChanges($variables), false, DiviGlobals::hash($state), 'cleanup_design_data', $force);
            $out['retired_variables'] = $summary($variables);
            $out['restore_variables'] = 'restore_variables with the newest snapshot of list_variables sets them active again.';
            $out['errors'] = array_merge($out['errors'], (array) ($written['errors'] ?? []));
            $out['warnings'] = array_values(array_unique(array_merge($out['warnings'], (array) ($written['warnings'] ?? []))));
            if (empty($written['verified'])) {
                $out['removed'] = false;
                $out['verified'] = false;
                $out['errors'][] = (string) ($written['summary'] ?? 'Divi did not store the variables as intended.');
            }
        }
        $out['state_hash'] = DesignCleanupService::stateHash();
        $out['summary'] = $out['verified']
            ? sprintf('%d preset(s) deleted and %d variable(s) or colour(s) archived or set inactive; verified by reading them back from Divi.', count($presets), count($variables))
            : 'Not everything was removed as intended: read errors.';
        return $out;
    }
}
