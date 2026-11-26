<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;

/**
 * Short-lived, read-only links that let anyone with the link see ONE post
 * (also a draft) without logging in. Only the SHA-256 of the random token is
 * stored; the token itself exists only in the link.
 */
final class PreviewLink
{
    const QUERY_VAR = 'divi5_mcp_preview';
    const PREFIX = 'divi5_mcp_pv_';
    const TTL = 1800;
    const TYPES = ['page', 'post'];

    /** @var int post the current request may see, 0 = none */
    private static $postId = 0;

    // ----------------------------------------------------------- pure helpers

    public static function isWellFormed(string $token): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $token) === 1;
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Transient name: the prefix and the first 16 hex characters of the token hash. */
    public static function keyFor(string $token): string
    {
        return self::PREFIX . substr(self::hashOf($token), 0, 16);
    }

    /**
     * @param mixed $stored the transient value
     * @return int the post ID the token is valid for, 0 when the record is not valid for $token at $now
     */
    public static function postIdFrom($stored, string $token, int $now): int
    {
        if (!self::isWellFormed($token) || !is_array($stored)) {
            return 0;
        }
        if (!isset($stored['hash'], $stored['post_id'], $stored['expires']) || !is_string($stored['hash'])) {
            return 0;
        }
        if (!hash_equals($stored['hash'], self::hashOf($token))) {
            return 0;
        }
        if ((int) $stored['expires'] <= $now) {
            return 0;
        }
        return (int) $stored['post_id'];
    }

    // -------------------------------------------------------------- the link

    /**
     * @return array{url: string, expires_at: string, post_id: int, note: string}
     * @throws ToolException
     */
    public static function create(\WP_Post $post): array
    {
        if (!in_array((string) $post->post_type, self::TYPES, true)) {
            throw new ToolException(sprintf('Post %d is of type "%s"; preview links are available for: %s.', $post->ID, $post->post_type, implode(', ', self::TYPES)));
        }
        if ((string) $post->post_status === 'trash') {
            throw new ToolException(sprintf('Post %d is in the trash and cannot be previewed. Restore it first.', $post->ID));
        }
        try {
            $token = bin2hex(random_bytes(32));
        } catch (\Throwable $e) {
            throw new ToolException('A secure random token could not be generated on this server, so no preview link was made.');
        }
        $expires = time() + self::TTL;
        TempStore::set(self::keyFor($token), ['post_id' => (int) $post->ID, 'expires' => $expires, 'hash' => self::hashOf($token)], self::TTL);

        return [
            'url' => add_query_arg(self::QUERY_VAR, $token, self::baseUrl($post)),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires),
            'post_id' => (int) $post->ID,
            'note' => 'The link is valid for 30 minutes and shows exactly one post, read-only, to anyone who has it, without logging in. It is not indexed and not cached. Third-party scripts on the page (analytics, for example) will see the URL, so treat it as private. Open it at desktop and phone width and look at it before you report the work as done.',
        ];
    }

    private static function baseUrl(\WP_Post $post): string
    {
        $id = (int) $post->ID;
        if (in_array((string) $post->post_status, ['publish', 'private'], true)) {
            $link = get_permalink($id);
            if (is_string($link) && $link !== '') {
                return $link;
            }
        }
        // Drafts and other unpublished states have no pretty URL: use the plain ID form.
        return add_query_arg((string) $post->post_type === 'page' ? 'page_id' : 'p', $id, home_url('/'));
    }

    // ---------------------------------------------------------- front-end side

    /** Called on "init" only when the query variable is in the URL. Does nothing for an invalid or expired token. */
    public static function boot(): void
    {
        if (is_admin() || !isset($_GET[self::QUERY_VAR]) || !is_string($_GET[self::QUERY_VAR])) {
            return;
        }
        $token = strtolower(trim(wp_unslash($_GET[self::QUERY_VAR])));
        if (!self::isWellFormed($token)) {
            return;
        }
        $postId = self::postIdFrom(TempStore::get(self::keyFor($token)), $token, time());
        if ($postId < 1) {
            return;
        }

        self::$postId = $postId;
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        // Nothing of this request may end up in a (persistent) object cache: the post is shown
        // with a changed status, and a cached copy would outlive the request.
        wp_suspend_cache_addition(true);
        add_action('pre_get_posts', [self::class, 'noCaching'], 1);
        add_action('shutdown', [self::class, 'cleanUp'], 0);
        add_filter('wp_headers', [self::class, 'headers']);
        add_filter('posts_results', [self::class, 'showPost'], 10, 2);
        add_filter('show_admin_bar', '__return_false', 99);
        add_filter('comments_open', '__return_false', 99);
        add_filter('pings_open', '__return_false', 99);
        add_filter('wp_robots', [self::class, 'robots'], 99);
        add_filter('sgo_bypass_query_params', [self::class, 'bypassParams']);
    }

    /**
     * SiteGround Speed Optimizer does not cache requests that carry one of these query parameters. UNVERIFIED on the
     * host's NGINX layer (the plugin only controls its own file cache and the X-Cache-Enabled header).
     *
     * @param mixed $params
     * @return array<int, string>
     */
    public static function bypassParams($params): array
    {
        $params = is_array($params) ? $params : [];
        if (!in_array(self::QUERY_VAR, $params, true)) {
            $params[] = self::QUERY_VAR;
        }
        return $params;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function headers($headers): array
    {
        $headers = is_array($headers) ? $headers : [];
        $headers['X-Robots-Tag'] = 'noindex, nofollow';
        $headers['Cache-Control'] = 'no-store, private';
        $headers['Pragma'] = 'no-cache';
        $headers['Referrer-Policy'] = 'no-referrer';
        return $headers;
    }

    /** @param mixed $query */
    public static function noCaching($query): void
    {
        if ($query instanceof \WP_Query && $query->is_main_query()) {
            $query->set('cache_results', false);
            $query->set('update_post_meta_cache', false);
            $query->set('update_post_term_cache', false);
        }
    }

    /**
     * Belt and braces: drops the cached copies of this one post. Deliberately not clean_post_cache():
     * that also invalidates query caches site-wide and fires hooks cache plugins listen to.
     */
    public static function cleanUp(): void
    {
        if (self::$postId > 0) {
            wp_cache_delete(self::$postId, 'posts');
            wp_cache_delete(self::$postId, 'post_meta');
        }
    }

    /**
     * @param array<string, mixed> $robots
     * @return array<string, mixed>
     */
    public static function robots($robots): array
    {
        $robots = is_array($robots) ? $robots : [];
        $robots['noindex'] = true;
        $robots['nofollow'] = true;
        unset($robots['max-image-preview']);
        return $robots;
    }

    /**
     * Shows the one post of the token to this request, whatever its status: for the main
     * singular query, when exactly that post was found, it is presented as published.
     * The post ID is checked against the token, so the token reveals no other post.
     *
     * @param mixed $posts
     * @param \WP_Query $query
     * @return mixed
     */
    public static function showPost($posts, $query)
    {
        if (self::$postId < 1 || !is_array($posts) || count($posts) !== 1 || !($query instanceof \WP_Query)) {
            return $posts;
        }
        if (!$query->is_main_query() || !($query->is_single() || $query->is_page())) {
            return $posts;
        }
        $post = $posts[0];
        if (!($post instanceof \WP_Post) || (int) $post->ID !== self::$postId || !in_array((string) $post->post_type, self::TYPES, true)) {
            return $posts;
        }
        if ((string) $post->post_status !== 'publish' && (string) $post->post_status !== 'trash') {
            // Never change the original object (it may be cached): present a copy as published.
            $copy = clone $post;
            $copy->post_status = 'publish';
            $posts[0] = $copy;
        }
        return $posts;
    }
}
