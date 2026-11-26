<?php
namespace Divi5Mcp\Wp\Seo;

use Divi5Mcp\Seo\SeoPluginChoice;
use Divi5Mcp\Seo\SeoValue;
use Divi5Mcp\Seo\SocialProfiles;

/**
 * Yoast SEO (checked against 28.9). Per-post fields are post meta with the prefix _yoast_wpseo_, read and written
 * through WPSEO_Meta::get_value() / set_value() (Yoast sanitizes on save and removes a value equal to its
 * default). The front end reads Yoast's indexables table, so after a write the indexable of the post is rebuilt
 * with Yoast's own post watcher. Site-wide values go through WPSEO_Options::get() / set(), which run Yoast's
 * validation. Nothing here touches Yoast SEO Premium features.
 */
final class YoastBackend extends MetaBackend
{
    const PREFIX = '_yoast_wpseo_';
    /** SeoRecord key => WPSEO_Meta key, for the plain text and URL fields */
    const META = [
        'title' => 'title',
        'description' => 'metadesc',
        'focus_keyphrase' => 'focuskw',
        'canonical_url' => 'canonical',
        'og_title' => 'opengraph-title',
        'og_description' => 'opengraph-description',
        'og_image_url' => 'opengraph-image',
        'twitter_title' => 'twitter-title',
        'twitter_description' => 'twitter-description',
    ];
    /** Meta that Yoast's own analysis rewrites; left out of the fingerprint. */
    const VOLATILE = ['linkdex', 'content_score', 'inclusive_language_score', 'seo_title_score', 'meta_description_score', 'estimated-reading-time-minutes', 'wordproof_timestamp', 'opengraph-image-id', 'meta-robots-noindex', 'meta-robots-nofollow'];
    const NO_ADDITIONAL = 'Yoast SEO (free) has one focus keyphrase per page and no additional keyphrases; related keyphrases are a Yoast SEO Premium feature, which this plugin does not write and cannot verify. Use the variants in the text and headings instead.';

    public function id(): string
    {
        return SeoPluginChoice::YOAST;
    }

    public function unsupported(): array
    {
        $out = ['additional_keyphrases' => self::NO_ADDITIONAL];
        $index = self::fieldsIndex();
        foreach (['og' => ['opengraph', 'Open Graph data'], 'twitter' => ['twitter', 'X card data']] as $prefix => $network) {
            if (!isset($index[self::PREFIX . $network[0] . '-title'])) {
                foreach (['title', 'description', 'image_url'] as $field) {
                    if ($prefix . '_' . $field !== 'twitter_image_url') {
                        $out[$prefix . '_' . $field] = $network[1] . ' is switched off in Yoast SEO (Settings > Site features), so Yoast SEO has no such field. Switch it on with set_seo_settings {"changes": {"' . $network[0] . '": true}} first.';
                    }
                }
            }
        }
        return $out;
    }

    public function additionalMax(): int
    {
        return 0;
    }

    public function variablePattern(): string
    {
        return '/%%[a-z0-9_-]+%%/i';
    }

    public function screens(): array
    {
        return [
            'title_screen' => 'Yoast SEO > Settings > Content types',
            'sitemap_fix' => 'Call set_seo_settings {"changes": {"enable_xml_sitemap": true}} (wp-admin: Yoast SEO > Settings > Site features > XML sitemaps).',
            'settings_screen' => 'Yoast SEO > Settings',
        ];
    }

    /** @return array<string, mixed> Yoast's index of registered meta fields (full key => definition) */
    private static function fieldsIndex(): array
    {
        return isset(\WPSEO_Meta::$fields_index) && is_array(\WPSEO_Meta::$fields_index) ? \WPSEO_Meta::$fields_index : [];
    }

    // ------------------------------------------------------------------ per post

    public function load(\WP_Post $post): array
    {
        $id = (int) $post->ID;
        $get = static function (string $key) use ($id): string {
            $value = \WPSEO_Meta::get_value($key, $id);
            return is_scalar($value) ? (string) $value : '';
        };
        $title = $get('title');
        $description = $get('metadesc');
        $noindex = $get('meta-robots-noindex');
        // "0" follows the post type: noindex then says what Yoast really outputs for this page.
        $typeNoindex = \WPSEO_Options::get('noindex-' . $post->post_type, false) === true;
        $score = (int) $get('linkdex');
        $skip = [];
        foreach (array_merge(array_values(self::META), self::VOLATILE) as $key) {
            $skip[] = self::PREFIX . $key;
        }
        return [
            'existed' => true,
            'raw' => self::metaFingerprint($id, self::PREFIX, $skip),
            'writable' => true,
            'context' => [],
            'fields' => [
                'post_id' => $id,
                'title' => $title,
                'description' => $description,
                'effective_title' => $this->effective($post, 'title', $title),
                'effective_description' => $this->effective($post, 'metadesc', $description),
                'focus_keyphrase' => $get('focuskw'),
                'additional_keyphrases' => [],
                'canonical_url' => $get('canonical'),
                'og_title' => $get('opengraph-title'),
                'og_description' => $get('opengraph-description'),
                'og_image_url' => $get('opengraph-image'),
                'twitter_title' => $get('twitter-title'),
                'twitter_description' => $get('twitter-description'),
                'noindex' => $noindex === '1' || ($noindex !== '2' && $typeNoindex),
                'nofollow' => $get('meta-robots-nofollow') === '1',
                'robots_use_site_default' => $noindex !== '1' && $noindex !== '2',
                'plugin_seo_score' => $score > 0 ? $score : null,
                'plugin_seo_score_note' => 'plugin_seo_score is the Yoast SEO score (0-100) from the last time the page was analysed in the Yoast editor; it is not mcp_seo_score and does not change when fields are written here. Use audit_seo for a current check.',
                'effective_note' => 'effective_title and effective_description are what Yoast SEO outputs: the stored value, or the template of the post type (Yoast SEO > Settings > Content types) when it is empty, with %%variables%% such as %%title%% and %%sitename%% replaced. null means nothing is output or it could not be resolved.',
            ],
        ];
    }

    /** The stored value or the post type's template, with Yoast's replacement variables resolved. */
    private function effective(\WP_Post $post, string $kind, string $stored): ?string
    {
        try {
            $template = trim($stored) !== '' ? $stored : (string) \WPSEO_Options::get(($kind === 'title' ? 'title-' : 'metadesc-') . $post->post_type, '');
            if (trim($template) === '') {
                return null;
            }
            if (preg_match($this->variablePattern(), $template) !== 1) {
                return self::plain($template);
            }
            if (!function_exists('wpseo_replace_vars')) {
                return null;
            }
            $value = wpseo_replace_vars($template, $post);
            return is_string($value) ? self::plain($value) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function save(\WP_Post $post, array $changes, array $before): bool
    {
        $id = (int) $post->ID;
        $failed = false;
        foreach (self::META as $field => $key) {
            if (!array_key_exists($field, $changes)) {
                continue;
            }
            $value = (string) $changes[$field];
            self::write($key, $value, $id);
            if ($field === 'og_image_url') {
                // Yoast keeps the media library ID next to the URL; an image from elsewhere has none.
                $attachment = self::attachmentId($value);
                self::write('opengraph-image-id', $attachment > 0 ? (string) $attachment : '', $id);
            }
        }
        $noindexNow = \WPSEO_Meta::get_value('meta-robots-noindex', $id);
        if (array_key_exists('noindex', $changes)) {
            self::write('meta-robots-noindex', $changes['noindex'] ? '1' : '2', $id);
        } elseif (array_key_exists('robots_use_site_default', $changes)) {
            if ($changes['robots_use_site_default']) {
                self::write('meta-robots-noindex', '0', $id);
            } elseif ($noindexNow !== '1' && $noindexNow !== '2') {
                // Make the current default of the post type explicit, so what search engines see does not change.
                self::write('meta-robots-noindex', \WPSEO_Options::get('noindex-' . $post->post_type, false) === true ? '1' : '2', $id);
            }
        }
        if (array_key_exists('nofollow', $changes)) {
            self::write('meta-robots-nofollow', $changes['nofollow'] ? '1' : '0', $id);
        }
        // The front end reads the indexable, not the post meta: rebuild it now with Yoast's own watcher. (Yoast
        // also does this itself at the end of the request for every post whose Yoast meta changed.)
        try {
            $class = 'Yoast\\WP\\SEO\\Integrations\\Watchers\\Indexable_Post_Watcher';
            if (function_exists('YoastSEO') && class_exists($class)) {
                $watcher = YoastSEO()->classes->get($class);
                if (is_object($watcher) && method_exists($watcher, 'build_indexable')) {
                    $watcher->build_indexable($id);
                }
            }
        } catch (\Throwable $e) {
            error_log('divi5-mcp YoastBackend indexable: ' . get_class($e));
            $failed = true;
        }
        return $failed;
    }

    private static function write(string $key, string $value, int $postId): void
    {
        if ($value === '') {
            \WPSEO_Meta::delete($key, $postId);
            return;
        }
        \WPSEO_Meta::set_value($key, $value, $postId);
    }

    // ------------------------------------------------------------------ site-wide

    public function socialKeys(): array
    {
        return array_keys(SocialProfiles::HOSTS);
    }

    /** @return string[] */
    private static function otherUrls(): array
    {
        $urls = \WPSEO_Options::get('other_social_urls', []);
        return is_array($urls) ? array_values(array_filter(array_map('strval', $urls), 'strlen')) : [];
    }

    private static function option(string $key): string
    {
        $value = \WPSEO_Options::get($key, '');
        return is_scalar($value) ? (string) $value : '';
    }

    public function siteRead(array $front): array
    {
        $social = SocialProfiles::named(self::otherUrls(), ['facebook', 'twitter']);
        if (self::option('facebook_site') !== '') {
            $social = ['facebook' => self::option('facebook_site')] + $social;
        }
        if (self::option('twitter_site') !== '') {
            $social['twitter'] = SocialProfiles::twitterUrl(self::option('twitter_site'));
        }
        $chains = [
            'organization_name' => 'wpseo_titles: company_name',
            'organization_logo' => 'wpseo_titles: company_logo, company_logo_id',
            'default_social_image' => 'wpseo_social: og_default_image, og_default_image_id',
            'social_profiles' => 'wpseo_social: facebook_site, twitter_site (account name), other_social_urls (every other profile, matched by host)',
            'sitemap_enabled' => 'wpseo: enable_xml_sitemap',
        ];
        $out = [
            'home_title' => null,
            'home_description' => null,
            'organization_name' => self::option('company_name'),
            'organization_logo_url' => self::option('company_logo'),
            'social_profiles' => $social,
            'default_social_image_url' => self::option('og_default_image'),
            'sitemap_enabled' => \WPSEO_Options::get('enable_xml_sitemap', null) === null ? null : (bool) \WPSEO_Options::get('enable_xml_sitemap'),
            'chains' => $chains,
            'note' => 'Values with %%variables%% (for example %%sitename%%) are Yoast SEO replacement variables and are shown as stored. organization_name and organization_logo are used when Yoast SEO > Settings > Site representation is set to Organization (see get_seo_settings: company_or_person). Every other Yoast SEO setting: get_seo_settings.',
        ];
        // Yoast leaves the whole Organization node (name, logo, social profiles) out of the schema without a name and a logo.
        if (self::option('company_or_person') === 'company' && (self::option('company_name') === '' || (int) \WPSEO_Options::get('company_logo_id', 0) < 1)) {
            $out['warnings'] = ['Yoast SEO only outputs the Organization schema (name, logo and social profiles) when both the organization name and the organization logo are set: call set_site_seo with organization_name and organization_logo_id.'];
        }
        if ($front['mode'] !== 'page') {
            $out['home_title'] = self::option('title-home-wpseo');
            $out['home_description'] = self::option('metadesc-home-wpseo');
            $out['chains']['home_title'] = 'wpseo_titles: title-home-wpseo';
            $out['chains']['home_description'] = 'wpseo_titles: metadesc-home-wpseo';
        }
        return $out;
    }

    public function siteWrite(array $values, array $front): array
    {
        $result = ['saved' => [], 'verified' => [], 'not_verified' => []];
        $where = 'Yoast SEO';
        foreach ($values as $k => $v) {
            switch ($k) {
                case 'organization_name':
                    \WPSEO_Options::set('company_name', (string) $v);
                    self::settle($result, $k, SeoValue::text(self::option('company_name')) === SeoValue::text($v), $where);
                    break;
                case 'organization_logo_url':
                    \WPSEO_Options::set('company_logo', (string) $v);
                    \WPSEO_Options::set('company_logo_id', self::attachmentId((string) $v));
                    \WPSEO_Options::set('company_logo_meta', false); // Yoast's cache of the logo's size; it refills itself
                    self::settle($result, $k, SeoValue::urlEquals(self::option('company_logo'), (string) $v), $where);
                    break;
                case 'default_social_image_url':
                    \WPSEO_Options::set('og_default_image', (string) $v);
                    $attachment = self::attachmentId((string) $v);
                    \WPSEO_Options::set('og_default_image_id', $attachment > 0 ? $attachment : '');
                    self::settle($result, $k, SeoValue::urlEquals(self::option('og_default_image'), (string) $v), $where);
                    break;
                case 'home_title':
                case 'home_description':
                    if ($front['mode'] === 'posts') {
                        $key = $k === 'home_title' ? 'title-home-wpseo' : 'metadesc-home-wpseo';
                        \WPSEO_Options::set($key, (string) $v);
                        self::settle($result, $k, SeoValue::text(self::option($key)) === SeoValue::text($v), $where);
                    }
                    break;
                case 'social_profiles':
                    $this->writeSocial((array) $v, $result);
                    break;
            }
        }
        return $result;
    }

    /**
     * @param array<string, string> $profiles
     * @param array{saved: string[], verified: string[], not_verified: array<int, array{field: string, hint: string}>} $result
     */
    private function writeSocial(array $profiles, array &$result): void
    {
        $where = 'Yoast SEO';
        $others = [];
        foreach ($profiles as $friendly => $url) {
            if ($friendly === 'facebook') {
                \WPSEO_Options::set('facebook_site', (string) $url);
                self::settle($result, 'social_profiles.facebook', SeoValue::urlEquals(self::option('facebook_site'), (string) $url), $where);
            } elseif ($friendly === 'twitter') {
                $handle = SocialProfiles::twitterHandle((string) $url);
                if ((string) $url !== '' && $handle === '') {
                    $result['not_verified'][] = ['field' => 'social_profiles.twitter', 'hint' => 'Yoast SEO stores the X account name, not a URL: pass https://x.com/<name>. Nothing was changed.'];
                    continue;
                }
                \WPSEO_Options::set('twitter_site', $handle);
                self::settle($result, 'social_profiles.twitter', self::option('twitter_site') === $handle, $where);
            } else {
                $others[(string) $friendly] = (string) $url;
            }
        }
        if ($others === []) {
            return;
        }
        \WPSEO_Options::set('other_social_urls', SocialProfiles::apply(self::otherUrls(), $others));
        $stored = SocialProfiles::named(self::otherUrls());
        foreach ($others as $friendly => $url) {
            self::settle($result, 'social_profiles.' . $friendly, SeoValue::urlEquals(isset($stored[$friendly]) ? $stored[$friendly] : '', $url), $where);
        }
    }
}
