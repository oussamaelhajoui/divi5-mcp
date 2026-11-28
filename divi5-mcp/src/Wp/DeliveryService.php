<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\DeliveryCheck;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\ThemeBuilder\TemplateMatch;

/** The WordPress side of the delivery check: where a link leads, and which header and footer a page gets. Read-only. */
final class DeliveryService
{
    /** Post types a link is resolved to; anything else (attachments, layouts) is not a page a visitor opens. */
    const LINK_TYPES = ['page', 'post'];

    /**
     * The post of this site a link leads to.
     *
     * @return array{status: string, title: string}|null null for other sites, anchors, tel:/mailto:, unknown paths
     *         and unpublished posts the connected user may not read
     */
    public static function linkStatus(string $url): ?array
    {
        try {
            $id = self::linkedPostId($url);
            $post = $id > 0 ? get_post($id) : null;
            if (!$post || !in_array((string) $post->post_type, self::publicTypes(), true)) {
                return null;
            }
            // Nothing is said about a post the connected user may not read (somebody else's draft).
            if ((string) $post->post_status !== 'publish' && !current_user_can('read_post', $post->ID)) {
                return null;
            }
            return ['status' => (string) $post->post_status, 'title' => (string) $post->post_title];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Findings for the Theme Builder header and footer that apply to a post.
     *
     * @return array{report: array<string, mixed>, findings: array<int, array<string, mixed>>}
     */
    public static function themeBuilder(\WP_Post $post): array
    {
        if (!current_user_can('edit_theme_options')) {
            return ['report' => ['checked' => false, 'note' => 'The header and footer were not checked: reading the Theme Builder needs the edit_theme_options capability.'], 'findings' => []];
        }
        $state = ThemeBuilderStore::state();
        $view = TemplateMatch::forPost(ThemeBuilderStore::views($state), self::postFacts($post));
        $report = ['checked' => true, 'template' => $view === null ? null : ['id' => (int) $view['id'], 'title' => (string) $view['title'], 'default' => (bool) $view['default']]];
        $findings = [];
        foreach (['header', 'footer'] as $area) {
            $where = TemplateMatch::area($view, $area);
            $row = ['state' => $where['state']];
            if ($where['state'] === 'layout') {
                $row['layout_id'] = $where['layout_id'];
                $layoutPost = get_post($where['layout_id']);
                if (!$layoutPost) {
                    $row['note'] = 'The layout post does not exist.';
                } else {
                    try {
                        $layout = Layout::fromContent((string) $layoutPost->post_content);
                        foreach (DeliveryCheck::check($layout->roots(), ['area' => $area, 'link_status' => [self::class, 'linkStatus']]) as $finding) {
                            $findings[] = $finding + ['layout_id' => $where['layout_id']];
                        }
                    } catch (\Throwable $e) {
                        $row['note'] = 'The layout could not be read, so it was not checked.';
                    }
                }
            } elseif ($where['state'] === 'theme') {
                $row['note'] = 'No Theme Builder layout: the theme\'s own ' . $area . ' shows; it was not checked.';
            } else {
                $row['note'] = 'The template hides the ' . $area . ' on this page.';
            }
            $report[$area] = $row;
        }
        if ($view === null) {
            $report['note'] = 'No Theme Builder template applies to this page.';
        }
        return ['report' => $report, 'findings' => $findings];
    }

    /** @return array{id: int, post_type: string, front_page: bool, ancestors: int[], terms: array<string, int[]>} */
    private static function postFacts(\WP_Post $post): array
    {
        $terms = [];
        foreach ((array) get_object_taxonomies((string) $post->post_type) as $taxonomy) {
            $ids = wp_get_object_terms($post->ID, (string) $taxonomy, ['fields' => 'ids']);
            if (is_array($ids) && count($ids) > 0) {
                $terms[(string) $taxonomy] = array_map('intval', $ids);
            }
        }
        return [
            'id' => (int) $post->ID,
            'post_type' => (string) $post->post_type,
            'front_page' => get_option('show_on_front') === 'page' && (int) get_option('page_on_front') === (int) $post->ID,
            'ancestors' => array_map('intval', (array) get_post_ancestors($post)),
            'terms' => $terms,
        ];
    }

    /** @return string[] */
    private static function publicTypes(): array
    {
        $types = array_values((array) get_post_types(['public' => true]));
        return array_values(array_diff(array_map('strval', $types), ['attachment']));
    }

    private static function linkedPostId(string $url): int
    {
        $url = trim($url);
        if ($url === '' || $url[0] === '#' || preg_match('/^(mailto|tel|sms|javascript|data):/i', $url) === 1) {
            return 0;
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return 0;
        }
        $home = wp_parse_url(home_url('/'));
        if (isset($parts['host'])) {
            $bare = static function (string $host): string {
                return (string) preg_replace('/^www\./', '', strtolower($host));
            };
            if (!is_array($home) || !isset($home['host']) || $bare((string) $parts['host']) !== $bare((string) $home['host'])) {
                return 0;
            }
        } elseif (!isset($parts['path']) && !isset($parts['query'])) {
            return 0;
        }
        if (isset($parts['query'])) {
            parse_str((string) $parts['query'], $query);
            foreach (['p', 'page_id'] as $key) {
                if (isset($query[$key]) && is_scalar($query[$key]) && (int) $query[$key] > 0) {
                    return (int) $query[$key];
                }
            }
        }
        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        if ($path !== '' && $path[0] !== '/') {
            return 0; // a relative path depends on the page it is on
        }
        $homePath = is_array($home) && isset($home['path']) ? rtrim((string) $home['path'], '/') : '';
        if ($homePath !== '' && strpos($path, $homePath) === 0) {
            $path = substr($path, strlen($homePath));
        }
        $path = trim($path, '/');
        if ($path === '') {
            return 0;
        }
        $id = (int) url_to_postid(home_url('/' . $path . '/'));
        if ($id > 0) {
            return $id;
        }
        // A draft has no public address yet; its future address is its path.
        $found = get_page_by_path($path, OBJECT, self::LINK_TYPES);
        return $found instanceof \WP_Post ? (int) $found->ID : 0;
    }
}
