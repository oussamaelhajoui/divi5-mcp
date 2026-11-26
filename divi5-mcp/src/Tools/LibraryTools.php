<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\MediaRules;

/** Looking at what is already in the media library (list_media), improving existing items (update_media) and removing unused ones (trash_media). */
final class LibraryTools extends AbstractToolProvider
{
    const MAX_PER_PAGE = 100;
    const SCAN_LIMIT = 1000;
    const USED_IN_MAX_ITEMS = 20;
    const USED_IN_SHOW = 5;
    const ORIENTATIONS = ['landscape', 'portrait', 'square'];

    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'list_media',
            'Lists what is ALREADY in this site\'s media library, newest first, so you can reuse it before importing anything: id, url, thumbnail_url (medium size: open it to look at the picture), alt and has_alt, title, filename, width, height, mime, is_webp, filesize, uploaded date and used_in (up to 5 posts that use the image, filled in for pages of at most 20 items). Images only by default (mime "image"; use "image/webp", "video" or "all" to change that). Filters: search (title, caption, file name), min_width, orientation (landscape, portrait, square). Look at the candidates, reuse a suitable existing photo (real photos of the business beat stock), and add a missing alt with update_media. Import a new image with import_media only when nothing suitable exists.',
            [
                'search' => ['type' => 'string', 'description' => 'Optional search text.'],
                'mime' => ['type' => 'string', 'description' => 'Default "image". A type group ("image", "video", "audio"), a full type ("image/webp") or "all".'],
                'min_width' => ['type' => 'integer', 'description' => 'Only images at least this wide in pixels. Default 0.'],
                'orientation' => ['type' => 'string', 'enum' => self::ORIENTATIONS, 'description' => 'Optional: landscape, portrait or square.'],
                'per_page' => ['type' => 'integer', 'description' => 'Items per page, 1-100, default 20.'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1.'],
            ],
            [],
            'pages',
            Tool::RISK_READ,
            'upload_files',
            [self::class, 'listMedia']
        ));

        $registry->register(new Tool(
            'update_media',
            'Improves an EXISTING media library item without re-uploading it: set a missing or poor alt text, a better title or a caption. The alt follows the rules of import_media (at least 8 characters, describing what can be seen, not just the file name). The file is never renamed, so URLs keep working. Needs the upload_files capability and the right to edit that item.',
            [
                'attachment_id' => ['type' => 'integer', 'description' => 'ID of the media item (from list_media).'],
                'alt' => ['type' => 'string', 'description' => 'Alt text for an image: a real description, at least 8 characters.'],
                'title' => ['type' => 'string', 'description' => 'Media title.'],
                'caption' => ['type' => 'string', 'description' => 'Caption; an empty string clears it.'],
            ],
            ['attachment_id'],
            'pages',
            Tool::RISK_WRITE,
            'upload_files',
            [self::class, 'updateMedia']
        ));

        $registry->register(new Tool(
            'trash_media',
            'Removes one media library item that is no longer needed. When the site has a media trash (MEDIA_TRASH on), the item goes to the trash and can be restored from Media > Library (Trash) in the WordPress admin. Without a media trash (the WordPress default) WordPress can only delete it permanently: the file and all its sizes are removed and this CANNOT be undone, so the call is refused unless permanent: true is passed explicitly (ask the human first). Refused while the item is used in content (the used_in lookup of list_media: url or attachment id in a page, post or layout, or featured image, plus the site logo and site icon) unless force: true; a forced removal breaks those images. Needs upload_files and the right to delete that item. Call list_media first and show the human what will be removed.',
            [
                'attachment_id' => ['type' => 'integer', 'description' => 'ID of the media item (from list_media).'],
                'permanent' => ['type' => 'boolean', 'description' => 'Only when the site has no media trash: true deletes the file permanently (cannot be undone). Ignored when there is a media trash: the item then always goes to the trash.'],
                'force' => ['type' => 'boolean', 'description' => 'true removes the item even though content still uses it (those images break). Default false.'],
            ],
            ['attachment_id'],
            'pages',
            Tool::RISK_WRITE,
            'upload_files',
            [self::class, 'trashMedia']
        ));
    }

    public static function trashMedia(array $args): array
    {
        $id = ContentTools::intArg($args, 'attachment_id', 0);
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || (string) $post->post_type !== 'attachment') {
            throw new ToolException(sprintf('No media item with ID %d. Use list_media to find valid IDs.', $id));
        }
        if (!current_user_can('delete_post', $post->ID)) {
            throw new ToolException(sprintf('The connected WordPress user may not delete media item %d. Nothing was changed.', $post->ID));
        }
        $permanent = self::flag($args, 'permanent');
        $force = self::flag($args, 'force');
        $hasTrash = defined('MEDIA_TRASH') && MEDIA_TRASH;
        if ($hasTrash && (string) $post->post_status === 'trash') {
            throw new ToolException(sprintf('Media item %d is already in the trash. Restore or delete it from Media > Library (Trash) in the WordPress admin.', $post->ID));
        }
        if (!$hasTrash && !$permanent) {
            throw new ToolException(sprintf('This site has no media trash (MEDIA_TRASH is off, the WordPress default), so removing media item %d would delete the file and all its sizes PERMANENTLY; it cannot be undone. Nothing was changed. Only if the human explicitly agrees, call trash_media again with permanent: true.', $post->ID));
        }

        $url = (string) wp_get_attachment_url($post->ID);
        $usage = self::usage((int) $post->ID, $url);
        if (count($usage['places']) > 0 && !$force) {
            throw new ToolException(sprintf(
                'Media item %d is still used: %s. Removing it would break those images. Nothing was changed. Replace it there first (update_module), or pass force: true if the human agrees that those images break.',
                $post->ID,
                implode('; ', $usage['places'])
            ));
        }

        $filename = wp_basename((string) get_attached_file($post->ID));
        $title = (string) $post->post_title;
        $result = wp_delete_attachment($post->ID, !$hasTrash);
        if (!$result) {
            throw new ToolException(sprintf('WordPress could not %s media item %d.', $hasTrash ? 'move to the trash' : 'delete', $post->ID));
        }
        clean_post_cache($post->ID);
        $after = get_post($post->ID);
        $out = [
            'attachment_id' => (int) $post->ID,
            'title' => $title,
            'filename' => $filename,
            'action' => $hasTrash ? 'trashed' : 'deleted_permanently',
            'status' => $after ? (string) $after->post_status : 'deleted',
            'forced' => $force && count($usage['places']) > 0,
            'was_used_in' => $usage['places'],
            'message' => $hasTrash
                ? 'The item was moved to the media trash. Restore it from Media > Library (Trash) in the WordPress admin; it is deleted for good when the trash is emptied.'
                : 'The item and its files were deleted permanently. This cannot be undone.',
        ];
        if ($hasTrash && $permanent) {
            $out['note'] = 'permanent: true was ignored because this site has a media trash; empty the trash in the WordPress admin to delete it for good.';
        }
        return $out;
    }

    /** permanent / force: only a real true (or "true") counts. */
    private static function flag(array $args, string $key): bool
    {
        return array_key_exists($key, $args) && ($args[$key] === true || $args[$key] === 'true');
    }

    /**
     * Where an attachment is used, independent of who may edit those posts: the used_in lookup (content and featured
     * image) plus the site logo and site icon.
     *
     * @return array{places: string[]}
     */
    private static function usage(int $id, string $url): array
    {
        $places = [];
        $rows = self::usageRows($id, $url);
        if ($rows === null) {
            throw new ToolException(sprintf('Could not check where media item %d is used, so it was not removed. Nothing was changed.', $id));
        }
        $hidden = 0;
        foreach ($rows as $row) {
            if (current_user_can('edit_post', (int) $row['ID'])) {
                $places[] = sprintf('post %d "%s"', (int) $row['ID'], (string) $row['post_title']);
            } else {
                $hidden++;
            }
        }
        if ($hidden > 0) {
            $places[] = sprintf('%d other post(s) the connected user cannot edit', $hidden);
        }
        try {
            if ((int) get_option('site_icon') === $id) {
                $places[] = 'the site icon';
            }
            if ((int) get_theme_mod('custom_logo') === $id) {
                $places[] = 'the site logo';
            }
        } catch (\Throwable $e) {
            // the content lookup above still counts
        }
        return ['places' => $places];
    }

    public static function listMedia(array $args): array
    {
        $mime = isset($args['mime']) && is_string($args['mime']) && trim($args['mime']) !== '' ? strtolower(trim($args['mime'])) : 'image';
        if ($mime !== 'all' && preg_match('~^[a-z]+(?:/[a-z0-9.+-]+)?$~', $mime) !== 1) {
            throw new ToolException('"mime" must be a type group such as "image" or "video", a full type such as "image/webp", or "all".');
        }
        $minWidth = isset($args['min_width']) ? (int) $args['min_width'] : 0;
        if ($minWidth < 0) {
            throw new ToolException('"min_width" must be 0 or more (pixels).');
        }
        $orientation = isset($args['orientation']) && is_string($args['orientation']) && trim($args['orientation']) !== '' ? strtolower(trim($args['orientation'])) : '';
        if ($orientation !== '' && !in_array($orientation, self::ORIENTATIONS, true)) {
            throw new ToolException('"orientation" must be one of: ' . implode(', ', self::ORIENTATIONS) . '.');
        }
        $perPage = max(1, min(self::MAX_PER_PAGE, ContentTools::intArg($args, 'per_page', 20)));
        $page = max(1, ContentTools::intArg($args, 'page', 1));

        $query = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'orderby' => 'date',
            'order' => 'DESC',
            'ignore_sticky_posts' => true,
        ];
        if ($mime !== 'all') {
            $query['post_mime_type'] = $mime;
        }
        $search = ContentTools::strArg($args, 'search');
        if ($search !== null && trim($search) !== '') {
            $query['s'] = $search;
        }
        if (!current_user_can('edit_others_posts')) {
            $query['author'] = get_current_user_id();
        }

        $filtered = $minWidth > 0 || $orientation !== '';
        if ($filtered) {
            // Sizes live in serialized metadata, so filter in PHP over the newest items and page the result.
            $all = new \WP_Query($query + ['posts_per_page' => self::SCAN_LIMIT, 'fields' => 'ids', 'no_found_rows' => true]);
            $ids = [];
            foreach ($all->posts as $id) {
                $size = self::size((int) $id);
                if ($minWidth > 0 && $size[0] < $minWidth) {
                    continue;
                }
                if ($orientation !== '' && self::orientationOf($size[0], $size[1]) !== $orientation) {
                    continue;
                }
                $ids[] = (int) $id;
            }
            $total = count($ids);
            $pageIds = array_slice($ids, ($page - 1) * $perPage, $perPage);
        } else {
            $result = new \WP_Query($query + ['posts_per_page' => $perPage, 'paged' => $page, 'fields' => 'ids']);
            $pageIds = array_map('intval', $result->posts);
            $total = (int) $result->found_posts;
        }

        $withUsage = count($pageIds) <= self::USED_IN_MAX_ITEMS;
        $items = [];
        foreach ($pageIds as $id) {
            $items[] = self::item($id, $withUsage);
        }
        $out = [
            'items' => $items,
            'total' => $total,
            'total_pages' => (int) ceil($total / $perPage),
            'page' => $page,
            'per_page' => $perPage,
            'mime' => $mime,
        ];
        if (!$withUsage) {
            $out['used_in_note'] = 'used_in is only filled in for pages of at most ' . self::USED_IN_MAX_ITEMS . ' items; ask for a smaller per_page.';
        }
        if ($filtered && $total >= self::SCAN_LIMIT) {
            $out['note'] = 'The filters were applied to the newest ' . self::SCAN_LIMIT . ' items only.';
        }
        return $out;
    }

    public static function updateMedia(array $args): array
    {
        $id = ContentTools::intArg($args, 'attachment_id', 0);
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || (string) $post->post_type !== 'attachment') {
            throw new ToolException(sprintf('No media item with ID %d. Use list_media to find valid IDs.', $id));
        }
        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf('You may not edit media item %d, so it cannot be changed through this tool.', $post->ID));
        }
        $given = [];
        foreach (['alt', 'title', 'caption'] as $field) {
            if (array_key_exists($field, $args) && $args[$field] !== null) {
                if (!is_string($args[$field])) {
                    throw new ToolException(sprintf('"%s" must be text.', $field));
                }
                $given[] = $field;
            }
        }
        if (count($given) === 0) {
            throw new ToolException('Nothing to change: pass at least one of alt, title, caption.');
        }

        $isImage = strpos((string) $post->post_mime_type, 'image/') === 0;
        $changes = [];
        if (in_array('alt', $given, true)) {
            if (!$isImage) {
                throw new ToolException('"alt" only applies to images; this item is ' . (string) $post->post_mime_type . '. For a video, change title or caption.');
            }
            $file = (string) get_attached_file($post->ID);
            $slug = sanitize_title((string) pathinfo($file, PATHINFO_FILENAME));
            $problem = MediaRules::altProblem(trim($args['alt']), $slug);
            if ($problem !== null) {
                throw new ToolException($problem);
            }
        }
        $title = null;
        if (in_array('title', $given, true)) {
            $title = sanitize_text_field($args['title']);
            if ($title === '') {
                throw new ToolException('"title" may not be empty.');
            }
        }

        if (in_array('alt', $given, true)) {
            update_post_meta($post->ID, '_wp_attachment_image_alt', wp_slash(sanitize_text_field(trim($args['alt']))));
            $changes[] = 'alt';
        }
        $fields = [];
        if ($title !== null) {
            $fields['post_title'] = $title;
            $changes[] = 'title';
        }
        if (in_array('caption', $given, true)) {
            $fields['post_excerpt'] = sanitize_textarea_field($args['caption']);
            $changes[] = 'caption';
        }
        if (count($fields) > 0) {
            $result = wp_update_post(wp_slash(['ID' => $post->ID] + $fields), true);
            if (is_wp_error($result)) {
                throw new ToolException('WordPress could not update the media item: ' . $result->get_error_message());
            }
        }
        return ['attachment_id' => (int) $post->ID, 'updated' => $changes, 'item' => self::item((int) $post->ID, false), 'note' => 'The file name and url were not changed.'];
    }

    /** @return array<string, mixed> */
    private static function item(int $id, bool $withUsage): array
    {
        $post = get_post($id);
        $url = (string) wp_get_attachment_url($id);
        $size = self::size($id);
        $meta = wp_get_attachment_metadata($id);
        $file = (string) get_attached_file($id);
        $bytes = is_array($meta) && isset($meta['filesize']) ? (int) $meta['filesize'] : ($file !== '' ? (int) @filesize($file) : 0);
        $mime = $post ? (string) $post->post_mime_type : '';
        $alt = trim((string) get_post_meta($id, '_wp_attachment_image_alt', true));
        $thumb = strpos($mime, 'image/') === 0 ? wp_get_attachment_image_url($id, 'medium') : false;
        $item = [
            'id' => $id,
            'url' => $url,
            'thumbnail_url' => is_string($thumb) && $thumb !== '' ? $thumb : $url,
            'alt' => $alt,
            'has_alt' => $alt !== '',
            'title' => $post ? (string) $post->post_title : '',
            'filename' => $file !== '' ? wp_basename($file) : wp_basename($url),
            'width' => $size[0],
            'height' => $size[1],
            'mime' => $mime,
            'is_webp' => $mime === 'image/webp',
            'filesize' => $bytes,
            'uploaded' => $post ? mysql2date('c', (string) $post->post_date_gmt, false) : '',
        ];
        if ($withUsage) {
            $item['used_in'] = self::usedIn($id, $url);
        }
        return $item;
    }

    /** @return array{0: int, 1: int} */
    private static function size(int $id): array
    {
        $meta = wp_get_attachment_metadata($id);
        return is_array($meta) ? [isset($meta['width']) ? (int) $meta['width'] : 0, isset($meta['height']) ? (int) $meta['height'] : 0] : [0, 0];
    }

    private static function orientationOf(int $width, int $height): string
    {
        if ($width <= 0 || $height <= 0) {
            return '';
        }
        $ratio = $width / $height;
        return $ratio > 1.05 ? 'landscape' : ($ratio < 0.95 ? 'portrait' : 'square');
    }

    /**
     * Up to five posts (id and title) whose content has the url or attachment id, or that use it as featured image.
     *
     * @return array<int, array{post_id: int, title: string}>
     */
    private static function usedIn(int $id, string $url): array
    {
        $out = [];
        foreach ((array) self::usageRows($id, $url) as $row) {
            if (count($out) >= self::USED_IN_SHOW) {
                break;
            }
            if (current_user_can('edit_post', (int) $row['ID'])) {
                $out[] = ['post_id' => (int) $row['ID'], 'title' => (string) $row['post_title']];
            }
        }
        return $out;
    }

    /**
     * Up to 15 posts (any author) whose content has the url or attachment id, or that use it as featured image;
     * null when the lookup failed.
     *
     * @return array<int, array{ID: string, post_title: string}>|null
     */
    private static function usageRows(int $id, string $url): ?array
    {
        global $wpdb;
        if ($url === '') {
            return [];
        }
        try {
            $likes = [
                '%' . $wpdb->esc_like($url) . '%',
                '%' . $wpdb->esc_like('"id":' . $id . ',') . '%',
                '%' . $wpdb->esc_like('"id":' . $id . '}') . '%',
                '%' . $wpdb->esc_like('"id":"' . $id . '"') . '%',
            ];
            $sql = "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND post_type NOT IN ('attachment','revision','nav_menu_item') AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s)) ORDER BY post_modified DESC LIMIT 15";
            $rows = $wpdb->get_results($wpdb->prepare($sql, $likes[0], $likes[1], $likes[2], $likes[3], (string) $id), ARRAY_A);
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($rows) ? $rows : null;
    }
}
