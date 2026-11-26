<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Seo\StructuredData;

/**
 * Prints the per-page structured data once: inside All in One SEO's schema graph (aioseo_schema_output) when it is
 * active, leaving out types the graph already has and pointing provider/publisher at its organization node; otherwise
 * (no SEO plugin, or its schema output did not run) as one JSON-LD script in the head. Never throws.
 */
final class StructuredDataOutput
{
    /** @var bool */
    private static $done = false;

    public static function register(): void
    {
        add_filter('aioseo_schema_output', [self::class, 'filterGraph'], 21);
        add_action('wp_head', [self::class, 'printStandalone'], 32);
    }

    /** @return array<int, array<string, mixed>> */
    private static function current(): array
    {
        if (is_admin() || is_feed() || !is_singular(['page', 'post'])) {
            return [];
        }
        $post = get_queried_object();
        if (!$post instanceof \WP_Post) {
            return [];
        }
        $entries = StructuredDataStore::entries((int) $post->ID);
        return count($entries) > 0 ? StructuredDataStore::nodes($post, $entries) : [];
    }

    /**
     * @param mixed $graph
     * @return mixed
     */
    public static function filterGraph($graph)
    {
        try {
            if (self::$done || !is_array($graph)) {
                return $graph;
            }
            $nodes = self::current();
            if (count($nodes) === 0) {
                return $graph;
            }
            $merged = StructuredData::mergeWithGraph($nodes, $graph);
            self::$done = true;
            return array_merge($graph, $merged['nodes']);
        } catch (\Throwable $e) {
            return $graph;
        }
    }

    public static function printStandalone(): void
    {
        try {
            if (self::$done) {
                return;
            }
            $nodes = self::current();
            if (count($nodes) === 0) {
                return;
            }
            self::$done = true;
            $value = count($nodes) === 1 ? ['@context' => 'https://schema.org'] + $nodes[0] : ['@context' => 'https://schema.org', '@graph' => $nodes];
            echo '<script type="application/ld+json" class="divi5-mcp-page-schema">' . StructuredData::encode($value) . "</script>\n";
        } catch (\Throwable $e) {
            // never break a page
        }
    }
}
