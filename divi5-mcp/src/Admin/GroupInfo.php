<?php
namespace Divi5Mcp\Admin;

/** A readable name and one sentence for each tool group, and the order they are shown in on Settings > Divi 5 MCP. Pure. */
final class GroupInfo
{
    /** Group id => [label, what the AI can do with it]. The order here is the order on the settings page. */
    const INFO = [
        'site' => ['Site overview', 'Read what the site is and how it is set up, the site profile, the design system and the audits.'],
        'inspect' => ['Inspect', 'Look at pages, modules and the Divi source, and read the error log.'],
        'pages' => ['Pages and modules', 'Create and edit pages, insert, move and lock modules, canvases, components, versions and the check before a page goes live.'],
        'design' => ['Design', 'Divi variables and presets, effects, page CSS, the Divi Library, and cleaning up what is no longer used.'],
        'media' => ['Media', 'Upload images, video and SVG through one-time links, alt texts, and removing media.'],
        'theme_builder' => ['Theme Builder', 'Headers, footers and templates: view, create and assign, always with a dry run first.'],
        'site_settings' => ['Menus and site identity', 'Navigation menus, the site title, logo, favicon and the front page.'],
        'seo' => ['SEO', 'SEO fields per page, audits, site-wide settings of the active SEO plugin, structured data and files such as llms.txt.'],
        'redirects' => ['Redirects', 'List, add, change, import and test redirects, and read the 404 log.'],
        'site_code' => ['Code in head and footer', 'Small pieces of HTML, scripts and styles in the head or the footer, site-wide or per page.'],
        'performance' => ['Speed', 'Measure with PageSpeed Insights, Lighthouse reports and the Divi performance settings.'],
        'cache' => ['Cache', 'See the cache layers of the site and purge them.'],
        'translations' => ['Translations', 'TranslatePress: languages, the language switcher and the translations of a page.'],
        'forms' => ['Forms', 'Gravity Forms: forms, notifications, confirmations and settings. Entries are in a separate group.'],
        'form_entries' => ['Form entries', 'Read masked form entries. These are personal data, so this stays off unless you need it.'],
        'offerte' => ['Quote requests', 'Offerte Wizard: settings, tracking, the audit, where the wizard is placed and counts of the requests. The requests are in a separate group.'],
        'offerte_entries' => ['Quote request details', 'Read masked quote requests of Offerte Wizard. These are personal data, so this stays off unless you need it.'],
        'elho' => ['Elho Modules settings', 'Elho Modules for Divi 5: page settings (SEO, design style, image rules), site-wide SEO defaults, the audit and counts of the quote requests. The requests are in a separate group.'],
        'elho_entries' => ['Elho quote request details', 'Read masked quote requests of the Elho quote form. These are personal data, so this stays off unless you need it.'],
        'acf' => ['Custom fields', 'Field groups of Advanced Custom Fields and Secure Custom Fields, and binding a field to Divi.'],
        'acf_values' => ['Custom field values', 'Read and set the field values of a page. Values can hold personal data, so this is off by default.'],
        'tracking' => ['Analytics and tags', 'Site Kit by Google and GTM4WP: status, settings, and Search Console and Analytics reports.'],
        'mail' => ['E-mail', 'WP Mail SMTP: sender and non-secret SMTP fields, problems and a test e-mail.'],
        'activity_log' => ['Activity log', 'WP Activity Log: read events without personal data and change its settings.'],
        'siteground' => ['SiteGround', 'Speed Optimizer and Security Optimizer settings, with profiles and restore.'],
        'wordfence' => ['Wordfence', 'Firewall and scan status, scan issues and settings. Protection can be made stricter, never looser.'],
        'hardening' => ['Hardening', 'Check the security basics of the site and apply or restore them.'],
        'transfer' => ['Move a design', 'Export the design of this site and import one from another site. Switch it on only during a move.'],
        'self_update' => ['Update this plugin', 'Install a new version of Divi 5 MCP from a zip, or put the previous version back.'],
        'plugins' => ['Plugins and themes', 'Search, install, activate, update and delete plugins, and update the theme.'],
        'users' => ['Users', 'Create, change and delete WordPress users.'],
        'settings' => ['WordPress settings', 'Change general WordPress settings such as the site address and reading settings.'],
        'theme_files' => ['Child theme files', 'Write functions.php and style.css of the active child theme.'],
    ];

    public static function label(string $group): string
    {
        return isset(self::INFO[$group]) ? self::INFO[$group][0] : ucfirst(str_replace('_', ' ', $group));
    }

    public static function description(string $group): string
    {
        return isset(self::INFO[$group]) ? self::INFO[$group][1] : '';
    }

    /**
     * The groups in the order of INFO; groups this class does not know keep their own order and come after the known
     * ones that are not dangerous.
     *
     * @param array<string, bool> $groups
     * @return array<string, bool>
     */
    public static function sorted(array $groups): array
    {
        $known = [];
        foreach (array_keys(self::INFO) as $id) {
            if (array_key_exists($id, $groups)) {
                $known[$id] = $groups[$id];
            }
        }
        $unknown = array_diff_key($groups, $known);
        if ($unknown === []) {
            return $known;
        }
        $safe = [];
        $dangerous = [];
        foreach ($known as $id => $on) {
            if (in_array($id, GroupToggle::DANGEROUS, true)) {
                $dangerous[$id] = $on;
            } else {
                $safe[$id] = $on;
            }
        }
        return $safe + $unknown + $dangerous;
    }
}
