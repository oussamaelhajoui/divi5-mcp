<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\TextExtractor;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\LocalBusinessSchema;
use Divi5Mcp\Seo\SeoPluginChoice;
use Divi5Mcp\Seo\Snapshots;
use Divi5Mcp\Wp\Seo\AioseoBackend;
use Divi5Mcp\Wp\Seo\SeoPlugins;

/**
 * Site-wide SEO settings of the active SEO plugin (get/set/restore) and the site-wide audit. What is read and
 * written is the same for All in One SEO, Yoast SEO and Rank Math; where it is stored is up to the plugin's backend.
 */
final class SiteSeoService
{
    const HISTORY = 'divi5_mcp_site_seo_history';
    /** Social profile keys of All in One SEO; the other plugins have their own list (SeoBackend::socialKeys()). */
    const SOCIAL = AioseoBackend::SOCIAL;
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
        $backend = SeoPlugins::backend();
        if ($backend === null) {
            return ['aioseo_active' => false, 'seo_plugin' => SeoPlugins::field(), 'note' => SeoPlugins::missing()];
        }
        $front = self::front();
        try {
            $site = $backend->siteRead($front);
        } catch (\Throwable $e) {
            error_log('divi5-mcp SiteSeoService read: ' . get_class($e));
            throw new ToolException('The site-wide settings of ' . SeoPlugins::name() . ' could not be read.');
        }
        $chains = isset($site['chains']) && is_array($site['chains']) ? $site['chains'] : [];
        $title = isset($site['home_title']) ? $site['home_title'] : null;
        $description = isset($site['home_description']) ? $site['home_description'] : null;
        if ($front['mode'] === 'page') {
            try {
                $f = SeoStore::get($front['post_id']);
                $title = (string) $f['title'];
                $description = (string) $f['description'];
                $chains['home_title'] = $chains['home_description'] = 'per-post data of the front page';
            } catch (\Throwable $e) {
                $title = $description = null;
                $chains['home_title'] = $chains['home_description'] = 'unreadable';
            }
        }
        $out = [
            'aioseo_active' => $backend->id() === SeoPluginChoice::AIOSEO,
            'seo_plugin' => SeoPlugins::field(),
            'front_page' => $front,
            'home_title' => $title,
            'home_description' => $description,
            'organization_name' => isset($site['organization_name']) ? $site['organization_name'] : null,
            'organization_logo_url' => isset($site['organization_logo_url']) ? $site['organization_logo_url'] : null,
            'social_profiles' => (object) (isset($site['social_profiles']) && is_array($site['social_profiles']) ? $site['social_profiles'] : []),
            'social_profile_keys' => $backend->socialKeys(),
            'default_social_image_url' => isset($site['default_social_image_url']) ? $site['default_social_image_url'] : null,
            'sitemap_enabled' => isset($site['sitemap_enabled']) ? $site['sitemap_enabled'] : null,
            'chains' => (object) $chains,
            'note' => isset($site['note']) ? (string) $site['note'] : '',
        ];
        if (isset($site['warnings']) && is_array($site['warnings']) && $site['warnings'] !== []) {
            $out['warnings'] = array_values($site['warnings']);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function set(array $args): array
    {
        $backend = SeoPlugins::requireBackend();
        $values = self::normalize($args, $backend->socialKeys());
        return self::apply($values, true);
    }

    /**
     * @param array<string, mixed> $args
     * @param string[] $socialKeys social profile keys of the active plugin
     * @return array<string, mixed> internal keys: home_title, home_description, organization_name, organization_logo_url,
     *         default_social_image_url, social_profiles (friendly => url)
     * @throws ToolException
     */
    private static function normalize(array $args, array $socialKeys): array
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
                throw new ToolException('"social_profiles" must be an object such as {"facebook": "https://facebook.com/page"}. Keys: ' . implode(', ', $socialKeys) . '.');
            }
            $map = [];
            foreach ($sp as $k => $url) {
                if (!in_array((string) $k, $socialKeys, true)) {
                    throw new ToolException(sprintf('Unknown social profile "%s". Keys: %s.', (string) $k, implode(', ', $socialKeys)));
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
        $backend = SeoPlugins::requireBackend();
        $plugin = SeoPlugins::name();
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
                $before[$k] = isset($current[$k]) && is_string($current[$k]) ? $current[$k] : null;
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

        try {
            $written = $backend->siteWrite($values, $front);
        } catch (\Throwable $e) {
            error_log('divi5-mcp SiteSeoService write: ' . get_class($e));
            $written = ['saved' => [], 'verified' => [], 'not_verified' => [['field' => 'all', 'hint' => $plugin . ' raised an error while saving (' . get_class($e) . '); call get_site_seo to see what is stored.']]];
        }
        $saved = $written['saved'];
        $verified = $written['verified'];
        $notVerified = $written['not_verified'];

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
                            $notVerified[] = ['field' => $k, 'hint' => 'Saving the front page ' . $field . ' through ' . $plugin . ' failed (' . get_class($e) . '); check it with get_site_seo or set_seo on the front page (post ' . $front['post_id'] . ').'];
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
                            $notVerified[] = ['field' => $k, 'hint' => $plugin . ' did not store the front page ' . $field . '; see set_seo on the front page (post ' . $front['post_id'] . ').'];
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
            'note' => 'Verified = the stored ' . $plugin . ' option holds the value after saving. Not verified fields could not be confirmed after saving; read their hint. Undo with restore_site_seo {index: 0}.',
        ];
    }

    /** @return array<string, mixed> */
    public static function restore(int $index): array
    {
        $backend = SeoPlugins::requireBackend();
        try {
            $entry = Snapshots::entry(Snapshots::normalize(get_option(self::HISTORY, [])), $index);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        // Fields that were unreadable when the snapshot was taken hold null: they are skipped, not cleared.
        $data = Snapshots::dropUnreadable($entry['data']);
        // A snapshot taken with another SEO plugin can name social profiles this plugin does not have.
        if (isset($data['social_profiles']) && is_array($data['social_profiles'])) {
            $data['social_profiles'] = array_intersect_key($data['social_profiles'], array_flip($backend->socialKeys()));
            if ($data['social_profiles'] === []) {
                unset($data['social_profiles']);
            }
        }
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

        $backend = SeoPlugins::backend();
        $detected = SeoPlugins::detect();
        if ($detected['conflict']) {
            $add('single_seo_plugin', 'fail', (string) $detected['warning'], 'Deactivate all but one SEO plugin (deactivate_plugin, or wp-admin > Plugins).');
        }
        $site = null;
        if ($backend !== null) {
            try {
                $site = self::get();
            } catch (\Throwable $e) {
                $site = null;
            }
        }
        if ($backend === null || $site === null) {
            foreach (['front_title_set', 'front_description_set', 'social_image_set', 'sitemap_enabled'] as $id) {
                $add($id, 'skipped', $backend === null ? ($detected['id'] === null ? SeoPluginChoice::MISSING_SHORT . '.' : SeoPlugins::missing()) : 'The site-wide settings of ' . $detected['name'] . ' could not be read.', $backend === null ? ($detected['id'] === null ? 'Install and activate All in One SEO, Yoast SEO or Rank Math.' : 'Ask the owner to finish the setup of ' . $detected['name'] . ' in wp-admin.') : 'Check the settings in wp-admin (' . $backend->screens()['settings_screen'] . ').');
            }
        } else {
            $screens = $backend->screens();
            $t = isset($site['home_title']) ? (string) $site['home_title'] : '';
            $d = isset($site['home_description']) ? (string) $site['home_description'] : '';
            $add('front_title_set', $t !== '' ? 'pass' : 'warn', $t !== '' ? 'The front page has an SEO title.' : 'The front page has no SEO title of its own.', $t !== '' ? '' : 'Call set_site_seo with home_title (30-60 characters).');
            $add('front_description_set', $d !== '' ? 'pass' : 'warn', $d !== '' ? 'The front page has a meta description.' : 'The front page has no meta description of its own.', $d !== '' ? '' : 'Call set_site_seo with home_description (120-160 characters).');
            $img = isset($site['default_social_image_url']) ? (string) $site['default_social_image_url'] : '';
            $add('social_image_set', $img !== '' ? 'pass' : 'warn', $img !== '' ? 'A default social share image is set.' : 'No default social share image is set.', $img !== '' ? '' : 'Call set_site_seo with default_social_image_id (see import_media).');
            foreach (isset($site['warnings']) ? $site['warnings'] : [] as $warning) {
                $add('organization_schema', 'warn', (string) $warning, 'Call set_site_seo with organization_name and organization_logo_id (import_media for the logo).');
            }
            $sm = isset($site['sitemap_enabled']) ? $site['sitemap_enabled'] : null;
            $add('sitemap_enabled', $sm === null ? 'skipped' : ($sm ? 'pass' : 'fail'), $sm === null ? 'The sitemap setting could not be read.' : ($sm ? 'The XML sitemap is enabled.' : 'The XML sitemap is switched off.'), $sm === false ? $screens['sitemap_fix'] : '');
        }
        $public = (int) get_option('blog_public', 1) === 1;
        $add('indexing_allowed', $public ? 'pass' : 'fail', $public ? 'Search engines may index the site.' : 'Settings > Reading blocks search engines (blog_public = 0).', $public ? '' : 'Untick "Discourage search engines" in WordPress Settings > Reading (this plugin does not change it).');
        $icon = function_exists('has_site_icon') && has_site_icon();
        $add('site_icon', $icon ? 'pass' : 'warn', $icon ? 'A site icon is set.' : 'No site icon is set.', $icon ? '' : 'Upload a square image of at least 512 px as the site icon (Settings > General or the Customizer).');
        $counts = ['pass' => 0, 'warn' => 0, 'fail' => 0, 'skipped' => 0];
        foreach ($checks as $c) {
            $counts[$c['status']]++;
        }
        return ['seo_plugin' => SeoPlugins::field(), 'checks' => $checks, 'counts' => $counts, 'summary' => sprintf('%d pass, %d warn, %d fail, %d skipped.', $counts['pass'], $counts['warn'], $counts['fail'], $counts['skipped'])];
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
