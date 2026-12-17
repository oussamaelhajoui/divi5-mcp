<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Layout\RecipientFields;
use Divi5Mcp\Layout\ValidationResult;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\ThemeBuilder\TemplateView;

/**
 * Loads, validates, saves and verifies Divi pages. Every write goes through
 * wp_update_post / wp_insert_post, after a restorable revision of the
 * previous state exists, and is read back and test-rendered afterwards.
 */
final class PageStore
{
    const LIVE_WARNING = 'This page is published: the change is live now.';
    /** Content may be read and edited on these types. */
    const EDIT_TYPES = ['page', 'post', 'et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout'];
    /** New content may be created, and existing content trashed, only on these. */
    const CREATE_TYPES = ['page', 'post', 'et_pb_layout'];
    const TYPES_REFUSED = 'Theme Builder templates (et_template, et_theme_builder) get their own tools later.';
    const REVISIONS_REFUSED = 'This site keeps fewer than 2 revisions per page (revisions are disabled or limited to 1), so changes could not be undone. WordPress must keep at least 2; set WP_POST_REVISIONS to 5 or more (or remove the limit) in wp-config.php, then retry.';
    const META_PREFIXES = ['_et_pb_', '_et_builder_'];
    const SAVE_FIELDS = ['post_title', 'post_name', 'post_status', 'post_parent', 'post_excerpt'];
    const STATUSES = ['draft', 'pending', 'private', 'publish', 'future'];
    const PUBLISHING = ['publish', 'future', 'private'];

    /** True for the types whose content may be read and edited. */
    public static function isAllowedType(string $postType): bool
    {
        return in_array($postType, self::EDIT_TYPES, true);
    }

    /** True for the types that may be created and trashed. */
    public static function canCreateType(string $postType): bool
    {
        return in_array($postType, self::CREATE_TYPES, true);
    }

    /** Message for a type that is not allowed for $action (read/edit, create or trash). */
    public static function typeRefusal(string $postType, string $action, bool $create): string
    {
        return sprintf(
            'Post type "%s" cannot be %s through this tool. Allowed: %s. %s',
            $postType,
            $action,
            '"' . implode('", "', $create ? self::CREATE_TYPES : self::EDIT_TYPES) . '"',
            self::TYPES_REFUSED
        );
    }

    /** A restore point is only worth something when WordPress keeps at least two revisions (-1 = unlimited). */
    public static function revisionLimitAllowsRestore(int $revisionsToKeep): bool
    {
        return $revisionsToKeep < 0 || $revisionsToKeep >= 2;
    }

    /** @throws ToolException when revisions are off or limited to 1 for this post */
    public static function assertRevisionsKept(\WP_Post $post): void
    {
        try {
            $keep = (int) wp_revisions_to_keep($post);
        } catch (\Throwable $e) {
            throw new ToolException(self::REVISIONS_REFUSED);
        }
        if (!self::revisionLimitAllowsRestore($keep)) {
            throw new ToolException(self::REVISIONS_REFUSED);
        }
    }

    private static function revisionExists(int $revisionId): bool
    {
        $revision = get_post($revisionId);
        return $revision && (string) $revision->post_type === 'revision';
    }

    /**
     * @param bool $forEdit true (default) refuses a page whose layout is incomplete (it cannot be edited safely);
     *                      false still returns it, for read-only use (check Layout::isComplete())
     * @return array{post: \WP_Post, layout: Layout}
     */
    public static function load(int $postId, bool $forEdit = true): array
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post) {
            throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $postId));
        }
        if (!self::isAllowedType((string) $post->post_type)) {
            throw new ToolException(sprintf('Post %d: ', $post->ID) . self::typeRefusal((string) $post->post_type, 'read or edited', false));
        }
        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf('You may not edit post %d, so it cannot be changed through this tool. Pick a post the connected WordPress user can edit.', $post->ID));
        }

        $layout = self::parse((string) $post->post_content);
        if ($forEdit && !$layout->isComplete()) {
            throw new ToolException(sprintf(
                'Post %d could not be parsed completely (%s), so it cannot be edited safely through this tool. Edit it in the Visual Builder instead.',
                $post->ID,
                (string) $layout->incompleteReason()
            ));
        }
        return ['post' => $post, 'layout' => $layout];
    }

    /** Validation report without saving anything. */
    public static function dryRun(Layout $layout, ?Layout $before): array
    {
        $result = self::validate($layout, $before);
        return self::report(null, $result->errors, $result->warnings, false, $layout->contentHash(), $layout->isWrapped(), null, null, [
            'ok' => null,
            'html_length' => 0,
            'note' => 'Not rendered: this was a dry run, nothing was saved.',
        ], null, null);
    }

    /**
     * @param array<string,mixed> $postFields extra wp_update_post fields (title, status, ...)
     * @param string|null $template page template ("default" or a template file of the theme); null leaves it alone
     */
    public static function save(\WP_Post $post, Layout $layout, ?Layout $before, array $postFields = [], ?string $template = null): array
    {
        // A form's recipient address never changes as a side effect of a layout write, whichever tool writes it.
        $recipientConfirmed = RecipientFields::takeConfirmation();
        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf('You may not edit post %d, so it cannot be changed through this tool.', $post->ID));
        }
        $result = self::validate($layout, $before);
        self::failOnErrors($result);
        RecipientFields::assertConfirmed($before === null ? [] : $before->roots(), $layout->roots(), $recipientConfirmed);
        $content = self::content($layout);

        unset($postFields['ID'], $postFields['post_content'], $postFields['post_type']);
        $unknown = array_diff(array_map('strval', array_keys($postFields)), self::SAVE_FIELDS);
        if (count($unknown) > 0) {
            throw new ToolException(sprintf(
                'Field%s %s cannot be changed through this tool. Allowed: %s.',
                count($unknown) === 1 ? '' : 's',
                implode(', ', $unknown),
                implode(', ', self::SAVE_FIELDS)
            ));
        }
        self::checkStatus($post->post_type, $postFields);
        if ($template !== null) {
            self::checkTemplate($template, (string) $post->post_type);
        }

        // Lost-update guard: the stored content must still be what the caller read.
        $current = self::storedContent((int) $post->ID);
        if ($current === null || $current !== (string) $post->post_content) {
            throw new ToolException(sprintf('Post %d was changed by someone else after it was read. Call get_page again and retry.', $post->ID));
        }
        self::checkThemeBuilderLayout($post, $postFields, $layout, $content !== $current ? $current : null);
        if ($content !== $current) {
            // A content write needs a restore point that WordPress will actually keep.
            self::assertRevisionsKept($post);
        }

        $warnings = $result->warnings;
        $restoreId = self::restorePoint($post);

        $updated = wp_update_post(wp_slash(['ID' => $post->ID, 'post_content' => $content] + $postFields), true);
        if (is_wp_error($updated)) {
            throw new ToolException('WordPress could not save post ' . $post->ID . ': ' . $updated->get_error_message());
        }
        if ($template !== null) {
            self::writeTemplate((int) $post->ID, $template, $warnings);
        }

        return self::finish((int) $post->ID, $content, $layout, $warnings, true, $restoreId, $current !== '');
    }

    /**
     * @param array<string,mixed> $postFields wp_insert_post fields (post_type, post_title, post_status, ...)
     * @param array<string,string> $meta
     * @param string|null $template page template ("default" or a template file of the theme); overrides a template in $meta
     */
    public static function create(array $postFields, Layout $layout, array $meta, ?string $template = null): array
    {
        $result = self::validate($layout, null);
        self::failOnErrors($result);
        $content = self::content($layout);

        unset($postFields['ID'], $postFields['post_content']);
        $type = isset($postFields['post_type']) ? (string) $postFields['post_type'] : 'page';
        $postFields['post_type'] = $type;
        $typeObject = self::postTypeObject($type);
        if (!current_user_can($typeObject->cap->create_posts)) {
            throw new ToolException(sprintf('The connected WordPress user may not create posts of type "%s" (missing capability "%s").', $type, $typeObject->cap->create_posts));
        }
        if (!isset($postFields['post_status'])) {
            $postFields['post_status'] = 'draft';
        }
        self::checkStatus($type, $postFields);
        if ($template !== null) {
            self::checkTemplate($template, $type);
            unset($meta['_wp_page_template']);
        }

        foreach ($meta as $key => $value) {
            if (!self::isAllowedMetaKey((string) $key) || !is_scalar($value)) {
                throw new ToolException(sprintf(
                    'Meta key "%s" cannot be set while creating a page. Allowed: keys starting with "_et_pb_" or "_et_builder_", and "_wp_page_template", with a plain string value.',
                    $key
                ));
            }
        }

        $metaInput = [];
        foreach ($meta as $key => $value) {
            $metaInput[(string) $key] = (string) $value;
        }

        $id = wp_insert_post(wp_slash(array_merge($postFields, ['post_content' => $content, 'meta_input' => $metaInput])), true);
        if (is_wp_error($id)) {
            throw new ToolException('WordPress could not create the post: ' . $id->get_error_message());
        }

        $warnings = $result->warnings;
        if ($template !== null) {
            self::writeTemplate((int) $id, $template, $warnings);
        }

        return self::finish((int) $id, $content, $layout, $warnings, false, null, false);
    }

    /** The registered type object of a post type that may be created; ToolException otherwise. */
    public static function postTypeObject(string $type): \WP_Post_Type
    {
        if (!self::canCreateType($type)) {
            throw new ToolException(self::typeRefusal($type, 'created', true));
        }
        $typeObject = get_post_type_object($type);
        if ($typeObject === null) {
            throw new ToolException(sprintf('Post type "%s" is not registered on this site.', $type));
        }
        return $typeObject;
    }

    /** @throws ToolException unless the template is "default" or offered by the active theme for this post type */
    public static function checkTemplate(string $template, string $postType): void
    {
        if (trim($template) === '') {
            throw new ToolException('"template" may not be empty. Use "default" for the default template, or a template file name.');
        }
        if ($template === 'default') {
            return;
        }
        try {
            $available = array_map('strval', array_keys((array) wp_get_theme()->get_page_templates(null, $postType)));
        } catch (\Throwable $e) {
            throw new ToolException('The page templates of the active theme could not be read, so the template was not changed. Nothing was saved.');
        }
        if (!in_array($template, $available, true)) {
            throw new ToolException(sprintf(
                'Unknown template "%s" for post type "%s". Available: default%s.',
                $template,
                $postType,
                count($available) > 0 ? ', ' . implode(', ', $available) : ''
            ));
        }
    }

    /** @param string[] $warnings */
    private static function writeTemplate(int $postId, string $template, array &$warnings): void
    {
        update_post_meta($postId, '_wp_page_template', wp_slash($template));
        if ((string) get_post_meta($postId, '_wp_page_template', true) !== $template) {
            $warnings[] = 'The page template could not be set to "' . $template . '". Check it in the page settings.';
        }
    }

    /** @return array{edit_url: ?string, preview_url: ?string, visual_builder_url: ?string} */
    public static function urls(int $postId): array
    {
        $edit = get_edit_post_link($postId, 'raw');
        $preview = get_preview_post_link($postId);
        $permalink = get_permalink($postId);
        return [
            'edit_url' => is_string($edit) && $edit !== '' ? $edit : null,
            'preview_url' => is_string($preview) && $preview !== '' ? $preview : null,
            'visual_builder_url' => is_string($permalink) && $permalink !== '' ? add_query_arg('et_fb', '1', $permalink) : null,
        ];
    }

    private static function parse(string $content): Layout
    {
        try {
            return Layout::fromContent($content);
        } catch (LayoutException $e) {
            throw new ToolException($e->getMessage());
        }
    }

    private static function content(Layout $layout): string
    {
        try {
            return $layout->toContent();
        } catch (LayoutException $e) {
            throw new ToolException($e->getMessage());
        }
    }

    private static function validate(Layout $layout, ?Layout $before): ValidationResult
    {
        try {
            return Validator::validate($layout->roots(), SiteCatalog::instance(), $before ? $before->roots() : null);
        } catch (LayoutException $e) {
            throw new ToolException($e->getMessage());
        }
    }

    private static function failOnErrors(ValidationResult $result): void
    {
        if ($result->ok()) {
            return;
        }
        $lines = [];
        foreach ($result->errors as $message) {
            $lines[] = (count($lines) + 1) . '. ' . $message;
        }
        foreach ($result->warnings as $message) {
            $lines[] = (count($lines) + 1) . '. (warning) ' . $message;
        }
        throw new ToolException('The layout is not valid:' . "\n" . implode("\n", $lines) . "\n" . 'Nothing was saved.');
    }

    /** Publishing needs the publish capability; WordPress itself does not check it in wp_insert/update_post. */
    private static function checkStatus(string $postType, array $postFields): void
    {
        if (!isset($postFields['post_status'])) {
            return;
        }
        if (!in_array($postFields['post_status'], self::STATUSES, true)) {
            throw new ToolException(sprintf(
                'post_status "%s" is not allowed. Use one of: %s.',
                is_scalar($postFields['post_status']) ? (string) $postFields['post_status'] : gettype($postFields['post_status']),
                implode(', ', self::STATUSES)
            ));
        }
        if (!in_array($postFields['post_status'], self::PUBLISHING, true)) {
            return;
        }
        $typeObject = get_post_type_object($postType);
        if ($typeObject === null || !current_user_can($typeObject->cap->publish_posts)) {
            throw new ToolException(sprintf(
                'The connected WordPress user may not publish posts of type "%s". Use post_status "draft" or "pending" instead.',
                $postType
            ));
        }
    }

    /**
     * Theme Builder layouts: their status is managed by the Theme Builder (Divi only uses published layouts), and a
     * body layout in use must keep its Post Content module, otherwise the pages it applies to show no content.
     *
     * @param string|null $previous the stored content when the content changes, null when it does not
     */
    private static function checkThemeBuilderLayout(\WP_Post $post, array $postFields, Layout $layout, ?string $previous): void
    {
        $type = (string) $post->post_type;
        if (!in_array($type, TemplateView::LAYOUT_TYPES, true)) {
            return;
        }
        if (isset($postFields['post_status']) && (string) $postFields['post_status'] !== (string) $post->post_status) {
            throw new ToolException(sprintf('Post %d is a Theme Builder layout (%s); its status cannot be changed with the page tools, because Divi only shows published layouts and every page using the template would change. Use save_template / delete_template instead. Nothing was saved.', $post->ID, $type));
        }
        if ($type !== TemplateView::LAYOUT_TYPES['body'] || $previous === null) {
            return;
        }
        $names = ['divi/post-content', 'divi/fullwidth-post-content'];
        if (count(TemplateView::modulesIn($layout->roots(), $names)) > 0) {
            return;
        }
        $had = false;
        try {
            $had = count(TemplateView::modulesIn(Layout::fromContent($previous)->roots(), $names)) > 0;
        } catch (\Throwable $e) {
            $had = false;
        }
        if ($had || self::usedAsBody((int) $post->ID)) {
            throw new ToolException(sprintf('Post %d is a Theme Builder body layout and the new content has no Post Content module (divi/post-content); the pages it applies to would show no content of their own. Keep or add {"module": "divi/post-content"} inside a column. Nothing was saved.', $post->ID));
        }
    }

    /** True when an et_template uses this post as its body layout. */
    private static function usedAsBody(int $layoutId): bool
    {
        $ids = get_posts([
            'post_type' => 'et_template',
            'post_status' => 'any',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_key' => '_et_body_layout_id',
            'meta_value' => (string) $layoutId,
        ]);
        return is_array($ids) && count($ids) > 0;
    }

    private static function isAllowedMetaKey(string $key): bool
    {
        if ($key === '_wp_page_template') {
            return true;
        }
        foreach (self::META_PREFIXES as $prefix) {
            if (strpos($key, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Makes sure a non-autosave revision holding the content currently in the
     * database exists, so the state before an edit can be restored, and returns
     * its ID. Returns null when there is nothing to restore (empty content) or
     * revisions are switched off for the post. Throws ToolException when
     * revisions are enabled but none could be created.
     */
    public static function restorePoint(\WP_Post $post): ?int
    {
        $stored = self::storedContent((int) $post->ID);
        return self::ensureRestorable($post, $stored === null ? (string) $post->post_content : $stored);
    }

    /** See restorePoint(). Never returns an autosave. */
    private static function ensureRestorable(\WP_Post $post, string $content): ?int
    {
        $postId = (int) $post->ID;
        if ($content === '') {
            return null;
        }
        $existing = self::revisionWith($postId, $content);
        if ($existing !== null) {
            return $existing;
        }

        try {
            wp_save_post_revision($postId);
        } catch (\Throwable $e) {
            // judged below by whether a matching revision exists
        }
        $existing = self::revisionWith($postId, $content);
        if ($existing !== null) {
            return $existing;
        }

        $current = get_post($postId);
        $revisionsOn = $current && post_type_supports($current->post_type, 'revisions') && wp_revisions_to_keep($current) !== 0;
        if (!$revisionsOn) {
            return null;
        }

        // wp_save_post_revision skips a revision that differs from the newest one only in whitespace.
        try {
            $created = _wp_put_post_revision($current);
        } catch (\Throwable $e) {
            $created = null;
        }
        if (is_int($created) && $created > 0 && self::revisionWith($postId, $content) === $created) {
            return $created;
        }
        throw new ToolException(sprintf(
            'Could not create a revision of post %d to restore from, so it was not changed. Nothing was saved.',
            $postId
        ));
    }

    /** ID of the newest non-autosave revision whose content is exactly $content. */
    private static function revisionWith(int $postId, string $content): ?int
    {
        global $wpdb;
        // The SQL "=" is collation-insensitive (case, accents, trailing spaces), so it only
        // preselects candidates; the byte-exact comparison is done here.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_name NOT LIKE %s AND post_content = %s ORDER BY ID DESC LIMIT 5",
            $postId,
            '%' . $wpdb->esc_like('-autosave-') . '%',
            $content
        ), ARRAY_A);
        foreach ((array) $rows as $row) {
            if (isset($row['ID'], $row['post_content']) && (string) $row['post_content'] === $content) {
                return (int) $row['ID'];
            }
        }
        return null;
    }

    /** @return array{id: int, content: string}|null the newest non-autosave revision of the post */
    private static function newestRevision(int $postId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_name NOT LIKE %s ORDER BY ID DESC LIMIT 1",
            $postId,
            '%' . $wpdb->esc_like('-autosave-') . '%'
        ), ARRAY_A);
        if (!is_array($row) || !isset($row['ID'])) {
            return null;
        }
        return ['id' => (int) $row['ID'], 'content' => (string) (isset($row['post_content']) ? $row['post_content'] : '')];
    }

    /** Current post_content straight from the database (bypassing the object cache), or null when the post is gone. */
    private static function storedContent(int $postId): ?string
    {
        global $wpdb;
        $content = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $postId));
        return $content === null ? null : (string) $content;
    }

    /**
     * Steps shared by save and create after the write: read back, test-render,
     * look up the revision. The catalog transient is left to expire.
     *
     * @param string[] $warnings
     */
    private static function finish(int $postId, string $intended, Layout $layout, array $warnings, bool $expectRevision, ?int $restoreId, bool $hadContent): array
    {
        $restoreLost = false;
        if ($restoreId !== null && !self::revisionExists($restoreId)) {
            $warnings[] = 'WARNING: the restore revision ' . $restoreId . ' of the previous state no longer exists (WordPress removed it, probably because of the revision limit), so this edit cannot be undone through restore_version. Raise WP_POST_REVISIONS in wp-config.php.';
            $restoreId = null;
            $restoreLost = true;
        }
        $stored = get_post($postId);
        $identical = $stored ? (string) $stored->post_content === $intended : false;
        if (!$identical) {
            $warnings[] = 'WordPress stored different content than was sent' . ($stored ? '' : ' (the post could not be read back)')
                . '. This usually happens when the connected user lacks the "unfiltered_html" capability, so WordPress removed markup. Check the result with get_preview_link.';
        }

        $render = self::renderCheck($stored, $warnings);

        // Report the revision only when it really is the state after this edit: not the
        // restore point, and byte-identical to what is stored now.
        $revisionId = null;
        $newest = self::newestRevision($postId);
        if ($newest !== null && $newest['id'] !== $restoreId && $stored && $newest['content'] === (string) $stored->post_content) {
            $revisionId = $newest['id'];
        }
        if ($expectRevision && $hadContent && $restoreId === null && !$restoreLost) {
            $warnings[] = 'No revision of the previous state could be made (revisions seem to be disabled for this post), so this edit cannot be undone from the revision history.';
        }

        return self::report(
            $postId,
            [],
            $warnings,
            true,
            $layout->contentHash(),
            $layout->isWrapped(),
            $revisionId,
            $identical,
            $render,
            $restoreId,
            $stored ? (string) $stored->post_status : null
        );
    }

    /**
     * @param string[] $warnings appended to when the render fails
     * @return array{ok: bool, html_length: int, note: string}
     */
    private static function renderCheck(?\WP_Post $stored, array &$warnings): array
    {
        $render = ['ok' => false, 'html_length' => 0, 'note' => ''];
        if (!$stored) {
            $render['note'] = 'Not rendered: the post could not be read back.';
            return $render;
        }

        $level = ob_get_level();
        $hadPost = array_key_exists('post', $GLOBALS);
        $previousPost = $hadPost ? $GLOBALS['post'] : null;
        ob_start();
        try {
            $GLOBALS['post'] = $stored;
            $html = do_blocks((string) $stored->post_content);
            $render['ok'] = true;
            $render['html_length'] = strlen((string) $html);
            if (trim((string) $html) === '') {
                $render['note'] = 'Divi returned no HTML in this request context; open get_preview_link to check the result.';
                $warnings[] = 'The test render produced no HTML. The page may be empty or Divi may not render in this request context; open get_preview_link to check the result.';
            }
        } catch (\Throwable $e) {
            $render['ok'] = false;
            $render['note'] = 'Rendering failed: ' . $e->getMessage();
            $warnings[] = 'Test render failed (' . get_class($e) . '): ' . $e->getMessage() . '. Open get_preview_link to check the page.';
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            if ($hadPost) {
                $GLOBALS['post'] = $previousPost;
            } else {
                unset($GLOBALS['post']);
            }
        }
        return $render;
    }

    /**
     * @param string[] $errors
     * @param string[] $warnings
     * @param array{ok: ?bool, html_length: int, note: string} $render
     */
    private static function report(
        ?int $postId,
        array $errors,
        array $warnings,
        bool $saved,
        string $hash,
        bool $wrapped,
        ?int $revisionId,
        ?bool $identical,
        array $render,
        ?int $restoreId,
        ?string $status
    ): array {
        $urls = $postId === null
            ? ['edit_url' => null, 'preview_url' => null, 'visual_builder_url' => null]
            : self::urls($postId);

        // A saved write on a published post is visible to visitors at once: say so first.
        $live = $saved && $status === 'publish';
        if ($live) {
            array_unshift($warnings, self::LIVE_WARNING);
        }
        return [
            'post_id' => $postId,
            'status' => $status,
            'saved' => $saved,
            'live' => $live,
            'errors' => $errors,
            'warnings' => $warnings,
            'content_hash' => $hash,
            'wrapped' => $wrapped,
            // Revision of the state after this save (may be null).
            'revision_id' => $revisionId,
            // Revision holding the content from before this save; null when none could be made.
            'restore_revision_id' => $restoreId,
            'stored_identical' => $identical,
            'render' => $render,
        ] + $urls;
    }
}
