<?php
namespace Divi5Mcp\Seo;

/**
 * Runs the SEO checks on a page. Pure PHP.
 *
 * $seo keys (all optional): available (bool, false = no supported SEO plugin
 * is active or its data could not be read; title and description checks are
 * skipped), plugin (name of the active SEO plugin, default All in One SEO),
 * title, description (stored values), effective_title, effective_description
 * (what the plugin outputs when the stored value is empty or uses template
 * variables, null when unknown), keyphrase, additional_keyphrases,
 * additional_unsupported (reason, when the plugin has no additional keyphrases),
 * title_screen (where the plugin's title templates are set in wp-admin).
 * $profile keys: primary_keyword, location.
 *
 * Matching of the keyphrase is case-insensitive and Unicode-aware, ignores
 * the difference between hyphens and spaces, and matches at the start of a
 * word so Dutch inflections ("tegelzetter" in "tegelzetters") still count.
 */
final class Auditor
{
    const TITLE_MIN = 30;
    const TITLE_MAX = 60;
    const DESCRIPTION_MIN = 120;
    const DESCRIPTION_MAX = 160;
    /*
     * The numbers below are this plugin's own guidelines, modelled on common All in One SEO / TruSEO advice. They are
     * not official figures of any plugin or search engine. Word count limits per page type live in PageType::WORDS.
     */
    const H1_MIN_CHARS = 30;
    const H1_MAX_CHARS = 65;
    const HEADING_MIN_CHARS = 20;
    const HEADING_MAX_CHARS = 70;
    /** Pages of at least this many words should have MIN_SUBHEADINGS subheadings (H2/H3). */
    const SUBHEADINGS_FROM_WORDS = 300;
    const MIN_SUBHEADINGS = 2;
    /** More than one subheading per this many words is over-fragmented. */
    const WORDS_PER_SUBHEADING = 60;
    /** No stretch of body text longer than this without an H2/H3. */
    const MAX_WORDS_WITHOUT_SUBHEADING = 300;
    /** Recommended: one image per this many words (rounded up, at least one). */
    const WORDS_PER_IMAGE = 300;
    const MIN_ADDITIONAL_KEYPHRASES = 2;
    /** Warn when the focus keyphrase is in more than this share of the subheadings. */
    const KEYPHRASE_HEADING_SHARE = 0.5;
    /** Link texts that say nothing about the target (compared after trimming punctuation, lowercase). */
    const WEAK_ANCHORS = ['klik hier', 'klik hier voor meer informatie', 'klik', 'lees meer', 'lees verder', 'meer lezen', 'meer informatie', 'meer info', 'hier', 'click here', 'click', 'here', 'read more', 'learn more', 'more', 'more info', 'continue reading', 'find out more'];
    const MAX_PARAGRAPH_WORDS = 150;
    const MAX_AVG_SENTENCE_WORDS = 20;
    const DENSITY_MIN = 0.5;
    const DENSITY_MAX = 2.5;
    /** At least this many question + answer pairs in text modules suggest an accordion. */
    const FAQ_MIN_QUESTIONS = 3;
    /** At least this many image modules in one row suggest a gallery. */
    const GALLERY_MIN_IMAGES = 4;

    /** @var array<int, array{id: string, group: string, status: string, message: string, fix: string}> */
    private $checks = [];
    /** @var int|null */
    private $keyphraseCount = null;
    /** @var float|null */
    private $keyphraseDensity = null;
    /** @var string name of the SEO plugin that holds the title, description and keyphrases */
    private $plugin = 'All in One SEO';
    /** @var string why the SEO fields cannot be checked (used when they are not available) */
    private $missing = SeoPluginChoice::MISSING_SHORT;

    /**
     * @param array<string, mixed> $seo
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $options page_type (see PageType; default "page")
     */
    public static function audit(PageFacts $facts, array $seo, array $profile = [], array $options = []): AuditResult
    {
        $auditor = new self();
        $type = isset($options['page_type']) && is_string($options['page_type']) && isset(PageType::WORDS[$options['page_type']]) ? $options['page_type'] : PageType::DEFAULT_TYPE;
        $auditor->run($facts, $seo, $profile, $type);

        $images = $facts->images;
        $levels = array_count_values($facts->headingLevels());
        $stats = [
            'words' => $facts->wordCount,
            'h1' => isset($levels[1]) ? $levels[1] : 0,
            'h2' => isset($levels[2]) ? $levels[2] : 0,
            'h3' => isset($levels[3]) ? $levels[3] : 0,
            'images' => count($images),
            'images_without_alt' => count(array_filter($images, static function (array $i): bool {
                return trim($i['alt']) === '';
            })),
            'internal_links' => count($facts->internalLinks()),
            'external_links' => count($facts->externalLinks()),
            'keyphrase_count' => $auditor->keyphraseCount,
            'keyphrase_density' => $auditor->keyphraseDensity,
        ];
        $headings = array_map(static function (array $h): array {
            return ['level' => $h['level'], 'text' => $h['text'], 'path' => $h['path']];
        }, $facts->headings);
        return new AuditResult($auditor->checks, !array_key_exists('available', $seo) || (bool) $seo['available'], $headings, $stats);
    }

    /**
     * @param array<string, mixed> $seo
     * @param array<string, mixed> $profile
     */
    private function run(PageFacts $facts, array $seo, array $profile, string $pageType): void
    {
        $available = !array_key_exists('available', $seo) || (bool) $seo['available'];
        $named = isset($seo['plugin']) && is_string($seo['plugin']) && $seo['plugin'] !== '';
        $this->plugin = $named ? $seo['plugin'] : 'All in One SEO';
        // Why the SEO fields cannot be checked: no plugin at all, or the active plugin's data was unreadable.
        $this->missing = $named ? 'The ' . $this->plugin . ' data of this page could not be read' : SeoPluginChoice::MISSING_SHORT;
        $keyphrase = self::text($seo, 'keyphrase');
        $title = $available ? $this->effective($seo, 'title') : null;
        $description = $available ? $this->effective($seo, 'description') : null;

        $this->h1($facts);
        $this->headingOrder($facts);
        $this->headingCount($facts);
        $this->subheadingDistribution($facts);
        $this->headingLength($facts);
        $this->titleChecks($available, $seo, $title);
        $this->descriptionChecks($available, $seo, $description);
        $this->wordCount($facts, $pageType);
        $this->links($facts);
        $this->images($facts, $keyphrase);
        $this->keyphraseChecks($facts, $keyphrase, $available, $title, $description);
        $this->additionalKeyphrases($facts, $seo, $available);
        $this->paragraphLength($facts);
        $this->sentenceLength($facts);
        $this->profileChecks($facts, $profile, $keyphrase);
        $this->structureHints($facts);
    }

    // ------------------------------------------------------------------- basics

    private function h1(PageFacts $facts): void
    {
        $h1s = array_values(array_filter($facts->headings, static function (array $h): bool {
            return $h['level'] === 1;
        }));
        $n = count($h1s);
        if ($n === 1) {
            $this->add('single_h1', 'basics', AuditResult::PASS, 'The page has exactly one H1: "' . self::clip($h1s[0]['text']) . '".', '');
        } elseif ($n === 0) {
            $this->add('single_h1', 'basics', AuditResult::FAIL, 'The page content has no H1.', 'Use update_module on the main divi/heading (or insert_module a divi/heading) and set its headingLevel to "h1" (title.decoration.font.font.desktop.value.headingLevel). Use the keyphrase in it.');
        } else {
            $where = [];
            $all = [];
            foreach ($h1s as $i => $h) {
                $place = $h['path'] === null ? 'free HTML' : 'path ' . $h['path'];
                $all[] = '"' . self::clip($h['text']) . '" (' . $place . ')';
                if ($i > 0) {
                    $where[] = $h['path'] === null ? 'free HTML' : $h['path'];
                }
            }
            $this->add('single_h1', 'basics', AuditResult::FAIL, sprintf('The page has %d H1 headings; there should be exactly one: %s.', $n, implode('; ', $all)), 'Keep the first H1 and change the others to h2 with update_module (headingLevel) or by editing the <h1> in the text module, at: ' . implode(', ', $where) . '.');
        }
    }

    private function headingOrder(PageFacts $facts): void
    {
        $previous = null;
        foreach ($facts->headings as $h) {
            if ($previous !== null && $h['level'] > $previous['level'] + 1) {
                $this->add(
                    'heading_order',
                    'basics',
                    AuditResult::WARN,
                    sprintf('Heading level skips from H%d to H%d ("%s"%s).', $previous['level'], $h['level'], self::clip($h['text']), $h['path'] === null ? ', in free HTML' : ' at path ' . $h['path']),
                    sprintf('Use update_module%s to make this heading H%d.', $h['path'] === null ? '' : ' on path ' . $h['path'], $previous['level'] + 1)
                );
                return;
            }
            $previous = $h;
        }
        $this->add('heading_order', 'basics', AuditResult::PASS, count($facts->headings) === 0 ? 'No headings to order.' : 'Headings do not skip levels.', '');
    }

    /** @return array<int, array{level: int, text: string, path: ?string, source: string}> H2 and H3 headings */
    private static function subheadings(PageFacts $facts): array
    {
        return array_values(array_filter($facts->headings, static function (array $h): bool {
            return $h['level'] === 2 || $h['level'] === 3;
        }));
    }

    private function headingCount(PageFacts $facts): void
    {
        $subs = count(self::subheadings($facts));
        $words = $facts->wordCount;
        if ($words === 0) {
            $this->skip('heading_count', 'basics', 'The page has no text.');
            return;
        }
        if ($words >= self::SUBHEADINGS_FROM_WORDS && $subs < self::MIN_SUBHEADINGS) {
            $this->add('heading_count', 'basics', AuditResult::WARN, sprintf('The page has %d words but %d subheading(s) (H2/H3); at least %d are recommended from %d words.', $words, $subs, self::MIN_SUBHEADINGS, self::SUBHEADINGS_FROM_WORDS), 'Use insert_module (divi/heading with headingLevel "h2") or update_module to add descriptive H2 subheadings that split the text into topics.');
            return;
        }
        if ($subs > $words / self::WORDS_PER_SUBHEADING) {
            $this->add('heading_count', 'basics', AuditResult::WARN, sprintf('The page has %d subheadings (H2/H3) in %d words, more than one per %d words: the text is over-fragmented.', $subs, $words, self::WORDS_PER_SUBHEADING), 'Merge short sections or turn some subheadings into normal text with update_module and delete_module.');
            return;
        }
        $this->add('heading_count', 'basics', AuditResult::PASS, sprintf('%d subheading(s) (H2/H3) in %d words.', $subs, $words), '');
    }

    private function subheadingDistribution(PageFacts $facts): void
    {
        if ($facts->wordCount === 0) {
            $this->skip('subheading_distribution', 'basics', 'The page has no text.');
            return;
        }
        // Walk the text blocks in order; a block equal to the next heading is that heading (it resets the stretch for H2/H3).
        // Accordion and toggle item titles break a stretch too: each item is a question with its own short answer.
        $headings = $facts->headings;
        $next = 0;
        $items = $facts->itemTitles;
        $nextItem = 0;
        $flatten = static function (string $text): string {
            return trim((string) preg_replace('/\s+/u', ' ', $text));
        };
        $words = 0;
        $start = 'the top of the page';
        $startBlock = null;
        $worst = null;
        foreach ($facts->textBlocks as $block) {
            $flat = $flatten($block);
            $isItem = $nextItem < count($items) && $flat === $flatten($items[$nextItem]);
            if ($next < count($headings) && $flat === $flatten($headings[$next]['text'])) {
                $h = $headings[$next];
                $next++;
                if ($isItem) {
                    $nextItem++;
                }
                if ($h['level'] === 2 || $h['level'] === 3 || $isItem) {
                    if ($words > self::MAX_WORDS_WITHOUT_SUBHEADING && ($worst === null || $words > $worst['words'])) {
                        $worst = ['words' => $words, 'start' => $start];
                    }
                    $words = 0;
                    $start = 'the heading "' . self::clip($h['text']) . '"';
                    $startBlock = null;
                }
                continue;
            }
            if ($isItem) {
                $nextItem++;
                if ($words > self::MAX_WORDS_WITHOUT_SUBHEADING && ($worst === null || $words > $worst['words'])) {
                    $worst = ['words' => $words, 'start' => $start];
                }
                $words = 0;
                $start = 'the item "' . self::clip($items[$nextItem - 1]) . '"';
                continue;
            }
            $words += PageFacts::countWords($block);
        }
        if ($words > self::MAX_WORDS_WITHOUT_SUBHEADING && ($worst === null || $words > $worst['words'])) {
            $worst = ['words' => $words, 'start' => $start];
        }
        if ($worst === null) {
            $this->add('subheading_distribution', 'basics', AuditResult::PASS, sprintf('No stretch of text is longer than %d words without an H2/H3.', self::MAX_WORDS_WITHOUT_SUBHEADING), '');
            return;
        }
        $this->add('subheading_distribution', 'basics', AuditResult::WARN, sprintf('A stretch of %d words has no H2/H3 (the longest starts after %s; the limit is %d).', $worst['words'], $worst['start'], self::MAX_WORDS_WITHOUT_SUBHEADING), 'Use insert_module to add a descriptive H2 (divi/heading) inside that stretch, or move_module to spread the text over sections with their own headings.');
    }

    private function headingLength(PageFacts $facts): void
    {
        if (count($facts->headings) === 0) {
            $this->skip('heading_length', 'basics', 'The page has no headings.');
            return;
        }
        $bad = [];
        foreach ($facts->headings as $h) {
            $len = Str::length($h['text']);
            $min = $h['level'] === 1 ? self::H1_MIN_CHARS : self::HEADING_MIN_CHARS;
            $max = $h['level'] === 1 ? self::H1_MAX_CHARS : self::HEADING_MAX_CHARS;
            if ($len < $min || $len > $max) {
                $bad[] = sprintf('H%d "%s" (%d characters, target %d-%d, %s)', $h['level'], self::clip($h['text']), $len, $min, $max, $h['path'] === null ? 'free HTML' : 'path ' . $h['path']);
            }
        }
        if (count($bad) === 0) {
            $this->add('heading_length', 'basics', AuditResult::PASS, sprintf('All %d heading(s) are %d-%d characters (H1: %d-%d).', count($facts->headings), self::HEADING_MIN_CHARS, self::HEADING_MAX_CHARS, self::H1_MIN_CHARS, self::H1_MAX_CHARS), '');
            return;
        }
        $this->add('heading_length', 'basics', AuditResult::WARN, sprintf('%d heading(s) are outside the recommended length: %s%s.', count($bad), implode('; ', array_slice($bad, 0, 5)), count($bad) > 5 ? '; and ' . (count($bad) - 5) . ' more' : ''), 'Use update_module on these headings to make them descriptive and ' . self::HEADING_MIN_CHARS . '-' . self::HEADING_MAX_CHARS . ' characters (H1: ' . self::H1_MIN_CHARS . '-' . self::H1_MAX_CHARS . ').');
    }

    /** @param array<string, mixed> $seo */
    private function titleChecks(bool $available, array $seo, ?string $title): void
    {
        if (!$available) {
            $this->skip('seo_title_present', 'basics', $this->missing . ', so the SEO title cannot be checked.');
            $this->skip('seo_title_length', 'basics', $this->missing . ', so the SEO title cannot be checked.');
            return;
        }
        $stored = self::text($seo, 'title');
        if ($stored === '') {
            $this->add('seo_title_present', 'basics', AuditResult::FAIL, 'No SEO title is stored; the default format of ' . $this->plugin . ' is used' . (isset($seo['title_screen']) && is_string($seo['title_screen']) && $seo['title_screen'] !== '' ? ' (the template in ' . $seo['title_screen'] . ')' : '') . '.', 'Use set_seo with title: 30-60 characters, with the focus keyphrase near the start.');
        } else {
            $this->add('seo_title_present', 'basics', AuditResult::PASS, 'An SEO title is set.', '');
        }
        if ($title === null) {
            $this->skip('seo_title_length', 'basics', $stored === '' ? 'No stored SEO title and the default title is unknown.' : 'The SEO title contains template variables that could not be resolved, so its final length is unknown.');
            return;
        }
        $this->length('seo_title_length', 'SEO title', $title, self::TITLE_MIN, self::TITLE_MAX, 'set_seo with title');
    }

    /** @param array<string, mixed> $seo */
    private function descriptionChecks(bool $available, array $seo, ?string $description): void
    {
        if (!$available) {
            $this->skip('meta_description_present', 'basics', $this->missing . ', so the meta description cannot be checked.');
            $this->skip('meta_description_length', 'basics', $this->missing . ', so the meta description cannot be checked.');
            return;
        }
        $stored = self::text($seo, 'description');
        if ($stored === '') {
            $this->add('meta_description_present', 'basics', AuditResult::FAIL, 'No meta description is stored. Descriptions generated from Divi content are unreliable.', 'Use set_seo with description: 120-160 characters that sum up the page and contain the focus keyphrase.');
        } else {
            $this->add('meta_description_present', 'basics', AuditResult::PASS, 'A meta description is set.', '');
        }
        if ($description === null) {
            $this->skip('meta_description_length', 'basics', $stored === '' ? 'No stored meta description and the default is unknown.' : 'The meta description contains smart tags, so its final length is unknown.');
            return;
        }
        $this->length('meta_description_length', 'Meta description', $description, self::DESCRIPTION_MIN, self::DESCRIPTION_MAX, 'set_seo with description');
    }

    private function length(string $id, string $label, string $text, int $min, int $max, string $tool): void
    {
        $len = Str::length($text);
        if ($len >= $min && $len <= $max) {
            $this->add($id, 'basics', AuditResult::PASS, sprintf('%s is %d characters (target %d-%d).', $label, $len, $min, $max), '');
            return;
        }
        $this->add($id, 'basics', AuditResult::WARN, sprintf('%s is %d characters (target %d-%d).', $label, $len, $min, $max), sprintf('Use %s to %s it to %d-%d characters.', $tool, $len < $min ? 'lengthen' : 'shorten', $min, $max));
    }

    private function wordCount(PageFacts $facts, string $pageType): void
    {
        $n = $facts->wordCount;
        list($min, $recommended, $max) = PageType::words($pageType);
        $numbers = sprintf('%s: minimum %d, recommended %d, consider splitting above %d', $pageType, $min, $recommended, $max);
        if ($n < PageType::failBelow($pageType)) {
            $this->add('word_count', 'basics', AuditResult::FAIL, sprintf('The page has %d words, below the minimum of %d (%s).', $n, $min, $numbers), sprintf('Use insert_module (divi/text) or update_module to add about %d more words of useful, specific copy (at least %d, recommended %d).', $recommended - $n, $min, $recommended));
        } elseif ($n < $min) {
            $this->add('word_count', 'basics', AuditResult::WARN, sprintf('The page has %d words, below the minimum of %d (%s); it fails only below %d.', $n, $min, $numbers, PageType::failBelow($pageType)), sprintf('Use insert_module (divi/text) or update_module to add about %d more words of useful, specific copy (at least %d, recommended %d), unless the page is meant to be short.', $recommended - $n, $min, $recommended));
        } elseif ($n < $recommended) {
            $this->add('word_count', 'basics', AuditResult::WARN, sprintf('The page has %d words; %d are recommended (%s).', $n, $recommended, $numbers), sprintf('Use insert_module (divi/text) or update_module to add about %d more words of useful, specific copy.', $recommended - $n));
        } elseif ($n > $max) {
            $this->add('word_count', 'basics', AuditResult::WARN, sprintf('The page has %d words, more than the %d of the upper guideline (%s): consider splitting it.', $n, $max, $numbers), 'Consider splitting the page into two pages that each cover one topic (create_page), and link them to each other.');
        } else {
            $this->add('word_count', 'basics', AuditResult::PASS, sprintf('The page has %d words (%s).', $n, $numbers), '');
        }
    }

    private function links(PageFacts $facts): void
    {
        $internal = count($facts->internalLinks());
        $external = count($facts->externalLinks());
        if ($internal >= 1) {
            $this->add('internal_link', 'basics', AuditResult::PASS, sprintf('%d internal link(s).', $internal), '');
        } else {
            $this->add('internal_link', 'basics', AuditResult::WARN, 'The page links to no other page of this site.', 'Use update_module on a divi/text module to add a link to a related page of this site (use list_content to find one), or add a divi/button with linkUrl.');
        }
        if ($external >= 1) {
            $this->add('external_link', 'basics', AuditResult::PASS, sprintf('%d outgoing link(s).', $external), '');
        } else {
            $this->add('external_link', 'basics', AuditResult::WARN, 'The page has no outgoing link to another website.', 'Use update_module on a divi/text module to link to one relevant, trustworthy external source.');
        }
        $weak = [];
        foreach ($facts->links as $link) {
            $anchor = trim((string) preg_replace('/[^\p{L}\p{N} ]+/u', '', self::fold((string) preg_replace('/\s+/u', ' ', $link['text']))));
            if (in_array($anchor, self::WEAK_ANCHORS, true)) {
                $weak[] = '"' . self::clip($link['text']) . '" (' . ($link['path'] === null ? 'free HTML' : 'path ' . $link['path']) . ')';
            }
        }
        if (count($weak) === 0) {
            $this->add('anchor_text', 'basics', AuditResult::PASS, count($facts->links) === 0 ? 'No links to judge the anchor text of.' : 'No link uses a generic anchor text.', '');
        } else {
            $this->add('anchor_text', 'basics', AuditResult::WARN, sprintf('%d link(s) have a generic anchor text: %s%s.', count($weak), implode('; ', array_slice($weak, 0, 5)), count($weak) > 5 ? '; and ' . (count($weak) - 5) . ' more' : ''), 'Use update_module to rewrite these anchors so they say where the link goes (for example the service or page name), never "click here" or "read more".');
        }
    }

    private function images(PageFacts $facts, string $keyphrase): void
    {
        $n = count($facts->images);
        $bg = $facts->backgroundImages;
        $recommended = max(1, (int) ceil($facts->wordCount / self::WORDS_PER_IMAGE));
        if ($n >= $recommended) {
            $this->imageCount(AuditResult::PASS, sprintf('%d content image(s) for %d words (recommended %d, one per %d words); %d background image(s).', $n, $facts->wordCount, $recommended, self::WORDS_PER_IMAGE, $bg), '');
        } elseif ($n >= 1) {
            $this->imageCount(AuditResult::WARN, sprintf('%d content image(s) for %d words; %d are recommended (one per %d words).', $n, $facts->wordCount, $recommended, self::WORDS_PER_IMAGE), 'Use list_media to find existing photos (or import_media / get_upload_link), then insert_module a divi/image with a descriptive alt to reach ' . $recommended . ' images.');
        } elseif (count($facts->unreadableImageModules) > 0) {
            $names = [];
            foreach (array_slice($facts->unreadableImageModules, 0, 5) as $m) {
                $names[] = $m['module'] . ' at ' . $m['path'];
            }
            $this->imageCount(AuditResult::WARN, 'No content image could be read, but the page has module(s) that normally show images whose attributes this audit cannot read: ' . implode(', ', $names) . '.', 'Check with get_page whether these modules contain images with alt text. If not, use list_media or import_media and insert_module a divi/image with a descriptive alt.');
        } else {
            $this->imageCount(AuditResult::FAIL, sprintf('The page has no content image (%d background image(s), which do not count); at least 1 is required and %d recommended.', $bg, $recommended), 'Use list_media to reuse an existing photo (or import_media / get_upload_link), then insert_module a divi/image with image.innerContent.desktop.value.src and a descriptive alt.');
        }

        $missing = array_values(array_filter($facts->images, static function (array $i): bool {
            return trim($i['alt']) === '';
        }));
        if ($n === 0) {
            $this->skip('image_alt', 'basics', 'There are no content images.');
        } elseif (count($missing) === 0) {
            $this->add('image_alt', 'basics', AuditResult::PASS, sprintf('All %d image(s) have alt text.', $n), '');
        } else {
            $fixes = [];
            foreach (array_slice($missing, 0, 5) as $img) {
                $where = $img['path'] === null ? 'the free HTML' : 'path ' . $img['path'];
                $fixes[] = $img['source'] !== 'html'
                    ? 'update_module on ' . $where . ' (set image.innerContent.desktop.value.alt)'
                    : 'edit the <img> in the text module at ' . $where . ' (add an alt attribute)';
            }
            $this->add('image_alt', 'basics', AuditResult::FAIL, sprintf('%d of %d image(s) have no alt text: %s%s.', count($missing), $n, implode('; ', array_map(static function (array $i): string {
                return $i['path'] === null ? 'free HTML' : 'path ' . $i['path'];
            }, array_slice($missing, 0, 5))), count($missing) > 5 ? '; and ' . (count($missing) - 5) . ' more' : ''), 'Describe each image in a short alt text: ' . implode('; ', $fixes) . (count($missing) > 5 ? '; and ' . (count($missing) - 5) . ' more' : '') . '.');
        }
        $this->altVariety($facts, $keyphrase);
    }

    /** Adds image_count and its unscored alias has_image (the id of earlier versions). */
    private function imageCount(string $status, string $message, string $fix): void
    {
        $this->add('image_count', 'basics', $status, $message, $fix);
        $this->add('has_image', 'basics', $status, $message . ' (alias of image_count)', $fix);
    }

    /** image_alt_variety: no two images with the same alt, and not every alt carrying the focus keyphrase. */
    private function altVariety(PageFacts $facts, string $keyphrase): void
    {
        $alts = [];
        foreach ($facts->images as $img) {
            $alt = trim((string) preg_replace('/\s+/u', ' ', $img['alt']));
            if ($alt !== '') {
                $alts[] = ['alt' => $alt, 'key' => self::fold($alt), 'path' => $img['path']];
            }
        }
        if (count($alts) < 2) {
            $this->skip('image_alt_variety', 'basics', 'There are fewer than two images with alt text.');
            return;
        }
        $seen = [];
        $dupes = [];
        foreach ($alts as $a) {
            if (isset($seen[$a['key']])) {
                $dupes[$a['key']] = '"' . self::clip($a['alt']) . '"';
            }
            $seen[$a['key']] = true;
        }
        if (count($dupes) > 0) {
            $this->add('image_alt_variety', 'basics', AuditResult::WARN, sprintf('Several images share the same alt text: %s.', implode(', ', array_slice(array_values($dupes), 0, 5))), 'Use update_module (or update_media in the library) to describe what each picture shows in its own words.');
            return;
        }
        $regex = $keyphrase === '' ? null : self::regex($keyphrase);
        if ($regex !== null) {
            $all = true;
            foreach ($alts as $a) {
                if (!self::matches($regex, $a['alt'])) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                $this->add('image_alt_variety', 'basics', AuditResult::WARN, sprintf('Every one of the %d alt texts contains the focus keyphrase "%s", which looks like keyword stuffing.', count($alts), $keyphrase), 'Use update_module to describe the pictures naturally; keep the keyphrase in at most one or two of the alt texts.');
                return;
            }
        }
        $this->add('image_alt_variety', 'basics', AuditResult::PASS, sprintf('The %d alt texts are all different.', count($alts)), '');
    }

    // ----------------------------------------------------------------- keyphrase

    private function keyphraseChecks(PageFacts $facts, string $keyphrase, bool $available, ?string $title, ?string $description): void
    {
        $ids = ['keyphrase_in_title', 'keyphrase_in_slug', 'keyphrase_in_description', 'keyphrase_in_intro', 'keyphrase_in_subheading', 'keyphrase_in_image_alt', 'keyphrase_density', 'keyphrase_overuse_in_headings'];
        if (!$available) {
            $this->add('keyphrase_set', 'keywords', AuditResult::FAIL, 'The focus keyphrase is stored in the SEO plugin: ' . $this->missing . '.', 'Install and activate All in One SEO, Yoast SEO or Rank Math, then use set_seo with focus_keyphrase.');
        } elseif ($keyphrase === '') {
            $this->add('keyphrase_set', 'keywords', AuditResult::FAIL, 'No focus keyphrase is set.', 'Use set_seo with focus_keyphrase: the one search phrase this page should rank for (see get_site_profile for the primary keyword).');
        } else {
            $this->add('keyphrase_set', 'keywords', AuditResult::PASS, 'Focus keyphrase: "' . $keyphrase . '".', '');
        }
        $regex = $keyphrase === '' ? null : self::regex($keyphrase);
        if ($regex === null || !$available) {
            foreach ($ids as $id) {
                $this->skip($id, 'keywords', 'No focus keyphrase is set, so this cannot be checked.');
            }
            return;
        }

        $this->inField('keyphrase_in_title', 'SEO title', $title, $regex, AuditResult::FAIL, 'Use set_seo with title to include "' . $keyphrase . '", preferably near the start.');
        $slug = self::matches($regex, $facts->slug);
        if ($facts->slug === '') {
            $this->skip('keyphrase_in_slug', 'keywords', 'The page has no slug yet.');
        } elseif ($slug) {
            $this->add('keyphrase_in_slug', 'keywords', AuditResult::PASS, 'The slug "' . $facts->slug . '" contains the keyphrase.', '');
        } else {
            $live = !in_array($facts->postStatus, ['draft', 'auto-draft', 'pending', 'future'], true);
            $fix = $live
                ? 'Leave the URL as it is unless a redirect from the old URL is arranged: changing the slug of a live page breaks existing links. (For a new URL, set_page_meta with a slug containing "' . $keyphrase . '" only together with a redirect.)'
                : 'The page is not live yet: change the slug with set_page_meta to one containing "' . $keyphrase . '" (hyphenated).';
            $this->add('keyphrase_in_slug', 'keywords', AuditResult::WARN, 'The slug "' . $facts->slug . '" does not contain the keyphrase.', $fix);
        }
        $this->inField('keyphrase_in_description', 'Meta description', $description, $regex, AuditResult::FAIL, 'Use set_seo with description to include "' . $keyphrase . '".');

        $intro = $facts->firstParagraph;
        if ($intro === null) {
            $this->add('keyphrase_in_intro', 'keywords', AuditResult::FAIL, 'The page has no paragraph text.', 'Use insert_module to add a divi/text module with an intro that contains "' . $keyphrase . '".');
        } elseif (self::matches($regex, $intro['text'])) {
            $this->add('keyphrase_in_intro', 'keywords', AuditResult::PASS, 'The first paragraph contains the keyphrase.', '');
        } else {
            $this->add('keyphrase_in_intro', 'keywords', AuditResult::FAIL, 'The first paragraph does not contain the keyphrase.', 'Use update_module' . ($intro['path'] === null ? '' : ' on path ' . $intro['path']) . ' to work "' . $keyphrase . '" into the first sentences.');
        }

        $this->subheading($facts, $regex, $keyphrase);
        $this->headingOveruse($facts, $regex, $keyphrase);

        if (count($facts->images) === 0) {
            $this->skip('keyphrase_in_image_alt', 'keywords', 'There are no content images.');
        } else {
            $hit = false;
            foreach ($facts->images as $img) {
                if (self::matches($regex, $img['alt'])) {
                    $hit = true;
                    break;
                }
            }
            if ($hit) {
                $this->add('keyphrase_in_image_alt', 'keywords', AuditResult::PASS, 'At least one image alt text contains the keyphrase.', '');
            } else {
                $first = $facts->images[0];
                $this->add('keyphrase_in_image_alt', 'keywords', AuditResult::WARN, 'No image alt text contains the keyphrase.', 'Use update_module' . ($first['path'] === null ? '' : ' on path ' . $first['path']) . ' to write an alt text for the main image that includes "' . $keyphrase . '" naturally.');
            }
        }

        $this->density($facts, $regex, $keyphrase);
    }

    private function inField(string $id, string $label, ?string $value, string $regex, string $failStatus, string $fix): void
    {
        if ($value === null) {
            $this->skip($id, 'keywords', $label . ' is not set, so this cannot be checked.');
        } elseif (self::matches($regex, $value)) {
            $this->add($id, 'keywords', AuditResult::PASS, $label . ' contains the keyphrase.', '');
        } else {
            $this->add($id, 'keywords', $failStatus, $label . ' does not contain the keyphrase.', $fix);
        }
    }

    private function subheading(PageFacts $facts, string $regex, string $keyphrase): void
    {
        $subs = array_values(array_filter($facts->headings, static function (array $h): bool {
            return $h['level'] >= 2;
        }));
        foreach ($subs as $h) {
            if (self::matches($regex, $h['text'])) {
                $this->add('keyphrase_in_subheading', 'keywords', AuditResult::PASS, 'A subheading contains the keyphrase.', '');
                return;
            }
        }
        if (count($subs) === 0) {
            $this->add('keyphrase_in_subheading', 'keywords', AuditResult::WARN, 'The page has no subheadings (H2-H6).', 'Use insert_module to add a divi/heading with headingLevel "h2" that contains "' . $keyphrase . '".');
            return;
        }
        $this->add('keyphrase_in_subheading', 'keywords', AuditResult::WARN, sprintf('None of the %d subheading(s) contains the keyphrase.', count($subs)), 'Use update_module' . ($subs[0]['path'] === null ? '' : ' on path ' . $subs[0]['path']) . ' to put "' . $keyphrase . '" in at least one subheading.');
    }

    private function headingOveruse(PageFacts $facts, string $regex, string $keyphrase): void
    {
        $subs = array_values(array_filter($facts->headings, static function (array $h): bool {
            return $h['level'] >= 2;
        }));
        if (count($subs) === 0) {
            $this->skip('keyphrase_overuse_in_headings', 'keywords', 'The page has no subheadings.');
            return;
        }
        $with = 0;
        foreach ($subs as $h) {
            if (self::matches($regex, $h['text'])) {
                $with++;
            }
        }
        $message = sprintf('The keyphrase is in %d of %d subheading(s).', $with, count($subs));
        if ($with > count($subs) * self::KEYPHRASE_HEADING_SHARE) {
            $this->add('keyphrase_overuse_in_headings', 'keywords', AuditResult::WARN, $message . ' That is more than half, which reads as stuffing.', 'Use update_module on some of these subheadings to use related words and variations ("' . $keyphrase . '" in at most half of them).');
        } else {
            $this->add('keyphrase_overuse_in_headings', 'keywords', AuditResult::PASS, $message, '');
        }
    }

    /**
     * @param array<string, mixed> $seo additional_keyphrases (list of text)
     */
    private function additionalKeyphrases(PageFacts $facts, array $seo, bool $available): void
    {
        if (!$available) {
            $this->skip('additional_keyphrases_set', 'keywords', $this->missing . ', so additional keyphrases cannot be read.');
            $this->skip('additional_keyphrases_used', 'keywords', $this->missing . ', so additional keyphrases cannot be read.');
            return;
        }
        if (isset($seo['additional_unsupported']) && is_string($seo['additional_unsupported']) && $seo['additional_unsupported'] !== '') {
            $this->skip('additional_keyphrases_set', 'keywords', $seo['additional_unsupported']);
            $this->skip('additional_keyphrases_used', 'keywords', $seo['additional_unsupported']);
            return;
        }
        $phrases = [];
        if (isset($seo['additional_keyphrases']) && is_array($seo['additional_keyphrases'])) {
            foreach ($seo['additional_keyphrases'] as $p) {
                if (is_string($p) && trim($p) !== '') {
                    $phrases[] = trim($p);
                }
            }
        }
        $fixChoose = 'Use set_seo with additional_keyphrases: choose natural variants and related terms (synonyms, the place name, noun and verb forms of the service), not repetitions of the focus keyphrase.';
        if (count($phrases) < self::MIN_ADDITIONAL_KEYPHRASES) {
            $this->add('additional_keyphrases_set', 'keywords', AuditResult::WARN, sprintf('%d additional keyphrase(s) are set; at least %d are recommended.', count($phrases), self::MIN_ADDITIONAL_KEYPHRASES), $fixChoose);
        } else {
            $this->add('additional_keyphrases_set', 'keywords', AuditResult::PASS, sprintf('%d additional keyphrases are set.', count($phrases)), '');
        }
        if (count($phrases) === 0) {
            $this->skip('additional_keyphrases_used', 'keywords', 'No additional keyphrases are set.');
            return;
        }
        $unused = [];
        $inHeading = false;
        $subs = array_values(array_filter($facts->headings, static function (array $h): bool {
            return $h['level'] >= 2;
        }));
        foreach ($phrases as $phrase) {
            $regex = self::regex($phrase);
            if ($regex === null) {
                continue;
            }
            if (!self::inBlocks($regex, $facts->textBlocks)) {
                $unused[] = '"' . $phrase . '"';
            }
            foreach ($subs as $h) {
                if (self::matches($regex, $h['text'])) {
                    $inHeading = true;
                }
            }
        }
        if (count($unused) > 0) {
            $this->add('additional_keyphrases_used', 'keywords', AuditResult::WARN, sprintf('%d additional keyphrase(s) do not occur in the text: %s.', count($unused), implode(', ', $unused)), 'Use update_module to work each unused keyphrase into the text naturally, or replace it with set_seo. ' . ($inHeading ? '' : 'Also put at least one of them in a subheading.'));
        } elseif (!$inHeading) {
            $this->add('additional_keyphrases_used', 'keywords', AuditResult::WARN, 'All additional keyphrases occur in the text, but none is in a subheading.', 'Use update_module to put at least one additional keyphrase in a subheading.');
        } else {
            $this->add('additional_keyphrases_used', 'keywords', AuditResult::PASS, 'Every additional keyphrase occurs in the text and at least one is in a subheading.', '');
        }
    }

    private function density(PageFacts $facts, string $regex, string $keyphrase): void
    {
        if ($facts->wordCount === 0) {
            $this->skip('keyphrase_density', 'keywords', 'The page has no text.');
            return;
        }
        $count = 0;
        foreach ($facts->textBlocks as $block) {
            $found = preg_match_all($regex, self::fold($block));
            $count += $found === false ? 0 : $found;
        }
        $words = max(1, count(self::words($keyphrase)));
        $density = $count * $words / $facts->wordCount * 100;
        $this->keyphraseCount = $count;
        $this->keyphraseDensity = round($density, 2);
        $message = sprintf('The keyphrase appears %d time(s) in %d words: %.1f%% (target %.1f-%.1f%%).', $count, $facts->wordCount, $density, self::DENSITY_MIN, self::DENSITY_MAX);
        if ($density >= self::DENSITY_MIN && $density <= self::DENSITY_MAX) {
            $this->add('keyphrase_density', 'keywords', AuditResult::PASS, $message, '');
        } else {
            $this->add('keyphrase_density', 'keywords', AuditResult::WARN, $message, $density < self::DENSITY_MIN
                ? 'Use update_module on the text modules to use "' . $keyphrase . '" a few more times, naturally.'
                : 'Use update_module on the text modules to reduce repetitions of "' . $keyphrase . '" and use variations instead.');
        }
    }

    // -------------------------------------------------------------- readability

    private function paragraphLength(PageFacts $facts): void
    {
        $long = array_values(array_filter($facts->paragraphs, static function (array $p): bool {
            return $p['words'] > Auditor::MAX_PARAGRAPH_WORDS;
        }));
        if (count($long) === 0) {
            $this->add('paragraph_length', 'readability', AuditResult::PASS, 'No paragraph is longer than ' . self::MAX_PARAGRAPH_WORDS . ' words.', '');
            return;
        }
        $where = [];
        foreach (array_slice($long, 0, 5) as $p) {
            $where[] = ($p['path'] === null ? 'free HTML' : $p['path']) . ' (' . $p['words'] . ' words)';
        }
        $this->add('paragraph_length', 'readability', AuditResult::WARN, sprintf('%d paragraph(s) are longer than %d words.', count($long), self::MAX_PARAGRAPH_WORDS), 'Use update_module to split these into shorter paragraphs: ' . implode(', ', $where) . '.');
    }

    private function sentenceLength(PageFacts $facts): void
    {
        $sentences = 0;
        $words = 0;
        $longest = null;
        foreach ($facts->paragraphs as $p) {
            $parts = preg_split('/(?<=[.!?\x{2026}])\s+/u', $p['text'], -1, PREG_SPLIT_NO_EMPTY);
            foreach (is_array($parts) ? $parts : [$p['text']] as $sentence) {
                $n = PageFacts::countWords($sentence);
                if ($n === 0) {
                    continue;
                }
                $sentences++;
                $words += $n;
                if ($longest === null || $n > $longest['words']) {
                    $longest = ['words' => $n, 'path' => $p['path']];
                }
            }
        }
        if ($sentences === 0) {
            $this->skip('sentence_length', 'readability', 'The page has no sentences to measure.');
            return;
        }
        $avg = $words / $sentences;
        $message = sprintf('Average sentence length is %.1f words (maximum %d).', $avg, self::MAX_AVG_SENTENCE_WORDS);
        if ($avg < self::MAX_AVG_SENTENCE_WORDS) {
            $this->add('sentence_length', 'readability', AuditResult::PASS, $message, '');
        } else {
            $this->add('sentence_length', 'readability', AuditResult::WARN, $message, 'Use update_module to shorten sentences' . ($longest !== null && $longest['path'] !== null ? '; the longest one (' . $longest['words'] . ' words) is in the module at path ' . $longest['path'] : '') . '.');
        }
    }

    // -------------------------------------------------------- structure hints

    /**
     * Content that has a purpose-built Divi module but is written as plain text or loose images. Advisory only:
     * these checks are added only when they apply, are warnings (never failures) and are left out of mcp_seo_score.
     */
    private function structureHints(PageFacts $facts): void
    {
        $has = static function (array $names) use ($facts): bool {
            foreach ($names as $name) {
                if (!empty($facts->moduleCounts[$name])) {
                    return true;
                }
            }
            return false;
        };

        $questions = count($facts->questionAnswers);
        if ($questions >= self::FAQ_MIN_QUESTIONS && !$has(['divi/accordion', 'divi/toggle'])) {
            $paths = self::paths($facts->questionAnswers);
            $this->add('faq_as_text', 'structure', AuditResult::WARN, sprintf('%d questions with an answer are written as headings or bold lines in a text module (%s) and the page has no accordion or toggle module. Frequently asked questions belong in an accordion: visitors scan them faster and the answers stay in the page text.', $questions, $paths), 'Call get_module_starter with module divi/accordion (items: ' . min($questions, 12) . '), put each question in an item title and each answer in the item content (keep the wording), insert it with insert_module and remove the questions and answers from the text module with update_module or delete_module. Check it with get_preview_link.');
        }

        $lists = $facts->stepLists;
        if (count($lists) > 0 && !$has(['divi/icon-list', 'divi/timeline'])) {
            $first = $lists[0];
            $this->add('list_as_text', 'structure', AuditResult::WARN, sprintf('A numbered list of %d steps is written in a text module (path %s) and the page has no icon list or timeline module. This is advice, not an error: a process reads better as an icon list or a timeline.', $first['items'], $first['path'] === null ? 'free HTML' : $first['path']), 'Consider get_module_starter with module divi/icon-list (or divi/timeline), items: ' . min($first['items'], 12) . ', one step per item, then replace the list in the text module.');
        }

        $rows = array_filter($facts->imagesPerRow, static function (int $n): bool {
            return $n >= self::GALLERY_MIN_IMAGES;
        });
        if (count($rows) > 0 && !$has(['divi/gallery'])) {
            arsort($rows);
            $path = (string) key($rows);
            $this->add('gallery_as_images', 'structure', AuditResult::WARN, sprintf('%d separate image modules sit in one row (path %s). A photo set is better as one gallery module.', (int) current($rows), $path), 'Consider get_module_starter with module divi/gallery, move the pictures into it (keep their alt texts) and delete the separate image modules.');
        }
    }

    /** @param array<int, array{text: string, path: ?string}> $items */
    private static function paths(array $items): string
    {
        $paths = [];
        foreach ($items as $item) {
            $place = $item['path'] === null ? 'free HTML' : 'path ' . $item['path'];
            if (!in_array($place, $paths, true)) {
                $paths[] = $place;
            }
        }
        return implode(', ', array_slice($paths, 0, 3));
    }

    // ------------------------------------------------------------ site profile

    /** @param array<string, mixed> $profile */
    private function profileChecks(PageFacts $facts, array $profile, string $keyphrase = ''): void
    {
        $keyword = self::text($profile, 'primary_keyword');
        $regex = $keyword === '' ? null : self::regex($keyword);
        if ($regex === null) {
            $this->skip('profile_keyword_in_h1_or_intro', 'keywords', 'No primary keyword in the site profile (set_site_profile).');
        } elseif ($keyphrase !== '') {
            // A page with its own focus keyphrase is judged on that (the keyphrase checks); the site-wide keyword is only a fallback.
            $this->skip('profile_keyword_in_h1_or_intro', 'keywords', 'The page has its own focus keyphrase "' . $keyphrase . '", so the site\'s primary keyword "' . $keyword . '" is not required here.');
        } else {
            $hit = false;
            foreach ($facts->headings as $h) {
                if ($h['level'] === 1 && self::matches($regex, $h['text'])) {
                    $hit = true;
                }
            }
            if ($facts->firstParagraph !== null && self::matches($regex, $facts->firstParagraph['text'])) {
                $hit = true;
            }
            if ($hit) {
                $this->add('profile_keyword_in_h1_or_intro', 'keywords', AuditResult::PASS, 'The site\'s primary keyword "' . $keyword . '" appears in the H1 or first paragraph.', '');
            } else {
                $this->add('profile_keyword_in_h1_or_intro', 'keywords', AuditResult::WARN, 'The site\'s primary keyword "' . $keyword . '" is not in the H1 or first paragraph.', 'If it fits this page, use update_module on the H1 or first paragraph to include "' . $keyword . '".');
            }
        }

        $location = self::text($profile, 'location');
        $locRegex = $location === '' ? null : self::regex($location);
        if ($locRegex === null) {
            $this->skip('profile_location_in_text', 'keywords', 'No location in the site profile (set_site_profile).');
        } elseif (self::inBlocks($locRegex, $facts->textBlocks)) {
            $this->add('profile_location_in_text', 'keywords', AuditResult::PASS, 'The location "' . $location . '" appears in the page text.', '');
        } else {
            $this->add('profile_location_in_text', 'keywords', AuditResult::WARN, 'The location "' . $location . '" does not appear in the page text.', 'For a local business, use update_module on a text module to mention "' . $location . '" naturally.');
        }
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Stored value, or the effective one when nothing is stored; null when
     * neither is usable (empty, or a smart-tag template that was not resolved).
     *
     * @param array<string, mixed> $seo
     */
    private function effective(array $seo, string $field): ?string
    {
        $stored = self::text($seo, $field);
        if ($stored !== '' && preg_match('/#[a-z_]+/i', $stored) !== 1) {
            return $stored;
        }
        $effective = self::text($seo, 'effective_' . $field);
        if ($effective !== '') {
            return $effective;
        }
        return null;
    }

    /** @param array<string, mixed> $data */
    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_string($data[$key]) ? trim($data[$key]) : '';
    }

    /** @return string[] lowercase words of a phrase (hyphens and punctuation are separators) */
    private static function words(string $phrase): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', self::fold($phrase), -1, PREG_SPLIT_NO_EMPTY);
        return is_array($parts) ? $parts : [];
    }

    private static function regex(string $phrase): ?string
    {
        $words = self::words($phrase);
        if (count($words) === 0) {
            return null;
        }
        $quoted = array_map(static function (string $w): string {
            return preg_quote($w, '/');
        }, $words);
        return '/(?<![\p{L}\p{N}])' . implode('[^\p{L}\p{N}]+', $quoted) . '/iu';
    }

    private static function matches(string $regex, string $haystack): bool
    {
        return $haystack !== '' && preg_match($regex, self::fold($haystack)) === 1;
    }

    /** @param string[] $blocks */
    private static function inBlocks(string $regex, array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (self::matches($regex, $block)) {
                return true;
            }
        }
        return false;
    }

    /** Lowercase and strip common Latin diacritics, so "cafe" matches "Café" (no intl needed). */
    public static function fold(string $text): string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            $pairs = [
                'a' => "àáâãäåāăą",
                'c' => "çćč",
                'd' => "ďđ",
                'e' => "èéêëēęě",
                'g' => "ğ",
                'i' => "ìíîïīı",
                'l' => "ł",
                'n' => "ñńň",
                'o' => "òóôõöøōő",
                'r' => "ř",
                's' => "śšş",
                't' => "ť",
                'u' => "ùúûüūůű",
                'y' => "ýÿ",
                'z' => "źżž",
            ];
            foreach ($pairs as $plain => $chars) {
                foreach (preg_split('//u', $chars, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
                    $map[$char] = $plain;
                }
            }
            $map["ß"] = 'ss';
            $map["æ"] = 'ae';
            $map["œ"] = 'oe';
        }
        return strtr(Str::lower($text), $map);
    }

    private static function clip(string $text): string
    {
        return Str::length($text) > 60 ? Str::sub($text, 0, 57) . '...' : $text;
    }

    private function add(string $id, string $group, string $status, string $message, string $fix): void
    {
        $this->checks[] = ['id' => $id, 'group' => $group, 'status' => $status, 'message' => $message, 'fix' => $fix];
    }

    private function skip(string $id, string $group, string $message): void
    {
        $this->add($id, $group, AuditResult::SKIPPED, $message, '');
    }
}
