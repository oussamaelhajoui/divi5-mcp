<?php
namespace Divi5Mcp\Elho;

/**
 * Which system prints each SEO tag of a page when "Elho Modules for Divi 5" is active (pure). Follows the plugin's
 * PagePerformanceExtensions (version 3.4.12): should_render_seo() (the page switch, else the site-wide provider_mode,
 * else auto; auto means "only when no SEO plugin is found"), render_head(), filter_robots(), the provider filters it
 * hooks (Yoast SEO, Rank Math, SEOPress, The SEO Framework; none for All in One SEO) and
 * render_provider_canonical_fallback(). WordPress itself prints a canonical link on every single page (rel_canonical).
 */
final class SeoOwnership
{
    const ELHO = 'elho';
    const SEO_PLUGIN = 'seo_plugin';
    const BOTH = 'elho_and_seo_plugin';
    const ELHO_AND_WORDPRESS = 'elho_and_wordpress';
    const WORDPRESS = 'wordpress';
    const NOBODY = 'nobody';

    const TAGS = ['meta_description' => 'description', 'canonical' => 'canonical', 'robots' => 'robots', 'og_title' => 'og:title', 'og_description' => 'og:description', 'og_image' => 'og:image'];
    /** Provider ids => name. */
    const PROVIDERS = ['yoast' => 'Yoast SEO', 'rankmath' => 'Rank Math', 'aioseo' => 'All in One SEO', 'seopress' => 'SEOPress', 'tsf' => 'The SEO Framework'];
    /** The parts of a plugin path the plugin looks for in the list of active plugins. */
    const PATH_MARKS = ['wordpress-seo/' => 'yoast', 'rank-math/' => 'rankmath', 'all-in-one-seo' => 'aioseo', 'seopress/' => 'seopress', 'autodescription/' => 'tsf', 'seo-framework/' => 'tsf'];
    /** Plugins the plugin counts as an SEO provider only where WordPress has is_plugin_active() loaded. */
    const LISTED_ONLY = [
        'google-site-kit/google-site-kit.php' => 'Site Kit by Google',
        'header-footer-code-manager/header-footer-code-manager.php' => 'Header Footer Code Manager',
        'seo-by-10web/seo-by-10web.php' => 'SEO by 10Web',
        'wp-meta-seo/wp-meta-seo.php' => 'WP Meta SEO',
    ];
    /** Providers whose canonical the plugin can replace through their own filter. */
    const CANONICAL_FILTER = ['yoast', 'rankmath', 'seopress', 'tsf'];
    /** Providers that get the Elho description in mode "always". */
    const DESCRIPTION_FILTER = ['yoast', 'rankmath', 'seopress'];
    /** Providers that get an Elho Open Graph description or image when they have none (mode auto). */
    const SOCIAL_FALLBACK = ['yoast', 'rankmath', 'seopress'];

    /**
     * The SEO provider the plugin finds on a front-end request.
     *
     * @param array<string, bool> $loaded provider id => its code is loaded (its version constant or class exists)
     * @param string[] $activePlugins plugin paths of the site and the network
     * @return array{active: bool, id: ?string, name: ?string, uncertain: string[]}
     */
    public static function provider(array $loaded, array $activePlugins): array
    {
        $id = null;
        foreach (array_keys(self::PROVIDERS) as $candidate) {
            if (!empty($loaded[$candidate])) {
                $id = $candidate;
                break;
            }
        }
        $uncertain = [];
        foreach ($activePlugins as $plugin) {
            $plugin = strtolower((string) $plugin);
            if ($id === null) {
                foreach (self::PATH_MARKS as $mark => $candidate) {
                    if (strpos($plugin, $mark) !== false) {
                        $id = $candidate;
                        break;
                    }
                }
            }
            if (isset(self::LISTED_ONLY[$plugin])) {
                $uncertain[] = self::LISTED_ONLY[$plugin];
            }
        }
        return [
            'active' => $id !== null,
            'id' => $id,
            'name' => $id === null ? null : self::PROVIDERS[$id],
            'uncertain' => $id === null ? array_values(array_unique($uncertain)) : [],
        ];
    }

    public static function effectiveMode(string $pageMode, string $defaultMode): string
    {
        if ($pageMode === 'never' || $pageMode === 'always') {
            return $pageMode;
        }
        return in_array($defaultMode, PageRules::MODES, true) ? $defaultMode : 'auto';
    }

    /**
     * @param array{
     *   page: array<string, mixed>, defaults: array<string, mixed>, provider: array{active: bool, id: ?string, name: ?string},
     *   valid_images?: array<int, bool>, has_featured_image?: bool, search_engines_discouraged?: bool
     * } $ctx page = PageRules::state(), defaults = SiteRules::state()
     * @return array{mode: array<string, string>, elho_prints_seo_tags: bool, seo_plugin: ?string, tags: array<string, array<string, mixed>>, warnings: string[]}
     */
    public static function tags(array $ctx): array
    {
        $page = $ctx['page'];
        $site = $ctx['defaults'];
        $provider = $ctx['provider'];
        $active = !empty($provider['active']);
        $id = $active ? (string) ($provider['id'] ?? '') : '';
        $name = $active ? (string) ($provider['name'] ?? 'the SEO plugin') : '';
        $validImages = isset($ctx['valid_images']) && is_array($ctx['valid_images']) ? $ctx['valid_images'] : [];
        $pageMode = (string) ($page['seo_override'] ?? 'auto');
        $siteMode = (string) ($site['provider_mode'] ?? 'auto');
        $mode = self::effectiveMode($pageMode, $siteMode);
        $renders = $mode === 'always' || ($mode === 'auto' && !$active);
        $warnings = [];

        $pick = static function (string $key) use ($page, $site): array {
            $own = (string) ($page[$key] ?? '');
            if ($own !== '') {
                return [$own, 'page'];
            }
            $default = (string) ($site[$key] ?? '');
            return $default !== '' ? [$default, 'site default'] : ['', 'none'];
        };
        $row = static function (string $by, string $value, string $from, string $how): array {
            return ['printed_by' => $by, 'elho_value' => $value, 'elho_value_from' => $from, 'explanation' => $how];
        };
        $tags = [];

        // meta description
        [$value, $from] = $pick('meta_description');
        if ($renders && !$active) {
            $tags['meta_description'] = $value !== ''
                ? $row(self::ELHO, $value, $from, 'Elho prints <meta name="description"> with this text.')
                : $row(self::NOBODY, '', $from, 'No description tag is printed: the page and the site defaults have none.');
        } elseif ($renders) {
            if ($value === '') {
                $tags['meta_description'] = $row(self::SEO_PLUGIN, '', $from, $name . ' prints its own description; Elho has no text for this page.');
            } elseif (in_array($id, self::DESCRIPTION_FILTER, true)) {
                $tags['meta_description'] = $row(self::BOTH, $value, $from, 'Two description tags: Elho prints one with this text and ' . $name . ' prints its own tag, which Elho also fills with this text.');
            } else {
                $tags['meta_description'] = $row(self::BOTH, $value, $from, 'Two description tags: Elho prints one with this text and ' . $name . ' prints its own with the text stored there.');
            }
        } elseif ($active) {
            if ($value !== '' && $mode === 'auto' && $id === 'yoast') {
                $how = 'Yoast SEO prints the tag. The Elho text is only used as its content when the page has no description in Yoast SEO.';
            } elseif ($value !== '') {
                $how = $name . ' prints the tag with its own text. The Elho text is stored but not printed.';
            } else {
                $how = $name . ' prints the tag.';
            }
            $tags['meta_description'] = $row(self::SEO_PLUGIN, $value, $from, $how);
        } else {
            $tags['meta_description'] = $row(self::NOBODY, $value, $from, 'No description tag is printed: Elho SEO is switched off for this page (never) and no SEO plugin is active.');
        }

        // canonical
        $own = (string) ($page['canonical'] ?? '');
        [$value, $from] = $pick('canonical');
        $shown = $value !== '' ? $value : 'the address of the page';
        $noindex = strpos((string) ($page['robots'] ?? ''), 'noindex') !== false
            || ((string) ($page['robots'] ?? 'default') === 'default' && strpos((string) ($site['robots'] ?? ''), 'noindex') !== false)
            || !empty($ctx['search_engines_discouraged']);
        if ($renders && !$active) {
            $tags['canonical'] = $row(self::ELHO_AND_WORDPRESS, $value, $from, 'Two canonical tags: Elho prints one with ' . $shown . ' and WordPress prints its own with the address of the page.' . ($value !== '' ? ' They differ, so search engines get two answers.' : ''));
            if ($value !== '') {
                $warnings[] = 'The page gets two different canonical tags: the Elho address and the page address WordPress prints itself.';
            }
        } elseif ($renders) {
            $tags['canonical'] = $row(self::BOTH, $value, $from, 'Two canonical tags: Elho prints one with ' . $shown . ' and ' . $name . ' prints its own'
                . ($own !== '' && in_array($id, self::CANONICAL_FILTER, true) ? ', which Elho also sets to the address of this page setting.' : '.'));
        } else {
            $by = $active ? self::SEO_PLUGIN : self::WORDPRESS;
            $who = $active ? $name : 'WordPress';
            if ($active && $own !== '' && $pageMode !== 'never' && in_array($id, self::CANONICAL_FILTER, true)) {
                $how = $name . ' prints the tag, and Elho hands it the address of this page setting, so that address is printed.';
            } elseif ($active && $own !== '') {
                $how = $name . ' prints the tag with its own address. The Elho address is stored but not printed' . ($id === 'aioseo' ? ' (Elho has no hook for All in One SEO)' : '') . '.';
            } else {
                $how = $who . ' prints the tag.';
            }
            if ($noindex) {
                $how .= ' Elho adds a second canonical tag (marked data-elho-canonical-fallback) with ' . $shown . ', because the page or the site is set to noindex.';
                $warnings[] = 'A second canonical tag is printed by Elho (its noindex fallback) next to the one of ' . $who . '.';
            } elseif ($active) {
                $how .= ' When ' . $name . ' marks the page noindex, Elho adds a second canonical tag (marked data-elho-canonical-fallback).';
            }
            $tags['canonical'] = $row($by, $value, $from, $how);
        }

        // robots: only the page's own value is ever printed
        $robots = (string) ($page['robots'] ?? 'default');
        $set = $robots !== 'default' && $robots !== '';
        $value = $set ? $robots : '';
        $from = $set ? 'page' : 'none';
        $unused = (string) ($site['robots'] ?? 'default') !== 'default' ? ' The site-wide default robots value is stored but never printed as a robots tag.' : '';
        if ($renders && $set && !$active) {
            $tags['robots'] = $row(self::ELHO, $value, $from, 'WordPress prints the robots tag and Elho sets its index/follow part to this value.' . $unused);
        } elseif ($renders && $set) {
            $tags['robots'] = $row(self::BOTH, $value, $from, 'Elho sets this value on WordPress\'s robots tag, and ' . $name . ' prints or replaces the robots tag with its own setting. Check the page source to see which one counts.' . $unused);
        } elseif ($active) {
            $tags['robots'] = $row(self::SEO_PLUGIN, $value, $from, $name . ' decides the robots tag.' . ($set ? ' The Elho value is stored but not printed.' : '') . $unused);
        } else {
            $tags['robots'] = $row(self::WORDPRESS, $value, $from, 'WordPress prints its own robots tag.' . ($set ? ' The Elho value is stored but not printed.' : '') . $unused);
        }

        // Open Graph title and description
        foreach (['og_title' => 'og:title', 'og_description' => 'og:description'] as $key => $tag) {
            [$value, $from] = $pick($key);
            if ($renders && $value !== '') {
                $tags[$key] = $active
                    ? $row(self::BOTH, $value, $from, 'Two ' . $tag . ' tags: Elho prints one with this text and ' . $name . ' prints its own.')
                    : $row(self::ELHO, $value, $from, 'Elho prints ' . $tag . ' with this text.');
            } elseif ($active) {
                $how = $name . ' prints the tag with its own text.';
                if ($key === 'og_description' && $mode === 'auto' && in_array($id, self::SOCIAL_FALLBACK, true)) {
                    $how .= ' When ' . $name . ' has no Open Graph description, Elho hands it the Elho Open Graph description, else the Elho meta description.';
                } elseif ($value !== '') {
                    $how .= ' The Elho text is stored but not printed.';
                }
                $tags[$key] = $row(self::SEO_PLUGIN, $value, $from, $how);
            } else {
                $tags[$key] = $row(self::NOBODY, $value, $from, $renders ? 'No ' . $tag . ' tag is printed: the page and the site defaults have none.' : 'No ' . $tag . ' tag is printed: Elho SEO is switched off for this page (never) and no SEO plugin is active.');
            }
        }

        // Open Graph image
        $imageId = (int) ($page['og_image'] ?? 0);
        $from = 'page';
        if ($imageId === 0) {
            $imageId = (int) ($site['og_image'] ?? 0);
            $from = $imageId === 0 ? 'none' : 'site default';
        }
        $valid = $imageId > 0 && !empty($validImages[$imageId]);
        if ($imageId > 0 && !$valid) {
            $warnings[] = 'The Open Graph image (' . $from . ') is attachment ' . $imageId . ', which is not an image in the media library: the plugin prints nothing for it.';
        }
        $value = $imageId > 0 ? (string) $imageId : '';
        if ($renders && $valid) {
            $tags['og_image'] = $active
                ? $row(self::BOTH, $value, $from, 'Two og:image tags: Elho prints one with this attachment and ' . $name . ' prints its own.')
                : $row(self::ELHO, $value, $from, 'Elho prints og:image with the full-size address of this attachment.');
        } elseif ($active) {
            $how = $name . ' prints the tag with its own image.';
            if ($mode === 'auto' && in_array($id, self::SOCIAL_FALLBACK, true)) {
                $how .= ' When ' . $name . ' has no image, Elho hands it the Elho image of the page, else the site default, else the featured image' . (!empty($ctx['has_featured_image']) ? '' : ' (this page has none)') . '.';
            } elseif ($valid) {
                $how .= ' The Elho image is stored but not printed.';
            }
            $tags['og_image'] = $row(self::SEO_PLUGIN, $value, $from, $how);
        } else {
            $tags['og_image'] = $row(self::NOBODY, $value, $from, $renders ? 'No og:image tag is printed: no valid Elho image is set.' : 'No og:image tag is printed: Elho SEO is switched off for this page (never) and no SEO plugin is active.');
        }

        if ($renders && $active) {
            $warnings[] = 'Mode "always" with ' . $name . ' active: Elho and ' . $name . ' both print SEO tags on this page, so tags are doubled. Use "auto" unless the owner chose this.';
        }
        return [
            'mode' => ['page' => $pageMode, 'site_default' => $siteMode, 'effective' => $mode],
            'elho_prints_seo_tags' => $renders,
            'seo_plugin' => $active ? $name : null,
            'tags' => $tags,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Warnings for a write: a value that is stored but that another system prints.
     *
     * @param string[] $keys the settings being written
     * @param array{tags: array<string, array<string, mixed>>, seo_plugin: ?string} $ownership tags() for the state after the write
     * @return string[]
     */
    public static function writeWarnings(array $keys, array $ownership): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (!isset($ownership['tags'][$key]) || (string) $ownership['tags'][$key]['elho_value'] === '') {
                continue;
            }
            $by = $ownership['tags'][$key]['printed_by'];
            if ($by === self::SEO_PLUGIN) {
                $out[] = sprintf('%s: %s Write the value in %s with set_seo if it must show.', $key, $ownership['tags'][$key]['explanation'], (string) $ownership['seo_plugin']);
            } elseif ($by === self::WORDPRESS || $by === self::NOBODY) {
                $out[] = sprintf('%s: %s', $key, $ownership['tags'][$key]['explanation']);
            } elseif ($by === self::BOTH || $by === self::ELHO_AND_WORDPRESS) {
                $out[] = sprintf('%s: %s', $key, $ownership['tags'][$key]['explanation']);
            }
        }
        return $out;
    }

    /**
     * Fields where Elho and the SEO plugin both hold a value and the values differ.
     *
     * @param array<string, mixed> $elho effective Elho values: meta_description, canonical, og_title, og_description
     * @param array<string, mixed> $plugin the same fields as the SEO plugin stores them
     * @return array<int, array{field: string, elho: string, seo_plugin: string}>
     */
    public static function differences(array $elho, array $plugin): array
    {
        $out = [];
        foreach (['meta_description', 'canonical', 'og_title', 'og_description'] as $key) {
            $a = trim((string) ($elho[$key] ?? ''));
            $b = trim((string) ($plugin[$key] ?? ''));
            if ($a !== '' && $b !== '' && ($key === 'canonical' ? rtrim($a, '/') !== rtrim($b, '/') : $a !== $b)) {
                $out[] = ['field' => $key, 'elho' => $a, 'seo_plugin' => $b];
            }
        }
        return $out;
    }
}
