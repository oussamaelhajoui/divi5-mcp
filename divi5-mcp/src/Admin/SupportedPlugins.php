<?php
namespace Divi5Mcp\Admin;

/** Renders the list of supported third-party plugins (Providers::collectSupportedPlugins) as HTML or plain text. Pure. */
final class SupportedPlugins
{
    const UNVERIFIED_NOTE = 'built from the public documentation, not run against the plugin itself';

    /**
     * @param array<int, array{name: string, slug: string, tested: string, summary: string, verified: bool}> $rows
     * @param string[]|null $activeSlugs plugin folders that are active on this site; null leaves the "On this site" column out
     */
    public static function html(array $rows, ?array $activeSlugs = null): string
    {
        if ($rows === []) {
            return '<p>No plugin integrations are loaded.</p>';
        }
        $html = '<table class="widefat striped"><thead><tr><th>Plugin</th><th>Tested with</th><th>What the AI can do</th>'
            . ($activeSlugs === null ? '' : '<th>On this site</th>') . '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td><strong>' . self::esc($row['name']) . '</strong></td><td>' . self::esc(self::tested($row)) . '</td><td>' . self::esc($row['summary']) . '</td>';
            if ($activeSlugs !== null) {
                $html .= '<td>' . (in_array($row['slug'], $activeSlugs, true) ? 'active' : 'not active') . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table>';
    }

    /**
     * One line per plugin, for readme.txt and other plain text.
     *
     * @param array<int, array{name: string, slug: string, tested: string, summary: string, verified: bool}> $rows
     */
    public static function text(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = '* ' . $row['name'] . ' (' . self::tested($row) . '): ' . $row['summary'];
        }
        return implode("\n", $lines);
    }

    /**
     * A Markdown table, for the README.
     *
     * @param array<int, array{name: string, slug: string, tested: string, summary: string, verified: bool}> $rows
     */
    public static function markdown(array $rows): string
    {
        $lines = ['| Plugin | Tested with | What the AI can do |', '|---|---|---|'];
        foreach ($rows as $row) {
            $lines[] = '| ' . self::cell($row['name']) . ' | ' . self::cell(self::tested($row)) . ' | ' . self::cell($row['summary']) . ' |';
        }
        return implode("\n", $lines);
    }

    /** @param array{tested: string, verified: bool} $row */
    public static function tested(array $row): string
    {
        $version = $row['tested'] !== '' ? $row['tested'] : 'not stated';
        return $row['verified'] ? $version : $version . ' (' . self::UNVERIFIED_NOTE . ')';
    }

    /**
     * Plugin folders out of WordPress's list of active plugin files ("folder/file.php").
     *
     * @param mixed $activePluginFiles
     * @return string[]
     */
    public static function activeSlugs($activePluginFiles): array
    {
        $slugs = [];
        foreach (is_array($activePluginFiles) ? $activePluginFiles : [] as $file) {
            if (is_string($file) && strpos($file, '/') !== false) {
                $slugs[] = strtolower(substr($file, 0, (int) strpos($file, '/')));
            }
        }
        return array_values(array_unique($slugs));
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $text);
    }
}
