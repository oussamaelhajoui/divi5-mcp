<?php
namespace Divi5Mcp\Tools;

/** Finds the tool providers: every src/Tools/*Tools.php class that implements ToolProvider. Read-only, once per request. */
final class Providers
{
    /** @var string[]|null */
    private static $cache = null;

    /** @return string[] fully qualified class names, alphabetical */
    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = self::discover(__DIR__, __NAMESPACE__);
        }
        return self::$cache;
    }

    /**
     * @return string[] classes named after the *Tools.php files of a directory that exist and implement ToolProvider
     */
    public static function discover(string $dir, string $namespace): array
    {
        $files = glob(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '*Tools.php');
        $found = [];
        foreach (is_array($files) ? $files : [] as $file) {
            $class = $namespace . '\\' . basename($file, '.php');
            try {
                if (class_exists($class) && is_subclass_of($class, ToolProvider::class)) {
                    $found[] = $class;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        sort($found, SORT_STRING);
        return $found;
    }

    /**
     * Group defaults of several providers merged: a group two providers disagree about is off.
     *
     * @param string[] $providers
     * @return array<string, bool>
     */
    public static function mergedGroups(array $providers): array
    {
        $merged = [];
        foreach ($providers as $class) {
            try {
                $groups = $class::groups();
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($groups as $name => $default) {
                $name = (string) $name;
                $merged[$name] = array_key_exists($name, $merged) ? ($merged[$name] && (bool) $default) : (bool) $default;
            }
        }
        return $merged;
    }

    /**
     * Guide sections of several providers, a failing provider skipped, malformed sections dropped.
     *
     * @param string[] $providers
     * @return array<int, array{id: string, title: string, order: int, text: string, core: bool}>
     */
    public static function collectGuideSections(array $providers): array
    {
        $out = [];
        foreach ($providers as $class) {
            try {
                $sections = $class::guideSections();
                foreach (is_array($sections) ? $sections : [] as $section) {
                    if (is_array($section) && isset($section['id'], $section['title'], $section['order'], $section['text'])
                        && is_string($section['id']) && is_string($section['title']) && is_string($section['text'])) {
                        $out[] = ['id' => $section['id'], 'title' => $section['title'], 'order' => (int) $section['order'], 'text' => $section['text'], 'core' => !empty($section['core'])];
                    }
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        return $out;
    }

    /**
     * The third-party plugins the providers work with, from each provider's optional static supportedPlugins().
     * A failing provider is skipped, malformed rows are dropped, a slug listed twice keeps its first row; sorted by name.
     *
     * @param string[] $providers
     * @return array<int, array{name: string, slug: string, tested: string, summary: string, verified: bool}>
     */
    public static function collectSupportedPlugins(array $providers): array
    {
        $rows = [];
        foreach ($providers as $class) {
            try {
                $list = method_exists($class, 'supportedPlugins') ? $class::supportedPlugins() : [];
            } catch (\Throwable $e) {
                continue;
            }
            foreach (is_array($list) ? $list : [] as $row) {
                if (!is_array($row) || !is_string($row['name'] ?? null) || !is_string($row['slug'] ?? null) || !is_string($row['summary'] ?? null)) {
                    continue;
                }
                $slug = strtolower(trim($row['slug']));
                if ($slug === '' || trim($row['name']) === '' || isset($rows[$slug]) || !preg_match('/^[a-z0-9][a-z0-9._-]*$/', $slug)) {
                    continue;
                }
                $rows[$slug] = [
                    'name' => trim($row['name']),
                    'slug' => $slug,
                    'tested' => is_string($row['tested'] ?? null) ? trim($row['tested']) : '',
                    'summary' => trim($row['summary']),
                    'verified' => !array_key_exists('verified', $row) || (bool) $row['verified'],
                ];
            }
        }
        $rows = array_values($rows);
        usort($rows, static function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name']);
        });
        return $rows;
    }
}
