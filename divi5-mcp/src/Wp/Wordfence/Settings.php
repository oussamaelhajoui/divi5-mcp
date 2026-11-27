<?php
namespace Divi5Mcp\Wp\Wordfence;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\RingBuffer;
use Divi5Mcp\Wordfence\ProtectionRules;
use Divi5Mcp\Wordfence\SettingsRules;

/**
 * get_wordfence_settings, set_wordfence_settings, restore_wordfence_settings and tighten_wordfence_protection.
 * Every change goes through Wordfence's own validation and save routine (wfConfig::validate and wfConfig::save, what
 * its options screen calls), so its side effects happen too (scan rescheduling, the summary e-mail schedule, the
 * firewall mode in the firewall's own storage). Values are read back afterwards.
 */
final class Settings
{
    const SNAPSHOTS = 'divi5_mcp_wordfence_snapshots';
    const TIGHTEN_LOG = 'divi5_mcp_wordfence_tightened';
    const PROTECTION = 'protection';

    /** @return array<string, int|string|null> every ordinary setting (null = not in this Wordfence version) */
    public static function state(): array
    {
        $out = [];
        foreach (SettingsRules::keys() as $key) {
            if (!Wordfence::knows($key)) {
                $out[$key] = null;
                continue;
            }
            $out[$key] = SettingsRules::normalise($key, Wordfence::get($key));
            if ($out[$key] === null && SettingsRules::SETTINGS[$key][1] === SettingsRules::BOOL) {
                $out[$key] = 0; // a switch the plugin knows but has not stored yet is off
            }
        }
        return $out;
    }

    /** @return array<string, int|string|null> every setting that can be tightened */
    public static function protectionState(): array
    {
        $out = [];
        foreach (ProtectionRules::tightenKeys() as $key) {
            if ($key === 'wafStatus') {
                $out[$key] = Wordfence::firewallMode();
                continue;
            }
            $out[$key] = Wordfence::knows($key) ? ProtectionRules::normalise($key, Wordfence::get($key)) : null;
        }
        return $out;
    }

    /** What the configured scan type really runs: check => bool. */
    private static function effectiveScan(): array
    {
        try {
            $options = \wfScanner::shared()->scanOptions();
            return is_array($options) ? $options : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function read(array $args): array
    {
        if (Wordfence::version() === null) {
            return ['active' => false, 'note' => Wordfence::missingText()];
        }
        StrictFlag::onlyArgs($args, ['group']);
        $groups = array_merge(SettingsRules::GROUPS, [self::PROTECTION]);
        $group = $args['group'] ?? null;
        if ($group !== null && (!is_string($group) || !in_array($group, $groups, true))) {
            throw new ToolException('"group" must be one of: ' . implode(', ', $groups) . '.');
        }
        $values = self::state();
        $premium = Wordfence::premium();
        $out = ['active' => true, 'version' => Wordfence::version(), 'licence' => $premium ? 'premium' : 'free'];
        if ($group === null || $group !== self::PROTECTION) {
            $out['settings'] = SettingsRules::describe($values, self::effectiveScan(), $premium, $group);
        }
        if ($group === null || $group === self::PROTECTION) {
            $out['protection'] = ProtectionRules::describe(self::protectionState(), $group === self::PROTECTION) + [
                'note' => 'can_be_tightened: only stricter values, with tighten_wordfence_protection (dangerous tool; it cannot be undone through the MCP). owner_only: never changed through the MCP. Their values (counts, never addresses or names) are in get_wordfence_status.',
                'tightened_through_the_mcp' => self::tightenLog(),
            ];
        }
        return $out + [
            'groups' => $groups,
            'state_hash' => SettingsRules::hash($values),
            'snapshots' => Wordfence::historyList(self::SNAPSHOTS),
            'next_step' => $group === null
                ? 'This is the short form: value and recommended value. Call again with "group" for what each setting of a group does, its allowed values and the reason for the recommendation. Then set_wordfence_settings {changes, dry_run: true} first.'
                : 'Explain the recommendations that differ from the current values; set_wordfence_settings {changes, dry_run: true} first. Scan checks are only used with scanType "custom".',
        ];
    }

    /** @param array<string, int|string> $changes */
    private static function write(array $changes, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $before = self::state();
        $diff = SettingsRules::diff($before, $changes);
        $report = [
            'dry_run' => $dryRun,
            'will_change' => $diff === [] ? new \stdClass() : $diff,
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => SettingsRules::warnings($diff),
        ] + $extra;
        $hash = SettingsRules::hash($before);
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        if (!is_string($expectedHash) || $expectedHash === '') {
            throw new ToolException(sprintf('Pass expected_state_hash (state_hash from your latest get_wordfence_settings call), so an outdated view cannot overwrite newer settings. Current: %s.', $hash));
        }
        if ($expectedHash !== $hash) {
            throw new ToolException(sprintf('The settings changed since you read them (expected %s, now %s). Call get_wordfence_settings again and retry.', $expectedHash, $hash));
        }
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }
        $payload = [];
        foreach ($diff as $key => $change) {
            $payload[$key] = SettingsRules::forPlugin($key, $change['to']);
        }
        Wordfence::push(self::SNAPSHOTS, $before, $source);
        $error = Wordfence::save($payload);
        $after = self::state();
        $verified = [];
        $failed = [];
        foreach ($diff as $key => $change) {
            $verified[$key] = ($after[$key] ?? null) === $change['to'];
            if (!$verified[$key]) {
                $failed[$key] = $error !== null ? $error : 'Wordfence saved without an error, but the value reads back as ' . json_encode($after[$key] ?? null) . '.';
            }
        }
        return array_merge($report, [
            'verified' => $verified,
            'failed' => $failed === [] ? new \stdClass() : $failed,
            'takes_effect' => 'At once; scan settings apply to the next scan.',
            'snapshot_index' => 0,
            'undo' => 'restore_wordfence_settings {"index": 0, "expected_state_hash": ...} puts these settings back.',
            'state_hash' => SettingsRules::hash($after),
        ]);
    }

    public static function set(array $args): array
    {
        Wordfence::requireActive();
        StrictFlag::onlyArgs($args, ['changes', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $changes = SettingsRules::validateChanges($args['changes'] ?? null, self::state(), Wordfence::premium());
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, 'set_wordfence_settings');
    }

    public static function restore(array $args): array
    {
        Wordfence::requireActive();
        StrictFlag::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $index = $args['index'] ?? null;
        if (!is_int($index) || $index < 0) {
            throw new ToolException('"index" must be a snapshot number (0 = newest); get_wordfence_settings lists them under "snapshots".');
        }
        $history = Wordfence::history(self::SNAPSHOTS);
        $entry = RingBuffer::get($history, $index);
        if ($entry === null || !is_array($entry['state'] ?? null)) {
            throw new ToolException(sprintf('No snapshot %d; there are %d (0 = newest). get_wordfence_settings lists them.', $index, count($history)));
        }
        $plan = SettingsRules::fromSnapshot($entry['state'], self::state(), Wordfence::premium());
        $extra = ['restoring_index' => $index, 'skipped' => $plan['skipped'] === [] ? new \stdClass() : $plan['skipped']];
        return self::write($plan['changes'], $dryRun, $args['expected_state_hash'] ?? null, 'restore_wordfence_settings ' . $index, $extra);
    }

    /** @return array<int, array<string, mixed>> what tighten_wordfence_protection changed, newest first */
    private static function tightenLog(): array
    {
        $out = [];
        foreach (Wordfence::history(self::TIGHTEN_LOG) as $entry) {
            $out[] = [
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'changed' => is_array($entry['state'] ?? null) && $entry['state'] !== [] ? $entry['state'] : new \stdClass(),
            ];
        }
        return $out;
    }

    /** @return array{changes: array<string, int|string>, already: string[], diff: array<string, array{from: mixed, to: mixed}>} */
    private static function tightenPlan(array $args): array
    {
        Wordfence::requireActive();
        StrictFlag::onlyArgs($args, ['changes']);
        $current = self::protectionState();
        $plan = ProtectionRules::validateTighten($args['changes'] ?? null, $current);
        $diff = [];
        foreach ($plan['changes'] as $key => $value) {
            $diff[$key] = ['from' => $current[$key], 'to' => $value];
        }
        return $plan + ['diff' => $diff];
    }

    /** Preview of tighten_wordfence_protection (first call of the dangerous tool). */
    public static function previewTighten(array $args): array
    {
        $plan = self::tightenPlan($args);
        if ($plan['changes'] === []) {
            throw new ToolException('Nothing to do: ' . implode(', ', $plan['already']) . ' already ' . (count($plan['already']) === 1 ? 'has' : 'have') . ' that value.');
        }
        return [
            'summary' => 'Make Wordfence stricter: ' . implode(', ', array_keys($plan['changes'])) . '. This cannot be undone through the MCP.',
            'will_change' => $plan['diff'],
            'already_set' => $plan['already'],
            'side_effects' => ProtectionRules::warnings($plan['changes']),
            'undo' => 'Only the owner can loosen these again, in ' . ProtectionRules::ALL_OPTIONS . '. The values from before are kept in get_wordfence_settings > protection > tightened_through_the_mcp.',
        ];
    }

    public static function tighten(array $args): array
    {
        $plan = self::tightenPlan($args);
        if ($plan['changes'] === []) {
            return ['changed' => new \stdClass(), 'already_set' => $plan['already'], 'note' => 'Nothing to do: everything already has that value.'];
        }
        $payload = [];
        foreach ($plan['changes'] as $key => $value) {
            $payload[$key] = ProtectionRules::forPlugin($key, $value);
        }
        $error = Wordfence::save($payload);
        $after = self::protectionState();
        $verified = [];
        $failed = [];
        $done = [];
        foreach ($plan['diff'] as $key => $change) {
            $verified[$key] = ($after[$key] ?? null) === $change['to'];
            if ($verified[$key]) {
                $done[$key] = $change;
            } else {
                $failed[$key] = $error !== null ? $error : 'Wordfence saved without an error, but the value reads back as ' . json_encode($after[$key] ?? null) . '.';
            }
        }
        if ($done !== []) {
            Wordfence::push(self::TIGHTEN_LOG, $done, 'tighten_wordfence_protection');
        }
        return [
            'changed' => $done === [] ? new \stdClass() : $done,
            'already_set' => $plan['already'],
            'verified' => $verified,
            'failed' => $failed === [] ? new \stdClass() : $failed,
            'side_effects' => ProtectionRules::warnings(array_intersect_key($plan['changes'], $done)),
            'undo' => 'Only the owner can loosen these again, in ' . ProtectionRules::ALL_OPTIONS . ' (values from before: "from" above).',
            'next_step' => 'Tell the owner what changed. If the firewall was enabled, ask them to open a few pages, save a page in the Divi builder and send a form, and to allowlist what is blocked wrongly in wp-admin > Wordfence > Firewall.',
        ];
    }
}
