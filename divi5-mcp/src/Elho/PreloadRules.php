<?php
namespace Divi5Mcp\Elho;

/**
 * What "Elho Modules for Divi 5" prints in the head for a page's image rules (pure): the preload links, in order, and
 * what each rule does to its image tag. Follows PagePerformanceExtensions::render_preloads() and apply_image_rule()
 * of version 3.4.12. The plugin's own code for this is private, so the outcome is worked out here from the same
 * inputs and compared with the real front end in the tests.
 */
final class PreloadRules
{
    /** The plugin prints at most this many preloads per page. */
    const MAX_PRELOADS = 12;
    const MOBILE_MEDIA = '(max-width: 980px)';
    const DESKTOP_MEDIA = '(min-width: 981px)';

    /**
     * @param array<int, array<string, mixed>> $rules typed rules (PageRules::storedRules)
     * @param array<int, array{image: bool, url?: string, mime?: string, srcset?: string, sizes?: string}> $attachments facts per attachment id
     * @return array{links: array<int, array<string, mixed>>, not_printed: array<int, array{attachment_id: int, source: string, why: string}>, image_attributes: array<int, array<string, mixed>>}
     */
    public static function plan(array $rules, int $mobileId, array $attachments): array
    {
        $valid = static function (int $id) use ($attachments): bool {
            return $id > 0 && !empty($attachments[$id]['image']);
        };
        $desktop = 0;
        foreach ($rules as $rule) {
            if (!empty($rule['preload']) && $valid((int) $rule['attachment_id'])) {
                $desktop = (int) $rule['attachment_id'];
                break;
            }
        }
        $mobile = $valid($mobileId) ? $mobileId : 0;
        $queue = [];
        foreach ($rules as $i => $rule) {
            $queue[] = ['attachment_id' => (int) $rule['attachment_id'], 'preload' => !empty($rule['preload']), 'source' => 'image_rules[' . $i . ']', 'mobile' => false];
        }
        if ($mobile > 0) {
            $queue[] = ['attachment_id' => $mobile, 'preload' => true, 'source' => 'mobile_image_id', 'mobile' => true];
        }
        $links = [];
        $skipped = [];
        $seen = [];
        foreach ($queue as $item) {
            $id = $item['attachment_id'];
            if (!$item['preload']) {
                continue;
            }
            if (count($links) >= self::MAX_PRELOADS) {
                $skipped[] = ['attachment_id' => $id, 'source' => $item['source'], 'why' => 'the plugin prints at most ' . self::MAX_PRELOADS . ' preloads per page'];
                continue;
            }
            $url = $valid($id) ? (string) ($attachments[$id]['url'] ?? '') : '';
            if ($url === '') {
                $skipped[] = ['attachment_id' => $id, 'source' => $item['source'], 'why' => 'attachment ' . $id . ' is not an image in the media library'];
                continue;
            }
            if (isset($seen[$url])) {
                $skipped[] = ['attachment_id' => $id, 'source' => $item['source'], 'why' => 'the same image is already preloaded by ' . $seen[$url]];
                continue;
            }
            $seen[$url] = $item['source'];
            $media = $item['mobile'] ? self::MOBILE_MEDIA : '';
            if ($mobile > 0 && $desktop > 0 && $id === $desktop && $id !== $mobile && !$item['mobile']) {
                $media = self::DESKTOP_MEDIA;
            }
            $srcset = $item['mobile'] ? '' : (string) ($attachments[$id]['srcset'] ?? '');
            $sizes = (string) ($attachments[$id]['sizes'] ?? '');
            $links[] = [
                'attachment_id' => $id,
                'source' => $item['source'],
                'href' => $url,
                'type' => (string) ($attachments[$id]['mime'] ?? ''),
                'media' => $media,
                'imagesrcset' => $srcset,
                'imagesizes' => $srcset === '' ? '' : ($sizes !== '' ? $sizes : '100vw'),
                'fetchpriority' => 'high',
            ];
        }
        if ($mobileId > 0 && $mobile === 0) {
            $skipped[] = ['attachment_id' => $mobileId, 'source' => 'mobile_image_id', 'why' => 'attachment ' . $mobileId . ' is not an image in the media library'];
        }
        $effects = [];
        foreach ($rules as $i => $rule) {
            $id = (int) $rule['attachment_id'];
            $effects[] = [
                'rule' => $i,
                'attachment_id' => $id,
                'applies' => $valid($id),
                'fetchpriority' => $rule['fetchpriority'] === 'auto' ? 'removed from the image tag' : 'fetchpriority="' . $rule['fetchpriority'] . '"',
                'loading' => $rule['loading'] === 'default' ? 'unchanged' : 'loading="' . $rule['loading'] . '"',
                'decoding' => $rule['decoding'] === 'default' ? 'unchanged' : 'decoding="' . $rule['decoding'] . '"',
            ];
        }
        return ['links' => $links, 'not_printed' => $skipped, 'image_attributes' => $effects];
    }

    /**
     * The link element as the plugin writes it.
     *
     * @param array<string, mixed> $link one entry of plan()['links']
     * @param callable $escUrl fn(string): string, the escaping of an address
     * @param callable $escAttr fn(string): string, the escaping of an attribute value
     */
    public static function tag(array $link, callable $escUrl, callable $escAttr): string
    {
        $tag = '<link rel="preload" as="image" href="' . $escUrl((string) $link['href']) . '"';
        if ((string) $link['type'] !== '') {
            $tag .= ' type="' . $escAttr((string) $link['type']) . '"';
        }
        if ((string) $link['media'] !== '') {
            $tag .= ' media="' . $escAttr((string) $link['media']) . '"';
        }
        if ((string) $link['imagesrcset'] !== '') {
            $tag .= ' imagesrcset="' . $escAttr((string) $link['imagesrcset']) . '"';
            $tag .= ' imagesizes="' . $escAttr((string) $link['imagesizes']) . '"';
        }
        return $tag . ' fetchpriority="high">';
    }
}
