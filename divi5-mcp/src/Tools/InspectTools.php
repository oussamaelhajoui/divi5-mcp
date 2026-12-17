<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\PageStore;

/**
 * Read-only tools that show how this site's Divi 5 install stores its data,
 * plus one draft-only write (clone_as_draft) to test Visual Builder
 * compatibility of content saved outside the builder.
 */
final class InspectTools extends AbstractToolProvider
{
    const DEFAULT_MAX_CHARS = 20000;
    const META_VALUE_MAX_CHARS = 500;
    const PRESET_CLASS = 'ET\\Builder\\Packages\\GlobalData\\GlobalPreset';
    const DATA_CLASS = 'ET\\Builder\\Packages\\GlobalData\\GlobalData';
    const MODULE_CLASS = 'ET\\Builder\\Packages\\ModuleLibrary\\ModuleRegistration';

    public static function groups(): array
    {
        return ['inspect' => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $maxChars = ['type' => 'integer', 'description' => 'Maximum characters of raw data to return. Default 20000.'];

        $registry->register(new Tool(
            'inspect_post',
            'Shows how one post is stored: raw post_content (with its length and md5), the length of post_content_filtered, Divi-related post meta (values clipped), every other meta key with only its value count and total bytes (never values), and a count per block name.',
            ['post_id' => ['type' => 'integer', 'description' => 'ID of the post or page.'], 'max_chars' => $maxChars],
            ['post_id'],
            'inspect',
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'inspectPost']
        ));

        $registry->register(new Tool(
            'inspect_theme_builder',
            'Lists every registered post type whose name starts with "et_", with item counts and the five most recently modified items of each type including their Divi-related meta.',
            [],
            [],
            'inspect',
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'inspectThemeBuilder']
        ));

        $registry->register(new Tool(
            'inspect_design',
            'Shows presets, global colors and global variables as returned by Divi\'s own PHP classes, plus the names and sizes (never the values) of Divi-related options. When the preset class is unavailable, preset_option_raw holds the raw preset option (the only option value this tool ever reads).',
            ['max_chars' => $maxChars],
            [],
            'inspect',
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'inspectDesign']
        ));

        $registry->register(new Tool(
            'inspect_modules',
            'Without "name": lists all registered Divi 5 module block names. With "name": shows that module\'s registered attributes, settings and default attributes.',
            ['name' => ['type' => 'string', 'description' => 'Block name such as "divi/text".'], 'max_chars' => $maxChars],
            [],
            'inspect',
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'inspectModules']
        ));

        $registry->register(new Tool(
            'clone_as_draft',
            'FOR TESTS ONLY (title prefix "[MCP test]"): for a working copy of a page use duplicate_page. Creates a draft copy of a page, post or et_pb_layout (library layout), saved directly to the database outside the Visual Builder, to test whether such content opens in the builder. Always copies the page template, and "_et_" meta unless copy_meta is false. Returns what was actually stored (content md5 comparison, resulting meta) and the Visual Builder URL. Never publishes.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the post or page to copy.'],
                'copy_meta' => ['type' => 'boolean', 'description' => 'Also copy post meta whose key starts with "_et_". Default true.'],
            ],
            ['post_id'],
            'inspect',
            Tool::RISK_WRITE,
            'edit_pages',
            [self::class, 'cloneAsDraft']
        ));
    }

    public static function inspectPost(array $args): array
    {
        $post = self::requirePost($args);
        $max = self::maxChars($args);
        $content = (string) $post->post_content;

        $counts = [];
        $blocks = parse_blocks($content);
        self::countBlocks($blocks, $counts);
        arsort($counts);

        $topLevel = [];
        foreach ($blocks as $block) {
            if (!empty($block['blockName'])) {
                $topLevel[] = $block['blockName'];
            }
        }

        return [
            'id' => $post->ID,
            'post_type' => $post->post_type,
            'status' => $post->post_status,
            'title' => $post->post_title,
            'content_length' => strlen($content),
            'content_truncated' => strlen($content) > $max,
            'content' => substr($content, 0, $max),
            'top_level_blocks' => $topLevel,
            'block_counts' => (object) $counts,
            'content_filtered_length' => strlen((string) $post->post_content_filtered),
            'content_md5' => md5($content),
            'meta' => self::diviMeta($post->ID),
            'other_meta' => self::otherMeta($post->ID),
        ];
    }

    public static function inspectThemeBuilder(array $args): array
    {
        $types = [];
        foreach (array_keys(get_post_types()) as $type) {
            if (strpos($type, 'et_') === 0) {
                $types[] = $type;
            }
        }
        sort($types);

        $out = ['post_types' => [], 'samples' => []];

        foreach ($types as $type) {
            $counts = [];
            foreach ((array) wp_count_posts($type) as $status => $count) {
                if ((int) $count > 0) {
                    $counts[$status] = (int) $count;
                }
            }
            $out['post_types'][$type] = (object) $counts;

            $posts = get_posts([
                'post_type' => $type,
                'post_status' => 'any',
                'numberposts' => 5,
                'orderby' => 'modified',
                'order' => 'DESC',
            ]);
            foreach ($posts as $post) {
                $out['samples'][$type][] = [
                    'id' => $post->ID,
                    'title' => $post->post_title,
                    'status' => $post->post_status,
                    'content_length' => strlen((string) $post->post_content),
                    'meta' => self::diviMeta($post->ID),
                ];
            }
        }

        $out['post_types'] = (object) $out['post_types'];
        $out['samples'] = (object) $out['samples'];

        return $out;
    }

    public static function inspectDesign(array $args): array
    {
        global $wpdb;
        $max = self::maxChars($args);
        $presetClass = self::PRESET_CLASS;
        $dataClass = self::DATA_CLASS;

        $options = $wpdb->get_results(
            "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options}
             WHERE option_name LIKE 'et\\_%' OR option_name LIKE 'builder\\_%'
             ORDER BY option_name",
            ARRAY_A
        );

        $presetOption = self::tryCall(function () use ($presetClass) {
            return $presetClass::option_name();
        }, $max);

        return [
            'classes_present' => [
                'GlobalPreset' => class_exists($presetClass),
                'GlobalData' => class_exists($dataClass),
            ],
            'preset_option_name' => $presetOption,
            'preset_option_raw' => self::presetOptionRaw($presetOption, $max),
            'presets' => self::tryCall(function () use ($presetClass) {
                return $presetClass::get_data();
            }, $max),
            'global_colors' => self::tryCall(function () use ($dataClass) {
                return $dataClass::get_global_colors();
            }, $max),
            'global_variables' => self::tryCall(function () use ($dataClass) {
                return $dataClass::get_global_variables();
            }, $max),
            'option_names_and_sizes' => $options,
        ];
    }

    public static function inspectModules(array $args): array
    {
        $all = \WP_Block_Type_Registry::get_instance()->get_all_registered();
        $moduleClass = self::MODULE_CLASS;

        $name = isset($args['name']) ? (string) $args['name'] : '';
        if ($name === '') {
            $names = [];
            foreach (array_keys($all) as $blockName) {
                if (ModuleNames::isModule((string) $blockName)) {
                    $names[] = $blockName;
                }
            }
            sort($names);
            return ['count' => count($names), 'names' => $names];
        }

        if (!isset($all[$name])) {
            throw new ToolException(sprintf(
                'No block named "%s" is registered. Call inspect_modules without "name" to list valid names.',
                $name
            ));
        }

        $max = self::maxChars($args);

        return [
            'name' => $name,
            'title' => $all[$name]->title,
            'category' => $all[$name]->category,
            'attributes' => self::clip($all[$name]->attributes, $max),
            'settings' => self::tryCall(function () use ($moduleClass, $name) {
                return $moduleClass::get_module_settings($name);
            }, $max),
            'default_attrs' => self::tryCall(function () use ($moduleClass, $name) {
                return $moduleClass::get_default_attrs($name);
            }, $max),
        ];
    }

    public static function cloneAsDraft(array $args): array
    {
        $post = self::requirePost($args);

        // Same type rules as the page tools: a draft copy is created, so only creatable types.
        if (!PageStore::canCreateType((string) $post->post_type)) {
            throw new ToolException(sprintf('Post %d: ', $post->ID) . PageStore::typeRefusal((string) $post->post_type, 'cloned', true));
        }

        if (!current_user_can('edit_post', $post->ID)) {
            throw new ToolException(sprintf(
                'You may not edit post %d (type "%s"), so it cannot be cloned. Pick a post the connected WordPress user can edit.',
                $post->ID,
                $post->post_type
            ));
        }

        $typeObject = get_post_type_object($post->post_type);
        if ($typeObject === null || !current_user_can($typeObject->cap->create_posts)) {
            $cap = $typeObject === null ? 'unknown' : $typeObject->cap->create_posts;
            throw new ToolException(sprintf(
                'The connected WordPress user may not create posts of type "%s" (missing capability "%s").',
                $post->post_type,
                $cap
            ));
        }

        $copyMeta = !array_key_exists('copy_meta', $args) || (bool) $args['copy_meta'];

        $newId = wp_insert_post([
            'post_type' => $post->post_type,
            'post_status' => 'draft',
            'post_title' => wp_slash('[MCP test] ' . $post->post_title),
            'post_content' => wp_slash($post->post_content),
        ], true);

        if (is_wp_error($newId)) {
            throw new ToolException('Could not create the draft: ' . $newId->get_error_message());
        }

        $copied = [];
        if ($copyMeta) {
            foreach (get_post_meta($post->ID) as $key => $values) {
                if (strpos($key, '_et_') !== 0) {
                    continue;
                }
                delete_post_meta($newId, $key);
                $added = false;
                foreach ($values as $value) {
                    if (add_post_meta($newId, $key, wp_slash(maybe_unserialize($value)))) {
                        $added = true;
                    }
                }
                if ($added) {
                    $copied[] = $key;
                }
            }
        }

        $template = get_post_meta($post->ID, '_wp_page_template', true);
        if ($template !== '' && $template !== false) {
            update_post_meta($newId, '_wp_page_template', $template);
        }

        $stored = get_post($newId);
        $sourceMd5 = md5((string) $post->post_content);
        $storedMd5 = md5($stored ? (string) $stored->post_content : '');

        return [
            'new_post_id' => $newId,
            'status' => 'draft',
            'page_template' => $template === '' || $template === false ? null : $template,
            'copied_meta_keys' => $copied,
            'content_identical' => $sourceMd5 === $storedMd5,
            'source_content_md5' => $sourceMd5,
            'stored_content_md5' => $storedMd5,
            'resulting_meta' => self::diviMeta($newId),
            'resulting_other_meta' => self::otherMeta($newId),
            'edit_url' => get_edit_post_link($newId, 'raw'),
            'preview_url' => get_preview_post_link($newId),
            'visual_builder_url' => add_query_arg('et_fb', '1', get_permalink($newId)),
        ];
    }

    private static function requirePost(array $args): \WP_Post
    {
        $id = isset($args['post_id']) ? (int) $args['post_id'] : 0;
        $post = $id > 0 ? get_post($id) : null;
        if (!$post) {
            throw new ToolException(sprintf('No post with ID %d. Pass the numeric ID of an existing post or page as "post_id".', $id));
        }
        return $post;
    }

    private static function maxChars(array $args): int
    {
        return isset($args['max_chars']) ? max(1000, (int) $args['max_chars']) : self::DEFAULT_MAX_CHARS;
    }

    private static function countBlocks(array $blocks, array &$counts): void
    {
        foreach ($blocks as $block) {
            if (!empty($block['blockName'])) {
                $counts[$block['blockName']] = ($counts[$block['blockName']] ?? 0) + 1;
            }
            if (!empty($block['innerBlocks'])) {
                self::countBlocks($block['innerBlocks'], $counts);
            }
        }
    }

    /** @return object Meta whose key marks it as Divi-related, values clipped. Object so an empty map encodes as {}. */
    private static function diviMeta(int $postId): object
    {
        $meta = [];
        foreach (get_post_meta($postId) as $key => $values) {
            if (!self::isDiviMetaKey($key)) {
                continue;
            }
            $meta[$key] = array_map(function ($value) {
                return substr((string) $value, 0, self::META_VALUE_MAX_CHARS);
            }, $values);
        }
        ksort($meta);
        return (object) $meta;
    }

    /** @return object Every non-Divi meta key with value count and total bytes, never the values. Sorted by key. */
    private static function otherMeta(int $postId): object
    {
        $meta = [];
        foreach (get_post_meta($postId) as $key => $values) {
            if (self::isDiviMetaKey($key)) {
                continue;
            }
            $bytes = 0;
            foreach ($values as $value) {
                $bytes += strlen((string) $value);
            }
            $meta[$key] = ['values' => count($values), 'bytes' => $bytes];
        }
        ksort($meta);
        return (object) $meta;
    }

    private static function isDiviMetaKey(string $key): bool
    {
        return strpos($key, '_et_') === 0 || strpos($key, 'et_') === 0 || $key === '_wp_page_template';
    }

    /**
     * Fallback for when GlobalPreset::get_data() is unavailable: the one permitted option value read.
     *
     * @param mixed $optionName Result of tryCall(option_name).
     * @return mixed
     */
    private static function presetOptionRaw($optionName, int $max)
    {
        if (!is_string($optionName) || $optionName === '') {
            return ['unavailable' => 'GlobalPreset::option_name() returned no option name.'];
        }
        if (!preg_match('/preset/i', $optionName)) {
            return ['unavailable' => 'The option name returned by GlobalPreset::option_name() does not contain "preset", so it is not read.'];
        }
        return self::clip(get_option($optionName), $max);
    }

    /**
     * Runs a call into Divi and reports a failure as data, so one missing
     * class or changed method does not hide the other results.
     *
     * @return mixed
     */
    private static function tryCall(callable $call, int $max)
    {
        try {
            return self::clip($call(), $max);
        } catch (\Throwable $e) {
            return ['unavailable' => get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /**
     * @param mixed $value
     * @return mixed The value itself when small enough, otherwise its JSON clipped to $max characters.
     */
    private static function clip($value, int $max)
    {
        $json = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($json) <= $max) {
            return $value;
        }
        return ['truncated_json' => substr($json, 0, $max), 'full_length' => strlen($json)];
    }
}
