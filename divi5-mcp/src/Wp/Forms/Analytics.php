<?php
namespace Divi5Mcp\Wp\Forms;

use Divi5Mcp\Forms\AnalyticsRules;
use Divi5Mcp\Forms\FormShape;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;

/**
 * get_form_analytics, set_form_analytics_feed and restore_form_analytics_feeds for the Gravity Forms Google Analytics
 * Add-On. Feeds go through GFAPI (get_feeds, add_feed, update_feed, update_feed_property). The connection itself
 * (Google account, measurement ID, API secret) is the owner's: it is only described, never changed, and no token or
 * secret is returned.
 */
final class Analytics
{
    const SNAPSHOTS = 'divi5_mcp_gf_feed_snapshots';
    const SNAPSHOT_LIMIT = 30;

    private static function missingNote(): string
    {
        return 'The Gravity Forms Google Analytics Add-On (' . AnalyticsRules::SLUG . ') is not active on this site, so there are no analytics feeds. It comes with a Gravity Forms licence: the site owner installs it in wp-admin > Forms > Add-Ons and connects it to Google there.';
    }

    /** The add-on's stored plugin settings (its own accessor when there is one, else its option). */
    private static function settings(): array
    {
        try {
            if (class_exists('GF_Google_Analytics') && method_exists('GF_Google_Analytics', 'get_instance')) {
                $addon = \GF_Google_Analytics::get_instance();
                if (is_object($addon) && method_exists($addon, 'get_plugin_settings')) {
                    $settings = $addon->get_plugin_settings();
                    if (is_array($settings)) {
                        return $settings;
                    }
                }
            }
        } catch (\Throwable $e) {
            // fall through to the option
        }
        $stored = get_option('gravityformsaddon_' . AnalyticsRules::SLUG . '_settings', []);
        return is_array($stored) ? $stored : [];
    }

    /** @return array<int, string> field id => label */
    private static function labels(array $form): array
    {
        $out = [];
        foreach ($form['fields'] as $field) {
            $out[(int) $field['id']] = (string) ($field['label'] ?? '');
        }
        return $out;
    }

    /** @return int[] ids of the fields that store a value */
    private static function valueIds(array $form): array
    {
        $out = [];
        foreach ($form['fields'] as $field) {
            if (!in_array((string) ($field['type'] ?? ''), FormShape::DISPLAY_ONLY, true)) {
                $out[] = (int) $field['id'];
            }
        }
        return $out;
    }

    public static function read(array $args): array
    {
        if (!GravityForms::active()) {
            return ['active' => false, 'note' => GravityForms::missingNote()];
        }
        StrictFlag::onlyArgs($args, ['form_id']);
        $version = GravityForms::analyticsVersion();
        if ($version === null) {
            return ['active' => true, 'addon_active' => false, 'note' => self::missingNote()];
        }
        $connection = AnalyticsRules::connection(self::settings());
        $forms = isset($args['form_id']) ? [GravityForms::form($args['form_id'])] : GravityForms::forms();
        $out = [];
        foreach ($forms as $form) {
            $id = (int) $form['id'];
            $feeds = GravityForms::feeds($id, AnalyticsRules::SLUG);
            $labels = self::labels($form);
            $out[] = [
                'form_id' => $id,
                'title' => (string) ($form['title'] ?? ''),
                'feeds' => array_map(function ($feed) use ($labels) {
                    return AnalyticsRules::describeFeed($feed, $labels);
                }, $feeds),
                'state_hash' => AnalyticsRules::feedsHash($feeds),
                'snapshots' => GravityForms::snapshotList(self::SNAPSHOTS, $id),
            ];
        }
        return [
            'active' => true,
            'addon_active' => true,
            'addon_version' => $version === '' ? null : $version,
            'connection' => $connection,
            'event' => 'Every feed sends the event "' . AnalyticsRules::DEFAULT_EVENT . '" (Google Analytics and Measurement Protocol modes); the add-on has no event name per feed. In Tag Manager mode the trigger is set in the feed in wp-admin.',
            'owner_only' => 'Connecting the Google account and choosing or changing the measurement ID, API secret or Tag Manager container are done by the site owner in wp-admin > Forms > Settings > Google Analytics. No token or secret is ever returned; settings_keys lists only the names of the stored settings.',
            'forms' => $out,
            'notes' => $connection['connected'] ? [] : ['The add-on does not look connected: feeds can be prepared, but nothing reaches Google until the owner connects it.'],
        ];
    }

    public static function setFeed(array $args): array
    {
        GravityForms::requireActive();
        if (GravityForms::analyticsVersion() === null) {
            throw new ToolException(self::missingNote());
        }
        StrictFlag::onlyArgs($args, ['form_id', 'feed', 'expected_state_hash', 'dry_run']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $form = GravityForms::form($args['form_id'] ?? null);
        $id = (int) $form['id'];
        $input = $args['feed'] ?? null;
        $feeds = GravityForms::feeds($id, AnalyticsRules::SLUG);
        $existing = null;
        if (is_array($input) && array_key_exists('feed_id', $input)) {
            foreach ($feeds as $feed) {
                if ((int) $feed['id'] === $input['feed_id']) {
                    $existing = $feed;
                }
            }
            if ($existing === null) {
                throw new ToolException(sprintf('Feed %s is not a Google Analytics feed of form %d (get_form_analytics lists them). Leave "feed_id" out to add a feed.', json_encode($input['feed_id']), $id));
            }
        }
        $meta = AnalyticsRules::feedMeta($existing === null ? null : (is_array($existing['meta'] ?? null) ? $existing['meta'] : []), $input, self::valueIds($form));
        $active = $existing === null ? true : !empty($existing['is_active']);
        if (is_array($input) && array_key_exists('active', $input)) {
            if (!is_bool($input['active'])) {
                throw new ToolException('feed.active must be true or false.');
            }
            $active = $input['active'];
        }
        $preview = AnalyticsRules::describeFeed(['id' => $existing['id'] ?? 0, 'is_active' => $active, 'meta' => $meta], self::labels($form));
        $report = ['dry_run' => $dryRun, 'form_id' => $id, 'action' => $existing === null ? 'add' : 'change', 'feed' => $preview];
        $connection = AnalyticsRules::connection(self::settings());
        if (!$connection['connected']) {
            $report['warning'] = 'The add-on does not look connected to Google, so this feed sends nothing until the owner connects it in wp-admin.';
        } elseif ($connection['mode'] === 'gtm') {
            $report['warning'] = 'Tag Manager mode: a feed also needs its Tag Manager trigger, which is set in the feed in wp-admin > Forms > [form] > Settings > Google Analytics.';
        }
        $hash = AnalyticsRules::feedsHash($feeds);
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_state_hash (from get_form_analytics, this form) to apply.'];
        }
        GravityForms::assertHash($args['expected_state_hash'] ?? null, $hash, 'expected_state_hash', 'get_form_analytics');
        GravityForms::pushSnapshot(self::SNAPSHOTS, $id, ['feeds' => $feeds], 'set_form_analytics_feed', self::SNAPSHOT_LIMIT);
        if ($existing === null) {
            GravityForms::need('add_feed');
            $feedId = \GFAPI::add_feed($id, $meta, AnalyticsRules::SLUG);
            if (is_wp_error($feedId)) {
                throw new ToolException('Gravity Forms refused the feed: ' . $feedId->get_error_message());
            }
            $feedId = (int) $feedId;
        } else {
            GravityForms::need('update_feed');
            $feedId = (int) $existing['id'];
            $result = \GFAPI::update_feed($feedId, $meta, $id);
            // update_feed answers WP_Error "not_found" when the stored meta is already the same
            if (is_wp_error($result) && $meta != ($existing['meta'] ?? null)) {
                throw new ToolException('Gravity Forms refused the change: ' . $result->get_error_message());
            }
        }
        self::setActive($feedId, $active, $existing === null ? true : !empty($existing['is_active']));
        $after = GravityForms::feeds($id, AnalyticsRules::SLUG);
        $stored = null;
        foreach ($after as $feed) {
            if ((int) $feed['id'] === $feedId) {
                $stored = $feed;
            }
        }
        return $report + [
            'feed_id' => $feedId,
            'verified' => $stored !== null && ($stored['meta'] ?? null) == $meta && !empty($stored['is_active']) === $active,
            'snapshot_index' => 0,
            'undo' => 'restore_form_analytics_feeds {"form_id": ' . $id . ', "index": 0, "expected_state_hash": ...}',
            'state_hash' => AnalyticsRules::feedsHash($after),
            'check_now' => 'Submit the form once on the site and look in Google Analytics > Reports > Realtime for the event "' . AnalyticsRules::DEFAULT_EVENT . '".',
        ];
    }

    private static function setActive(int $feedId, bool $active, bool $current): void
    {
        if ($active === $current) {
            return;
        }
        GravityForms::need('update_feed_property');
        $result = \GFAPI::update_feed_property($feedId, 'is_active', $active ? 1 : 0);
        if (is_wp_error($result)) {
            throw new ToolException('Gravity Forms could not switch the feed ' . ($active ? 'on' : 'off') . ': ' . $result->get_error_message());
        }
    }

    public static function restore(array $args): array
    {
        GravityForms::requireActive();
        if (GravityForms::analyticsVersion() === null) {
            throw new ToolException(self::missingNote());
        }
        StrictFlag::onlyArgs($args, ['form_id', 'index', 'expected_state_hash', 'dry_run']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $form = GravityForms::form($args['form_id'] ?? null);
        $id = (int) $form['id'];
        $snapshot = GravityForms::snapshot(self::SNAPSHOTS, $id, $args['index'] ?? null, 'get_form_analytics');
        $current = [];
        foreach (GravityForms::feeds($id, AnalyticsRules::SLUG) as $feed) {
            $current[(int) $feed['id']] = $feed;
        }
        $then = [];
        foreach (is_array($snapshot['feeds'] ?? null) ? $snapshot['feeds'] : [] as $feed) {
            $then[(int) $feed['id']] = $feed;
        }
        $plan = ['put_back' => [], 'switched_off' => [], 'gone' => []];
        foreach ($then as $feedId => $feed) {
            if (!isset($current[$feedId])) {
                $plan['gone'][] = $feedId;
            } elseif (($current[$feedId]['meta'] ?? null) != ($feed['meta'] ?? null) || !empty($current[$feedId]['is_active']) !== !empty($feed['is_active'])) {
                $plan['put_back'][] = $feedId;
            }
        }
        foreach ($current as $feedId => $feed) {
            if (!isset($then[$feedId]) && !empty($feed['is_active'])) {
                $plan['switched_off'][] = $feedId;
            }
        }
        $report = ['dry_run' => $dryRun, 'form_id' => $id, 'restoring_index' => (int) $args['index']] + $plan + [
            'notes' => array_values(array_filter([
                $plan['switched_off'] === [] ? null : 'Feeds made after the snapshot are switched off, not deleted.',
                $plan['gone'] === [] ? null : 'Feeds listed under gone were deleted in wp-admin since; they are not recreated.',
            ])),
        ];
        $hash = AnalyticsRules::feedsHash(array_values($current));
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Call again without dry_run and with expected_state_hash to restore.'];
        }
        GravityForms::assertHash($args['expected_state_hash'] ?? null, $hash, 'expected_state_hash', 'get_form_analytics');
        if ($plan['put_back'] === [] && $plan['switched_off'] === []) {
            return $report + ['note' => 'Nothing to do: the feeds already are like that.', 'state_hash' => $hash];
        }
        GravityForms::pushSnapshot(self::SNAPSHOTS, $id, ['feeds' => array_values($current)], 'restore_form_analytics_feeds ' . (int) $args['index'], self::SNAPSHOT_LIMIT);
        foreach ($plan['put_back'] as $feedId) {
            if (($current[$feedId]['meta'] ?? null) != ($then[$feedId]['meta'] ?? null)) {
                GravityForms::need('update_feed');
                $result = \GFAPI::update_feed($feedId, (array) $then[$feedId]['meta'], $id);
                if (is_wp_error($result)) {
                    throw new ToolException('Gravity Forms refused the change: ' . $result->get_error_message());
                }
            }
            self::setActive($feedId, !empty($then[$feedId]['is_active']), !empty($current[$feedId]['is_active']));
        }
        foreach ($plan['switched_off'] as $feedId) {
            self::setActive($feedId, false, true);
        }
        return $report + ['restored' => true, 'state_hash' => AnalyticsRules::feedsHash(GravityForms::feeds($id, AnalyticsRules::SLUG))];
    }
}
