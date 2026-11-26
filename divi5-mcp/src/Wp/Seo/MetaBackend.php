<?php
namespace Divi5Mcp\Wp\Seo;

/** What the post-meta based backends (Yoast SEO, Rank Math) share. */
abstract class MetaBackend implements SeoBackend
{
    public function restore(\WP_Post $post, array $expectedRecord, array $keys, array $before): void
    {
        $this->save($post, array_intersect_key($expectedRecord, array_flip($keys)), $before);
    }

    public function notes(array $given, array $args, array $before, array $final): array
    {
        return [];
    }

    /** A title or description as a visitor's browser shows it: no tags, entities decoded, single spaces. */
    protected static function plain(string $value): ?string
    {
        $text = html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return $text === '' ? null : $text;
    }

    /**
     * Fingerprint of the plugin's other post meta, to notice changes outside the fields this plugin manages.
     *
     * @param string[] $skip full meta keys that are managed or volatile
     * @return array<string, string>
     */
    protected static function metaFingerprint(int $postId, string $prefix, array $skip): array
    {
        $out = [];
        $all = get_post_meta($postId);
        foreach (is_array($all) ? $all : [] as $key => $values) {
            $key = (string) $key;
            if (strpos($key, $prefix) !== 0 || in_array($key, $skip, true)) {
                continue;
            }
            $json = wp_json_encode($values);
            if (is_string($json)) {
                $out[$key] = $json;
            }
        }
        return $out;
    }

    /** The media library ID of an image URL of this site, or 0. */
    protected static function attachmentId(string $url): int
    {
        return $url === '' ? 0 : (int) attachment_url_to_postid($url);
    }

    /**
     * One site-wide field after writing: saved and verified when the stored value is what was sent.
     *
     * @param array{saved: string[], verified: string[], not_verified: array<int, array{field: string, hint: string}>} $result
     */
    protected static function settle(array &$result, string $field, bool $ok, string $where): void
    {
        if ($ok) {
            $result['saved'][] = $field;
            $result['verified'][] = $field;
        } else {
            $result['not_verified'][] = ['field' => $field, 'hint' => 'The value was sent to ' . $where . ' but the stored value differs afterwards: the plugin rejected or changed it. Do not retry with the same value; check it in wp-admin.'];
        }
    }
}
