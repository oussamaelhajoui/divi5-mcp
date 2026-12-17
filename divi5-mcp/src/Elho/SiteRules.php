<?php
namespace Divi5Mcp\Elho;

use Divi5Mcp\Mcp\ToolException;

/**
 * The site-wide settings of "Elho Modules for Divi 5" (pure): the SEO defaults (option oedh_divi5_seo_defaults) and
 * the switch that lets an uninstall delete the plugin's data (oedh_divi5_delete_data_on_uninstall). Keys, values and
 * defaults follow the plugin's SettingsPage and PagePerformanceExtensions::seo_defaults() (version 3.4.12).
 */
final class SiteRules
{
    const NAME = 'Elho Modules for Divi 5';
    const SLUG = 'elho-divi5-modules';
    const TESTED = '3.4.12';
    const OPTION_DEFAULTS = 'oedh_divi5_seo_defaults';
    const OPTION_DELETE = 'oedh_divi5_delete_data_on_uninstall';
    const OPTION_VERSION = 'oedh_divi5_header_version';
    const UNINSTALL = 'delete_data_on_uninstall';
    const UNINSTALL_TOOL = 'enable_elho_uninstall_data_removal';
    const CODE_TOOL = 'set_elho_code';

    /** The keys of the option, in the plugin's own order. */
    const DEFAULTS = [
        'provider_mode' => 'auto', 'meta_description' => '', 'robots' => 'default', 'canonical' => '', 'og_title' => '',
        'og_description' => '', 'head_code' => '', 'og_image' => 0,
    ];

    const HELP = [
        'provider_mode' => 'Who prints the SEO tags when an SEO plugin is active: auto (the SEO plugin; Elho only fills what it leaves empty) | never (Elho prints no SEO tags) | always (Elho prints its tags next to the SEO plugin\'s: two sets of tags). A page can override it with seo_override.',
        'meta_description' => 'Meta description for pages that have none of their own.',
        'robots' => 'default | index,follow | noindex,follow | index,nofollow | noindex,nofollow. The plugin stores it but does not print it as a robots tag; a noindex value only makes it print a fallback canonical.',
        'canonical' => 'Canonical address for pages without their own. One address for every page is almost never right; leave it empty.',
        'og_title' => 'Open Graph title for pages without their own.',
        'og_description' => 'Open Graph description for pages without their own.',
        'og_image' => 'Attachment ID of the Open Graph image for pages without their own, 0 for none.',
        'delete_data_on_uninstall' => 'Whether uninstalling the plugin deletes its data. Here only false; true goes through ' . self::UNINSTALL_TOOL . '.',
    ];

    /** @return string[] what set_elho_settings accepts */
    public static function settableKeys(): array
    {
        return array_merge(array_values(array_diff(array_keys(self::DEFAULTS), ['head_code'])), [self::UNINSTALL]);
    }

    /**
     * @param mixed $option the stored defaults option
     * @param mixed $delete the stored uninstall option
     * @return array<string, mixed> typed state
     */
    public static function state($option, $delete): array
    {
        $option = is_array($option) ? $option : [];
        $text = static function (string $key) use ($option): string {
            return isset($option[$key]) && is_scalar($option[$key]) ? (string) $option[$key] : '';
        };
        $mode = $text('provider_mode');
        $robots = $text('robots');
        return [
            'provider_mode' => in_array($mode, PageRules::MODES, true) ? $mode : 'auto',
            'meta_description' => $text('meta_description'),
            'robots' => in_array($robots, PageRules::ROBOTS, true) ? $robots : 'default',
            'canonical' => $text('canonical'),
            'og_title' => $text('og_title'),
            'og_description' => $text('og_description'),
            'head_code' => $text('head_code'),
            'og_image' => max(0, (int) $text('og_image')),
            self::UNINSTALL => $delete === 'yes',
        ];
    }

    public static function hash(array $state): string
    {
        return PageRules::hash($state);
    }

    /**
     * @param mixed $changes {setting: value}
     * @return array<string, mixed> typed
     * @throws ToolException
     */
    public static function changes($changes): array
    {
        if ($changes instanceof \stdClass) {
            $changes = get_object_vars($changes);
        }
        $allowed = self::settableKeys();
        if (!is_array($changes) || $changes === []) {
            throw new ToolException('"changes" must be an object {setting: value} with at least one setting. Settings: ' . implode(', ', $allowed) . '.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if ($key === 'head_code') {
                throw new ToolException('"head_code" is code that runs on every page: set it with ' . self::CODE_TOOL . ' (group site_code, without post_id), which checks it like set_site_code. Nothing was changed.');
            }
            if ($key === 'version') {
                throw new ToolException('"version" is written by the plugin itself when it updates; it cannot be set.');
            }
            if (!in_array($key, $allowed, true)) {
                throw new ToolException(sprintf('Unknown setting "%s". Settings: %s.', $key, implode(', ', $allowed)));
            }
            $out[$key] = self::value($key, $value);
        }
        return $out;
    }

    /** @param mixed $value @return mixed @throws ToolException */
    public static function value(string $key, $value)
    {
        switch ($key) {
            case 'provider_mode':
                return PageRules::choice($key, $value, PageRules::MODES);
            case 'robots':
                return PageRules::choice($key, $value, PageRules::ROBOTS);
            case 'canonical':
                return PageRules::url($key, $value);
            case 'og_image':
                return PageRules::value('og_image', $value);
            case self::UNINSTALL:
                if (!is_bool($value)) {
                    throw new ToolException('"delete_data_on_uninstall" must be true or false.');
                }
                if ($value) {
                    throw new ToolException('Refused, nothing was changed: switching delete_data_on_uninstall ON makes the next uninstall of the plugin delete every stored quote request, the page settings and the plugin settings for good. Use ' . self::UNINSTALL_TOOL . ', which shows the user what would be deleted and asks for confirmation. Switching it off needs no confirmation.');
                }
                return false;
            case 'head_code':
                if (!is_string($value)) {
                    throw new ToolException('"head" must be text (HTML), or "" to remove the code.');
                }
                return $value;
        }
        return PageRules::text($key, $value);
    }

    /**
     * The form the plugin's settings screen posts for the SEO defaults.
     *
     * @param array<string, mixed> $state typed state
     * @return array<string, mixed>
     */
    public static function form(array $state): array
    {
        $form = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            $form[$key] = $key === 'og_image' ? (int) ($state[$key] ?? 0) : (string) ($state[$key] ?? '');
        }
        return $form;
    }

    /**
     * What is deleted by an uninstall with the switch on, from the plugin's uninstall.php.
     *
     * @return array{deleted: string[], kept: string[]}
     */
    public static function uninstallEffect(): array
    {
        return [
            'deleted' => [
                'the table with every stored quote request',
                'the page settings _elho_page_head_code, _elho_page_body_open_code, _elho_page_footer_code, _elho_page_meta_description, _elho_page_robots, _elho_page_canonical, _elho_page_og_title, _elho_page_og_description, _elho_page_og_image and _elho_page_image_rules of every page',
                'the options ' . self::OPTION_VERSION . ', oedh_divi5_header_settings and oedh_divi5_header_options',
            ],
            'kept' => [
                'the SEO defaults (' . self::OPTION_DEFAULTS . ') and the page settings _elho_page_seo_override, _elho_page_mobile_image_id, _elho_page_design_style and _elho_page_design_override: the plugin\'s uninstall does not name them',
                'the page layouts: modules of the plugin stay in the page content but no longer render',
            ],
        ];
    }
}
