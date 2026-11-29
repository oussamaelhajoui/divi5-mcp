<?php
namespace Divi5Mcp\Wp\Offerte;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Offerte\AuditRules;
use Divi5Mcp\Offerte\MappingRules;
use Divi5Mcp\Offerte\PreviewRules;
use Divi5Mcp\Offerte\SettingsRules;
use Divi5Mcp\Wp\Tracking\Gtm4wp;
use Divi5Mcp\Wp\Tracking\SiteKit;
use Divi5Mcp\Wp\Tracking\Support;

/**
 * get_offerte_settings, set_offerte_settings, restore_offerte_settings, set_offerte_recipient and
 * get_offerte_tracking_preview. Every write posts the complete settings form to the plugin's own sanitize code and
 * reads the result back; the API key is never read into an answer, a snapshot or the posted form.
 */
final class OfferteSettings
{
    const SNAPSHOTS = 'divi5_mcp_offerte_snapshots';
    const CONFIRMATIONS = ['confirm_personal_data', 'confirm_shorter_retention'];

    // ------------------------------------------------------------------------------------------------ tracking help

    /** A made-up request with this site's price indication, for the plugin's payload builder. */
    private static function sample(array $settings, bool $withSizes = true): array
    {
        $sample = PreviewRules::sample($withSizes);
        if ($withSizes) {
            $sample['pricing'] = Wizard::pricing((float) $sample['wand'], (float) $sample['plafond'], true, $settings);
        }
        return $sample;
    }

    /**
     * The parameters of the event that carry personal data with these settings (empty when tracking is off).
     *
     * @param array<string, mixed> $settings plugin settings
     * @return string[]
     */
    public static function personalParameters(array $settings): array
    {
        if ((string) ($settings['tracking'] ?? 'uit') === 'uit' || !Wizard::hasPayload()) {
            return [];
        }
        try {
            $sample = self::sample($settings);
            return PreviewRules::personal(
                Wizard::payload($sample, PreviewRules::SAMPLE_REQUEST_ID, $settings),
                Wizard::payload($sample, PreviewRules::SAMPLE_REQUEST_ID, ['tracking_pii' => 0] + $settings)
            );
        } catch (\Throwable $e) {
            return !empty($settings['tracking_pii']) ? ['personal data (the plugin\'s payload code raised ' . get_class($e) . ')'] : [];
        }
    }

    /** Other plugins that already load the container the wizard is set to load itself. @return string[] */
    private static function loaders(array $settings): array
    {
        if (empty($settings['tracking_load_container'])) {
            return [];
        }
        try {
            return AuditRules::containerLoaders((string) ($settings['tracking_container_id'] ?? ''), SiteKit::auditInput(), Gtm4wp::auditInput());
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return string[] the source names of the plugin */
    private static function sourceNames(): array
    {
        return array_map('strval', array_keys(Wizard::sources()));
    }

    // -------------------------------------------------------------------------------------------------------- read

    public static function read(array $args): array
    {
        $version = Wizard::version();
        if ($version === null) {
            return ['active' => false, 'note' => Wizard::missingNote()];
        }
        $settings = Wizard::settings();
        $state = SettingsRules::state($settings);
        $defaults = SettingsRules::state(Wizard::defaults());
        unset($defaults['ai_key_configured']);
        $personal = self::personalParameters($settings);
        $unknown = SettingsRules::unknownKeys($settings);
        $out = [
            'active' => true,
            'version' => $version,
            'tested_with' => SettingsRules::TESTED,
            'groups' => SettingsRules::grouped($state, $defaults, Wizard::live()),
            'tracking_sources' => Support::map(MappingRules::sources(Wizard::sources())),
            'tracking_mapping_syntax' => MappingRules::SYNTAX . ' At most ' . Wizard::maxMappingLines() . ' lines. A source marked personal_data is only sent while tracking_pii is on.',
            'tracking_now' => [
                'sends_an_event' => (string) ($settings['tracking'] ?? 'uit') !== 'uit',
                'personal_parameters' => $personal,
                'see' => 'get_offerte_tracking_preview shows the exact event and parameters, for the current settings or for proposed changes.',
            ],
            'not_settable' => [
                'ai_key' => SettingsRules::NEVER['ai_key'],
                'update_url' => SettingsRules::NEVER['update_url'],
                'recipient' => 'A new recipient address is set with ' . SettingsRules::RECIPIENT_TOOL . ', which asks the user to confirm: every request, with the customer\'s details, is mailed there. set_offerte_settings accepts only "" or the WordPress admin address.',
            ],
            'confirmations' => [
                'confirm_personal_data' => 'Needed when a change makes the tracking event start carrying personal data (tracking on with tracking_pii on and a payload other than "ga4").',
                'confirm_shorter_retention' => 'Needed when retention_days goes down: older floor plan files are deleted for good at the next clean-up.',
            ],
            'state_hash' => SettingsRules::hash($state),
            'snapshots' => Support::snapshotList(self::SNAPSHOTS),
            'next_step' => 'set_offerte_settings {changes: {setting: value}, dry_run: true} shows what would change. audit_offerte lists what needs attention.',
        ];
        if ($unknown !== []) {
            $out['unknown_settings'] = ['names' => $unknown, 'note' => 'Settings of this plugin version that these tools do not know (written for ' . SettingsRules::TESTED . '). They are not shown or changed; a write carries them over as stored where a form field can.'];
        }
        return $out;
    }

    // ------------------------------------------------------------------------------------------------------- write

    /**
     * Validates "changes" against the rules and, for the mapping, against the plugin's own parser.
     *
     * @param mixed $changes
     * @return array<string, mixed> typed changes
     * @throws ToolException
     */
    private static function validate($changes, array $state): array
    {
        $changes = SettingsRules::changes($changes, $state, Wizard::live());
        if (isset($changes['tracking_mapping'])) {
            if (!Wizard::hasPayload()) {
                throw new ToolException('This version of Offerte Wizard has no own parameter mapping.');
            }
            $check = MappingRules::check($changes['tracking_mapping'], [Wizard::class, 'acceptsMappingLine'], self::sourceNames(), Wizard::maxMappingLines());
            if ($check['errors'] !== []) {
                $lines = [];
                foreach ($check['errors'] as $error) {
                    $lines[] = sprintf('line %d (%s): %s', $error['line'], $error['text'], $error['problem']);
                }
                throw new ToolException('tracking_mapping is not valid, nothing was changed. ' . implode(' ', $lines) . ' Syntax: ' . MappingRules::SYNTAX);
            }
            if ($check['duplicates'] !== []) {
                throw new ToolException('tracking_mapping names a parameter twice (' . implode(', ', $check['duplicates']) . '): only the last line would count. Give each parameter one line.');
            }
            $changes['tracking_mapping'] = Wizard::normalizeMapping($changes['tracking_mapping']);
        }
        return $changes;
    }

    /**
     * The common write path.
     *
     * @param array<string, mixed> $changes typed, validated
     * @param array<string, bool> $confirmed confirmation argument => given
     */
    private static function write(array $changes, bool $dryRun, $expectedHash, array $confirmed, string $source, array $extra = []): array
    {
        $settings = Wizard::settings();
        $before = SettingsRules::state($settings);
        $diff = SettingsRules::diff($before, $changes);
        $after = array_merge($before, $changes);
        $form = SettingsRules::form($after, $settings);
        try {
            $effective = Wizard::sanitize($form);
        } catch (\Throwable $e) {
            throw new ToolException('Offerte Wizard\'s own settings check raised ' . get_class($e) . '; nothing was changed.');
        }
        $ctx = ['personal_before' => self::personalParameters($settings), 'personal_after' => self::personalParameters($effective), 'loaders' => self::loaders($effective)];
        $needed = SettingsRules::confirmations($diff, $ctx);
        $missing = array_diff_key($needed, array_filter($confirmed));
        $hash = SettingsRules::hash($before);
        $report = [
            'dry_run' => $dryRun,
            'will_change' => Support::map($diff),
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => SettingsRules::warnings($diff, $after, $ctx),
            'needs_confirmation' => Support::map($missing),
        ] + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply' . ($missing !== [] ? ', and with ' . implode(': true, ', array_keys($missing)) . ': true once the user agreed to that' : '') . '.'];
        }
        Support::assertHash($expectedHash, $hash, 'get_offerte_settings');
        if ($missing !== []) {
            $why = [];
            foreach ($missing as $argument => $reason) {
                $why[] = $argument . ': true (' . $reason . ')';
            }
            throw new ToolException('Refused, nothing was changed. This change needs ' . implode(' and ', $why) . '. Explain it to the user and pass the argument only after they agreed.');
        }
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }
        Support::pushSnapshot(self::SNAPSHOTS, $before, $source);
        try {
            Wizard::store($form);
        } catch (ToolException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ToolException('Offerte Wizard raised ' . get_class($e) . ' while saving. Read the settings again (get_offerte_settings) to see what is stored; restore_offerte_settings {index: 0} puts the previous values back.');
        }
        $now = Wizard::state();
        $stored = [];
        $failed = [];
        foreach ($diff as $key => $change) {
            $value = $now[$key] ?? null;
            $stored[$key] = ['asked' => $change['to'], 'stored' => $value, 'verified' => $value === $change['to']];
            if ($value !== $change['to']) {
                $failed[$key] = 'The plugin\'s own validation stored another value than asked.';
            }
        }
        $also = [];
        foreach ($now as $key => $value) {
            if (!isset($diff[$key]) && array_key_exists($key, $before) && $before[$key] !== $value) {
                $also[$key] = ['from' => $before[$key], 'to' => $value];
            }
        }
        return $report + [
            'stored' => $stored,
            'verified' => $failed === [],
            'failed' => Support::map($failed),
            'also_changed' => Support::map($also),
            'check_now' => 'audit_offerte lists what needs attention; get_offerte_tracking_preview shows the event the wizard now sends.',
            'snapshot_index' => 0,
            'undo' => 'restore_offerte_settings {"index": 0, "expected_state_hash": ...} puts these settings back.',
            'state_hash' => SettingsRules::hash($now),
        ];
    }

    /** @return array<string, bool> */
    private static function confirmed(array $args): array
    {
        $out = [];
        foreach (self::CONFIRMATIONS as $name) {
            $out[$name] = StrictFlag::arg($args, $name);
        }
        return $out;
    }

    public static function set(array $args): array
    {
        Wizard::requireActive();
        StrictFlag::onlyArgs($args, array_merge(['changes', 'dry_run', 'expected_state_hash'], self::CONFIRMATIONS));
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $state = Wizard::state();
        $changes = self::validate($args['changes'] ?? null, $state);
        if (isset($changes[SettingsRules::RECIPIENT]) && !SettingsRules::recipientIsKnown($changes[SettingsRules::RECIPIENT], (string) $state[SettingsRules::RECIPIENT], (string) get_option('admin_email', ''))) {
            throw new ToolException(sprintf(
                'Refused, nothing was changed: %s would become the address every quote request, with the customer\'s details, is mailed to. Use %s {recipient, expected_state_hash}: it shows the user what will be sent where and asks for confirmation. Only "" or the WordPress admin address need no confirmation.',
                $changes[SettingsRules::RECIPIENT],
                SettingsRules::RECIPIENT_TOOL
            ));
        }
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, self::confirmed($args), 'set_offerte_settings');
    }

    public static function restore(array $args): array
    {
        Wizard::requireActive();
        StrictFlag::onlyArgs($args, array_merge(['index', 'dry_run', 'expected_state_hash'], self::CONFIRMATIONS));
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $snapshot = Support::snapshot(self::SNAPSHOTS, $args['index'] ?? null, 'get_offerte_settings');
        $state = Wizard::state();
        $admin = (string) get_option('admin_email', '');
        $candidate = [];
        $skipped = [];
        foreach (SettingsRules::settableKeys() as $key) {
            if (!array_key_exists($key, $snapshot) || !array_key_exists($key, $state) || $snapshot[$key] === $state[$key]) {
                continue;
            }
            if ($key === SettingsRules::RECIPIENT && !SettingsRules::recipientIsKnown((string) $snapshot[$key], (string) $state[$key], $admin)) {
                $skipped[] = 'recipient (the snapshot holds another address than the current one; set it with ' . SettingsRules::RECIPIENT_TOOL . ', which asks the user to confirm)';
                continue;
            }
            $candidate[$key] = $snapshot[$key];
        }
        $extra = ['restoring_index' => (int) $args['index'], 'not_restored' => array_merge($skipped, ['update_url and the API key are never part of a restore'])];
        if ($candidate === []) {
            return ['dry_run' => $dryRun, 'will_change' => new \stdClass()] + $extra + ['note' => 'Nothing to do: the settings already equal this snapshot.', 'state_hash' => SettingsRules::hash($state)];
        }
        try {
            $changes = self::validate($candidate, $state);
        } catch (ToolException $e) {
            throw new ToolException('This snapshot cannot be put back as it is: ' . $e->getMessage());
        }
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, self::confirmed($args), 'restore_offerte_settings ' . (int) $args['index'], $extra);
    }

    // --------------------------------------------------------------------------------------------------- recipient

    /** @return array{recipient: string, current: string, admin: string, state: array} @throws ToolException */
    private static function recipientPlan(array $args): array
    {
        Wizard::requireActive();
        StrictFlag::onlyArgs($args, ['recipient', 'expected_state_hash']);
        $state = Wizard::state();
        $recipient = SettingsRules::value(SettingsRules::RECIPIENT, $args['recipient'] ?? null);
        if (!array_key_exists(SettingsRules::RECIPIENT, $state)) {
            throw new ToolException('This version of Offerte Wizard has no recipient setting.');
        }
        $current = (string) $state[SettingsRules::RECIPIENT];
        $admin = (string) get_option('admin_email', '');
        if (SettingsRules::recipientIsKnown($recipient, $current, $admin)) {
            throw new ToolException($recipient === $current && $recipient !== ''
                ? 'That address is already the recipient; nothing to do.'
                : 'This is not a new recipient ("" and the WordPress admin address need no confirmation): use set_offerte_settings {changes: {recipient: ...}}.');
        }
        Support::assertHash($args['expected_state_hash'] ?? null, SettingsRules::hash($state), 'get_offerte_settings');
        return ['recipient' => $recipient, 'current' => $current, 'admin' => $admin, 'state' => $state];
    }

    public static function previewRecipient(array $args): array
    {
        $plan = self::recipientPlan($args);
        return [
            'summary' => sprintf(
                'From now on every quote request of the Offerte Wizard is e-mailed to %s instead of %s. Each mail holds the customer\'s name, e-mail address, phone number, job address, remarks and price indication, and an uploaded floor plan as attachment. Quotes sent to customers get this address as reply-to.',
                $plan['recipient'],
                $plan['current'] !== '' ? $plan['current'] : 'the WordPress admin address'
            ),
            'new_recipient' => $plan['recipient'],
            'current_recipient' => $plan['current'] !== '' ? $plan['current'] : '(empty: the WordPress admin address)',
            'undo' => 'Afterwards restore_offerte_settings {index: 0} puts the previous recipient back only when that was empty or the WordPress admin address; any other address is set again with this tool.',
        ];
    }

    public static function setRecipient(array $args): array
    {
        $plan = self::recipientPlan($args);
        return self::write([SettingsRules::RECIPIENT => $plan['recipient']], false, $args['expected_state_hash'] ?? null, [], SettingsRules::RECIPIENT_TOOL) + ['new_recipient' => $plan['recipient']];
    }

    // ----------------------------------------------------------------------------------------------------- preview

    public static function preview(array $args): array
    {
        $version = Wizard::version();
        if ($version === null) {
            return ['active' => false, 'note' => Wizard::missingNote()];
        }
        StrictFlag::onlyArgs($args, ['changes']);
        if (!Wizard::hasPayload()) {
            return ['active' => true, 'version' => $version, 'note' => 'This version of Offerte Wizard has no TrackingPayload class (it came with 1.10.0), so the event cannot be previewed. Update the plugin.'];
        }
        $settings = Wizard::settings();
        $state = SettingsRules::state($settings);
        $proposed = isset($args['changes']) && $args['changes'] !== [] && $args['changes'] !== null;
        $changes = $proposed ? self::validate($args['changes'], $state) : [];
        $diff = SettingsRules::diff($state, $changes);
        $after = array_merge($state, $changes);
        try {
            $effective = $proposed ? Wizard::sanitize(SettingsRules::form($after, $settings)) : $settings;
            // With tracking off the event is built as if it were "datalayer", so a mapping can be checked first.
            $asIf = (string) ($effective['tracking'] ?? 'uit') === 'uit' ? ['tracking' => 'datalayer'] + $effective : $effective;
            $parameters = Wizard::payload(self::sample($effective), PreviewRules::SAMPLE_REQUEST_ID, $effective);
            $withoutPrice = Wizard::payload(self::sample($effective, false), PreviewRules::SAMPLE_REQUEST_ID, $effective);
            $personal = self::personalParameters($asIf);
        } catch (\Throwable $e) {
            throw new ToolException('Offerte Wizard\'s own tracking code raised ' . get_class($e) . '; no preview.');
        }
        $on = (string) ($effective['tracking'] ?? 'uit') !== 'uit';
        $sources = Wizard::sources();
        $configuration = [];
        foreach (array_keys(SettingsRules::FIELDS) as $key) {
            if (strpos($key, 'tracking') === 0 && array_key_exists($key, $effective)) {
                $configuration[$key] = SettingsRules::state($effective)[$key];
            }
        }
        $ctx = ['personal_before' => self::personalParameters($settings), 'personal_after' => self::personalParameters($effective), 'loaders' => self::loaders($effective)];
        return [
            'active' => true,
            'version' => $version,
            'previewing' => $proposed ? 'the current settings with the proposed changes (nothing was saved)' : 'the current settings',
            'configuration' => $configuration,
            'sends_an_event' => $on,
            'calls' => PreviewRules::calls($asIf, $parameters),
            'parameters' => Support::map($parameters),
            'parameters_without_price' => Support::map($withoutPrice),
            'personal_parameters' => $personal,
            'personal_data' => $personal === []
                ? 'The event carries no personal data.'
                : 'PERSONAL DATA: ' . implode(', ', $personal) . ' hold the customer\'s own details' . ($on ? ' and are sent with every request.' : ' and would be sent once tracking is on.'),
            'loads_container_itself' => $on && !empty($effective['tracking_load_container']) ? (string) $effective['tracking_container_id'] : null,
            'warnings' => SettingsRules::warnings($diff, SettingsRules::state($effective), $ctx),
            'needs_confirmation' => Support::map(SettingsRules::confirmations($diff, $ctx)),
            'sources' => Support::map(MappingRules::sources($sources)),
            'sample' => PreviewRules::SAMPLE_NOTE,
            'notes' => PreviewRules::notes($effective),
        ];
    }
}
