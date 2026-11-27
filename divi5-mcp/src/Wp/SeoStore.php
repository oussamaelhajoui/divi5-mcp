<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\SeoPluginChoice;
use Divi5Mcp\Seo\SeoRecord;
use Divi5Mcp\Seo\SeoReport;
use Divi5Mcp\Wp\Seo\AioseoBackend;
use Divi5Mcp\Wp\Seo\SeoBackend;
use Divi5Mcp\Wp\Seo\SeoPlugins;

/**
 * Reads and writes the per-post SEO data of the active SEO plugin (All in One SEO, Yoast SEO or Rank Math) through
 * its backend (Wp\Seo\SeoBackend), which uses that plugin's own API and storage.
 *
 * Every write is verified: the record is snapshotted before, read back after, and fields that changed without
 * being asked to are restored. Everything that touches the plugin runs inside try/catch, and raw exception
 * messages never reach the client.
 */
final class SeoStore
{
    const MODEL = AioseoBackend::MODEL;
    const TITLE_MAX = 200;
    const DESCRIPTION_MAX = 500;
    const KEYPHRASE_MAX = 100;
    const ADDITIONAL_MAX = 10;
    const MISSING = SeoPluginChoice::MISSING;
    const SCORE_NOTE = AioseoBackend::SCORE_NOTE;

    /** Tool argument names; at least one is required for set_seo. */
    const FIELDS = ['title', 'description', 'focus_keyphrase', 'additional_keyphrases', 'canonical_url', 'og_title', 'og_description', 'og_image_url', 'twitter_title', 'twitter_description', 'noindex', 'nofollow'];

    /** A supported SEO plugin is active. */
    public static function isAvailable(): bool
    {
        return SeoPlugins::detect()['id'] !== null;
    }

    /** Version of All in One SEO (the "aioseo" part of the audit answer); null when it is not active. */
    public static function version(): ?string
    {
        return AioseoBackend::available() ? AioseoBackend::version() : null;
    }

    /** @throws ToolException when no supported SEO plugin is active */
    public static function assertAvailable(): void
    {
        SeoPlugins::requireBackend();
    }

    /**
     * @throws ToolException
     */
    public static function post(int $postId): \WP_Post
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post) {
            throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $postId));
        }
        if (!PageStore::isAllowedType((string) $post->post_type)) {
            throw new ToolException(sprintf('Post %d: ', $post->ID) . PageStore::typeRefusal((string) $post->post_type, 'read or changed (SEO)', false));
        }
        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf('You may not edit post %d, so its SEO fields cannot be read or changed through this tool.', $post->ID));
        }
        return $post;
    }

    /** @return array<string, mixed> stored SEO fields of a post */
    public static function get(int $postId): array
    {
        $post = self::post($postId);
        $backend = SeoPlugins::requireBackend();
        try {
            $loaded = $backend->load($post);
        } catch (\Throwable $e) {
            self::log('get', $e);
            throw new ToolException(sprintf('The SEO data of post %d could not be read.', $post->ID));
        }
        return self::withPlugin($loaded['fields'], $backend);
    }

    /**
     * Adds what the caller needs to know about the plugin behind the fields.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function withPlugin(array $fields, SeoBackend $backend): array
    {
        $fields['seo_plugin'] = SeoPlugins::field();
        $unsupported = $backend->unsupported();
        if ($unsupported !== []) {
            $fields['not_supported_fields'] = self::unsupportedList($unsupported, array_keys($unsupported));
        }
        return $fields;
    }

    /**
     * @param array<string, string> $unsupported
     * @param string[] $fields
     * @return array<int, array{field: string, reason: string}>
     */
    private static function unsupportedList(array $unsupported, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (isset($unsupported[$field])) {
                $out[] = ['field' => $field, 'reason' => $unsupported[$field]];
            }
        }
        return $out;
    }

    /**
     * SEO data for the audit. Never throws: without an SEO plugin (or when it cannot be read) the result says
     * available = false.
     *
     * @return array<string, mixed>
     */
    public static function forAudit(\WP_Post $post): array
    {
        $backend = SeoPlugins::backend();
        if ($backend === null) {
            // No plugin at all, or one that is active but not set up (its name then goes into the audit texts).
            $detected = SeoPlugins::name();
            return $detected === '' ? ['available' => false] : ['available' => false, 'plugin' => $detected, 'error' => SeoPlugins::missing()];
        }
        $name = SeoPluginChoice::name($backend->id());
        try {
            $data = $backend->load($post)['fields'];
        } catch (\Throwable $e) {
            self::log('audit', $e);
            return ['available' => false, 'plugin' => $name, 'error' => 'The ' . $name . ' data of this post could not be read, so the title and description checks were skipped.'];
        }
        $unsupported = $backend->unsupported();
        return [
            'available' => true,
            'plugin' => $name,
            'title_screen' => $backend->screens()['title_screen'],
            'title' => (string) $data['title'],
            'description' => (string) $data['description'],
            'effective_title' => $data['effective_title'],
            'effective_description' => $data['effective_description'],
            'keyphrase' => (string) $data['focus_keyphrase'],
            'additional_keyphrases' => $data['additional_keyphrases'],
            'additional_unsupported' => isset($unsupported['additional_keyphrases']) ? $unsupported['additional_keyphrases'] : null,
            'aioseo_truseo_score' => isset($data['aioseo_truseo_score']) ? $data['aioseo_truseo_score'] : null,
            'plugin_seo_score' => isset($data['plugin_seo_score']) ? $data['plugin_seo_score'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $args tool arguments
     * @return array<string, mixed> SeoReport::result() / readBackFailed(): always the same keys
     * @throws ToolException only for missing post/capability, invalid arguments, no SEO plugin active,
     *         or existing data unreadable (nothing written); never for "fields were not stored"
     */
    public static function set(int $postId, array $args): array
    {
        $post = self::post($postId);
        $backend = SeoPlugins::requireBackend();
        $name = SeoPluginChoice::name($backend->id());

        $given = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $args) && $args[$field] !== null) {
                $given[] = $field;
            }
        }
        if (count($given) === 0) {
            throw new ToolException('Nothing to change: pass at least one of ' . implode(', ', self::FIELDS) . '.');
        }
        // Fields the active plugin has no equivalent of are reported, never written and never silently dropped.
        $unsupported = $backend->unsupported();
        $notSupported = self::unsupportedList($unsupported, $given);
        $given = array_values(array_diff($given, array_keys($unsupported)));
        if (count($given) === 0) {
            throw new ToolException('Nothing was changed: ' . implode(' ', array_map(static function (array $f): string {
                return '"' . $f['field'] . '": ' . $f['reason'];
            }, $notSupported)));
        }

        // Validate and sanitise everything before touching the plugin.
        $expected = []; // SeoRecord key => value that must be stored afterwards
        foreach (['title' => self::TITLE_MAX, 'description' => self::DESCRIPTION_MAX, 'og_title' => self::TITLE_MAX, 'og_description' => self::DESCRIPTION_MAX, 'twitter_title' => self::TITLE_MAX, 'twitter_description' => self::DESCRIPTION_MAX] as $field => $max) {
            if (in_array($field, $given, true)) {
                $expected[$field] = self::textArg($args, $field, $max);
            }
        }
        foreach (['canonical_url', 'og_image_url'] as $field) {
            if (in_array($field, $given, true)) {
                $expected[$field] = self::urlArg($args, $field);
            }
        }
        foreach (['noindex', 'nofollow'] as $flag) {
            if (in_array($flag, $given, true)) {
                $value = filter_var($args[$flag], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($value === null) {
                    throw new ToolException(sprintf('"%s" must be true or false.', $flag));
                }
                $expected[$flag] = $value;
            }
        }
        $sideEffects = []; // SeoRecord key => value written along with the caller's fields, not a caller field
        if (isset($expected['noindex']) || isset($expected['nofollow'])) {
            $sideEffects['robots_use_site_default'] = false; // robots settings only apply when the site default is switched off
        }
        $robotsSideEffect = count($sideEffects) > 0;
        if (in_array('focus_keyphrase', $given, true)) {
            $expected['focus_keyphrase'] = self::textArg($args, 'focus_keyphrase', self::KEYPHRASE_MAX);
        }
        if (in_array('additional_keyphrases', $given, true)) {
            $expected['additional_keyphrases'] = self::additionalArg($args, min(self::ADDITIONAL_MAX, $backend->additionalMax()), $name);
        }

        // Snapshot. If the existing data cannot be read safely, nothing is written.
        try {
            $before = $backend->load($post);
        } catch (\Throwable $e) {
            self::log('set/snapshot', $e);
            throw new ToolException(sprintf('The existing SEO data of post %d could not be read safely, so nothing was changed.', $post->ID));
        }
        if (empty($before['writable'])) {
            throw new ToolException(sprintf('The existing SEO data of post %d could not be read safely, so nothing was changed.', $post->ID));
        }

        // From here on every outcome is returned as the same structured result; nothing below throws.
        $warnings = [];
        $detected = SeoPlugins::detect();
        if ($detected['warning'] !== null) {
            $warnings[] = $detected['warning'];
        }
        foreach ($notSupported as $f) {
            $warnings[] = sprintf('"%s" was not written: %s', $f['field'], $f['reason']);
        }
        $created = !$before['existed'];
        $failureSignal = self::save($backend, $post, $expected + $sideEffects, $before);
        if ($failureSignal) {
            $warnings[] = $name . ' returned an unexpected result from the save; the read-back is what counts.';
        }

        try {
            $first = $backend->load($post);
        } catch (\Throwable $e) {
            self::log('set/readback', $e);
            return self::finish(SeoReport::readBackFailed((int) $post->ID, $created, $warnings, []), $notSupported, $name);
        }

        $final = $first;
        $diff = SeoRecord::compare($before['fields'], $first['fields'], $expected + $sideEffects);
        if (count($diff['unexpected']) > 0) {
            // Fields that were not passed changed anyway: put them back, never touching what the caller passed.
            try {
                $backend->restore($post, SeoRecord::expectedRecord($before['fields'], $expected + $sideEffects), $diff['unexpected'], $before);
            } catch (\Throwable $e) {
                self::log('set/restore', $e);
            }
            try {
                $final = $backend->load($post);
            } catch (\Throwable $e) {
                self::log('set/readback2', $e);
                $warnings[] = 'The record could not be read back after putting the unexpectedly changed fields back, so they are reported as not put back.';
            }
        }

        $outcome = SeoRecord::outcome($before['fields'], $first['fields'], $final['fields'], $expected, $sideEffects);
        $otherColumns = SeoReport::otherColumns($before['raw'], $final['raw'], $before['existed']);
        try {
            $notes = $backend->notes($given, $args, $before, $final);
        } catch (\Throwable $e) {
            $notes = [];
        }

        return self::finish(SeoReport::result((int) $post->ID, $outcome, $otherColumns, $created, $robotsSideEffect, $warnings, $notes, self::withPlugin($final['fields'], $backend), $name), $notSupported, $name);
    }

    /**
     * Adds the plugin fields to the set_seo answer and names the active plugin in the hints.
     *
     * @param array<string, mixed> $result
     * @param array<int, array{field: string, reason: string}> $notSupported
     * @return array<string, mixed>
     */
    private static function finish(array $result, array $notSupported, string $name): array
    {
        if ($name !== 'All in One SEO') {
            foreach ($result['not_stored_fields'] as $i => $f) {
                $result['not_stored_fields'][$i]['hint'] = str_replace('All in One SEO', $name, (string) $f['hint']);
            }
        }
        $result['not_supported_fields'] = $notSupported;
        $result['seo_plugin'] = SeoPlugins::field();
        return $result;
    }

    /**
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $before
     */
    private static function save(SeoBackend $backend, \WP_Post $post, array $changes, array $before): bool
    {
        try {
            return $backend->save($post, $changes, $before);
        } catch (\Throwable $e) {
            self::log('save', $e);
            return true;
        }
    }

    /** Details stay in the server log, never in a tool answer. */
    private static function log(string $where, \Throwable $e): void
    {
        error_log('divi5-mcp SeoStore ' . $where . ': ' . get_class($e));
    }

    // ------------------------------------------------------------- input checks

    /** @param array<string, mixed> $args */
    private static function textArg(array $args, string $name, int $max): string
    {
        if (!is_string($args[$name])) {
            throw new ToolException(sprintf('"%s" must be text.', $name));
        }
        $clean = sanitize_text_field($args[$name]);
        $length = mb_strlen($clean, 'UTF-8');
        if ($length > $max) {
            throw new ToolException(sprintf('"%s" is too long (%d characters); the maximum is %d. Search engines show about %d characters of it.', $name, $length, $max, $max === self::DESCRIPTION_MAX ? 160 : 60));
        }
        return $clean;
    }

    /** @param array<string, mixed> $args */
    private static function urlArg(array $args, string $name): string
    {
        if (!is_string($args[$name])) {
            throw new ToolException(sprintf('"%s" must be a URL (text).', $name));
        }
        $raw = trim($args[$name]);
        if ($raw === '') {
            return '';
        }
        $url = preg_match('#^https?://#i', $raw) === 1 ? esc_url_raw($raw, ['http', 'https']) : '';
        if ($url === '') {
            throw new ToolException(sprintf('"%s" must be a full http or https URL such as https://example.com/page, or an empty string to clear it.', $name));
        }
        return $url;
    }

    /**
     * @param array<string, mixed> $args
     * @return string[]
     */
    private static function additionalArg(array $args, int $max, string $plugin): array
    {
        $list = $args['additional_keyphrases'];
        if (!is_array($list) || (count($list) > 0 && array_keys($list) !== range(0, count($list) - 1))) {
            throw new ToolException('"additional_keyphrases" must be a list of text values, for example ["tegels leggen", "badkamer tegelen"].');
        }
        if (count($list) > $max) {
            throw new ToolException(sprintf('"additional_keyphrases" has %d entries; the maximum is %d%s.', count($list), $max, $max < self::ADDITIONAL_MAX ? ' with ' . $plugin : ''));
        }
        $out = [];
        foreach ($list as $phrase) {
            if (!is_string($phrase)) {
                throw new ToolException('"additional_keyphrases" must contain only text values.');
            }
            $clean = sanitize_text_field($phrase);
            if ($clean === '') {
                continue;
            }
            if (mb_strlen($clean, 'UTF-8') > self::KEYPHRASE_MAX) {
                throw new ToolException(sprintf('An additional keyphrase is longer than %d characters.', self::KEYPHRASE_MAX));
            }
            $out[] = $clean;
        }
        return array_values(array_unique($out));
    }
}
