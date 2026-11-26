<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Design\CssHistory;
use Divi5Mcp\Design\CssRuleException;
use Divi5Mcp\Design\CssRules;
use Divi5Mcp\Mcp\ToolException;

/** The page-level custom CSS (post meta _et_pb_custom_css) and its history of earlier values. */
final class PageCss
{
    const META = '_et_pb_custom_css';
    const HISTORY_META = '_divi5_mcp_css_history';

    public static function read(int $postId): string
    {
        $value = get_post_meta($postId, self::META, true);
        return is_string($value) ? $value : '';
    }

    /** @return array<int, array{time: string, user: string, css: string}> newest first */
    public static function history(int $postId): array
    {
        return CssHistory::normalize(get_post_meta($postId, self::HISTORY_META, true));
    }

    /** @return string[] host names url() may point to: this site's */
    public static function allowedHosts(): array
    {
        $hosts = [];
        foreach ([home_url('/'), site_url('/')] as $url) {
            $host = wp_parse_url($url, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[strtolower($host)] = true;
            }
        }
        return array_keys($hosts);
    }

    /**
     * Stores $css (already checked by CssRules) after putting the current value in the history. The value is read back:
     * a database column that drops or changes characters (a utf8 column drops 4-byte characters) could turn accepted CSS
     * into CSS the rules would refuse. When the stored value is not byte-identical it is checked again; if it fails the
     * previous value is put back and a ToolException is thrown, otherwise it is kept and reported as stored_differs.
     *
     * @return array{stored: bool, stored_differs: bool, changed: bool, snapshot: bool, cache_cleared: ?bool, history_count: int}
     * @throws ToolException when the database altered the CSS into something the rules refuse (the change is reverted)
     */
    public static function write(int $postId, string $css): array
    {
        $current = self::read($postId);
        if ($current === $css) {
            return ['stored' => true, 'stored_differs' => false, 'changed' => false, 'snapshot' => false, 'cache_cleared' => null, 'history_count' => count(self::history($postId))];
        }
        $hadMeta = metadata_exists('post', $postId, self::META);
        if ($css === '') {
            delete_post_meta($postId, self::META);
        } else {
            update_post_meta($postId, self::META, wp_slash($css));
        }
        $readBack = self::read($postId);
        $differs = $readBack !== $css;
        if ($differs && $readBack === $current) {
            // Nothing changed: a filter refused the update. The history is left alone.
            return ['stored' => false, 'stored_differs' => false, 'changed' => false, 'snapshot' => false, 'cache_cleared' => null, 'history_count' => count(self::history($postId))];
        }
        if ($differs) {
            try {
                if ($readBack === '') {
                    throw new CssRuleException('internal', 'Rule "internal": the stored CSS is empty.');
                }
                if (CssRules::clean($readBack, self::allowedHosts()) !== $readBack) {
                    throw new CssRuleException('internal', 'Rule "internal": the stored CSS is not in the normal form (comment-free, normalised line endings).');
                }
            } catch (CssRuleException $e) {
                if ($hadMeta) {
                    update_post_meta($postId, self::META, wp_slash($current));
                } else {
                    delete_post_meta($postId, self::META);
                }
                throw new ToolException('The database altered the CSS while storing it (the stored text differs from the text that passed the CSS rules, for example because the column dropped characters), and the altered CSS is not allowed: ' . $e->getMessage() . ' The change was reverted; the previous CSS is still in place. Use only ASCII characters in the CSS (write other characters as CSS escapes such as \\e9 ).');
            }
        }
        $user = wp_get_current_user();
        $history = CssHistory::push(self::history($postId), $current, gmdate('c'), $user instanceof \WP_User && $user->exists() ? (string) $user->user_login : '');
        update_post_meta($postId, self::HISTORY_META, wp_slash($history));
        return ['stored' => true, 'stored_differs' => $differs, 'changed' => true, 'snapshot' => true, 'cache_cleared' => self::clearCache($postId), 'history_count' => count($history)];
    }

    /**
     * Asks Divi to drop its static CSS files for this post, when it has a function for it.
     *
     * @return bool|null true = asked, false = the call failed, null = Divi offers no such function
     */
    public static function clearCache(int $postId): ?bool
    {
        try {
            if (class_exists('ET_Core_PageResource') && method_exists('ET_Core_PageResource', 'remove_static_resources')) {
                \ET_Core_PageResource::remove_static_resources($postId, 'all', true);
                return true;
            }
            if (function_exists('et_core_page_resource_auto_clear')) {
                et_core_page_resource_auto_clear();
                return true;
            }
        } catch (\Throwable $e) {
            return false;
        }
        return null;
    }
}
