<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\TextExtractor;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\LocalBusinessSchema;
use Divi5Mcp\Seo\Snapshots;

/** Site-wide All in One SEO settings (get/set/restore) and the site-wide audit. */
final class SiteSeoService
{
    const HISTORY = 'divi5_mcp_site_seo_history';
    const SCHEMA = ['searchAppearance', 'global', 'schema'];
    const PROFILES = ['social', 'profiles', 'urls'];
    /** friendly key => AIOSEO option name under social->profiles->urls */
    const SOCIAL = [
        'facebook' => 'facebookPageUrl', 'twitter' => 'twitterUrl', 'instagram' => 'instagramUrl', 'tiktok' => 'tiktokUrl',
        'pinterest' => 'pinterestUrl', 'youtube' => 'youtubeUrl', 'linkedin' => 'linkedinUrl', 'tumblr' => 'tumblrUrl',
        'yelp' => 'yelpPageUrl', 'soundcloud' => 'soundCloudUrl', 'wikipedia' => 'wikipediaUrl', 'myspace' => 'myspaceUrl',
        'google_places' => 'googlePlacesUrl', 'wordpress' => 'wordPressUrl', 'bluesky' => 'blueskyUrl', 'threads' => 'threadsUrl',
    ];
    const FIELDS = ['home_title', 'home_description', 'organization_name', 'organization_logo_id', 'social_profiles', 'default_social_image_id'];

    /** @return array{mode: string, post_id: int} */
    private static function front(): array
    {
        $id = (int) get_option('page_on_front');
        return get_option('show_on_front') === 'page' && $id > 0 && get_post($id) ? ['mode' => 'page', 'post_id' => $id] : ['mode' => 'posts', 'post_id' => 0];
    }

    /** @return array<string, mixed> */
    public static function get(): array
    {
        if (!AioseoOptions::available()) {
            return ['aioseo_active' => false, 'note' => SeoStore::MISSING];
        }
        $front = self::front();
        $chains = [];
        $read = static function (string $field, array $path) use (&$chains) {
            $r = AioseoOptions::read($path);
            $chains[$field] = $r['ok'] ? 'readable' : 'unreadable (chain ' . implode('->', $path) . ' not found: unverified for this plugin version)';
            return $r['ok'] && is_scalar($r['value']) ? (string) $r['value'] : null;
        };
        $title = null;
        $description = null;
        if ($front['mode'] === 'page') {
            try {
                $f = SeoStore::get($front['post_id']);
                $title = (string) $f['title'];
                $description = (string) $f['description'];
                $chains['home_title'] = $chains['home_description'] = 'per-post data of the front page';
            } catch (\Throwable $e) {
                $chains['home_title'] = $chains['home_description'] = 'unreadable';
            }
        } else {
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
            'aioseo_active' => true,
            'front_page' => $front,
            'home_title' => $title,
            'home_description' => $description,
            'organization_name' => $read('organization_name', array_merge(self::SCHEMA, ['organizationName'])),
            'organization_logo_url' => $read('organization_logo', array_merge(self::SCHEMA, ['organizationLogo'])),
            'social_profiles' => (object) $social,
            'default_social_image_url' => $read('default_social_image', ['social', 'facebook', 'general', 'defaultImagePosts']),
            'sitemap_enabled' => $sitemap['ok'] ? (bool) filter_var($sitemap['value'], FILTER_VALIDATE_BOOLEAN) : null,
            'chains' => (object) $chains,
            'note' => 'Values of "#smart_tags" (for example #site_title) are All in One SEO placeholders and are shown as stored.',
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function set(array $args): array
    {
        if (!AioseoOptions::available()) {
            throw new ToolException(SeoStore::MISSING);
        }
        $values = self::normalize($args);
        return self::apply($values, true);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed> internal keys: home_title, home_description, organization_name, organization_logo_url,
     *         default_social_image_url, social_profiles (friendly => url)
     * @throws ToolException
     */
    private static function normalize(array $args): array
    {
        $out = [];
        foreach (['home_title' => 200, 'home_description' => 500, 'organization_name' => 120] as $f => $max) {
            if (array_key_exists($f, $args) && $args[$f] !== null) {
                if (!is_string($args[$f])) {
                    throw new ToolException(sprintf('"%s" must be text.', $f));
                }
                $t = sanitize_text_field($args[$f]);
                if (mb_strlen($t, 'UTF-8') > $max) {
                    throw new ToolException(sprintf('"%s" is too long (maximum %d characters).', $f, $max));
                }
                $out[$f] = $t;
            }
        }
        foreach (['organization_logo_id' => 'organization_logo_url', 'default_social_image_id' => 'default_social_image_url'] as $f => $key) {
            if (array_key_exists($f, $args) && $args[$f] !== null) {
                if (!is_numeric($args[$f]) || (int) $args[$f] < 0) {
                    throw new ToolException(sprintf('"%s" must be the ID of an image in the media library (0 clears it).', $f));
                }
                $id = (int) $args[$f];
                if ($id === 0) {
                    $out[$key] = '';
                } else {
                    $url = wp_attachment_is_image($id) ? wp_get_attachment_url($id) : false;
                    if (!is_string($url) || $url === '') {
                        throw new ToolException(sprintf('"%s" (%d) is not an image in the media library. Use list_media or import_media.', $f, $id));
                    }
                    $out[$key] = $url;
                }
            }
        }
        if (array_key_exists('social_profiles', $args) && $args['social_profiles'] !== null) {
            $sp = is_object($args['social_profiles']) ? get_object_vars($args['social_profiles']) : $args['social_profiles'];
            if (!is_array($sp)) {
                throw new ToolException('"social_profiles" must be an object such as {"facebook": "https://facebook.com/page"}. Keys: ' . implode(', ', array_keys(self::SOCIAL)) . '.');
            }
            $map = [];
            foreach ($sp as $k => $url) {
                if (!isset(self::SOCIAL[(string) $k])) {
                    throw new ToolException(sprintf('Unknown social profile "%s". Keys: %s.', (string) $k, implode(', ', array_keys(self::SOCIAL))));
                }
                $u = is_string($url) ? trim($url) : '';
                if ($u !== '' && (preg_match('#^https?://#i', $u) !== 1 || filter_var($u, FILTER_VALIDATE_URL) === false)) {
                    throw new ToolException(sprintf('Social profile "%s" must be a full http(s) URL, or "" to clear it.', (string) $k));
                }
                $map[(string) $k] = $u;
            }
            $out['social_profiles'] = $map;
        }
        if (count($out) === 0) {
            throw new ToolException('Nothing to change: pass at least one of ' . implode(', ', self::FIELDS) . '.');
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function apply(array $values, bool $snapshot): array
    {
        $front = self::front();
        // state before, for the touched fields only
        $before = [];
        $current = self::get();
        foreach (array_keys($values) as $k) {
            if ($k === 'social_profiles') {
                $cur = isset($current['social_profiles']) ? get_object_vars($current['social_profiles']) : [];
                $b = [];
                $chainStates = isset($current['chains']) && is_object($current['chains']) ? get_object_vars($current['chains']) : [];
                foreach (array_keys($values['social_profiles']) as $friendly) {
                    $state = isset($chainStates['social_profiles.' . $friendly]) ? (string) $chainStates['social_profiles.' . $friendly] : '';
                    // A chain that could not be read is stored as null (not ''), so a restore does not clear a value it never saw.
                    $b[$friendly] = strpos($state, 'unreadable') === 0 ? null : (isset($cur[$friendly]) ? $cur[$friendly] : '');
                }
                $before[$k] = $b;
            } else {
                $map = ['organization_logo_url' => 'organization_logo_url', 'default_social_image_url' => 'default_social_image_url'];
                $field = isset($map[$k]) ? $map[$k] : $k;
                $before[$k] = isset($current[$field]) && is_string($current[$field]) ? $current[$field] : null;
            }
        }

        $saved = [];
        $verified = [];
        $notVerified = [];
        $chainWrites = []; // field => [path, value]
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

        // The snapshot goes in before the first write; it is taken out again when nothing was saved.
        $historyBefore = get_option(self::HISTORY, []);
        $snapshotIndex = null;
        if ($snapshot) {
            $user = wp_get_current_user();
            update_option(self::HISTORY, Snapshots::push(Snapshots::normalize($historyBefore), $before, gmdate('Y-m-d\TH:i:s\Z'), $user && $user->exists() ? (string) $user->user_login : ''), false);
            $snapshotIndex = 0;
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
        $postResult = null;
        if ($front['mode'] === 'page') {
            $args = [];
            foreach (['home_title' => 'title', 'home_description' => 'description'] as $k => $field) {
                if (array_key_exists($k, $values)) {
                    $args[$field] = $values[$k];
                }
            }
            if (count($args) > 0) {
                try {
                    $postResult = SeoStore::set($front['post_id'], $args);
                } catch (\Throwable $e) {
                    $postResult = null;
                    foreach (['home_title' => 'title', 'home_description' => 'description'] as $k => $field) {
                        if (array_key_exists($k, $values)) {
                            $notVerified[] = ['field' => $k, 'hint' => 'Saving the front page ' . $field . ' through All in One SEO failed (' . get_class($e) . '); check it with get_site_seo or set_seo on the front page (post ' . $front['post_id'] . ').'];
                        }
                    }
                }
                foreach ($postResult === null ? [] : ['home_title' => 'title', 'home_description' => 'description'] as $k => $field) {
                    if (array_key_exists($k, $values)) {
                        $ok = in_array($field, $postResult['stored_fields'], true) || in_array($field, $postResult['unchanged_fields'], true);
                        if ($ok) {
                            $saved[] = $k;
                            if (!empty($postResult['verified'])) {
                                $verified[] = $k;
                            }
                        } else {
                            $notVerified[] = ['field' => $k, 'hint' => 'All in One SEO did not store the front page ' . $field . '; see set_seo on the front page (post ' . $front['post_id'] . ').'];
                        }
                    }
                }
            }
        }
        if ($snapshot && count($saved) === 0) {
            update_option(self::HISTORY, $historyBefore, false);
            $snapshotIndex = null;
        }
        return [
            'saved' => $saved,
            'verified' => $verified,
            'not_verified' => $notVerified,
            'snapshot_index' => $snapshotIndex,
            'fields' => self::get(),
            'note' => 'Verified = the stored All in One SEO option holds the value after saving. Not verified fields were attempted through an unconfirmed option chain. Undo with restore_site_seo {index: 0}.',
        ];
    }

    /** @return array<string, mixed> */
    public static function restore(int $index): array
    {
        if (!AioseoOptions::available()) {
            throw new ToolException(SeoStore::MISSING);
        }
        try {
            $entry = Snapshots::entry(Snapshots::normalize(get_option(self::HISTORY, [])), $index);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        // Fields that were unreadable when the snapshot was taken hold null: they are skipped, not cleared.
        $data = Snapshots::dropUnreadable($entry['data']);
        if (count($data) === 0) {
            throw new ToolException(sprintf('History entry %d holds no readable values to restore (the option chains could not be read when it was taken).', $index));
        }
        $result = self::apply($data, true);
        $result['restored_index'] = $index;
        return $result;
    }

    // ------------------------------------------------------------------------------------------ audit

    /** @return array<string, mixed> */
    public static function audit(): array
    {
        $checks = [];
        $add = static function (string $id, string $status, string $message, string $fix) use (&$checks) {
            $checks[] = ['id' => $id, 'status' => $status, 'message' => $message, 'fix' => $fix];
        };
        $profile = LocalBusinessStore::get();
        $configured = LocalBusinessStore::isConfigured();
        $add('business_profile_exists', $configured ? 'pass' : 'fail', $configured ? 'A business profile exists.' : 'No business profile is stored, so no LocalBusiness schema is output.', $configured ? '' : 'Call set_business_profile with name, type, address and phone.');
        $missing = LocalBusinessSchema::missing($profile);
        $add('business_profile_complete', !$configured ? 'skipped' : (count($missing) === 0 ? 'pass' : 'warn'), !$configured ? 'No profile.' : (count($missing) === 0 ? 'The profile has name, type, address and phone.' : 'The profile lacks: ' . implode(', ', $missing) . '.'), count($missing) > 0 ? 'Call set_business_profile with ' . implode(', ', $missing) . '.' : '');
        if ($configured) {
            $wired = has_filter('aioseo_schema_output', [LocalBusinessOutput::class, 'filterGraph']) !== false;
            $addon = LocalBusinessOutput::addonActive();
            $add('schema_output', $addon ? 'skipped' : ($wired ? 'pass' : 'warn'), $addon ? 'The All in One SEO Local Business add-on appears active; this plugin does not add a second LocalBusiness node.' : ($wired ? 'The LocalBusiness node is output on ' . ((isset($profile['pages']) ? $profile['pages'] : 'front') === 'all' ? 'all pages.' : 'the front page.') : 'The schema hook is not registered on this request: the plugin wiring (FeatureBoot::boot) is not active.'), $wired || $addon ? '' : 'Activate the FeatureBoot wiring in the plugin.');
        }
        $add('nap_consistency', ...self::nap($profile, $configured));

        $site = AioseoOptions::available() ? self::get() : null;
        if ($site === null) {
            foreach (['front_title_set', 'front_description_set', 'social_image_set', 'sitemap_enabled'] as $id) {
                $add($id, 'skipped', 'All in One SEO is not active.', 'Install and activate All in One SEO.');
            }
        } else {
            $t = isset($site['home_title']) ? (string) $site['home_title'] : '';
            $d = isset($site['home_description']) ? (string) $site['home_description'] : '';
            $add('front_title_set', $t !== '' ? 'pass' : 'warn', $t !== '' ? 'The front page has an SEO title.' : 'The front page has no SEO title of its own.', $t !== '' ? '' : 'Call set_site_seo with home_title (30-60 characters).');
            $add('front_description_set', $d !== '' ? 'pass' : 'warn', $d !== '' ? 'The front page has a meta description.' : 'The front page has no meta description of its own.', $d !== '' ? '' : 'Call set_site_seo with home_description (120-160 characters).');
            $img = isset($site['default_social_image_url']) ? (string) $site['default_social_image_url'] : '';
            $add('social_image_set', $img !== '' ? 'pass' : 'warn', $img !== '' ? 'A default social share image is set.' : 'No default social share image is set.', $img !== '' ? '' : 'Call set_site_seo with default_social_image_id (see import_media).');
            $sm = isset($site['sitemap_enabled']) ? $site['sitemap_enabled'] : null;
            $add('sitemap_enabled', $sm === null ? 'skipped' : ($sm ? 'pass' : 'fail'), $sm === null ? 'The sitemap setting could not be read (unverified option chain).' : ($sm ? 'The XML sitemap is enabled.' : 'The XML sitemap is switched off.'), $sm === false ? 'Switch on the XML sitemap in the All in One SEO settings (this plugin does not change it).' : '');
        }
        $public = (int) get_option('blog_public', 1) === 1;
        $add('indexing_allowed', $public ? 'pass' : 'fail', $public ? 'Search engines may index the site.' : 'Settings > Reading blocks search engines (blog_public = 0).', $public ? '' : 'Untick "Discourage search engines" in WordPress Settings > Reading (this plugin does not change it).');
        $icon = function_exists('has_site_icon') && has_site_icon();
        $add('site_icon', $icon ? 'pass' : 'warn', $icon ? 'A site icon is set.' : 'No site icon is set.', $icon ? '' : 'Upload a square image of at least 512 px as the site icon (Settings > General or the Customizer).');
        $counts = ['pass' => 0, 'warn' => 0, 'fail' => 0, 'skipped' => 0];
        foreach ($checks as $c) {
            $counts[$c['status']]++;
        }
        return ['checks' => $checks, 'counts' => $counts, 'summary' => sprintf('%d pass, %d warn, %d fail, %d skipped.', $counts['pass'], $counts['warn'], $counts['fail'], $counts['skipped'])];
    }

    /**
     * @param array<string, mixed> $profile
     * @return array{0: string, 1: string, 2: string}
     */
    private static function nap(array $profile, bool $configured): array
    {
        if (!$configured) {
            return ['skipped', 'No business profile to compare with.', ''];
        }
        $texts = [];
        $sources = [];
        $front = self::front();
        if ($front['post_id'] > 0) {
            $texts[] = self::pageText($front['post_id']);
            $sources[] = 'front page';
        }
        $contact = get_page_by_path('contact');
        if ($contact instanceof \WP_Post) {
            $texts[] = self::pageText((int) $contact->ID);
            $sources[] = 'contact page';
        }
        if (count($texts) === 0) {
            return ['skipped', 'The front page is not a static page and there is no page with the slug "contact", so the text could not be compared.', ''];
        }
        $all = implode("\n", $texts);
        $digits = preg_replace('/\D/', '', $all);
        $problems = [];
        $phone = preg_replace('/\D/', '', isset($profile['phone']) ? (string) $profile['phone'] : '');
        if ($phone !== '' && strlen($phone) >= 8 && strpos((string) $digits, substr($phone, -8)) === false) {
            $problems[] = 'the phone number of the profile does not appear';
        }
        $postal = strtoupper(str_replace(' ', '', isset($profile['postal_code']) ? (string) $profile['postal_code'] : ''));
        if ($postal !== '' && strpos(strtoupper(str_replace(' ', '', $all)), $postal) === false) {
            $problems[] = 'the postal code of the profile does not appear';
        }
        $label = implode(' and ', $sources);
        return count($problems) === 0
            ? ['pass', 'Phone number and postal code of the profile appear in the text of the ' . $label . '.', '']
            : ['warn', 'In the text of the ' . $label . ' ' . implode(' and ', $problems) . '.', 'Show the same phone number and address as the profile on the page (update_module), or correct them with set_business_profile.'];
    }

    private static function pageText(int $postId): string
    {
        $post = get_post($postId);
        if (!$post) {
            return '';
        }
        try {
            return implode("\n", TextExtractor::texts(Layout::fromContent((string) $post->post_content)->roots()));
        } catch (\Throwable $e) {
            return wp_strip_all_tags((string) $post->post_content);
        }
    }
}
