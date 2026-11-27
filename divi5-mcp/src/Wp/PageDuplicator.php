<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Mcp\ToolException;

/**
 * duplicate_page: a new DRAFT with the source's layout (exact bytes), page CSS and Divi page settings (the _et_ meta),
 * page template, featured image, excerpt and, unless switched off, the All in One SEO fields and the structured data.
 * Never the source's slug, never published. Undo: trash_content on the copy.
 */
final class PageDuplicator
{
    /** Meta that is never copied: editor locks and this plugin's own histories (they belong to the source). */
    const SKIP_META = ['_edit_lock', '_edit_last', '_wp_old_slug', '_wp_trash_meta_status', '_wp_trash_meta_time', PageCss::HISTORY_META, StructuredDataStore::HISTORY];

    public static function duplicate(array $args): array
    {
        $sourceId = isset($args['post_id']) && is_numeric($args['post_id']) ? (int) $args['post_id'] : 0;
        $source = $sourceId > 0 ? get_post($sourceId) : null;
        if (!$source) {
            throw new ToolException(sprintf('No page or post with ID %d. Use list_content to find valid IDs.', $sourceId));
        }
        if (!in_array((string) $source->post_type, ['page', 'post'], true)) {
            throw new ToolException(sprintf('Post %d is of type "%s". duplicate_page copies pages and posts; library layouts and Theme Builder layouts have their own tools.', $sourceId, (string) $source->post_type));
        }
        if (!current_user_can('edit_post', $sourceId)) {
            throw new ToolException(sprintf('You may not edit post %d, so it cannot be duplicated.', $sourceId));
        }
        $typeObject = PageStore::postTypeObject((string) $source->post_type);
        if (!current_user_can($typeObject->cap->create_posts)) {
            throw new ToolException(sprintf('The connected WordPress user may not create posts of type "%s".', (string) $source->post_type));
        }
        $flag = static function (string $key, bool $default) use ($args): bool {
            if (!array_key_exists($key, $args) || $args[$key] === null) {
                return $default;
            }
            if (!is_bool($args[$key])) {
                throw new ToolException(sprintf('"%s" must be true or false.', $key));
            }
            return $args[$key];
        };
        $copySeo = $flag('copy_seo', true);
        $title = isset($args['title']) && is_string($args['title']) && trim($args['title']) !== '' ? trim($args['title']) : (string) $source->post_title . ' (copy)';
        $slug = '';
        if (isset($args['slug']) && is_string($args['slug']) && trim($args['slug']) !== '') {
            $slug = sanitize_title($args['slug']);
            if ($slug === '' || $slug === (string) $source->post_name) {
                throw new ToolException('"slug" must differ from the slug of the source page ("' . (string) $source->post_name . '"): two pages cannot share a URL.');
            }
        }
        $parent = (int) $source->post_parent;
        if (array_key_exists('parent', $args) && $args['parent'] !== null) {
            $parent = is_numeric($args['parent']) ? (int) $args['parent'] : -1;
            $p = $parent > 0 ? get_post($parent) : null;
            if ($parent < 0 || ($parent > 0 && (!$p || (string) $p->post_type !== (string) $source->post_type))) {
                throw new ToolException('"parent" must be the ID of another ' . (string) $source->post_type . ' (or 0 for none).');
            }
        }

        $fields = [
            'post_type' => (string) $source->post_type,
            'post_status' => 'draft',
            'post_title' => $title,
            'post_name' => $slug,
            'post_content' => (string) $source->post_content,
            'post_excerpt' => (string) $source->post_excerpt,
            'post_parent' => $parent,
            'menu_order' => (int) $source->menu_order,
            'comment_status' => (string) $source->comment_status,
            'ping_status' => (string) $source->ping_status,
            'post_password' => (string) $source->post_password, // a protected page must not become public by copying
        ];
        $newId = wp_insert_post(wp_slash($fields), true);
        if (is_wp_error($newId)) {
            throw new ToolException('WordPress could not create the copy: ' . $newId->get_error_message());
        }
        $newId = (int) $newId;

        $copied = [];
        $skipped = [];
        foreach (get_post_meta($sourceId) as $key => $values) {
            $key = (string) $key;
            if (in_array($key, self::SKIP_META, true) || (!$copySeo && ($key === StructuredDataStore::META || strpos($key, '_aioseo_') === 0))) {
                continue;
            }
            // Allow-list: Divi's layout/page settings, the template, the featured image, this plugin's own data and
            // (copy_seo) AIOSEO. Other plugins' meta (a canonical URL, redirects, cache flags) would point the copy
            // at the source, so it stays behind and is reported.
            if (preg_match('/^(_et_|et_|_divi5_mcp_|_aioseo_)/', $key) !== 1 && !in_array($key, ['_wp_page_template', '_thumbnail_id'], true)) {
                $skipped[] = $key;
                continue;
            }
            delete_post_meta($newId, $key);
            foreach ((array) $values as $value) {
                add_post_meta($newId, $key, wp_slash(maybe_unserialize($value)));
            }
            $copied[] = $key;
        }

        $warnings = [];
        $seo = 'not copied (copy_seo false)';
        if ($copySeo) {
            $seo = self::copySeo($sourceId, $newId, $warnings);
        }
        clean_post_cache($newId);
        $stored = get_post($newId);
        $storedContent = $stored ? (string) $stored->post_content : '';
        if ($storedContent !== (string) $source->post_content) {
            $warnings[] = 'WordPress changed the content while saving the copy (content filters of the connected user, for example without unfiltered_html); compare the copy before using it.';
        }
        $hash = '';
        try {
            $hash = Layout::fromContent($storedContent)->contentHash();
        } catch (\Throwable $e) {
            $hash = '';
        }
        return [
            'post_id' => $newId,
            'source_id' => $sourceId,
            'status' => 'draft',
            'title' => $title,
            'slug' => $slug === '' ? null : $slug,
            'content_identical' => $storedContent === (string) $source->post_content,
            'content_hash' => $hash,
            'copied_meta_keys' => $copied,
            'skipped_meta_keys' => $skipped,
            'password_protected' => (string) $source->post_password !== '',
            'featured_image_id' => (int) get_post_meta($newId, '_thumbnail_id', true) ?: null,
            'seo' => $seo,
            'structured_data' => $copySeo ? count(StructuredDataStore::entries($newId)) . ' entries copied' : 'not copied',
            'warnings' => $warnings,
            'next_step' => 'The copy is a DRAFT: get_preview_link {post_id: ' . $newId . '} to look at it. It gets its own URL when it is published (set_page_meta); give it its own focus keyphrase (set_seo). Remove it with trash_content.',
        ];
    }

    /** @param string[] $warnings */
    private static function copySeo(int $sourceId, int $newId, array &$warnings): string
    {
        if (!SeoStore::isAvailable()) {
            return 'No supported SEO plugin is active: no SEO fields to copy';
        }
        try {
            $f = SeoStore::get($sourceId);
        } catch (\Throwable $e) {
            $warnings[] = 'The SEO fields of the source could not be read; set them on the copy with set_seo.';
            return 'not copied (unreadable)';
        }
        $args = [];
        foreach (['title', 'description', 'focus_keyphrase', 'og_title', 'og_description', 'og_image_url', 'twitter_title', 'twitter_description'] as $k) {
            if (isset($f[$k]) && is_string($f[$k]) && $f[$k] !== '') {
                $args[$k] = $f[$k];
            }
        }
        if (!empty($f['additional_keyphrases']) && is_array($f['additional_keyphrases'])) {
            $args['additional_keyphrases'] = array_values($f['additional_keyphrases']);
        }
        if (isset($f['robots_use_site_default']) && $f['robots_use_site_default'] === false) {
            $args['noindex'] = !empty($f['noindex']);
            $args['nofollow'] = !empty($f['nofollow']);
        }
        if (count($args) === 0) {
            return 'the source has no SEO fields of its own';
        }
        try {
            $r = SeoStore::set($newId, $args);
        } catch (\Throwable $e) {
            $warnings[] = 'The SEO fields could not be written to the copy; set them with set_seo.';
            return 'not copied (write failed)';
        }
        if (empty($r['verified'])) {
            $warnings[] = 'Not every SEO field of the copy could be verified; check get_seo on the copy.';
        }
        return 'copied: ' . implode(', ', array_keys($args)) . ' (the canonical URL is not copied: the copy is its own page)';
    }
}
