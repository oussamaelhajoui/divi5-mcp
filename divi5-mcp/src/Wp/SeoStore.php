<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\AuditResult;
use Divi5Mcp\Seo\SeoRecord;
use Divi5Mcp\Seo\SeoReport;

/**
 * Reads and writes the per-post SEO data of All in One SEO (AIOSEO).
 *
 * AIOSEO keeps this data in its own table; the supported entry points are
 * AIOSEO\Plugin\Common\Models\Post::getPost() and ::savePost() (checked against
 * trunk: patch semantics, fields absent from $data are left alone; sanitizes,
 * does not check capabilities, so this class does). Because that is true only
 * for recent versions, every write is verified: the record is snapshotted
 * before, read back after, and fields that changed without being asked to are
 * restored. Everything that touches the plugin runs inside try/catch, and raw
 * exception messages never reach the client. UNCONFIRMED items are marked.
 */
final class SeoStore
{
    const MODEL = 'AIOSEO\\Plugin\\Common\\Models\\Post';
    const TITLE_MAX = 200;
    const DESCRIPTION_MAX = 500;
    const KEYPHRASE_MAX = 100;
    const ADDITIONAL_MAX = 10;
    const MISSING = 'All in One SEO is not active on this site, so SEO fields cannot be read or written.';
    const SCORE_NOTE = 'aioseo_truseo_score is the All in One SEO score, not mcp_seo_score. ' . AuditResult::AIOSEO_SCORE_SENTENCE . ' Use audit_seo for a current check.';

    /** Tool argument names; at least one is required for set_seo. */
    const FIELDS = ['title', 'description', 'focus_keyphrase', 'additional_keyphrases', 'canonical_url', 'og_title', 'og_description', 'og_image_url', 'twitter_title', 'twitter_description', 'noindex', 'nofollow'];

    /** Model columns that are volatile or checked through SeoRecord::KEYS and left out of the raw fingerprint. */
    const FINGERPRINT_SKIP = ['id', 'post_id', 'updated', 'created', 'seo_score', 'title', 'description', 'canonical_url', 'keyphrases', 'focus_keyword', 'robots_default', 'robots_noindex', 'robots_nofollow', 'additional_keywords'];
    const FINGERPRINT_SKIP_PREFIXES = ['og_', 'twitter_'];

    public static function isAvailable(): bool
    {
        try {
            return function_exists('aioseo') && class_exists(self::MODEL) && method_exists(self::MODEL, 'getPost') && method_exists(self::MODEL, 'savePost');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function version(): ?string
    {
        return defined('AIOSEO_VERSION') && is_string(constant('AIOSEO_VERSION')) ? (string) constant('AIOSEO_VERSION') : null;
    }

    /** @throws ToolException when AIOSEO is missing */
    public static function assertAvailable(): void
    {
        if (!self::isAvailable()) {
            throw new ToolException(self::MISSING);
        }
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
        self::assertAvailable();
        try {
            $loaded = self::load($post);
        } catch (\Throwable $e) {
            self::log('get', $e);
            throw new ToolException(sprintf('The SEO data of post %d could not be read.', $post->ID));
        }
        return $loaded['fields'];
    }

    /**
     * SEO data for the audit. Never throws: without AIOSEO (or when it cannot
     * be read) the result says available = false.
     *
     * @return array<string, mixed>
     */
    public static function forAudit(\WP_Post $post): array
    {
        if (!self::isAvailable()) {
            return ['available' => false];
        }
        try {
            $data = self::load($post)['fields'];
        } catch (\Throwable $e) {
            self::log('audit', $e);
            return ['available' => false, 'error' => 'The All in One SEO data of this post could not be read, so the title and description checks were skipped.'];
        }
        return [
            'available' => true,
            'title' => (string) $data['title'],
            'description' => (string) $data['description'],
            'effective_title' => $data['effective_title'],
            'effective_description' => $data['effective_description'],
            'keyphrase' => (string) $data['focus_keyphrase'],
            'additional_keyphrases' => $data['additional_keyphrases'],
            'aioseo_truseo_score' => $data['aioseo_truseo_score'],
        ];
    }

    /**
     * @param array<string, mixed> $args tool arguments
     * @return array<string, mixed> SeoReport::result() / readBackFailed(): always the same keys
     * @throws ToolException only for missing post/capability, invalid arguments, AIOSEO not active,
     *         or existing data unreadable (nothing written); never for "fields were not stored"
     */
    public static function set(int $postId, array $args): array
    {
        $post = self::post($postId);
        self::assertAvailable();

        $given = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $args) && $args[$field] !== null) {
                $given[] = $field;
            }
        }
        if (count($given) === 0) {
            throw new ToolException('Nothing to change: pass at least one of ' . implode(', ', self::FIELDS) . '.');
        }

        // Validate and sanitise everything before touching the plugin.
        $data = [];
        $expected = []; // SeoRecord key => value that must be stored afterwards
        foreach (['title' => self::TITLE_MAX, 'description' => self::DESCRIPTION_MAX, 'og_title' => self::TITLE_MAX, 'og_description' => self::DESCRIPTION_MAX, 'twitter_title' => self::TITLE_MAX, 'twitter_description' => self::DESCRIPTION_MAX] as $field => $max) {
            if (in_array($field, $given, true)) {
                $data[$field] = $expected[$field] = self::textArg($args, $field, $max);
            }
        }
        if (in_array('canonical_url', $given, true)) {
            $data['canonicalUrl'] = $expected['canonical_url'] = self::urlArg($args, 'canonical_url');
        }
        if (in_array('og_image_url', $given, true)) {
            $url = self::urlArg($args, 'og_image_url');
            $data['og_image_type'] = $url === '' ? 'default' : 'custom_image';
            $data['og_image_custom_url'] = $url;
            $expected['og_image_url'] = $url;
        }
        foreach (['noindex', 'nofollow'] as $flag) {
            if (in_array($flag, $given, true)) {
                $value = filter_var($args[$flag], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($value === null) {
                    throw new ToolException(sprintf('"%s" must be true or false.', $flag));
                }
                $data[$flag] = $expected[$flag] = $value;
            }
        }
        $sideEffects = []; // SeoRecord key => value written along with the caller's fields, not a caller field
        if (isset($data['noindex']) || isset($data['nofollow'])) {
            $data['default'] = false; // robots settings only apply when the site default is switched off
            $sideEffects['robots_use_site_default'] = false;
        }
        $robotsSideEffect = count($sideEffects) > 0;
        $focus = in_array('focus_keyphrase', $given, true) ? self::textArg($args, 'focus_keyphrase', self::KEYPHRASE_MAX) : null;
        $additional = in_array('additional_keyphrases', $given, true) ? self::additionalArg($args) : null;
        if ($focus !== null) {
            $expected['focus_keyphrase'] = $focus;
        }
        if ($additional !== null) {
            $expected['additional_keyphrases'] = $additional;
        }

        // Snapshot. If the existing data cannot be read safely, nothing is written.
        try {
            $before = self::load($post);
        } catch (\Throwable $e) {
            self::log('set/snapshot', $e);
            throw new ToolException(sprintf('The existing SEO data of post %d could not be read safely, so nothing was changed.', $post->ID));
        }
        if ($before['keyphrases'] === null) {
            throw new ToolException(sprintf('The existing SEO data of post %d could not be read safely, so nothing was changed.', $post->ID));
        }
        if ($focus !== null || $additional !== null) {
            $data['keyphrases'] = SeoRecord::mergeKeyphrases($before['keyphrases'], $focus, $additional);
            if ($focus !== null) {
                $data['focus_keyword'] = $focus;
            }
        }

        // From here on every outcome is returned as the same structured result; nothing below throws.
        $warnings = [];
        $created = !$before['existed'];
        $failureSignal = self::save($post, $data);
        if ($failureSignal) {
            $warnings[] = 'All in One SEO returned an unexpected result from the save; the read-back is what counts.';
        }

        try {
            $first = self::load($post);
        } catch (\Throwable $e) {
            self::log('set/readback', $e);
            return SeoReport::readBackFailed((int) $post->ID, $created, $warnings, []);
        }

        $final = $first;
        $diff = SeoRecord::compare($before['fields'], $first['fields'], $expected + $sideEffects);
        if (count($diff['unexpected']) > 0) {
            // Fields that were not passed changed anyway: put them back, never touching what the caller passed.
            $intended = isset($data['keyphrases']) && is_array($data['keyphrases']) ? $data['keyphrases'] : $before['keyphrases'];
            self::save($post, SeoRecord::restoreData(SeoRecord::expectedRecord($before['fields'], $expected + $sideEffects), $intended, $diff['unexpected']));
            try {
                $final = self::load($post);
            } catch (\Throwable $e) {
                self::log('set/readback2', $e);
                $warnings[] = 'The record could not be read back after putting the unexpectedly changed fields back, so they are reported as not put back.';
            }
        }

        $outcome = SeoRecord::outcome($before['fields'], $first['fields'], $final['fields'], $expected, $sideEffects);
        $otherColumns = SeoReport::otherColumns($before['raw'], $final['raw'], $before['existed']);

        $notes = [];
        if (in_array('og_image_url', $given, true) && $before['og_image_type'] !== $final['og_image_type']) {
            $notes[] = sprintf('Because og_image_url was %s, the social image type changed from "%s" to "%s".', $args['og_image_url'] === '' || $args['og_image_url'] === null ? 'cleared' : 'set', $before['og_image_type'] !== '' ? $before['og_image_type'] : 'unset', $final['og_image_type'] !== '' ? $final['og_image_type'] : 'unset');
        }

        return SeoReport::result((int) $post->ID, $outcome, $otherColumns, $created, $robotsSideEffect, $warnings, $notes, $final['fields']);
    }

    // ------------------------------------------------------------------ plugin I/O

    /**
     * Calls savePost. Returns true when the call looked like a failure (it threw, returned an error
     * string, or returned false for non-empty data). That is only a signal: the read-back decides
     * whether anything was really (not) stored.
     */
    private static function save(\WP_Post $post, array $data): bool
    {
        try {
            $result = call_user_func([self::MODEL, 'savePost'], (int) $post->ID, $data);
        } catch (\Throwable $e) {
            self::log('save', $e);
            return true;
        }
        return (is_string($result) && $result !== '') || ($result === false && count($data) > 0);
    }

    /**
     * Reads the record. keyphrases is null when a non-empty stored value cannot be decoded.
     *
     * @return array{fields: array<string, mixed>, keyphrases: ?array<string, mixed>, existed: bool, raw: array<string, string>}
     * @throws \Throwable
     */
    private static function load(\WP_Post $post): array
    {
        $model = call_user_func([self::MODEL, 'getPost'], (int) $post->ID);
        if (!is_object($model)) {
            throw new \RuntimeException('getPost returned no record');
        }
        $existed = true;
        try {
            if (method_exists($model, 'exists')) {
                $existed = (bool) $model->exists();
            }
        } catch (\Throwable $e) {
            $existed = true;
        }
        $keyphrases = self::decodeKeyphrases(self::prop($model, 'keyphrases'));
        $kp = $keyphrases === null ? [] : $keyphrases;

        $focus = '';
        if (isset($kp['focus']) && is_array($kp['focus']) && isset($kp['focus']['keyphrase']) && is_string($kp['focus']['keyphrase'])) {
            $focus = $kp['focus']['keyphrase'];
        }
        if ($focus === '') {
            $column = self::prop($model, 'focus_keyword');
            $focus = is_string($column) ? $column : '';
        }
        $additional = [];
        if (isset($kp['additional']) && is_array($kp['additional'])) {
            foreach ($kp['additional'] as $item) {
                $phrase = is_array($item) ? (isset($item['keyphrase']) ? $item['keyphrase'] : '') : $item;
                if (is_string($phrase) && trim($phrase) !== '') {
                    $additional[] = $phrase;
                }
            }
        }

        $title = self::str(self::prop($model, 'title'));
        $description = self::str(self::prop($model, 'description'));
        $score = self::prop($model, 'seo_score');

        return [
            'keyphrases' => $keyphrases,
            'existed' => $existed,
            'raw' => self::fingerprint($model),
            'og_image_type' => self::str(self::prop($model, 'og_image_type')),
            'fields' => [
                'post_id' => (int) $post->ID,
                'aioseo_version' => self::version(),
                'title' => $title,
                'description' => $description,
                'effective_title' => self::effective($post, 'title', $title),
                'effective_description' => self::effective($post, 'description', $description),
                'focus_keyphrase' => $focus,
                'additional_keyphrases' => $additional,
                'canonical_url' => self::str(self::prop($model, 'canonical_url')),
                'og_title' => self::str(self::prop($model, 'og_title')),
                'og_description' => self::str(self::prop($model, 'og_description')),
                'og_image_url' => self::str(self::prop($model, 'og_image_custom_url')),
                'twitter_title' => self::str(self::prop($model, 'twitter_title')),
                'twitter_description' => self::str(self::prop($model, 'twitter_description')),
                'noindex' => self::flag(self::prop($model, 'robots_noindex'), self::prop($model, 'noindex'), false),
                'nofollow' => self::flag(self::prop($model, 'robots_nofollow'), self::prop($model, 'nofollow'), false),
                'robots_use_site_default' => self::flag(self::prop($model, 'robots_default'), self::prop($model, 'default'), true),
                'aioseo_truseo_score' => is_numeric($score) && (int) $score > 0 ? (int) $score : null,
                'aioseo_truseo_score_note' => self::SCORE_NOTE,
                'effective_note' => 'effective_title and effective_description are what All in One SEO outputs when the stored value is empty or uses smart tags (for example #post_title). null means they could not be resolved: the plugin\'s default format applies.',
            ],
        ];
    }

    /**
     * The title or description All in One SEO outputs. UNCONFIRMED: this uses
     * aioseo()->meta->title->getPostTitle() / ->description->getPostDescription();
     * when those do not exist or fail, null is returned.
     */
    private static function effective(\WP_Post $post, string $kind, string $stored): ?string
    {
        if (trim($stored) !== '' && preg_match('/#[a-z_]+/i', $stored) !== 1) {
            return $stored;
        }
        try {
            $aioseo = aioseo();
            $meta = is_object($aioseo) && isset($aioseo->meta) ? $aioseo->meta : null;
            $object = is_object($meta) && isset($meta->{$kind}) ? $meta->{$kind} : null;
            $method = $kind === 'title' ? 'getPostTitle' : 'getPostDescription';
            if (!is_object($object) || !method_exists($object, $method)) {
                return null;
            }
            $value = $object->{$method}($post);
            if (!is_string($value)) {
                return null;
            }
            $value = trim(html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $value === '' ? null : $value;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param mixed $value JSON string, object or array
     * @return array<string, mixed>|null [] when empty, null when non-empty but not decodable
     */
    private static function decodeKeyphrases($value): ?array
    {
        if ($value === null || $value === '' || $value === [] || $value === false) {
            return [];
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : null;
        }
        if (is_object($value)) {
            $decoded = json_decode((string) wp_json_encode($value), true);
            return is_array($decoded) ? $decoded : null;
        }
        return is_array($value) ? $value : null;
    }

    /**
     * Fingerprint of the model columns that SeoRecord does not cover, to notice unexpected changes there.
     *
     * @param object $model
     * @return array<string, string>
     */
    private static function fingerprint($model): array
    {
        $out = [];
        try {
            foreach (get_object_vars($model) as $name => $value) {
                $name = (string) $name;
                if (in_array($name, self::FINGERPRINT_SKIP, true)) {
                    continue;
                }
                foreach (self::FINGERPRINT_SKIP_PREFIXES as $prefix) {
                    if (strpos($name, $prefix) === 0) {
                        continue 2;
                    }
                }
                if (is_scalar($value) || $value === null || is_array($value) || $value instanceof \stdClass) {
                    $json = wp_json_encode($value);
                    if (is_string($json)) {
                        $out[$name] = $json;
                    }
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /**
     * @param mixed $model
     * @return mixed
     */
    private static function prop($model, string $name)
    {
        if (is_array($model)) {
            return array_key_exists($name, $model) ? $model[$name] : null;
        }
        if (!is_object($model)) {
            return null;
        }
        try {
            return isset($model->{$name}) ? $model->{$name} : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @param mixed $value */
    private static function str($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param mixed $primary
     * @param mixed $fallback
     */
    private static function flag($primary, $fallback, bool $default): bool
    {
        $value = $primary !== null ? $primary : $fallback;
        if ($value === null || $value === '') {
            return $default;
        }
        return (bool) filter_var($value, FILTER_VALIDATE_BOOLEAN);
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
    private static function additionalArg(array $args): array
    {
        $list = $args['additional_keyphrases'];
        if (!is_array($list) || (count($list) > 0 && array_keys($list) !== range(0, count($list) - 1))) {
            throw new ToolException('"additional_keyphrases" must be a list of text values, for example ["tegels leggen", "badkamer tegelen"].');
        }
        if (count($list) > self::ADDITIONAL_MAX) {
            throw new ToolException(sprintf('"additional_keyphrases" has %d entries; the maximum is %d.', count($list), self::ADDITIONAL_MAX));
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
