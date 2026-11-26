<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\ThemeBuilder\Snapshots;
use Divi5Mcp\ThemeBuilder\StateHash;
use Divi5Mcp\ThemeBuilder\TemplatePlan;
use Divi5Mcp\ThemeBuilder\TemplateView;

/**
 * Reads and writes the live Theme Builder: the et_theme_builder container (one _et_template meta row per template),
 * et_template posts and their meta, and the header/body/footer layout posts. Uses Divi's own helpers when they exist
 * (behind function_exists and try/catch) and falls back to WordPress APIs with the meta keys Divi uses.
 */
final class ThemeBuilderStore
{
    const CONTAINER_TYPE = 'et_theme_builder';
    const TEMPLATE_TYPE = 'et_template';
    const VERSIONS_OPTION = 'divi5_mcp_tb_versions';
    const BACKUP_OPTION_PREFIX = 'et_tb_templates_backup_';
    const EMPTY_LAYOUT = '<!-- wp:divi/placeholder --><!-- /wp:divi/placeholder -->';

    // ----------------------------------------------------------------- reading

    /** The live container (newest published et_theme_builder that is not a library item); 0 when none and !$create. */
    public static function containerId(bool $create): int
    {
        if (function_exists('et_theme_builder_get_theme_builder_post_id')) {
            try {
                $id = (int) call_user_func('et_theme_builder_get_theme_builder_post_id', true, $create);
                if ($id > 0 || !$create) {
                    return max(0, $id);
                }
            } catch (\Throwable $e) {
                // fall back below
            }
        }
        $query = new \WP_Query([
            'post_type' => self::CONTAINER_TYPE,
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'orderby' => 'date',
            'order' => 'DESC',
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_key' => '_et_library_theme_builder',
            'meta_compare' => 'NOT EXISTS',
        ]);
        if (!empty($query->posts)) {
            return (int) $query->posts[0];
        }
        if (!$create) {
            return 0;
        }
        $id = wp_insert_post(['post_type' => self::CONTAINER_TYPE, 'post_status' => 'publish', 'post_title' => 'Theme Builder'], true);
        if (is_wp_error($id) || (int) $id <= 0) {
            throw new ToolException('The Theme Builder container post could not be created' . (is_wp_error($id) ? ': ' . $id->get_error_message() : '') . '. Nothing else was changed.');
        }
        return (int) $id;
    }

    /** @return int[] the template IDs of the container, one per _et_template meta row, in row order */
    public static function templateRows(int $containerId): array
    {
        if ($containerId <= 0) {
            return [];
        }
        return array_values(array_map('intval', (array) get_post_meta($containerId, '_et_template', false)));
    }

    /** @return array<string, string[]> the _et_* meta of a post as lists of strings */
    public static function etMeta(int $postId): array
    {
        $out = [];
        foreach ((array) get_post_meta($postId) as $key => $values) {
            $key = (string) $key;
            if (strpos($key, '_et_') !== 0 || strpos($key, '_et_pb_') === 0) {
                continue;
            }
            $list = [];
            foreach ((array) $values as $v) {
                if (is_scalar($v)) {
                    $list[] = (string) $v;
                }
            }
            $out[$key] = $list;
        }
        ksort($out);
        return $out;
    }

    public static function contentHash(string $content): string
    {
        return substr(sha1($content), 0, 10);
    }

    /**
     * The whole state: container, template rows, each template (title, status, _et_ meta) and each layout they point at
     * (type, status, title, content hash).
     */
    public static function state(): array
    {
        $cid = self::containerId(false);
        $rows = self::templateRows($cid);
        $templates = [];
        $layouts = [];
        foreach ($rows as $tid) {
            $post = get_post($tid);
            if (!$post || (string) $post->post_type !== self::TEMPLATE_TYPE) {
                $templates[(string) $tid] = ['missing' => true, 'title' => '', 'status' => 'missing', 'meta' => []];
                continue;
            }
            $meta = self::etMeta($tid);
            $templates[(string) $tid] = ['title' => (string) $post->post_title, 'status' => (string) $post->post_status, 'meta' => $meta];
            foreach (TemplateView::AREAS as $area) {
                $lid = (int) (isset($meta['_et_' . $area . '_layout_id'][0]) ? $meta['_et_' . $area . '_layout_id'][0] : 0);
                if ($lid > 0 && !isset($layouts[(string) $lid])) {
                    $layouts[(string) $lid] = self::layoutInfo($lid);
                }
            }
        }
        $backup = $cid > 0 ? get_option(self::BACKUP_OPTION_PREFIX . $cid, false) : false;
        return [
            'container_id' => $cid,
            'template_ids' => $rows,
            'backup_option' => $backup !== false,
            'templates' => $templates,
            'layouts' => $layouts,
        ];
    }

    /** @return array{type: string, status: string, title: string, hash: string} */
    public static function layoutInfo(int $id): array
    {
        $post = get_post($id);
        if (!$post) {
            return ['type' => '', 'status' => 'missing', 'title' => '', 'hash' => ''];
        }
        return [
            'type' => (string) $post->post_type,
            'status' => (string) $post->post_status,
            'title' => (string) $post->post_title,
            'hash' => self::contentHash((string) $post->post_content),
        ];
    }

    public static function hashOf(array $state): string
    {
        return StateHash::of($state);
    }

    /** @return array[] TemplateView of each template in the state, in row order (missing posts left out) */
    public static function views(array $state): array
    {
        $out = [];
        foreach ($state['template_ids'] as $tid) {
            $t = $state['templates'][(string) $tid];
            if (!empty($t['missing'])) {
                continue;
            }
            $out[] = TemplateView::fromMeta((int) $tid, $t['title'], $t['status'], $t['meta']);
        }
        return $out;
    }

    // ----------------------------------------------------------------- guards

    /** Reads need edit_theme_options (checked by the tool); writes need edit_theme_options, manage_options and Divi's own permission. */
    public static function assertCanWrite(): void
    {
        foreach (['edit_theme_options', 'manage_options'] as $cap) {
            if (!current_user_can($cap)) {
                throw new ToolException(sprintf('Changing the Theme Builder needs the "%s" capability, which the connected WordPress user lacks. Nothing was changed.', $cap));
            }
        }
        if (function_exists('et_pb_is_allowed')) {
            try {
                $allowed = (bool) call_user_func('et_pb_is_allowed', 'theme_builder');
            } catch (\Throwable $e) {
                $allowed = true;
            }
            if (!$allowed) {
                throw new ToolException('Divi\'s Role Editor does not allow the connected user to use the Theme Builder ("theme_builder"). Nothing was changed.');
            }
        }
    }

    /** @throws ToolException when the caller's view of the state is outdated */
    public static function assertHash(?string $expected, string $actual): void
    {
        if ($expected === null || $expected === '') {
            throw new ToolException('expected_state_hash is required: pass the state_hash from your latest list_templates (or get_template) call, so an outdated view of the Theme Builder cannot overwrite newer changes.');
        }
        if ($expected !== $actual) {
            throw new ToolException(sprintf('The Theme Builder changed since you read it (expected state_hash %s, now %s). Nothing was changed. Call list_templates again, check the current state, and retry with the new state_hash.', $expected, $actual));
        }
    }

    /**
     * Divi reads the option et_tb_templates_backup_{id} INSTEAD of the meta rows while it exists (an interrupted
     * Theme Builder save). A backup that equals the rows is stale and is removed after a write (see backupIsStale);
     * any other refuses.
     */
    public static function assertNoPendingDiviSave(array $state): void
    {
        $cid = (int) $state['container_id'];
        if ($cid <= 0) {
            return;
        }
        $backup = get_option(self::BACKUP_OPTION_PREFIX . $cid, false);
        if ($backup === false) {
            return;
        }
        $ids = is_array($backup) ? array_map('intval', $backup) : [];
        $rows = $state['template_ids'];
        sort($ids);
        sort($rows);
        if ($ids !== $rows) {
            throw new ToolException(sprintf('Divi has an unfinished Theme Builder save (option %s%d lists other templates than the container). Open Divi > Theme Builder in the WordPress admin, save once, then retry. Nothing was changed.', self::BACKUP_OPTION_PREFIX, $cid));
        }
    }

    /**
     * True when Divi's backup option exists and lists the same templates as the rows BEFORE a write (or nothing): it
     * is stale and must be removed after the write, because Divi would otherwise keep reading the old list from it.
     * Decide this before writing; after a write that changes the rows the comparison no longer says anything.
     */
    public static function backupIsStale(array $state): bool
    {
        $cid = (int) $state['container_id'];
        if ($cid <= 0) {
            return false;
        }
        $backup = get_option(self::BACKUP_OPTION_PREFIX . $cid, false);
        if ($backup === false) {
            return false;
        }
        $ids = is_array($backup) ? array_map('intval', $backup) : [];
        $rows = array_map('intval', $state['template_ids']);
        sort($ids);
        sort($rows);
        return $ids === $rows || $ids === [];
    }

    public static function dropBackup(int $cid): void
    {
        if ($cid > 0) {
            delete_option(self::BACKUP_OPTION_PREFIX . $cid);
        }
    }

    /**
     * wp_trash_post deletes permanently when EMPTY_TRASH_DAYS is 0, so nothing in the Theme Builder is trashed then.
     *
     * @throws ToolException when the trash is off
     */
    public static function assertTrashEnabled(string $what): void
    {
        if (defined('EMPTY_TRASH_DAYS') && !EMPTY_TRASH_DAYS) {
            throw new ToolException(sprintf('%s would move posts to the trash, but this site has the trash switched off (EMPTY_TRASH_DAYS is 0 in wp-config.php), so WordPress would delete them permanently and they could not be restored. Nothing was changed. Enable the trash (remove EMPTY_TRASH_DAYS or set it above 0) first.', $what));
        }
    }

    // ----------------------------------------------------------------- snapshots

    /**
     * Saves the full current state (plus a restore-point revision for every layout) as version 0 of the ring buffer.
     * Throws (nothing changed) when a layout's restore point cannot be made.
     *
     * @return array{state_hash: string, warnings: string[]}
     */
    public static function snapshot(array $state, string $reason): array
    {
        $warnings = [];
        foreach ($state['layouts'] as $lid => $info) {
            $post = get_post((int) $lid);
            $state['layouts'][$lid]['revision_id'] = null;
            if (!$post || $info['status'] === 'missing') {
                continue;
            }
            $rev = PageStore::restorePoint($post);
            $state['layouts'][$lid]['revision_id'] = $rev;
            if ($rev === null && (string) $post->post_content !== '') {
                $warnings[] = sprintf('Layout %d has no revision to restore its content from (revisions seem to be off for it); its content is not covered by this version.', (int) $lid);
            }
        }
        $hash = self::hashOf(self::withoutRevisions($state));
        $list = Snapshots::push(self::versions(), $state, $hash, gmdate('Y-m-d H:i:s') . ' UTC', self::userLabel(), $reason);
        update_option(self::VERSIONS_OPTION, $list, false);
        return ['state_hash' => $hash, 'warnings' => $warnings];
    }

    /** @return array<int, array> */
    public static function versions(): array
    {
        return Snapshots::normalize(get_option(self::VERSIONS_OPTION, []));
    }

    public static function withoutRevisions(array $state): array
    {
        foreach ($state['layouts'] as $lid => $info) {
            unset($state['layouts'][$lid]['revision_id']);
        }
        return $state;
    }

    /** The user ID only (no login names in tool output). */
    private static function userLabel(): string
    {
        $id = (int) get_current_user_id();
        return $id > 0 ? (string) $id : '';
    }

    // ----------------------------------------------------------------- caches

    /** Clears Divi's Theme Builder related caches (the functions named in the Divi source) and says what happened. */
    public static function clearCaches(): array
    {
        $report = ['cleared' => [], 'not_available' => [], 'failed' => []];
        $steps = [
            'static CSS files (ET_Core_PageResource::remove_static_resources)' => [['ET_Core_PageResource', 'remove_static_resources'], ['all', 'all']],
            'post meta caches (ET_Core_PageResource::clear_post_meta_caches)' => [['ET_Core_PageResource', 'clear_post_meta_caches'], ['all']],
            'page caches of caching plugins (et_theme_builder_clear_wp_cache)' => ['et_theme_builder_clear_wp_cache', ['all']],
            'dynamic assets cache (ET_Builder_Dynamic_Assets_Feature::purge_cache)' => [['ET_Builder_Dynamic_Assets_Feature', 'purge_cache'], []],
        ];
        foreach ($steps as $label => $step) {
            list($callable, $args) = $step;
            $exists = is_array($callable)
                ? class_exists($callable[0]) && method_exists($callable[0], $callable[1])
                : function_exists($callable);
            if (!$exists) {
                $report['not_available'][] = $label;
                continue;
            }
            try {
                call_user_func_array($callable, $args);
                $report['cleared'][] = $label;
            } catch (\Throwable $e) {
                $report['failed'][] = $label . ': ' . $e->getMessage();
            }
        }
        $report['all_cleared'] = count($report['not_available']) === 0 && count($report['failed']) === 0;
        if (!$report['all_cleared']) {
            $report['note'] = 'Not every Divi cache could be cleared. If a page still shows the old header/footer, open Divi > Theme Options > Builder > Advanced and clear the static CSS file generation cache, and purge the hosting/page cache.';
        }
        return $report;
    }

    // ----------------------------------------------------------------- writes

    public static function attach(int $cid, int $tid): void
    {
        if (!in_array($tid, self::templateRows($cid), true)) {
            add_post_meta($cid, '_et_template', (string) $tid);
        }
    }

    public static function detach(int $cid, int $tid): void
    {
        delete_post_meta($cid, '_et_template', (string) $tid);
    }

    /** Applies TemplatePlan::diff changes: single meta rows are added or removed, scalars updated. */
    public static function applyChanges(int $postId, array $changes): void
    {
        foreach ($changes as $c) {
            $key = (string) $c['key'];
            if (array_key_exists('to', $c)) {
                update_post_meta($postId, $key, wp_slash((string) $c['to']));
                continue;
            }
            foreach ($c['remove'] as $value) {
                delete_post_meta($postId, $key, wp_slash((string) $value));
            }
            foreach ($c['add'] as $value) {
                add_post_meta($postId, $key, wp_slash((string) $value));
            }
        }
    }

    /**
     * Creates an empty, published layout post for one area, with both Divi 5 builder flags.
     *
     * @return array{id: int, via: string}
     */
    public static function createLayout(string $area, string $title): array
    {
        $type = TemplateView::LAYOUT_TYPES[$area];
        if (!post_type_exists($type)) {
            throw new ToolException(sprintf('Post type "%s" is not registered (is Divi active?), so no %s layout can be created. Nothing was changed.', $type, $area));
        }
        $id = 0;
        $via = 'wordpress';
        // Starts as an empty Divi wrapper, not "": PageStore reads an empty post_content back as a missing post.
        $initial = self::EMPTY_LAYOUT;
        if (function_exists('et_theme_builder_insert_layout') && current_user_can('edit_others_posts')) {
            try {
                $r = call_user_func('et_theme_builder_insert_layout', ['post_type' => $type, 'post_title' => $title, 'post_content' => wp_slash($initial)]);
                if (!is_wp_error($r) && (int) $r > 0) {
                    $id = (int) $r;
                    $via = 'divi';
                }
            } catch (\Throwable $e) {
                $id = 0;
            }
        }
        if ($id <= 0) {
            $r = wp_insert_post(wp_slash(['post_type' => $type, 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $initial]), true);
            if (is_wp_error($r) || (int) $r <= 0) {
                throw new ToolException(sprintf('WordPress could not create the %s layout%s.', $area, is_wp_error($r) ? ': ' . $r->get_error_message() : ''));
            }
            $id = (int) $r;
            if (taxonomy_exists('layout_type')) {
                wp_set_object_terms($id, 'layout', 'layout_type', true);
            }
            update_post_meta($id, '_et_pb_show_page_creation', 'off');
        }
        // Divi's insert helper sets only _et_pb_use_builder; Divi 5's own code sets both (see the source findings).
        self::markDivi5($id);
        return ['id' => $id, 'via' => $via];
    }

    public static function markDivi5(int $id): void
    {
        foreach (Conventions::FORCED_META as $key => $value) {
            if (get_post_meta($id, $key, true) !== $value) {
                update_post_meta($id, $key, $value);
            }
        }
    }

    /**
     * Creates or updates the et_template post so its meta equals $desired (no placeholders left).
     *
     * @param array<string, string[]> $desired
     * @return array{id: int, via: string, notes: string[]}
     */
    public static function storeTemplate(?int $id, string $title, array $desired): array
    {
        $notes = [];
        $via = 'wordpress';
        $newId = 0;
        if (function_exists('et_theme_builder_store_template') && current_user_can('edit_others_posts')) {
            $template = [
                'id' => $id === null ? 0 : $id,
                'title' => $title,
                'autogenerated_title' => $desired['_et_autogenerated_title'][0],
                'default' => $desired['_et_default'][0],
                'enabled' => $desired['_et_enabled'][0],
                'layouts' => [],
                'use_on' => $desired['_et_use_on'],
                'exclude_from' => $desired['_et_exclude_from'],
            ];
            foreach (TemplateView::AREAS as $area) {
                $template['layouts'][$area] = [
                    'id' => (int) $desired['_et_' . $area . '_layout_id'][0],
                    'enabled' => $desired['_et_' . $area . '_layout_enabled'][0] === '1',
                ];
            }
            try {
                $r = call_user_func('et_theme_builder_store_template', 0, $template, $desired['_et_default'][0] === '1');
                if ($r !== false && !is_wp_error($r) && (int) $r > 0) {
                    $newId = (int) $r;
                    $via = 'divi';
                }
            } catch (\Throwable $e) {
                $notes[] = 'Divi\'s et_theme_builder_store_template failed (' . $e->getMessage() . '); the template was written with WordPress functions instead.';
            }
            if ($id !== null && $newId > 0 && $newId !== $id) {
                // Divi inserted a new post instead of updating ours: undo that and write ours directly.
                wp_delete_post($newId, true);
                $notes[] = 'Divi\'s helper created a new template instead of updating ' . $id . '; that copy was removed and the template was written directly.';
                $newId = 0;
                $via = 'wordpress';
            }
        }

        if ($newId <= 0) {
            if ($id === null) {
                // A template may have an empty title (Divi generates one); WordPress refuses an "empty" post when the
                // post type is registered with editor support, so allow it for this one insert.
                $allowEmpty = function () {
                    return false;
                };
                add_filter('wp_insert_post_empty_content', $allowEmpty, 99);
                try {
                    $r = wp_insert_post(wp_slash(['post_type' => self::TEMPLATE_TYPE, 'post_status' => 'publish', 'post_title' => $title]), true);
                } finally {
                    remove_filter('wp_insert_post_empty_content', $allowEmpty, 99);
                }
                if (is_wp_error($r) || (int) $r <= 0) {
                    throw new ToolException('WordPress could not create the template post' . (is_wp_error($r) ? ': ' . $r->get_error_message() : '') . '.');
                }
                $newId = (int) $r;
            } else {
                $newId = $id;
                $post = get_post($id);
                if ($post && (string) $post->post_title !== $title) {
                    wp_update_post(wp_slash(['ID' => $id, 'post_title' => $title]));
                }
            }
        }

        // Whatever wrote it: make the stored meta exactly what was planned.
        $left = TemplatePlan::diff(self::etMeta($newId), $desired);
        if (count($left) > 0) {
            if ($via === 'divi') {
                $notes[] = 'Divi\'s helper did not store ' . implode(', ', array_column($left, 'key')) . ' as planned; corrected directly.';
            }
            self::applyChanges($newId, $left);
        }
        return ['id' => $newId, 'via' => $via, 'notes' => $notes];
    }
}
