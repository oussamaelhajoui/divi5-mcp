<?php
namespace Divi5Mcp\Admin;

/**
 * The texts of the "View details" window in wp-admin, as HTML. Pure. WordPress keeps only a few tags in that window
 * (headings, p, ul/ol/li, strong, em, code, a, img) and drops tables, so everything here is headings, paragraphs and lists.
 */
final class PluginDetails
{
    public const AUTHOR = 'oussamaelhajoui';
    public const AUTHOR_URL = 'https://oussamaelhajoui.nl';
    public const HOMEPAGE = 'https://github.com/oussamaelhajoui/divi5-mcp';

    public static function description(): string
    {
        $features = [
            'Pages and design' => 'Create and edit pages and modules with versions to go back to, a design system per site, Divi variables and presets, canvases (popups, side panels, mobile menus), components, the Theme Builder, icon search and a check before a page goes live.',
            'Content and media' => 'Uploads through one-time links with WebP and WebM conversion, menus and site identity, custom fields (Advanced Custom Fields, Secure Custom Fields) and translations with TranslatePress.',
            'SEO and speed' => 'SEO fields and audits with All in One SEO, Yoast SEO or Rank Math, structured data, redirects, llms.txt, PageSpeed and Lighthouse reports, cache purging.',
            'Site management' => 'Move a design between sites, forms, analytics, e-mail, the activity log, Wordfence, the SiteGround optimizers, hardening, and (only when you switch them on) plugins, users, settings and child theme files.',
            'Control' => 'Tools are grouped and a group that is off does not exist for the AI. Dangerous changes need a preview and your go-ahead. Every write is logged, connected clients can be revoked, and one switch turns all access off.',
        ];
        $html = '<p><strong>Divi 5 MCP lets your AI assistant build, design and manage this Divi 5 site.</strong> It works with Claude (web, desktop and Claude Code), ChatGPT, Codex and Cursor through the Model Context Protocol, with more than 250 tools.</p>';
        $html .= '<p>You stay in charge: new pages are drafts, every change can be undone, and dangerous tools are off until you switch them on.</p>';
        $html .= '<h3>What it can do</h3><ul>';
        foreach ($features as $title => $text) {
            $html .= '<li><strong>' . self::esc($title) . '.</strong> ' . self::esc($text) . '</li>';
        }
        $html .= '</ul>';
        $html .= '<h3>Where to find things</h3><p>Everything is under <strong>Settings &gt; Divi 5 MCP</strong>: connecting an app, the tool groups, the supported plugins, the activity log and updates.</p>';
        return $html;
    }

    public static function installation(string $endpoint): string
    {
        $address = '<code>' . self::esc($endpoint) . '</code>';
        return '<ol>'
            . '<li><strong>Connect your AI app.</strong> Open Settings &gt; Divi 5 MCP &gt; Connect, pick your app and copy the address or the command shown there. The address of this site is ' . $address . '.</li>'
            . '<li><strong>Allow it.</strong> The app opens this site in your browser. Log in as an administrator and click Allow. No password is copied anywhere.</li>'
            . '<li><strong>Ask for something.</strong> Start with "give me the site_info", then for example "create a draft landing page in the style of the existing pages".</li>'
            . '</ol>'
            . '<p>An application password (Users &gt; Profile) works too, for any MCP client or script; the steps are on the same screen.</p>'
            . '<p>After every update of this plugin, reconnect the AI app: it reads the list of tools once, when it connects.</p>';
    }

    /**
     * @param array<int, array{name: string, slug: string, tested: string, summary: string, verified: bool}> $rows
     */
    public static function supportedPlugins(array $rows): string
    {
        if ($rows === []) {
            return '<p>No plugin integrations are loaded.</p>';
        }
        $html = '<p>Besides Divi 5 itself, the AI can work with the plugins below. The version is the one each integration was tested with. A plugin that is not active on this site is simply reported as such.</p>';
        foreach ($rows as $row) {
            $html .= '<h4>' . self::esc($row['name']) . '</h4>';
            $html .= '<p><em>Tested with ' . self::esc($row['tested']) . (empty($row['verified']) ? ', not yet run against the plugin itself' : '') . '</em></p>';
            $html .= '<p>' . self::esc($row['summary']) . '</p>';
        }
        return $html;
    }

    /**
     * Every version from the plugin's own readme, newest first; a newer release that this copy does not know yet comes first.
     *
     * @param array{version: string, changelog: string}|null $latest
     */
    public static function changelog(string $readme, ?array $latest): string
    {
        $entries = self::entries($readme);
        if ($latest !== null && $latest['version'] !== '' && !isset($entries[$latest['version']])) {
            $entries = [$latest['version'] => $latest['changelog'] !== '' ? $latest['changelog'] : 'No notes for this release.'] + $entries;
        }
        if ($entries === []) {
            return '<p>No notes.</p>';
        }
        $html = '';
        foreach ($entries as $version => $notes) {
            $html .= '<h4>' . self::esc((string) $version) . '</h4><p>' . nl2br(self::esc($notes)) . '</p>';
        }
        return $html;
    }

    /**
     * @return array<string, string> version => notes, in the order of the readme
     */
    public static function entries(string $readme): array
    {
        $readme = str_replace("\r\n", "\n", $readme);
        $at = strpos($readme, '## Changelog');
        if ($at === false) {
            return [];
        }
        preg_match_all('/^### ([0-9.]+)\n(.*?)(?=\n### [0-9.]+\n|\z)/ms', substr($readme, $at), $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $entry) {
            $out[$entry[1]] = trim($entry[2]);
        }
        return $out;
    }

    /**
     * @param array<int, array{url: string, caption: string}> $shots
     */
    public static function screenshots(array $shots): string
    {
        $html = '<ol>';
        foreach ($shots as $shot) {
            $html .= '<li><a href="' . self::esc($shot['url']) . '"><img src="' . self::esc($shot['url']) . '" alt="' . self::esc($shot['caption']) . '"></a><p>' . self::esc($shot['caption']) . '</p></li>';
        }
        return $html . '</ol>';
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
