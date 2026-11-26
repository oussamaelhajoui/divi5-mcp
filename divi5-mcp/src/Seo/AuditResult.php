<?php
namespace Divi5Mcp\Seo;

/**
 * The outcome of an SEO audit: a list of checks plus this plugin's own score.
 *
 * Score weighting (mcp_seo_score, 0-100; NOT the All in One SEO TruSEO score):
 * every check has a weight (WEIGHTS; checks not listed weigh 1). A pass earns
 * the full weight, a warn half of it, a fail nothing. Skipped checks are left
 * out of both the earned and the possible points, except the keyphrase
 * dependents when keyphrase_set failed while All in One SEO is active: those
 * count as failed (without the plugin they could not be assessed and stay out). Without any evaluated check
 * the score is 0. The heaviest checks are the ones that decide whether a page
 * can rank at all: a single H1, an SEO title, a meta description, a focus
 * keyphrase and enough text.
 */
final class AuditResult
{
    const PASS = 'pass';
    const WARN = 'warn';
    const FAIL = 'fail';
    const SKIPPED = 'skipped';

    /** The one sentence about the All in One SEO score that every tool, note and the guide repeats verbatim. */
    const AIOSEO_SCORE_SENTENCE = 'All in One SEO may re-analyse a page after it is saved; the score in wp-admin can lag or stay unchanged until the page is opened in the editor.';

    /** Checks that are reported as skipped without a keyphrase but still cost score (see score()). */
    const KEYPHRASE_DEPENDENTS = ['keyphrase_in_title', 'keyphrase_in_slug', 'keyphrase_in_description', 'keyphrase_in_intro', 'keyphrase_in_subheading', 'keyphrase_in_image_alt', 'keyphrase_density'];

    /** Advisory structure hints: warnings only, never part of the score. */
    const UNSCORED = ['faq_as_text', 'list_as_text', 'gallery_as_images'];

    const WEIGHTS = [
        'single_h1' => 4,
        'seo_title_present' => 4,
        'meta_description_present' => 4,
        'keyphrase_set' => 4,
        'word_count' => 3,
        'keyphrase_in_title' => 3,
        'keyphrase_in_intro' => 3,
        'keyphrase_in_description' => 2,
        'keyphrase_in_slug' => 2,
        'image_alt' => 2,
        'image_count' => 2,
        'has_image' => 0, // alias of image_count, not scored twice
        'heading_count' => 1,
        'subheading_distribution' => 1,
        'heading_length' => 1,
        'keyphrase_overuse_in_headings' => 1,
        'additional_keyphrases_set' => 1,
        'additional_keyphrases_used' => 1,
        'image_alt_variety' => 1,
        'anchor_text' => 1,
        'internal_link' => 2,
        'external_link' => 1,
        'seo_title_length' => 2,
        'meta_description_length' => 2,
        'heading_order' => 2,
        'keyphrase_density' => 2,
        'keyphrase_in_subheading' => 2,
        'keyphrase_in_image_alt' => 1,
        'paragraph_length' => 1,
        'sentence_length' => 1,
        'profile_keyword_in_h1_or_intro' => 1,
        'profile_location_in_text' => 1,
    ];

    /** @var array<int, array{id: string, group: string, status: string, message: string, fix: string}> */
    private $checks;
    /** @var bool false when All in One SEO is missing: the keyphrase could not be assessed, so dependents are not held against the page */
    private $seoAvailable;

    /** @var array<int, array{level: int, text: string, path: ?string}> */
    private $headings;
    /** @var array<string, mixed> */
    private $stats;

    /**
     * @param array<int, array{id: string, group: string, status: string, message: string, fix: string}> $checks
     * @param array<int, array{level: int, text: string, path: ?string}> $headings
     * @param array<string, mixed> $stats
     */
    public function __construct(array $checks, bool $seoAvailable = true, array $headings = [], array $stats = [])
    {
        $this->checks = array_values($checks);
        $this->seoAvailable = $seoAvailable;
        $this->headings = array_values($headings);
        $this->stats = $stats;
    }

    /** @return array<int, array{level: int, text: string, path: ?string}> */
    public function headings(): array
    {
        return $this->headings;
    }

    /** @return array<string, mixed> */
    public function stats(): array
    {
        return $this->stats;
    }

    /**
     * A compact view for write responses: how many fails and warnings, and the fix of up to three of them (fails first).
     *
     * @return array{fails: int, warns: int, top: array<int, array{id: string, fix: string}>}
     */
    public function compact(): array
    {
        $counts = $this->counts();
        $top = [];
        foreach ([self::FAIL, self::WARN] as $status) {
            foreach ($this->checks as $check) {
                if ($check['status'] === $status && $check['fix'] !== '' && $check['id'] !== 'has_image' && count($top) < 3) {
                    $top[] = ['id' => $check['id'], 'fix' => $check['fix']];
                }
            }
        }
        return ['fails' => $counts[self::FAIL], 'warns' => $counts[self::WARN], 'top' => $top];
    }

    /** @return array<int, array{id: string, group: string, status: string, message: string, fix: string}> */
    public function checks(): array
    {
        return $this->checks;
    }

    /** @return array{pass: int, warn: int, fail: int, skipped: int} */
    public function counts(): array
    {
        $counts = [self::PASS => 0, self::WARN => 0, self::FAIL => 0, self::SKIPPED => 0];
        foreach ($this->checks as $check) {
            if ($check['id'] === 'has_image') {
                continue; // alias of image_count: counted once
            }
            if (isset($counts[$check['status']])) {
                $counts[$check['status']]++;
            }
        }
        return $counts;
    }

    public function hasFailures(): bool
    {
        return $this->counts()[self::FAIL] > 0;
    }

    /** The plugin's own 0-100 score (see class docblock). */
    public function score(): int
    {
        $earned = 0.0;
        $possible = 0.0;
        $noKeyphrase = false;
        foreach ($this->checks as $check) {
            if ($this->seoAvailable && $check['id'] === 'keyphrase_set' && $check['status'] === self::FAIL) {
                $noKeyphrase = true;
            }
        }
        foreach ($this->checks as $check) {
            if (in_array($check['id'], self::UNSCORED, true)) {
                continue;
            }
            if ($check['status'] === self::SKIPPED) {
                // Without a keyphrase the dependent checks cannot pass: they count as failed, so a page
                // without a keyphrase never outscores one with a wrong keyphrase.
                if ($noKeyphrase && in_array($check['id'], self::KEYPHRASE_DEPENDENTS, true)) {
                    $possible += isset(self::WEIGHTS[$check['id']]) ? self::WEIGHTS[$check['id']] : 1;
                }
                continue;
            }
            $weight = isset(self::WEIGHTS[$check['id']]) ? self::WEIGHTS[$check['id']] : 1;
            $possible += $weight;
            if ($check['status'] === self::PASS) {
                $earned += $weight;
            } elseif ($check['status'] === self::WARN) {
                $earned += $weight / 2;
            }
        }
        return $possible > 0 ? (int) round($earned / $possible * 100) : 0;
    }

    public function summary(): string
    {
        $counts = $this->counts();
        $text = sprintf(
            '%d checks: %d passed, %d warnings, %d failed, %d skipped.',
            array_sum($counts),
            $counts[self::PASS],
            $counts[self::WARN],
            $counts[self::FAIL],
            $counts[self::SKIPPED]
        );
        $failed = [];
        foreach ($this->checks as $check) {
            if ($check['status'] === self::FAIL && $check['id'] !== 'has_image') {
                $failed[] = $check['id'];
            }
        }
        if (count($failed) > 0) {
            return $text . ' Fix these first: ' . implode(', ', $failed) . '.';
        }
        return $text . ($counts[self::WARN] > 0 ? ' No failures; the warnings are worth a look.' : ' Nothing to fix.');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'mcp_seo_score' => $this->score(),
            'summary' => $this->summary(),
            'counts' => $this->counts(),
            'checks' => $this->checks,
            'headings' => $this->headings,
            'stats' => $this->stats,
        ];
    }
}
