<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\IconRules;
use Divi5Mcp\Site\RingBuffer;

/** Reads and writes title, tagline, site icon, logo and front page, with a snapshot history (option, 10 entries). */
final class SiteIdentity
{
    const HISTORY = 'divi5_mcp_identity_history';
    const KEYS = ['title', 'tagline', 'site_icon', 'custom_logo', 'divi_logo', 'show_on_front', 'page_on_front', 'page_for_posts'];

    /** @return mixed */
    public static function value(string $key)
    {
        switch ($key) {
            case 'title':
                return self::plainText((string) get_option('blogname', ''));
            case 'tagline':
                return self::plainText((string) get_option('blogdescription', ''));
            case 'site_icon':
                return (int) get_option('site_icon', 0);
            case 'custom_logo':
                return (int) get_theme_mod('custom_logo', 0);
            case 'divi_logo':
                return self::diviLogo();
            case 'show_on_front':
                return (string) get_option('show_on_front', 'posts');
            case 'page_on_front':
                return (int) get_option('page_on_front', 0);
            case 'page_for_posts':
                return (int) get_option('page_for_posts', 0);
        }
        return null;
    }

    /**
     * WordPress stores blogname and blogdescription HTML-escaped (sanitize_option runs esc_html on them), so the raw option
     * of the title Tom's "Q" & Co is Tom&#039;s &quot;Q&quot; &amp; Co. The tool works with the plain text: the stored
     * value is decoded here, which also makes "did it change?" compare like with like (update_option escapes again).
     */
    private static function plainText(string $stored): string
    {
        return wp_specialchars_decode($stored, ENT_QUOTES);
    }

    /** True when Divi's theme options are there to hold a logo: its helper function or an existing et_divi option. */
    public static function diviPresent(): bool
    {
        return function_exists('et_update_option') || is_array(get_option('et_divi'));
    }

    public static function diviLogo(): string
    {
        try {
            $o = get_option('et_divi');
            return is_array($o) && isset($o['divi_logo']) && is_string($o['divi_logo']) ? $o['divi_logo'] : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** @param mixed $v */
    private static function put(string $key, $v): void
    {
        switch ($key) {
            case 'title':
                // update_option expects unslashed data (sanitize_option escapes it for HTML itself).
                update_option('blogname', (string) $v);
                break;
            case 'tagline':
                update_option('blogdescription', (string) $v);
                break;
            case 'site_icon':
                (int) $v > 0 ? update_option('site_icon', (int) $v) : delete_option('site_icon');
                break;
            case 'custom_logo':
                if ((int) $v > 0) {
                    set_theme_mod('custom_logo', (int) $v);
                } else {
                    remove_theme_mod('custom_logo');
                    // Block themes mirror the logo in the option site_logo (core keeps it when the last theme mod goes).
                    if (get_option('site_logo') !== false) {
                        delete_option('site_logo');
                    }
                }
                break;
            case 'divi_logo':
                if (function_exists('et_update_option')) {
                    et_update_option('divi_logo', (string) $v);
                } else {
                    // Never create the et_divi option on a site without Divi: only an existing one is updated.
                    $o = get_option('et_divi');
                    if (is_array($o)) {
                        $o['divi_logo'] = (string) $v;
                        update_option('et_divi', $o);
                    }
                }
                break;
            case 'show_on_front':
                update_option('show_on_front', $v === 'page' ? 'page' : 'posts');
                break;
            case 'page_on_front':
            case 'page_for_posts':
                update_option($key, (int) $v);
                break;
        }
    }

    /** @param string[] $keys the keys the write is about to change */
    public static function snapshot(string $action, array $keys): void
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = self::value($key);
        }
        $user = wp_get_current_user();
        $entry = ['time' => gmdate('c'), 'user' => $user && $user->exists() ? (string) $user->user_login : '', 'action' => $action, 'values' => $values];
        $history = get_option(self::HISTORY, []);
        update_option(self::HISTORY, RingBuffer::push(is_array($history) ? $history : [], $entry), false);
    }

    /** @param array<string, mixed> $changes key => new value; the previous values are snapshotted first */
    public static function apply(string $action, array $changes): void
    {
        $changed = [];
        foreach ($changes as $key => $v) {
            if (self::value((string) $key) !== $v) {
                $changed[(string) $key] = $v;
            }
        }
        if ($changed === []) {
            return;
        }
        self::snapshot($action, array_keys($changed));
        foreach ($changed as $key => $v) {
            self::put($key, $v);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public static function history(): array
    {
        $h = get_option(self::HISTORY, []);
        return is_array($h) ? array_values($h) : [];
    }

    /**
     * Puts a snapshot back. Every value is checked again first (the page, attachment or URL may be gone or may have changed
     * since); an invalid entry is skipped with a warning and the rest is restored.
     *
     * @param string[] $warnings
     * @return array<string, mixed> the values put back
     */
    public static function restore(int $index, array &$warnings = []): array
    {
        $entry = RingBuffer::get(self::history(), $index);
        if ($entry === null || !isset($entry['values']) || !is_array($entry['values'])) {
            throw new ToolException(sprintf('No snapshot with index %d. get_site_identity lists the history (index 0 is the newest, at most %d).', $index, RingBuffer::LIMIT));
        }
        $values = [];
        foreach ($entry['values'] as $key => $v) {
            $key = (string) $key;
            if (!in_array($key, self::KEYS, true)) {
                $warnings[] = sprintf('Skipped "%s": not a known identity field.', $key);
                continue;
            }
            $problem = self::restoreProblem($key, $v);
            if ($problem !== null) {
                $warnings[] = sprintf('Skipped "%s" while restoring: %s.', $key, $problem);
                continue;
            }
            $values[$key] = $v;
        }
        if (isset($values['show_on_front']) && $values['show_on_front'] === 'page' && array_key_exists('page_on_front', $entry['values']) && !array_key_exists('page_on_front', $values)) {
            unset($values['show_on_front']);
            $warnings[] = 'Skipped "show_on_front" while restoring: the static front page of that snapshot is no longer valid.';
        }
        self::apply('restore', $values);
        return $values;
    }

    /**
     * @param mixed $v
     * @return string|null why a snapshot value cannot be put back, null when it is fine
     */
    private static function restoreProblem(string $key, $v): ?string
    {
        switch ($key) {
            case 'title':
                return is_string($v) && trim($v) !== '' ? null : 'the stored title is empty';
            case 'tagline':
                return is_string($v) ? null : 'the stored tagline is not text';
            case 'site_icon':
            case 'custom_logo':
                if (!is_int($v) || $v < 0) {
                    return 'the stored value is not an attachment id';
                }
                if ($v === 0) {
                    return null;
                }
                $a = self::attachment($v);
                if ($a === null) {
                    return sprintf('attachment %d no longer exists', $v);
                }
                return $key === 'site_icon' ? IconRules::iconProblem($a['mime'], $a['width'], $a['height']) : IconRules::logoProblem($a['mime']);
            case 'divi_logo':
                if (!is_string($v)) {
                    return 'the stored logo URL is not text';
                }
                if (!self::diviPresent()) {
                    return 'Divi\'s theme options are not available on this site';
                }
                return $v === '' || IconRules::sameSiteUrl($v, home_url('/')) !== null ? null : 'the stored logo URL is not on this site';
            case 'show_on_front':
                return $v === 'page' || $v === 'posts' ? null : 'the stored value is not "page" or "posts"';
            case 'page_on_front':
            case 'page_for_posts':
                if (!is_int($v) || $v < 0) {
                    return 'the stored value is not a page id';
                }
                try {
                    self::pageId($v, $key);
                } catch (ToolException $e) {
                    return rtrim($e->getMessage(), '.');
                }
                return null;
        }
        return 'unknown field';
    }

    /** @return array{id: int, url: string, width: int, height: int, mime: string}|null */
    public static function attachment(int $id): ?array
    {
        if ($id <= 0 || get_post_type($id) !== 'attachment') {
            return null;
        }
        $meta = wp_get_attachment_metadata($id);
        $w = is_array($meta) && isset($meta['width']) ? (int) $meta['width'] : 0;
        $h = is_array($meta) && isset($meta['height']) ? (int) $meta['height'] : 0;
        if (($w <= 0 || $h <= 0)) {
            $file = get_attached_file($id);
            $info = is_string($file) && is_file($file) ? @getimagesize($file) : false;
            if (is_array($info)) {
                $w = (int) $info[0];
                $h = (int) $info[1];
            }
        }
        return ['id' => $id, 'url' => (string) wp_get_attachment_url($id), 'width' => $w, 'height' => $h, 'mime' => (string) get_post_mime_type($id)];
    }

    /** @return array<string, mixed> */
    public static function read(): array
    {
        $icon = self::attachment((int) self::value('site_icon'));
        $logo = self::attachment((int) self::value('custom_logo'));
        $supports = (bool) get_theme_support('custom-logo');
        $divi = self::diviLogo();
        $theme = wp_get_theme();
        $isDivi = stripos((string) $theme->get_template(), 'divi') === 0;
        if ($isDivi && $divi !== '') {
            $note = 'The Divi theme option divi_logo is set; the default Divi header uses it. A header built in the Theme Builder uses the logo module placed there. Which one is shown is unverified.';
        } elseif ($supports) {
            $note = 'The active theme supports a custom logo (custom_logo). Whether it prints it depends on the theme or header template: unverified.';
        } else {
            $note = 'Unverified: the active theme does not declare custom-logo support and no Divi logo option is set.';
        }
        $front = (string) self::value('show_on_front');
        $title = static function (int $id): ?string {
            return $id > 0 && get_post($id) ? (string) get_the_title($id) : null;
        };
        return [
            'title' => self::value('title'),
            'tagline' => self::value('tagline'),
            'site_icon' => $icon === null ? null : $icon + ['url_512' => (string) get_site_icon_url(512)],
            'custom_logo' => $logo,
            'theme_supports_custom_logo' => $supports,
            'divi_logo_url' => $divi !== '' ? $divi : null,
            'logo_in_use_note' => $note,
            'front_page' => [
                'mode' => $front === 'page' ? 'page' : 'posts',
                'front_page_id' => (int) self::value('page_on_front'),
                'front_page_title' => $title((int) self::value('page_on_front')),
                'posts_page_id' => (int) self::value('page_for_posts'),
                'posts_page_title' => $title((int) self::value('page_for_posts')),
            ],
            'permalink_structure' => (string) get_option('permalink_structure', ''),
            'history' => array_map(static function (array $e): array {
                return ['time' => $e['time'] ?? '', 'user' => $e['user'] ?? '', 'action' => $e['action'] ?? '', 'fields' => array_keys(is_array($e['values'] ?? null) ? $e['values'] : [])];
            }, self::history()),
        ];
    }

    /** @return int the validated page id */
    public static function pageId($value, string $label): int
    {
        $id = is_numeric($value) ? (int) $value : -1;
        if ($id === 0) {
            return 0;
        }
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || $post->post_type !== 'page' || $post->post_status !== 'publish') {
            throw new ToolException(sprintf('"%s" must be the ID of a published page (post type page); %s is not. Use list_content to find page IDs.', $label, is_numeric($value) ? (string) $id : 'that value'));
        }
        if (!current_user_can('edit_post', $id)) {
            throw new ToolException(sprintf('You may not edit page %d, so it cannot be used as "%s".', $id, $label));
        }
        return $id;
    }
}
