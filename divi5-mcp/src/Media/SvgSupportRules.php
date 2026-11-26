<?php
namespace Divi5Mcp\Media;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;

/**
 * Settings of the "SVG Support" plugin (svg-support, option bodhi_svgs_settings), pure: no WordPress calls.
 *
 * How the plugin stores them (read from its source, 2.6.4): its settings form posts a checkbox as "on" (skip_nested_svg
 * as "1") and leaves an unchecked one out; the two role pickers post a list of role slugs and are stored as ["none"]
 * when empty; sanitize_svg_front_end is stored as false when off. Uploads are always sanitised except for the roles
 * in sanitize_on_upload_roles, so "sanitisation off" means a role in that list.
 */
final class SvgSupportRules
{
    const OPTION = 'bodhi_svgs_settings';
    const DEFAULT_CLASS = 'style-svg';

    /** Tool key => [plugin key, type (roles | bool | text), what it does, recommended value, why]. */
    const SETTINGS = [
        'upload_roles' => ['restrict', 'roles', 'User roles that may upload SVG files (they also need the upload_files capability). Empty: nobody.', ['administrator'], 'Only administrators: an SVG can carry script, so only fully trusted users should upload them.'],
        'unsanitized_upload_roles' => ['sanitize_on_upload_roles', 'roles', 'User roles whose SVG uploads are stored WITHOUT sanitising. Empty: every upload is sanitised.', [], 'Empty: sanitise every upload.'],
        'sanitize_front_end' => ['sanitize_svg_front_end', 'bool', 'Sanitises SVGs in the browser (DOMPurify) before they are rendered inline. Only used in advanced mode.', true, 'Keep on: inline SVG runs in the page, so an unsanitised file can run script there.'],
        'minify' => ['minify_svg', 'bool', 'Minifies SVG files on upload.', null, 'Optional; smaller files.'],
        'frontend_css' => ['frontend_css', 'bool', 'Loads a very small style sheet that helps SVG attachments display.', null, 'Optional.'],
        'advanced_mode' => ['advanced_mode', 'bool', 'Switches on inline rendering: <img> tags with the target class are replaced by the SVG markup, so CSS and JS can style its parts. Adds a script to every page.', null, 'Only when inline SVG styling or animation is really needed; Divi shows SVG images fine without it.'],
        'css_target_class' => ['css_target', 'text', 'CSS class that marks an <img> for inline rendering (advanced mode). Empty: "style-svg".', null, 'Leave empty unless the site already uses another class.'],
        'skip_nested_svg' => ['skip_nested_svg', 'bool', 'Advanced mode: only the first SVG in a target container is rendered inline.', null, 'Optional.'],
        'js_in_footer' => ['js_foot_choice', 'bool', 'Advanced mode: loads the script before </body> instead of in the head.', null, 'Optional; the theme must call wp_footer() (Divi does).'],
        'use_vanilla_js' => ['use_vanilla_js', 'bool', 'Advanced mode: uses the script without jQuery.', null, 'Optional.'],
        'use_expanded_js' => ['use_expanded_js', 'bool', 'Advanced mode: loads the readable script instead of the minified one.', false, 'Off, unless a cache plugin minifies scripts itself.'],
        'force_inline_svg' => ['force_inline_svg', 'bool', 'Advanced mode (legacy): renders EVERY SVG image on the site inline.', false, 'Off: it changes every SVG image and makes each one run in the page.'],
        'auto_insert_class' => ['auto_insert_class', 'bool', 'Classic Editor only (legacy): adds the target class when an SVG is inserted into a post.', null, 'Not used by Divi.'],
        'delete_data_on_uninstall' => ['del_plugin_data', 'bool', 'Removes the plugin\'s settings and metadata when it is deleted.', null, 'Optional.'],
    ];

    /** Why a weaker setting is dangerous; shown in refusals and in the confirmation preview. */
    const WHY_DANGEROUS = 'An SVG file is a document that can carry JavaScript. An unsanitised SVG in the media library runs in the browser of everyone who opens it on this site, also an administrator (stored XSS): it can take over their session. So uploads stay limited to administrators and every upload is sanitised.';

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::SETTINGS);
    }

    /**
     * The plugin's option as tool values.
     *
     * @param mixed $option
     * @return array<string, mixed>
     */
    public static function fromOption($option): array
    {
        $option = is_array($option) ? $option : [];
        $out = [];
        foreach (self::SETTINGS as $key => $def) {
            $value = $option[$def[0]] ?? null;
            if ($def[1] === 'roles') {
                $out[$key] = self::roleList($value);
            } elseif ($def[1] === 'text') {
                $out[$key] = is_string($value) ? $value : '';
            } elseif ($key === 'sanitize_front_end' || $key === 'minify') {
                $out[$key] = $value === 'on';
            } else {
                $out[$key] = !empty($value);
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return string[] sorted, without the plugin's "none" marker
     */
    private static function roleList($value): array
    {
        $roles = [];
        foreach ((array) $value as $role) {
            if (is_string($role) && $role !== '' && $role !== 'none' && $role !== 'on') {
                $roles[] = $role;
            }
        }
        $roles = array_values(array_unique($roles));
        sort($roles, SORT_STRING);
        return $roles;
    }

    /**
     * What the plugin's settings form posts for these values (before its own sanitize callback).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function formPost(array $values): array
    {
        $post = [];
        foreach (self::SETTINGS as $key => $def) {
            $value = $values[$key] ?? null;
            if ($def[1] === 'roles') {
                if (is_array($value) && $value !== []) {
                    $post[$def[0]] = array_values($value);
                }
            } elseif ($def[1] === 'text') {
                $post[$def[0]] = is_string($value) ? $value : '';
            } elseif (!empty($value)) {
                $post[$def[0]] = $key === 'skip_nested_svg' ? '1' : 'on';
            }
        }
        return $post;
    }

    /**
     * The plugin's own sanitize callback (bodhi_svgs_settings_sanitize), for when it cannot be called and for tests.
     * The css_target cleaning (sanitize_text_field, esc_attr) is left out: validate() only lets a plain class through.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function sanitizeLikePlugin(array $post): array
    {
        if (!isset($post['sanitize_svg_front_end']) || $post['sanitize_svg_front_end'] !== 'on') {
            $post['sanitize_svg_front_end'] = false;
        }
        $post['sanitize_on_upload_roles'] = isset($post['sanitize_on_upload_roles']) ? (array) $post['sanitize_on_upload_roles'] : ['none'];
        $post['restrict'] = isset($post['restrict']) ? (array) $post['restrict'] : ['none'];
        return $post;
    }

    /**
     * @param mixed $changes
     * @param string[] $knownRoles role slugs of the site
     * @return array<string, mixed> validated values by tool key
     * @throws ToolException
     */
    public static function validate($changes, array $knownRoles): array
    {
        if ($changes instanceof \stdClass) {
            $changes = (array) $changes;
        }
        if (!is_array($changes) || $changes === []) {
            throw new ToolException('"changes" must be an object {setting: value}. Settings: ' . implode(', ', self::keys()) . '.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset(self::SETTINGS[$key])) {
                throw new ToolException(sprintf('Unknown setting "%s". Settings: %s.', $key, implode(', ', self::keys())));
            }
            $type = self::SETTINGS[$key][1];
            if ($type === 'roles') {
                if (!is_array($value) || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
                    throw new ToolException(sprintf('"%s" must be a list of role slugs, for example ["administrator"] ([] for none).', $key));
                }
                $roles = [];
                foreach ($value as $role) {
                    if (!is_string($role) || !in_array($role, $knownRoles, true)) {
                        throw new ToolException(sprintf('"%s": %s is not a role on this site. Roles: %s.', $key, is_string($role) ? '"' . $role . '"' : 'that value', implode(', ', $knownRoles)));
                    }
                    $roles[] = $role;
                }
                $roles = array_values(array_unique($roles));
                sort($roles, SORT_STRING);
                $out[$key] = $roles;
            } elseif ($type === 'text') {
                if (!is_string($value) || ($value !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/', $value) !== 1)) {
                    throw new ToolException(sprintf('"%s" must be one CSS class name without the dot (letters, digits, "-" and "_", at most 64 characters), or "" for the default "%s".', $key, self::DEFAULT_CLASS));
                }
                $out[$key] = $value;
            } else {
                $out[$key] = StrictFlag::parse($value, $key);
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $changes
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $before, array $changes): array
    {
        $diff = [];
        foreach ($changes as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $diff[$key] = ['from' => $before[$key] ?? null, 'to' => $value];
            }
        }
        return $diff;
    }

    /**
     * The changes that make SVG uploads less safe, with the reason: a role that skips sanitising, a role other than
     * administrator that may upload, front-end sanitising off. Changes in the safe direction are never listed.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $changes
     * @return array<string, string> setting => reason
     */
    public static function weakening(array $before, array $changes): array
    {
        $out = [];
        if (array_key_exists('unsanitized_upload_roles', $changes)) {
            $added = array_values(array_diff((array) $changes['unsanitized_upload_roles'], (array) ($before['unsanitized_upload_roles'] ?? [])));
            if ($added !== []) {
                $out['unsanitized_upload_roles'] = 'SVG uploads by ' . implode(', ', $added) . ' would be stored without sanitising: a script in such a file stays in it.';
            }
        }
        if (array_key_exists('upload_roles', $changes)) {
            $added = array_values(array_diff((array) $changes['upload_roles'], (array) ($before['upload_roles'] ?? []), ['administrator']));
            if ($added !== []) {
                $out['upload_roles'] = 'Users with the role ' . implode(', ', $added) . ' (not administrators) could upload SVG files.';
            }
        }
        if (array_key_exists('sanitize_front_end', $changes) && $changes['sanitize_front_end'] === false && ($before['sanitize_front_end'] ?? false) === true) {
            $out['sanitize_front_end'] = 'SVGs rendered inline would no longer be sanitised in the browser.';
        }
        return $out;
    }

    /**
     * What is weak in the current settings (for the audit).
     *
     * @param array<string, mixed> $values
     * @return string[]
     */
    public static function weakNow(array $values): array
    {
        $out = [];
        $skip = (array) ($values['unsanitized_upload_roles'] ?? []);
        if ($skip !== []) {
            $out[] = 'SVG uploads by these roles are NOT sanitised: ' . implode(', ', $skip) . '.';
        }
        $others = array_values(array_diff((array) ($values['upload_roles'] ?? []), ['administrator']));
        if ($others !== []) {
            $out[] = 'Roles other than administrator may upload SVG files: ' . implode(', ', $others) . '.';
        }
        if (!empty($values['advanced_mode']) && empty($values['sanitize_front_end'])) {
            $out[] = 'Advanced mode renders SVGs inline while front-end sanitising is off.';
        }
        if (!empty($values['advanced_mode']) && !empty($values['force_inline_svg'])) {
            $out[] = 'Force inline SVG is on: every SVG image runs inline in the page.';
        }
        return $out;
    }

    /** @param array<string, mixed> $values */
    public static function hash(array $values): string
    {
        $clean = [];
        foreach (self::keys() as $key) {
            $clean[$key] = $values[$key] ?? null;
        }
        return substr(hash('sha256', (string) json_encode($clean)), 0, 16);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, array<string, mixed>>
     */
    public static function describe(array $values): array
    {
        $out = [];
        foreach (self::SETTINGS as $key => $def) {
            $entry = ['value' => $values[$key] ?? null, 'what' => $def[2]];
            if ($def[3] !== null) {
                $entry['recommended'] = $def[3];
            }
            $entry['advice'] = $def[4];
            $entry['weakening_needs_confirmation'] = in_array($key, ['upload_roles', 'unsanitized_upload_roles', 'sanitize_front_end'], true);
            $out[$key] = $entry;
        }
        return $out;
    }
}
