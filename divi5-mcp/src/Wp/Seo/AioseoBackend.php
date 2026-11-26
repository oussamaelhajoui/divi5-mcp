<?php
namespace Divi5Mcp\Wp\Seo;

use Divi5Mcp\Seo\AuditResult;
use Divi5Mcp\Seo\SeoPluginChoice;
use Divi5Mcp\Seo\SeoRecord;
use Divi5Mcp\Wp\AioseoOptions;

/**
 * All in One SEO (AIOSEO). Per-post data lives in its own table; the supported entry points are
 * AIOSEO\Plugin\Common\Models\Post::getPost() and ::savePost() (patch semantics: fields absent from the data are
 * left alone; it sanitizes and does not check capabilities, so SeoStore does). Site-wide values go through the
 * option chains of AioseoOptions.
 */
final class AioseoBackend implements SeoBackend
{
    const MODEL = 'AIOSEO\\Plugin\\Common\\Models\\Post';
    const SCORE_NOTE = 'aioseo_truseo_score is the All in One SEO score, not mcp_seo_score. ' . AuditResult::AIOSEO_SCORE_SENTENCE . ' Use audit_seo for a current check.';

    /** Model columns that are volatile or checked through SeoRecord::KEYS and left out of the raw fingerprint. */
    const FINGERPRINT_SKIP = ['id', 'post_id', 'updated', 'created', 'seo_score', 'title', 'description', 'canonical_url', 'keyphrases', 'focus_keyword', 'robots_default', 'robots_noindex', 'robots_nofollow', 'additional_keywords'];
    const FINGERPRINT_SKIP_PREFIXES = ['og_', 'twitter_'];

    const SCHEMA = ['searchAppearance', 'global', 'schema'];
    const PROFILES = ['social', 'profiles', 'urls'];
    /** friendly key => AIOSEO option name under social->profiles->urls */
    const SOCIAL = [
        'facebook' => 'facebookPageUrl', 'twitter' => 'twitterUrl', 'instagram' => 'instagramUrl', 'tiktok' => 'tiktokUrl',
        'pinterest' => 'pinterestUrl', 'youtube' => 'youtubeUrl', 'linkedin' => 'linkedinUrl', 'tumblr' => 'tumblrUrl',
        'yelp' => 'yelpPageUrl', 'soundcloud' => 'soundCloudUrl', 'wikipedia' => 'wikipediaUrl', 'myspace' => 'myspaceUrl',
        'google_places' => 'googlePlacesUrl', 'wordpress' => 'wordPressUrl', 'bluesky' => 'blueskyUrl', 'threads' => 'threadsUrl',
    ];

    /** @var array<string, mixed>|null the keyphrases structure the last save meant to store */
    private $intendedKeyphrases = null;

    public static function available(): bool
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

    /** UNCONFIRMED against the paid edition: aioseo()->pro is how the free plugin tells the editions apart. */
    public static function isPro(): bool
    {
        try {
            $aioseo = aioseo();
            return is_object($aioseo) && isset($aioseo->pro) && $aioseo->pro === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function id(): string
    {
        return SeoPluginChoice::AIOSEO;
    }

    public function unsupported(): array
    {
        return [];
    }

    public function additionalMax(): int
    {
        return 10;
    }

    public function variablePattern(): string
    {
        return '/#[a-z_]+/i';
    }

    public function screens(): array
    {
        return [
            'title_screen' => 'All in One SEO > Search Appearance',
            'sitemap_fix' => 'Switch on the XML sitemap in the All in One SEO settings (this plugin does not change it).',
            'settings_screen' => 'All in One SEO > General Settings',
        ];
    }

    // ------------------------------------------------------------------ per post

    public function load(\WP_Post $post): array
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
            'existed' => $existed,
            'raw' => self::fingerprint($model),
            'writable' => $keyphrases !== null,
            'context' => [
                'keyphrases' => $keyphrases,
                'og_image_type' => self::str(self::prop($model, 'og_image_type')),
            ],
            'fields' => [
                'post_id' => (int) $post->ID,
                'aioseo_version' => self::version(),
                'title' => $title,
                'description' => $description,
                'effective_title' => $this->effective($post, 'title', $title),
                'effective_description' => $this->effective($post, 'description', $description),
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

    public function save(\WP_Post $post, array $changes, array $before): bool
    {
        $data = [];
        foreach (['title', 'description', 'og_title', 'og_description', 'twitter_title', 'twitter_description', 'noindex', 'nofollow'] as $key) {
            if (array_key_exists($key, $changes)) {
                $data[$key] = $changes[$key];
            }
        }
        if (array_key_exists('canonical_url', $changes)) {
            $data['canonicalUrl'] = (string) $changes['canonical_url'];
        }
        if (array_key_exists('og_image_url', $changes)) {
            $data['og_image_type'] = (string) $changes['og_image_url'] === '' ? 'default' : 'custom_image';
            $data['og_image_custom_url'] = (string) $changes['og_image_url'];
        }
        if (array_key_exists('robots_use_site_default', $changes)) {
            $data['default'] = (bool) $changes['robots_use_site_default']; // robots settings only apply when the site default is off
        }
        $focus = array_key_exists('focus_keyphrase', $changes) ? (string) $changes['focus_keyphrase'] : null;
        $additional = array_key_exists('additional_keyphrases', $changes) ? (array) $changes['additional_keyphrases'] : null;
        if ($focus !== null || $additional !== null) {
            $existing = isset($before['context']['keyphrases']) && is_array($before['context']['keyphrases']) ? $before['context']['keyphrases'] : [];
            $data['keyphrases'] = SeoRecord::mergeKeyphrases($existing, $focus, $additional);
            $this->intendedKeyphrases = $data['keyphrases'];
            if ($focus !== null) {
                $data['focus_keyword'] = $focus;
            }
        }
        return $this->savePost($post, $data);
    }

    public function restore(\WP_Post $post, array $expectedRecord, array $keys, array $before): void
    {
        $intended = $this->intendedKeyphrases;
        if ($intended === null) {
            $intended = isset($before['context']['keyphrases']) && is_array($before['context']['keyphrases']) ? $before['context']['keyphrases'] : [];
        }
        $this->savePost($post, SeoRecord::restoreData($expectedRecord, $intended, $keys));
    }

    public function notes(array $given, array $args, array $before, array $final): array
    {
        $from = isset($before['context']['og_image_type']) ? (string) $before['context']['og_image_type'] : '';
        $to = isset($final['context']['og_image_type']) ? (string) $final['context']['og_image_type'] : '';
        if (in_array('og_image_url', $given, true) && $from !== $to) {
            return [sprintf('Because og_image_url was %s, the social image type changed from "%s" to "%s".', $args['og_image_url'] === '' || $args['og_image_url'] === null ? 'cleared' : 'set', $from !== '' ? $from : 'unset', $to !== '' ? $to : 'unset')];
        }
        return [];
    }

    /**
     * Calls savePost. Returns true when the call looked like a failure (it threw, returned an error string, or
     * returned false for non-empty data). That is only a signal: the read-back decides.
     *
     * @param array<string, mixed> $data
     */
    private function savePost(\WP_Post $post, array $data): bool
    {
        try {
            $result = call_user_func([self::MODEL, 'savePost'], (int) $post->ID, $data);
        } catch (\Throwable $e) {
            error_log('divi5-mcp SeoStore save: ' . get_class($e));
            return true;
        }
        return (is_string($result) && $result !== '') || ($result === false && count($data) > 0);
    }

    /**
     * The title or description All in One SEO outputs. UNCONFIRMED: this uses
     * aioseo()->meta->title->getPostTitle() / ->description->getPostDescription(); when those do not exist or
     * fail, null is returned.
     */
    private function effective(\WP_Post $post, string $kind, string $stored): ?string
    {
        if (trim($stored) !== '' && preg_match($this->variablePattern(), $stored) !== 1) {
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

    // ------------------------------------------------------------------ site-wide

    public function socialKeys(): array
    {
        return array_keys(self::SOCIAL);
    }

    public function siteRead(array $front): array
    {
        $chains = [];
        $read = static function (string $field, array $path) use (&$chains) {
            $r = AioseoOptions::read($path);
            $chains[$field] = $r['ok'] ? 'readable' : 'unreadable (chain ' . implode('->', $path) . ' not found: unverified for this plugin version)';
            return $r['ok'] && is_scalar($r['value']) ? (string) $r['value'] : null;
        };
        $title = null;
        $description = null;
        if ($front['mode'] !== 'page') {
            $title = $read('home_title', ['searchAppearance', 'global', 'siteTitle']);
            $description = $read('home_description', ['searchAppearance', 'global', 'metaDescription']);
        }
        $social = [];
        foreach (self::SOCIAL as $friendly => $name) {
            $v = $read('social_profiles.' . $friendly, array_merge(self::PROFILES, [$name]));
            if ($v !== null && $v !== '') {
                $social[$friendly] = $v;
            }
        }
        $sitemap = AioseoOptions::read(['sitemap', 'general', 'enable']);
        return [
            'home_title' => $title,
            'home_description' => $description,
            'organization_name' => $read('organization_name', array_merge(self::SCHEMA, ['organizationName'])),
            'organization_logo_url' => $read('organization_logo', array_merge(self::SCHEMA, ['organizationLogo'])),
            'social_profiles' => $social,
            'default_social_image_url' => $read('default_social_image', ['social', 'facebook', 'general', 'defaultImagePosts']),
            'sitemap_enabled' => $sitemap['ok'] ? (bool) filter_var($sitemap['value'], FILTER_VALIDATE_BOOLEAN) : null,
            'chains' => $chains,
            'note' => 'Values of "#smart_tags" (for example #site_title) are All in One SEO placeholders and are shown as stored.',
        ];
    }

    public function siteWrite(array $values, array $front): array
    {
        $saved = [];
        $verified = [];
        $notVerified = [];
        $chainWrites = []; // field => [[path, value], ...]
        foreach ($values as $k => $v) {
            switch ($k) {
                case 'organization_name':
                    $chainWrites[$k] = [[array_merge(self::SCHEMA, ['organizationName']), $v]];
                    break;
                case 'organization_logo_url':
                    $chainWrites[$k] = [[array_merge(self::SCHEMA, ['organizationLogo']), $v]];
                    break;
                case 'default_social_image_url':
                    $chainWrites[$k] = [
                        [['social', 'facebook', 'general', 'defaultImagePosts'], $v],
                        [['social', 'twitter', 'general', 'defaultImagePosts'], $v],
                        [['social', 'facebook', 'general', 'defaultImageSourcePosts'], $v === '' ? 'default' : 'custom'],
                    ];
                    break;
                case 'social_profiles':
                    foreach ($v as $friendly => $url) {
                        $chainWrites['social_profiles.' . $friendly] = [[array_merge(self::PROFILES, [self::SOCIAL[$friendly]]), $url]];
                    }
                    break;
                case 'home_title':
                case 'home_description':
                    if ($front['mode'] === 'posts') {
                        $chainWrites[$k] = [[['searchAppearance', 'global', $k === 'home_title' ? 'siteTitle' : 'metaDescription'], $v]];
                    }
                    break;
            }
        }
        $pre = [];
        foreach ($chainWrites as $field => $writes) {
            $ok = true;
            foreach ($writes as $w) {
                $ok = AioseoOptions::assign($w[0], $w[1]) && $ok;
            }
            $pre[$field] = $ok;
        }
        $savedOk = count($chainWrites) > 0 ? AioseoOptions::save() : true;
        foreach ($chainWrites as $field => $writes) {
            $primary = $writes[0];
            $stored = AioseoOptions::stored($primary[0]);
            if (!$pre[$field] || !$savedOk) {
                $notVerified[] = ['field' => $field, 'hint' => 'The All in One SEO option chain ' . implode('->', $primary[0]) . ' could not be written on this plugin version. Set it in the All in One SEO settings.'];
            } elseif ($stored['ok'] && (string) $stored['value'] === (string) $primary[1]) {
                $saved[] = $field;
                // The other chains written for this field (for example the Twitter default image) are read back too.
                $unconfirmed = [];
                foreach (array_slice($writes, 1) as $extra) {
                    $got = AioseoOptions::stored($extra[0]);
                    if (!$got['ok'] || (string) $got['value'] !== (string) $extra[1]) {
                        $unconfirmed[] = implode('->', $extra[0]);
                    }
                }
                if (count($unconfirmed) === 0) {
                    $verified[] = $field;
                } else {
                    $notVerified[] = ['field' => $field, 'hint' => 'The main option was confirmed, but these related options could not be confirmed after saving: ' . implode(', ', $unconfirmed) . '. Check them in the All in One SEO settings.'];
                }
            } else {
                $saved[] = $field;
                $notVerified[] = ['field' => $field, 'hint' => 'Written through ' . implode('->', $primary[0]) . ' but the stored value could not be confirmed (' . ($stored['ok'] ? 'it differs' : 'the stored option has a different structure') . '). Check it in the All in One SEO settings.'];
            }
        }
        return ['saved' => $saved, 'verified' => $verified, 'not_verified' => $notVerified];
    }
}
