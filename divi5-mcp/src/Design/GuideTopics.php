<?php
namespace Divi5Mcp\Design;

/**
 * Splits the guide sections into the core guide and per-feature topics, and builds the
 * topic list and the single-topic answers of get_authoring_guide. Pure: no WordPress calls.
 *
 * A section is core when its id starts with "core_" or it has 'core' => true (missing counts
 * as false). Every other provider section is a topic; its id is the section id unless ALIASES
 * gives a shorter slug.
 */
final class GuideTopics
{
    /** Section id => stable topic id, where the section id is not the best slug. */
    public const ALIASES = [
        'divi_design_system' => 'variables',
        'divi_library' => 'library',
        'media_svg_video' => 'media_video_svg',
        'site_settings' => 'site_identity',
    ];

    public const ALL = 'all';
    public const INSTRUCTION = 'Before using the tools of a topic, call get_authoring_guide with that topic.';
    public const FIRST_SENTENCE_MAX = 70;

    /**
     * @param array<int, array<string, mixed>> $sections
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>} core sections, topic sections
     */
    public static function split(array $sections): array
    {
        $core = [];
        $topics = [];
        foreach ($sections as $section) {
            if (strpos((string) $section['id'], 'core_') === 0 || !empty($section['core'])) {
                $core[] = $section;
            } else {
                $topics[] = $section;
            }
        }
        return [$core, $topics];
    }

    public static function topicId(array $section): string
    {
        $id = (string) $section['id'];
        return isset(self::ALIASES[$id]) ? self::ALIASES[$id] : $id;
    }

    /** The section title without its number, or a title made from the id when the section has none. */
    public static function title(array $section): string
    {
        $title = trim((string) $section['title']);
        $title = trim((string) preg_replace('/^\d+[a-z]?\.\s*/', '', $title));
        return $title !== '' ? $title : ucfirst(str_replace('_', ' ', self::topicId($section)));
    }

    public static function firstSentence(string $text, int $max = self::FIRST_SENTENCE_MAX): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', ltrim(trim($text), "-* \t")));
        if (preg_match('/^(.+?[.!?])(\s|$)/u', $text, $m)) {
            $text = $m[1];
        }
        if (mb_strlen($text) > $max) {
            // Cut at the last whole word, so a summary never ends in half a word ("Speed Opt...").
            $cut = mb_substr($text, 0, $max - 3);
            $space = mb_strrpos($cut, ' ');
            if ($space !== false && $space > $max / 2) {
                $cut = mb_substr($cut, 0, $space);
            }
            $text = rtrim($cut, " ,;:({[") . '...';
        }
        return $text;
    }

    /**
     * Topic sections ordered like the guide, keyed by topic id.
     *
     * @param array<int, array<string, mixed>> $topics
     * @return array<string, array<string, mixed>>
     */
    public static function index(array $topics): array
    {
        $ordered = array_values($topics);
        usort($ordered, static function (array $a, array $b): int {
            return (int) $a['order'] <=> (int) $b['order'];
        });
        $out = [];
        foreach ($ordered as $section) {
            $out[self::topicId($section)] = $section;
        }
        return $out;
    }

    /**
     * The "Topics" section text: the instruction and one line per topic. With many topics (a site with many supported
     * plugins) the one-line summaries are shortened, and finally left out, until the text fits $maxBytes; the topic
     * ids and titles always stay.
     */
    public static function listText(array $topics, int $maxBytes = PHP_INT_MAX): string
    {
        $text = '';
        foreach ([self::FIRST_SENTENCE_MAX, 50, 36, 0] as $max) {
            $text = self::INSTRUCTION . "\n";
            foreach (self::index($topics) as $id => $section) {
                $text .= '- ' . $id . ': ' . self::title($section) . ($max > 0 ? ' - ' . self::firstSentence((string) $section['text'], $max) : '') . "\n";
            }
            $text .= "\n";
            if (strlen($text) <= $maxBytes) {
                break;
            }
        }
        return $text;
    }

    /**
     * @param array<int, array<string, mixed>> $topics
     * @return string|null the full text of the requested topic, or of every topic for "all"; null for an unknown topic
     */
    public static function answer(array $topics, string $requested): ?string
    {
        $index = self::index($topics);
        $key = strtolower(trim($requested));
        if ($key === self::ALL) {
            $text = '';
            foreach ($index as $id => $section) {
                $text .= self::render($id, $section);
            }
            return $text;
        }
        return isset($index[$key]) ? self::render($key, $index[$key]) : null;
    }

    /** @return string[] valid topic ids, plus "all" */
    public static function validIds(array $topics): array
    {
        return array_merge(array_keys(self::index($topics)), [self::ALL]);
    }

    private static function render(string $id, array $section): string
    {
        return '## Topic ' . $id . ': ' . self::title($section) . "\n" . rtrim((string) $section['text']) . "\n\n";
    }
}
