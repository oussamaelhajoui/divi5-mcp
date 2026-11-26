<?php
namespace Divi5Mcp\Seo;

/**
 * Which of the supported SEO plugins the tools work with (pure). When more than one is active the first in
 * PRIORITY wins, so the behaviour is the same on every request, and a warning says so.
 */
final class SeoPluginChoice
{
    const AIOSEO = 'aioseo';
    const YOAST = 'yoast';
    const RANKMATH = 'rankmath';

    /** Fixed order: the first active one is used. */
    const PRIORITY = [self::AIOSEO, self::YOAST, self::RANKMATH];

    /** id => [name, wordpress.org slug, name of the paid edition] */
    const PLUGINS = [
        self::AIOSEO => ['All in One SEO', 'all-in-one-seo-pack', 'All in One SEO Pro'],
        self::YOAST => ['Yoast SEO', 'wordpress-seo', 'Yoast SEO Premium'],
        self::RANKMATH => ['Rank Math', 'seo-by-rank-math', 'Rank Math PRO'],
    ];

    const MISSING = 'A supported SEO plugin is not active on this site (All in One SEO, Yoast SEO or Rank Math), so SEO fields cannot be read or written.';
    const MISSING_SHORT = 'No supported SEO plugin (All in One SEO, Yoast SEO or Rank Math) is active';

    public static function name(string $id): string
    {
        return isset(self::PLUGINS[$id]) ? self::PLUGINS[$id][0] : '';
    }

    /**
     * @param array<string, array{version?: ?string, premium?: bool}> $active id => details of every active plugin
     * @return array{id: ?string, name: ?string, version: ?string, premium: bool, active: string[], conflict: bool, warning: ?string}
     */
    public static function choose(array $active): array
    {
        $ids = [];
        foreach (self::PRIORITY as $id) {
            if (isset($active[$id])) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return ['id' => null, 'name' => null, 'version' => null, 'premium' => false, 'active' => [], 'conflict' => false, 'warning' => null];
        }
        $id = $ids[0];
        $warning = null;
        if (count($ids) > 1) {
            $names = array_map([self::class, 'name'], $ids);
            $warning = sprintf(
                'More than one SEO plugin is active (%s). Two SEO plugins print double titles, descriptions and schema. These tools read and write %s only (fixed order: %s); deactivate the other one(s).',
                implode(', ', $names),
                self::name($id),
                implode(', ', array_map([self::class, 'name'], self::PRIORITY))
            );
        }
        $details = is_array($active[$id]) ? $active[$id] : [];
        return [
            'id' => $id,
            'name' => self::name($id),
            'version' => isset($details['version']) && is_string($details['version']) && $details['version'] !== '' ? $details['version'] : null,
            'premium' => !empty($details['premium']),
            'active' => $ids,
            'conflict' => count($ids) > 1,
            'warning' => $warning,
        ];
    }

    /**
     * The seo_plugin field of the tool answers.
     *
     * @param array<string, mixed> $choice choose()
     * @return array<string, mixed>
     */
    public static function field(array $choice): array
    {
        if ($choice['id'] === null) {
            return ['id' => null, 'name' => null, 'version' => null, 'premium' => false, 'note' => self::MISSING];
        }
        $out = ['id' => $choice['id'], 'name' => $choice['name'], 'version' => $choice['version'], 'premium' => $choice['premium']];
        if ($choice['premium']) {
            $out['premium_note'] = sprintf('%s is active. Its paid features were not tested with this plugin: only the features of the free plugin are supported.', self::PLUGINS[$choice['id']][2]);
        }
        if ($choice['warning'] !== null) {
            $out['warning'] = $choice['warning'];
        }
        return $out;
    }
}
