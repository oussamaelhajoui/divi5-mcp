<?php
namespace Divi5Mcp\Wp\Forms;

use Divi5Mcp\Forms\AnalyticsRules;
use Divi5Mcp\Forms\FormAudit;
use Divi5Mcp\Forms\FormShape;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\RingBuffer;

/**
 * Detection of Gravity Forms and the calls into its documented PHP API (GFAPI, docs.gravityforms.com/api-functions).
 * Every method is checked before it is called, so an older or newer Gravity Forms gives a clear sentence, never a
 * fatal error. Also the snapshot rings the forms tools share.
 */
final class GravityForms
{
    const FORM_SNAPSHOTS = 'divi5_mcp_gf_form_snapshots';
    const FORM_SNAPSHOT_LIMIT = 30;
    const EMBED_POST_STATUSES = ['publish', 'private', 'draft', 'pending', 'future'];

    public static function active(): bool
    {
        return class_exists('GFAPI');
    }

    public static function version(): ?string
    {
        foreach (['GFForms', 'GFCommon'] as $class) {
            if (class_exists($class) && property_exists($class, 'version') && is_string($class::$version) && $class::$version !== '') {
                return $class::$version;
            }
        }
        return null;
    }

    public static function missingNote(): string
    {
        return 'Gravity Forms is not active on this site, so there are no forms to read or change. It is a paid plugin: the site owner installs and activates it in wp-admin > Plugins (it is not in the WordPress.org directory). For a simple contact form without it, use the Divi contact form module: get_design_example {"kind": "contact_form"}.';
    }

    /** @throws ToolException */
    public static function requireActive(): void
    {
        if (!self::active()) {
            throw new ToolException(self::missingNote());
        }
    }

    /** @throws ToolException when the installed Gravity Forms lacks the method */
    public static function need(string $method, string $class = 'GFAPI'): void
    {
        if (!class_exists($class) || !method_exists($class, $method)) {
            throw new ToolException(sprintf('The installed Gravity Forms%s has no %s::%s(), which this tool needs; nothing was changed. Do this step in wp-admin > Forms.', self::version() !== null ? ' ' . self::version() : '', $class, $method));
        }
    }

    public static function has(string $method, string $class = 'GFAPI'): bool
    {
        return class_exists($class) && method_exists($class, $method);
    }

    /** A form object with its fields as plain arrays (Gravity Forms returns GF_Field objects). */
    public static function plain($form): array
    {
        $form = is_array($form) ? $form : [];
        $form['fields'] = FormShape::fields($form);
        return $form;
    }

    /** @return array<int, array> every form that is not in the trash, active and inactive, by id */
    public static function forms(): array
    {
        self::requireActive();
        self::need('get_forms');
        $out = [];
        foreach ([true, false] as $active) {
            $forms = \GFAPI::get_forms($active, false);
            foreach (is_array($forms) ? $forms : [] as $form) {
                if (is_array($form) && isset($form['id'])) {
                    $out[(int) $form['id']] = self::plain($form);
                }
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** @throws ToolException when the form does not exist or is in the trash */
    public static function form($id): array
    {
        self::requireActive();
        self::need('get_form');
        if (!is_int($id) || $id < 1) {
            throw new ToolException('"form_id" must be the ID of a form (list_forms lists them).');
        }
        $form = \GFAPI::get_form($id);
        if (!is_array($form) || !empty($form['is_trash'])) {
            throw new ToolException(sprintf('Form %d does not exist%s. list_forms lists the forms.', $id, is_array($form) ? ' any more (it is in the trash; restore it in wp-admin > Forms > Trash)' : ''));
        }
        return self::plain($form);
    }

    /** Saves a complete form object. @throws ToolException with Gravity Forms' own message */
    public static function save(array $form, int $id): array
    {
        self::need('update_form');
        $result = \GFAPI::update_form($form, $id);
        if (is_wp_error($result)) {
            throw new ToolException('Gravity Forms refused the change: ' . $result->get_error_message());
        }
        return self::form($id);
    }

    /** Entries of one form with a status; -1 when Gravity Forms cannot count. */
    public static function countEntries(int $formId, string $status, array $criteria = []): int
    {
        if (!self::has('count_entries')) {
            return -1;
        }
        return (int) \GFAPI::count_entries($formId, ['status' => $status] + $criteria);
    }

    /** @return array<int, array> feeds of a form (every add-on, or one), active and inactive */
    public static function feeds(int $formId, ?string $addon = null): array
    {
        if (!self::has('get_feeds')) {
            return [];
        }
        $out = [];
        foreach ([true, false] as $active) {
            $feeds = \GFAPI::get_feeds(null, $formId, $addon, $active); // WP_Error when there are none
            foreach (is_array($feeds) ? $feeds : [] as $feed) {
                if (is_array($feed) && isset($feed['id'])) {
                    $out[(int) $feed['id']] = $feed;
                }
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** Whether reCAPTCHA or Turnstile keys are filled in (Gravity Forms core, or the reCAPTCHA / Turnstile add-ons). */
    public static function captchaConfigured(): array
    {
        $core = trim((string) get_option('rg_gforms_captcha_public_key', '')) !== '' && trim((string) get_option('rg_gforms_captcha_private_key', '')) !== '';
        $addon = function (string $slug): bool {
            $settings = get_option('gravityformsaddon_' . $slug . '_settings', []);
            $filled = 0;
            foreach (is_array($settings) ? $settings : [] as $key => $value) {
                if (preg_match('/(site_?key|secret)/i', (string) $key) && is_string($value) && trim($value) !== '') {
                    $filled++;
                }
            }
            return $filled >= 2;
        };
        return ['recaptcha_configured' => $core || $addon('gravityformsrecaptcha'), 'turnstile_configured' => $addon('gravityformsturnstile')];
    }

    public static function akismet(int $formId): bool
    {
        try {
            return self::has('akismet_enabled', 'GFCommon') && (bool) \GFCommon::akismet_enabled($formId);
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------------------------------------- add-on

    /** Version of the active Google Analytics Add-On, "" when active with an unknown version, null when not active. */
    public static function analyticsVersion(): ?string
    {
        $active = array_merge((array) get_option('active_plugins', []), is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', [])) : []);
        foreach ($active as $file) {
            if (strpos((string) $file, AnalyticsRules::SLUG . '/') === 0) {
                $path = WP_PLUGIN_DIR . '/' . $file;
                $data = is_file($path) ? get_file_data($path, ['Version' => 'Version']) : [];
                return (string) ($data['Version'] ?? '');
            }
        }
        return class_exists('GF_Google_Analytics') ? '' : null;
    }

    // ------------------------------------------------------------------------------------------------- embeds

    /**
     * Where forms are embedded: one query over post content (pages, posts, Theme Builder layouts; not widgets).
     *
     * @return array<int, array<int, array{post_id: int, title: string, type: string, status: string}>>|null form id => posts
     */
    public static function embeds(): ?array
    {
        global $wpdb;
        try {
            $statuses = "'" . implode("','", self::EMBED_POST_STATUSES) . "'";
            $rows = $wpdb->get_results(
                "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_status IN ({$statuses}) AND (post_content LIKE '%[gravityform%' OR post_content LIKE '%wp:gravityforms/form%') ORDER BY ID LIMIT 500",
                ARRAY_A
            );
            if (!is_array($rows)) {
                return null;
            }
            $out = [];
            foreach ($rows as $row) {
                foreach (FormAudit::embeddedFormIds((string) $row['post_content']) as $formId) {
                    $out[$formId][] = ['post_id' => (int) $row['ID'], 'title' => (string) $row['post_title'], 'type' => (string) $row['post_type'], 'status' => (string) $row['post_status']];
                }
            }
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------------------------------------- snapshots

    /** @return array<int, array> newest first */
    public static function history(string $option): array
    {
        $stored = get_option($option, []);
        return is_array($stored) ? array_values($stored) : [];
    }

    /** Keeps a state under a subject (a form id, or 0 for site-wide state). */
    public static function pushSnapshot(string $option, int $subject, array $state, string $source, int $limit = RingBuffer::LIMIT): void
    {
        $user = wp_get_current_user();
        $entry = ['subject' => $subject, 'state' => $state, 'time' => time(), 'user_login' => (string) $user->user_login, 'source' => $source];
        update_option($option, RingBuffer::push(self::history($option), $entry, $limit), false);
    }

    /** @return array<int, array> the snapshots of one subject, newest first */
    private static function ofSubject(string $option, int $subject): array
    {
        return array_values(array_filter(self::history($option), function ($entry) use ($subject) {
            return is_array($entry) && (int) ($entry['subject'] ?? -1) === $subject && is_array($entry['state'] ?? null);
        }));
    }

    /** @return array<int, array{index: int, time: string, user_login: string, source: string}> */
    public static function snapshotList(string $option, int $subject): array
    {
        $out = [];
        foreach (self::ofSubject($option, $subject) as $i => $entry) {
            $out[] = ['index' => $i, 'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC', 'user_login' => (string) ($entry['user_login'] ?? ''), 'source' => (string) ($entry['source'] ?? '')];
        }
        return $out;
    }

    /** @return array the snapshot state @throws ToolException */
    public static function snapshot(string $option, int $subject, $index, string $listTool): array
    {
        $list = self::ofSubject($option, $subject);
        if (!is_int($index) || $index < 0 || !isset($list[$index])) {
            throw new ToolException(sprintf('"index" must be a snapshot number (0 = newest); there are %d. %s lists them under "snapshots".', count($list), $listTool));
        }
        return $list[$index]['state'];
    }

    /** @throws ToolException */
    public static function assertHash($expected, string $actual, string $argument, string $readTool): void
    {
        if (!is_string($expected) || $expected === '') {
            throw new ToolException(sprintf('Pass %s (from your latest %s call), so an outdated view cannot overwrite newer changes. Current: %s.', $argument, $readTool, $actual));
        }
        if ($expected !== $actual) {
            throw new ToolException(sprintf('This changed since you read it (%s %s, now %s). Call %s again and retry.', $argument, $expected, $actual, $readTool));
        }
    }

    /** Cleans a text that may hold HTML for users who may not post unfiltered HTML. */
    public static function htmlCleaner(): ?callable
    {
        return current_user_can('unfiltered_html') ? null : 'wp_kses_post';
    }
}
