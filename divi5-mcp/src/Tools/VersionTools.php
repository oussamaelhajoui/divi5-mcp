<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\SiteCatalog;

/** Revision history of a page: list it, and bring an earlier state back. */
final class VersionTools extends AbstractToolProvider
{
    const MAX_LISTED = 50;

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
            'list_versions',
            'Lists the saved revisions of a page, newest first, with revision_id, date, author, content_hash, whether it equals the current content (is_current) and whether it is an autosave (autosave: true; autosaves are not restore points made by this server). Every write by this server saves a revision of the previous state first (its id is restore_revision_id in the response). Use it to find a revision_id for restore_version.',
            ['post_id' => ['type' => 'integer', 'description' => 'ID of the page.']],
            ['post_id'],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'listVersions']
        ));

        $registry->register(new Tool(
            'restore_version',
            'Restores a page to an earlier revision (title, excerpt and content come back). The current state is saved as a revision first (restore_revision_id in the response), so the restore can itself be undone. Builder flags (such as _et_pb_use_builder and _et_pb_use_divi_5) are post meta and are not part of a revision: they are not restored, so they stay as they are now. Call list_versions first to get the revision_id.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the page.'],
                'revision_id' => ['type' => 'integer', 'description' => 'revision_id from list_versions.'],
            ],
            ['post_id', 'revision_id'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'restoreVersion']
        ));
    }

    public static function listVersions(array $args): array
    {
        global $wpdb;
        $post = self::requirePost($args);
        $revisions = array_values(wp_get_post_revisions($post->ID, ['posts_per_page' => self::MAX_LISTED, 'check_enabled' => false]));
        $currentContent = self::storedContent((int) $post->ID, (string) $post->post_content);

        $items = [];
        foreach (array_slice($revisions, 0, self::MAX_LISTED) as $revision) {
            $author = get_userdata((int) $revision->post_author);
            $content = (string) $revision->post_content;
            $items[] = [
                'revision_id' => (int) $revision->ID,
                'date' => (string) $revision->post_date_gmt . ' UTC',
                'author' => $author ? (string) $author->display_name : null,
                // Equal to get_page's content_hash: page content round-trips through the parser byte for byte.
                'content_hash' => self::hashOf($content),
                'is_current' => $content === $currentContent,
                'autosave' => strpos((string) $revision->post_name, '-autosave-') !== false,
            ];
            unset($content);
        }

        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'",
            (int) $post->ID
        ));

        return [
            'post_id' => (int) $post->ID,
            'current_content_hash' => self::hashOf($currentContent),
            'total' => $total,
            'shown' => count($items),
            'revisions' => $items,
        ];
    }

    public static function restoreVersion(array $args): array
    {
        $post = self::requirePost($args);
        $revisionId = ContentTools::intArg($args, 'revision_id', 0);
        $revision = $revisionId > 0 ? wp_get_post_revision($revisionId) : null;
        if (!$revision || (int) $revision->post_parent !== (int) $post->ID) {
            throw new ToolException(sprintf('Revision %d does not belong to post %d. Call list_versions to find valid revision IDs.', $revisionId, $post->ID));
        }

        // A non-autosave revision of the current state; throws when revisions are on but none could be made.
        PageStore::assertRevisionsKept($post);
        $restorePoint = PageStore::restorePoint($post);

        $result = wp_restore_post_revision($revision->ID);
        if (!$result) {
            throw new ToolException(sprintf('WordPress could not restore revision %d of post %d. Nothing was changed.', $revisionId, $post->ID));
        }
        SiteCatalog::flush();

        $warnings = [];
        if ($restorePoint === null && trim((string) $post->post_content) !== '') {
            $warnings[] = 'No revision of the previous state could be made (revisions seem to be disabled for this post), so this restore cannot be undone from the revision history.';
        }

        $restored = get_post($post->ID);
        return [
            'post_id' => (int) $post->ID,
            'restored_revision_id' => (int) $revision->ID,
            // The state from before this restore; restore this revision to undo it.
            'restore_revision_id' => $restorePoint,
            'status' => $restored ? (string) $restored->post_status : null,
            'content_hash' => self::hashOf($restored ? (string) $restored->post_content : ''),
            'warnings' => $warnings,
        ] + PageStore::urls((int) $post->ID);
    }

    private static function requirePost(array $args): \WP_Post
    {
        $id = ContentTools::intArg($args, 'post_id', 0);
        $post = $id > 0 ? get_post($id) : null;
        if (!$post) {
            throw new ToolException(sprintf('No post with ID %d. Use list_content to find valid IDs.', $id));
        }
        if (!PageStore::isAllowedType((string) $post->post_type)) {
            throw new ToolException(sprintf('Post %d: ', $post->ID) . PageStore::typeRefusal((string) $post->post_type, 'handled', false));
        }
        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf('You may not edit post %d. Pick a post the connected WordPress user can edit.', $post->ID));
        }
        return $post;
    }

    /**
     * Same value as Layout::contentHash() and get_page's content_hash: page
     * content round-trips through the parser byte for byte, so no parsing is needed.
     */
    private static function hashOf(string $content): string
    {
        return substr(sha1($content), 0, 10);
    }

    /** post_content straight from the database (not the object cache). */
    private static function storedContent(int $postId, string $fallback): string
    {
        global $wpdb;
        $content = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $postId));
        return $content === null ? $fallback : (string) $content;
    }
}
