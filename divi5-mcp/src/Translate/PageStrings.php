<?php
namespace Divi5Mcp\Translate;

use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\Node;

/**
 * Pure helpers for the translation tools: the visible text pieces of a layout (candidates for dictionary lookups),
 * exact matching against dictionary rows, status labels and the strings hash. No WordPress.
 */
final class PageStrings
{
    const STATUS = [0 => 'untranslated', 1 => 'machine', 2 => 'manual', 3 => 'similar', 4 => 'language_file'];
    const KEY = 'innerContent';
    const MAX_SEGMENTS = 400;

    /**
     * Text pieces of the layout: every block-level piece of every text value, plus the whole text of the value
     * (TranslatePress may merge a block into one string). Plain text: tags removed, entities decoded, whitespace squashed.
     *
     * @param Node[] $roots
     * @return string[] unique, in document order, at most MAX_SEGMENTS
     */
    public static function segments(array $roots): array
    {
        $raw = [];
        self::collect($roots, $raw);
        $out = [];
        foreach ($raw as $html) {
            foreach (self::pieces($html) as $piece) {
                $out[$piece] = true;
            }
        }
        return array_slice(array_keys($out), 0, self::MAX_SEGMENTS);
    }

    /** @return string[] */
    public static function pieces(string $html): array
    {
        $pieces = [];
        $parts = preg_split('#</?(?:p|br|div|li|ul|ol|h[1-6]|tr|td|th|table|blockquote)\b[^>]*>#i', $html);
        foreach (is_array($parts) ? $parts : [$html] as $part) {
            $p = self::plain($part);
            if ($p !== '') {
                $pieces[] = $p;
            }
        }
        $whole = self::plain((string) preg_replace('#</?(?:p|br|div|li|ul|ol|h[1-6]|tr|td|th|table|blockquote)\b[^>]*>#i', ' ', $html));
        if ($whole !== '' && !in_array($whole, $pieces, true)) {
            $pieces[] = $whole;
        }
        return $pieces;
    }

    public static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
        $text = trim((string) $text);
        if ($text === '' || preg_match('/\p{L}/u', $text) !== 1) {
            return '';
        }
        if (preg_match('#^(https?:)?//#i', $text) === 1 || preg_match('#^(/|\#|mailto:|tel:)#i', $text) === 1) {
            return '';
        }
        return $text;
    }

    /**
     * @param Node[] $nodes
     * @param string[] $raw
     */
    private static function collect(array $nodes, array &$raw): void
    {
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                $raw[] = $node->raw;
                continue;
            }
            if ($node->attrs !== null) {
                $attrs = json_decode((string) json_encode($node->attrs), true);
                if (is_array($attrs)) {
                    self::values($attrs, false, $raw);
                }
            }
            if (!ModuleNames::isModule($node->name)) {
                foreach ($node->inner as $piece) {
                    if (is_string($piece)) {
                        $raw[] = $piece;
                    }
                }
            }
            self::collect($node->children, $raw);
        }
    }

    /**
     * @param mixed $value
     * @param string[] $raw
     */
    private static function values($value, bool $inside, array &$raw): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                self::values($child, $inside || (string) $key === self::KEY, $raw);
            }
        } elseif ($inside && is_string($value)) {
            $raw[] = $value;
        }
    }

    /**
     * Rows whose original equals a segment EXACTLY (byte for byte) are the strings of the page.
     *
     * @param string[] $segments
     * @param array<int, array{id: int, original: string, translated: string, status: int, block_type: int}> $rows
     * @return array{matched: array<int, array<string, mixed>>, ambiguous: string[], unmatched: string[]}
     */
    public static function partition(array $segments, array $rows): array
    {
        $byOriginal = [];
        foreach ($rows as $row) {
            $byOriginal[$row['original']][] = $row;
        }
        $matched = [];
        $ambiguous = [];
        $seen = [];
        foreach ($segments as $segment) {
            if (!isset($byOriginal[$segment])) {
                continue;
            }
            $seen[$segment] = true;
            if (count($byOriginal[$segment]) > 1) {
                $ambiguous[] = $segment;
                continue;
            }
            $matched[] = $byOriginal[$segment][0];
        }
        $unmatched = [];
        foreach ($segments as $segment) {
            if (!isset($seen[$segment])) {
                $unmatched[] = $segment;
            }
        }
        return ['matched' => $matched, 'ambiguous' => $ambiguous, 'unmatched' => $unmatched];
    }

    public static function label(int $status, string $translated): string
    {
        if ($status === 0 || ($translated === '' && $status !== 2)) {
            return 'untranslated';
        }
        return isset(self::STATUS[$status]) ? self::STATUS[$status] : 'unknown';
    }

    /**
     * @param array<int, array{id: int, original: string, translated: string, status: int}> $rows
     */
    public static function hash(array $rows): string
    {
        $parts = [];
        foreach ($rows as $row) {
            $parts[] = [(int) $row['id'], (string) $row['original'], (string) $row['translated'], (int) $row['status']];
        }
        usort($parts, static function (array $a, array $b): int {
            return $a[0] <=> $b[0];
        });
        return substr(sha1((string) json_encode($parts, JSON_UNESCAPED_UNICODE)), 0, 16);
    }
}
