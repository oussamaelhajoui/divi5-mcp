<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\AttributeReference;
use Divi5Mcp\Layout\BlockParser;

/** Finds real values of one attribute path in this site's stored content (any status, all editable post types). */
final class AttributeExamples
{
    const MAX_EXAMPLES = 3;
    const SCAN_POSTS = 150;
    const MAX_BYTES = 3000000;

    /**
     * @param string[] $path for example ['module', 'decoration', 'animation']
     * @return array<int, array{post_id: int, post_type: string, status: string, module: string, value: mixed}>
     */
    public static function find(array $path): array
    {
        global $wpdb;
        $out = [];
        if (count($path) === 0) {
            return $out;
        }
        try {
            $types = PageStore::EDIT_TYPES;
            $marks = implode(',', array_fill(0, count($types), '%s'));
            $needle = '%' . $wpdb->esc_like('"' . $path[count($path) - 1] . '"') . '%';
            $sql = "SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE post_type IN ($marks) AND post_status NOT IN ('trash','auto-draft','inherit') AND post_content LIKE %s ORDER BY post_modified DESC, ID DESC LIMIT %d";
            $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($types, [$needle, self::SCAN_POSTS])), ARRAY_A);
            $bytes = 0;
            foreach ((array) $rows as $row) {
                $id = (int) $row['ID'];
                if (!current_user_can('edit_post', $id)) {
                    continue;
                }
                $content = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id));
                $bytes += strlen($content);
                $found = [];
                try {
                    AttributeReference::collectValues(BlockParser::parse($content), $path, self::MAX_EXAMPLES - count($out), $found);
                } catch (\Throwable $e) {
                    $found = [];
                }
                foreach ($found as $json => $example) {
                    $duplicate = false;
                    foreach ($out as $have) {
                        if (json_encode($have['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) === $json) {
                            $duplicate = true;
                        }
                    }
                    if (!$duplicate && count($out) < self::MAX_EXAMPLES) {
                        $out[] = ['post_id' => $id, 'post_type' => (string) $row['post_type'], 'status' => (string) $row['post_status'], 'module' => $example['module'], 'value' => $example['value']];
                    }
                }
                unset($content);
                if (count($out) >= self::MAX_EXAMPLES || $bytes >= self::MAX_BYTES) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            // return what was found
        }
        return $out;
    }
}
