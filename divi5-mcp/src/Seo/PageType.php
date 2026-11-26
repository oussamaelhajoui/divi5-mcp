<?php
namespace Divi5Mcp\Seo;

/**
 * Page types and their word count guidelines. The numbers are this plugin's guidelines, modelled on common
 * All in One SEO / TruSEO advice; they are not official figures. Pure.
 */
final class PageType
{
    const DEFAULT_TYPE = 'page';

    /** type => [minimum (fail below), recommended (warn below), upper guideline (warn above: consider splitting)] */
    const WORDS = [
        'page' => [300, 600, 2500],
        'landing' => [300, 500, 2000],
        'service' => [400, 800, 2500],
        'blog' => [600, 1000, 3000],
        'cornerstone' => [1500, 2000, 5000],
        'contact' => [100, 200, 1000],
    ];

    /** @return string[] */
    public static function all(): array
    {
        return array_keys(self::WORDS);
    }

    /**
     * The page type to audit with: the requested one, else inferred from the post type (post = blog) and a slug or
     * title that mentions "contact" or "kontakt", else a plain page.
     *
     * @throws \InvalidArgumentException when a type is requested that does not exist
     */
    public static function resolve(?string $requested, string $postType, string $slug, string $title): string
    {
        if ($requested !== null && trim($requested) !== '') {
            $type = strtolower(trim($requested));
            if (!isset(self::WORDS[$type])) {
                throw new \InvalidArgumentException(sprintf('Unknown page_type "%s". Valid types: %s.', $requested, implode(', ', self::all())));
            }
            return $type;
        }
        if ($postType === 'post') {
            return 'blog';
        }
        if (preg_match('/contact|kontakt/i', $slug . ' ' . $title) === 1) {
            return 'contact';
        }
        return self::DEFAULT_TYPE;
    }

    /**
     * The word count below which word_count FAILS. For page, landing and contact that is half the minimum (between half
     * and the minimum it only warns, so a short but complete page is not told to pad itself); for the other types it is
     * the minimum itself.
     */
    public static function failBelow(string $type): int
    {
        $min = self::words($type)[0];
        return in_array($type, ['page', 'landing', 'contact'], true) ? intdiv($min, 2) : $min;
    }

    /** @return array{0: int, 1: int, 2: int} */
    public static function words(string $type): array
    {
        return isset(self::WORDS[$type]) ? self::WORDS[$type] : self::WORDS[self::DEFAULT_TYPE];
    }
}
