<?php
namespace Divi5Mcp\Wp\Seo;

use Divi5Mcp\Seo\SeoPluginChoice;
use Divi5Mcp\Seo\SeoValue;
use Divi5Mcp\Seo\SocialProfiles;

/**
 * Rank Math (checked against 1.0.283). Per-post fields are post meta with the prefix rank_math_. They are written
 * the way Rank Math's editor saves them (REST updateMeta): an empty value deletes the meta, anything else is stored
 * after RankMath\Rest\Sanitize::sanitize(). The focus keyword meta is one comma separated list: the first entry is
 * the focus keyphrase, the others are the additional ones. Site-wide values go through RankMathOptions.
 */
final class RankMathBackend extends MetaBackend
{
    const PREFIX = 'rank_math_';
    /** SeoRecord key => meta key, for the plain text and URL fields */
    const META = [
        'title' => 'rank_math_title',
        'description' => 'rank_math_description',
        'canonical_url' => 'rank_math_canonical_url',
        'og_title' => 'rank_math_facebook_title',
        'og_description' => 'rank_math_facebook_description',
        'og_image_url' => 'rank_math_facebook_image',
        'twitter_title' => 'rank_math_twitter_title',
        'twitter_description' => 'rank_math_twitter_description',
    ];
    /** Meta that is managed here or rewritten by Rank Math's own analysis; left out of the fingerprint. */
    const VOLATILE = ['rank_math_focus_keyword', 'rank_math_robots', 'rank_math_seo_score', 'rank_math_facebook_image_id', 'rank_math_twitter_use_facebook', 'rank_math_internal_links_processed', 'rank_math_analytic_object_id', 'rank_math_contentai_score'];

    /** @var bool the last save got a social image that is not in the media library */
    private $imageRefused = false;

    public function id(): string
    {
        return SeoPluginChoice::RANKMATH;
    }

    public function unsupported(): array
    {
        return [];
    }

    /** Rank Math (free) takes five focus keywords: one focus keyphrase and four more. */
    public function additionalMax(): int
    {
        $max = (int) apply_filters('rank_math/focus_keyword/maxtags', 5);
        return max(0, $max - 1);
    }

    public function variablePattern(): string
    {
        return '/%[a-z0-9_]+(\([^)]*\))?%/i';
    }

    public function screens(): array
    {
        return [
            'title_screen' => 'Rank Math > Titles & Meta',
            'sitemap_fix' => 'Call set_seo_settings {"changes": {"module_sitemap": true}} (wp-admin: Rank Math > Dashboard > Modules > Sitemap).',
            'settings_screen' => 'Rank Math > General Settings',
        ];
    }

    // ------------------------------------------------------------------ per post

    private static function meta(int $postId, string $key): string
    {
        $value = get_post_meta($postId, $key, true);
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return string[] */
    private static function keywords(int $postId): array
    {
        $out = [];
        foreach (explode(',', self::meta($postId, 'rank_math_focus_keyword')) as $phrase) {
            if (trim($phrase) !== '') {
                $out[] = trim($phrase);
            }
        }
        return $out;
    }

    /** @return string[] the robots meta of the post; [] = the site or post type default applies */
    private static function robots(int $postId): array
    {
        $value = get_post_meta($postId, 'rank_math_robots', true);
        return is_array($value) ? array_values(array_filter(array_map('strval', $value), 'strlen')) : [];
    }

    public function load(\WP_Post $post): array
    {
        $id = (int) $post->ID;
        $keywords = self::keywords($id);
        $robots = self::robots($id);
        // Without robots of its own the page follows the defaults: noindex/nofollow then say what Rank Math outputs.
        $effective = $robots === [] ? self::defaultRobots($post) : $robots;
        $title = self::meta($id, 'rank_math_title');
        $description = self::meta($id, 'rank_math_description');
        $score = (int) self::meta($id, 'rank_math_seo_score');
        return [
            'existed' => true,
            'raw' => self::metaFingerprint($id, self::PREFIX, array_merge(array_values(self::META), self::VOLATILE)),
            'writable' => true,
            'context' => ['twitter_use_facebook' => self::meta($id, 'rank_math_twitter_use_facebook')],
            'fields' => [
                'post_id' => $id,
                'title' => $title,
                'description' => $description,
                'effective_title' => $this->effective($post, 'title', $title),
                'effective_description' => $this->effective($post, 'description', $description),
                'focus_keyphrase' => $keywords === [] ? '' : $keywords[0],
                'additional_keyphrases' => array_slice($keywords, 1),
                'canonical_url' => self::meta($id, 'rank_math_canonical_url'),
                'og_title' => self::meta($id, 'rank_math_facebook_title'),
                'og_description' => self::meta($id, 'rank_math_facebook_description'),
                'og_image_url' => self::meta($id, 'rank_math_facebook_image'),
                'twitter_title' => self::meta($id, 'rank_math_twitter_title'),
                'twitter_description' => self::meta($id, 'rank_math_twitter_description'),
                'noindex' => in_array('noindex', $effective, true),
                'nofollow' => in_array('nofollow', $effective, true),
                'robots_use_site_default' => $robots === [],
                'plugin_seo_score' => $score > 0 ? $score : null,
                'plugin_seo_score_note' => 'plugin_seo_score is the Rank Math score (0-100) from the last time the page was analysed in the Rank Math editor; it is not mcp_seo_score and does not change when fields are written here. Use audit_seo for a current check.',
                'effective_note' => 'effective_title and effective_description are what Rank Math outputs: the stored value, or the template of the post type (Rank Math > Titles & Meta) when it is empty, with %variables% such as %title% and %sitename% replaced. null means nothing is output or it could not be resolved.',
            ],
        ];
    }

    /** The stored value or the post type's template, with Rank Math's variables resolved. */
    private function effective(\WP_Post $post, string $kind, string $stored): ?string
    {
        try {
            $template = $stored;
            if (trim($template) === '') {
                $setting = RankMathOptions::get('titles', 'pt_' . $post->post_type . '_' . $kind);
                $template = is_string($setting) ? $setting : '';
            }
            if (trim($template) === '') {
                return null;
            }
            if (preg_match($this->variablePattern(), $template) !== 1) {
                return self::plain($template);
            }
            // Rank Math remembers replacements per text within a request; another post may have filled that memory.
            $replacer = 'RankMath\\Replace_Variables\\Replacer';
            if (class_exists($replacer) && property_exists($replacer, 'replacements_cache')) {
                $replacer::$replacements_cache = [];
            }
            // Outside a front-end request Rank Math has not registered its variables yet (it does the same itself in
            // Singular::get_seo_meta()).
            $rm = rank_math();
            if (is_object($rm) && isset($rm->variables) && is_object($rm->variables) && method_exists($rm->variables, 'setup')) {
                $rm->variables->setup();
            }
            $value = \RankMath\Helper::replace_vars($template, $post);
            return is_string($value) ? self::plain($value) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function save(\WP_Post $post, array $changes, array $before): bool
    {
        $id = (int) $post->ID;
        foreach (self::META as $field => $key) {
            if (!array_key_exists($field, $changes)) {
                continue;
            }
            $value = (string) $changes[$field];
            if ($field === 'og_image_url') {
                // Rank Math outputs the social image by its media library ID only; a URL from elsewhere would be
                // stored and never shown, so it is not written (the read-back then reports it as not stored).
                $attachment = self::attachmentId($value);
                if ($value !== '' && $attachment < 1) {
                    $this->imageRefused = true;
                    continue;
                }
                self::write($id, 'rank_math_facebook_image_id', $attachment > 0 ? (string) $attachment : '');
            }
            self::write($id, $key, $value);
        }
        // Rank Math only uses the X fields of a post when "use data from Facebook tab" is off for it.
        $twitter = array_intersect_key($changes, ['twitter_title' => 1, 'twitter_description' => 1]);
        if ($twitter !== []) {
            $any = self::meta($id, 'rank_math_twitter_title') !== '' || self::meta($id, 'rank_math_twitter_description') !== '';
            self::write($id, 'rank_math_twitter_use_facebook', $any ? 'off' : 'on');
        }
        if (array_key_exists('focus_keyphrase', $changes) || array_key_exists('additional_keyphrases', $changes)) {
            $current = self::keywords($id);
            $focus = array_key_exists('focus_keyphrase', $changes) ? (string) $changes['focus_keyphrase'] : ($current === [] ? '' : $current[0]);
            $additional = array_key_exists('additional_keyphrases', $changes) ? (array) $changes['additional_keyphrases'] : array_slice($current, 1);
            $list = [];
            foreach (array_merge([$focus], $additional) as $phrase) {
                // The list is comma separated, so a phrase cannot hold a comma.
                $phrase = trim((string) preg_replace('/\s+/', ' ', str_replace(',', ' ', (string) $phrase)));
                if ($phrase !== '') {
                    $list[] = $phrase;
                }
            }
            self::write($id, 'rank_math_focus_keyword', implode(',', array_values(array_unique($list))));
        }
        if (array_key_exists('noindex', $changes) || array_key_exists('nofollow', $changes) || array_key_exists('robots_use_site_default', $changes)) {
            $this->writeRobots($post, $changes);
        }
        return false;
    }

    /** @return string[] the robots that apply to a post without robots of its own: its post type's, else the global ones */
    private static function defaultRobots(\WP_Post $post): array
    {
        $type = $post->post_type;
        $default = RankMathOptions::get('titles', 'pt_' . $type . '_custom_robots') ? RankMathOptions::get('titles', 'pt_' . $type . '_robots') : RankMathOptions::get('titles', 'robots_global');
        return is_array($default) ? array_values(array_map('strval', $default)) : [];
    }

    /** @param array<string, mixed> $changes */
    private function writeRobots(\WP_Post $post, array $changes): void
    {
        $id = (int) $post->ID;
        if (!empty($changes['robots_use_site_default']) && !array_key_exists('noindex', $changes) && !array_key_exists('nofollow', $changes)) {
            delete_post_meta($id, 'rank_math_robots');
            return;
        }
        $robots = self::robots($id);
        if ($robots === []) {
            $robots = self::defaultRobots($post); // start from what applies now, as the editor does
        }
        $noindex = array_key_exists('noindex', $changes) ? (bool) $changes['noindex'] : in_array('noindex', $robots, true);
        $nofollow = array_key_exists('nofollow', $changes) ? (bool) $changes['nofollow'] : in_array('nofollow', $robots, true);
        $robots = array_values(array_diff($robots, ['index', 'noindex', 'nofollow', 'follow']));
        array_unshift($robots, $noindex ? 'noindex' : 'index');
        if ($nofollow) {
            $robots[] = 'nofollow';
        }
        update_post_meta($id, 'rank_math_robots', array_values(array_unique($robots)));
    }

    /** Stores one meta value as Rank Math's editor does: empty deletes it, anything else is sanitized by Rank Math. */
    private static function write(int $postId, string $key, string $value): void
    {
        if ($value === '') {
            delete_post_meta($postId, $key);
            return;
        }
        $sanitizer = 'RankMath\\Rest\\Sanitize';
        if (!class_exists($sanitizer) || !method_exists($sanitizer, 'get')) {
            throw new \RuntimeException('Rank Math sanitizer is not available');
        }
        $clean = $sanitizer::get()->sanitize($key, $value);
        update_post_meta($postId, $key, wp_slash($clean));
    }

    public function notes(array $given, array $args, array $before, array $final): array
    {
        $notes = [];
        if ($this->imageRefused) {
            $notes[] = 'og_image_url was not stored: Rank Math only outputs a social image that is in the media library of this site. Add it with import_media and pass the URL that returns.';
        }
        $from = isset($before['context']['twitter_use_facebook']) ? (string) $before['context']['twitter_use_facebook'] : '';
        $to = isset($final['context']['twitter_use_facebook']) ? (string) $final['context']['twitter_use_facebook'] : '';
        if ($from !== $to && $to === 'off') {
            $notes[] = 'Because an X/Twitter title or description was set, "Use Data from Facebook Tab" was switched off for this page, so Rank Math outputs them.';
        }
        if ($from !== $to && $to === 'on') {
            $notes[] = 'The X/Twitter fields of this page are empty now, so "Use Data from Facebook Tab" was switched on again.';
        }
        return $notes;
    }

    // ------------------------------------------------------------------ site-wide

    public function socialKeys(): array
    {
        return array_keys(SocialProfiles::HOSTS);
    }

    private static function setting(string $key): string
    {
        $value = RankMathOptions::get('titles', $key);
        return is_scalar($value) && !is_bool($value) ? (string) $value : '';
    }

    /** @return string[] */
    private static function additionalProfiles(): array
    {
        $lines = preg_split('/[\r\n]+/', self::setting('social_additional_profiles'));
        return array_values(array_filter(array_map('trim', is_array($lines) ? $lines : []), 'strlen'));
    }

    public function siteRead(array $front): array
    {
        $social = SocialProfiles::named(self::additionalProfiles(), ['facebook', 'twitter']);
        if (self::setting('social_url_facebook') !== '') {
            $social = ['facebook' => self::setting('social_url_facebook')] + $social;
        }
        if (self::setting('twitter_author_names') !== '') {
            $social['twitter'] = SocialProfiles::twitterUrl(self::setting('twitter_author_names'));
        }
        $out = [
            'home_title' => null,
            'home_description' => null,
            'organization_name' => self::setting('knowledgegraph_name'),
            'organization_logo_url' => self::setting('knowledgegraph_logo'),
            'social_profiles' => $social,
            'default_social_image_url' => self::setting('open_graph_image'),
            'sitemap_enabled' => RankMathOptions::moduleActive('sitemap'),
            'chains' => [
                'organization_name' => 'rank-math-options-titles: knowledgegraph_name',
                'organization_logo' => 'rank-math-options-titles: knowledgegraph_logo, knowledgegraph_logo_id',
                'default_social_image' => 'rank-math-options-titles: open_graph_image, open_graph_image_id',
                'social_profiles' => 'rank-math-options-titles: social_url_facebook, twitter_author_names (account name), social_additional_profiles (every other profile, one URL per line, matched by host)',
                'sitemap_enabled' => 'rank_math_modules: sitemap',
            ],
            'note' => 'Values with %variables% (for example %sitename%) are Rank Math variables and are shown as stored. organization_name and organization_logo are the "Person or Company" name and logo of Rank Math > Titles & Meta > Local SEO. Every other Rank Math setting: get_seo_settings.',
        ];
        if ($front['mode'] !== 'page') {
            $out['home_title'] = self::setting('homepage_title');
            $out['home_description'] = self::setting('homepage_description');
            $out['chains']['home_title'] = 'rank-math-options-titles: homepage_title';
            $out['chains']['home_description'] = 'rank-math-options-titles: homepage_description';
        }
        return $out;
    }

    public function siteWrite(array $values, array $front): array
    {
        $result = ['saved' => [], 'verified' => [], 'not_verified' => []];
        $where = 'Rank Math';
        foreach ($values as $k => $v) {
            switch ($k) {
                case 'organization_name':
                    RankMathOptions::save('titles', ['knowledgegraph_name' => (string) $v], ['knowledgegraph_name' => 'text']);
                    self::settle($result, $k, SeoValue::text(self::setting('knowledgegraph_name')) === SeoValue::text($v), $where);
                    break;
                case 'organization_logo_url':
                    RankMathOptions::save('titles', ['knowledgegraph_logo' => (string) $v, 'knowledgegraph_logo_id' => self::attachmentId((string) $v)], ['knowledgegraph_logo' => 'file', 'knowledgegraph_logo_id' => 'number']);
                    self::settle($result, $k, SeoValue::urlEquals(self::setting('knowledgegraph_logo'), (string) $v), $where);
                    break;
                case 'default_social_image_url':
                    RankMathOptions::save('titles', ['open_graph_image' => (string) $v, 'open_graph_image_id' => self::attachmentId((string) $v)], ['open_graph_image' => 'file', 'open_graph_image_id' => 'number']);
                    self::settle($result, $k, SeoValue::urlEquals(self::setting('open_graph_image'), (string) $v), $where);
                    break;
                case 'home_title':
                case 'home_description':
                    if ($front['mode'] === 'posts') {
                        $key = $k === 'home_title' ? 'homepage_title' : 'homepage_description';
                        RankMathOptions::save('titles', [$key => (string) $v], [$key => $k === 'home_title' ? 'text' : 'textarea']);
                        self::settle($result, $k, SeoValue::text(self::setting($key)) === SeoValue::text($v), $where);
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
        $where = 'Rank Math';
        $others = [];
        foreach ($profiles as $friendly => $url) {
            if ($friendly === 'facebook') {
                RankMathOptions::save('titles', ['social_url_facebook' => (string) $url], ['social_url_facebook' => 'text']);
                self::settle($result, 'social_profiles.facebook', SeoValue::urlEquals(self::setting('social_url_facebook'), (string) $url), $where);
            } elseif ($friendly === 'twitter') {
                $handle = SocialProfiles::twitterHandle((string) $url);
                if ((string) $url !== '' && $handle === '') {
                    $result['not_verified'][] = ['field' => 'social_profiles.twitter', 'hint' => 'Rank Math stores the X account name, not a URL: pass https://x.com/<name>. Nothing was changed.'];
                    continue;
                }
                RankMathOptions::save('titles', ['twitter_author_names' => $handle], ['twitter_author_names' => 'text']);
                self::settle($result, 'social_profiles.twitter', self::setting('twitter_author_names') === $handle, $where);
            } else {
                $others[(string) $friendly] = (string) $url;
            }
        }
        if ($others === []) {
            return;
        }
        $list = implode("\n", SocialProfiles::apply(self::additionalProfiles(), $others));
        RankMathOptions::save('titles', ['social_additional_profiles' => $list], ['social_additional_profiles' => 'textarea']);
        $stored = SocialProfiles::named(self::additionalProfiles());
        foreach ($others as $friendly => $url) {
            self::settle($result, 'social_profiles.' . $friendly, SeoValue::urlEquals(isset($stored[$friendly]) ? $stored[$friendly] : '', $url), $where);
        }
    }
}
