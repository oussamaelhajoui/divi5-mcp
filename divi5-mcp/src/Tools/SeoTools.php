<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Seo\AuditResult;
use Divi5Mcp\Seo\Auditor;
use Divi5Mcp\Seo\PageFacts;
use Divi5Mcp\Seo\PageType;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Wp\Settings;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\Seo\SeoPlugins;
use Divi5Mcp\Wp\SeoStore;
use Divi5Mcp\Wp\SiteProfile;

/** SEO tools (group "seo"): the per-page fields of the active SEO plugin (All in One SEO, Yoast SEO or Rank Math), and an audit of page plus fields. */
final class SeoTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['seo' => true];
    }

    /**
     * The SEO workflow continues the guide's section 11 (SEO basics): an empty title means "no heading of its own".
     * It is left out while the seo group is switched off.
     */
    public static function guideSections(): array
    {
        if (!Settings::groupEnabled('seo')) {
            return [];
        }
        return [[
            'id' => 'seo_workflow',
            'core' => true,
            'title' => '',
            'order' => 1110,
            'text' => "- SEO workflow (tools get_seo, set_seo, audit_seo; they follow the active SEO plugin, All in One SEO, Yoast SEO or Rank Math, named in seo_plugin): after you build or change a page, call set_seo with an SEO title of 30-60 characters, a meta description of 120-160 characters, a focus keyphrase and the social fields og_title, og_description, og_image_url, twitter_title and twitter_description. Then call audit_seo, fix every check with status fail (and the warn checks that make sense) with the module tools or set_seo, and call audit_seo again until there is no fail.\n"
                . "- mcp_seo_score is this plugin's own indicator, not the SEO plugin's score. " . AuditResult::AIOSEO_SCORE_SENTENCE . "\n"
                . "- The primary keyword and location of the site profile (section 12) are the default focus for the home page and the service pages. Every page targets its own keyphrase; never give two pages the same one.\n"
                . "- SEO checks apply to pages and posts only. Theme-builder templates and library layouts have no SEO check: get_seo, set_seo and audit_seo refuse them and their responses carry no seo_check.\n"
                . "- EVERY page you create or review goes through this workflow. Write responses for a page or post (create_page, replace_page and the module tools) carry a compact seo_check {fails, warns, top}: when fails is above 0, run audit_seo and fix every fail before you report. Set at least 2 additional_keyphrases (not with Yoast SEO, which has none; natural variants and related terms: synonyms, the place name, noun and verb forms of the service; not repetitions) and use each of them in the text, at least one in a subheading. audit_seo takes page_type (page, landing, service, blog, cornerstone, contact) for the word count guideline.\n"
                . "- Guidelines audit_seo checks (this plugin's own numbers, not official figures):\n"
                . "  | Item | Guideline |\n"
                . "  | H1 | exactly one, 30-65 characters |\n"
                . "  | H2/H3 | each 20-70 characters; at least 2 from 300 words; at most 1 per 60 words; no 300 words of text without one |\n"
                . "  | Words | minimum / recommended / upper: page 300/600/2500, landing 300/500/2000, service 400/800/2500, blog 600/1000/3000, cornerstone 1500/2000/5000, contact 100/200/1000; for page, landing and contact the check only warns between half the minimum and the minimum and fails below half |\n"
                . "  | Focus keyphrase | density 0.5-2.5%; in at most half of the subheadings; in title, description, slug, intro, one subheading and one alt |\n"
                . "  | Images | at least 1, recommended 1 per 300 words; every image has an alt; all alts different, not all with the keyphrase |\n"
                . "  | Links | at least 1 internal and 1 external; no \"click here\" or \"read more\" anchors |\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $postId = ['type' => 'integer', 'description' => 'ID of the page or post.'];

        $registry->register(new Tool(
            'get_seo',
            'Reads the SEO fields of a page from the active SEO plugin (All in One SEO, Yoast SEO or Rank Math; seo_plugin in the answer says which, with its version): SEO title and meta description (stored, with the plugin\'s template variables as written, and effective_* = what the plugin outputs after resolving them or when nothing is stored; null when it cannot be resolved), focus keyphrase, additional keyphrases, canonical URL, social (Open Graph, Twitter) fields, noindex/nofollow, and the plugin\'s own score (aioseo_truseo_score, or plugin_seo_score for Yoast SEO and Rank Math). not_supported_fields lists fields the active plugin has no equivalent of. ' . AuditResult::AIOSEO_SCORE_SENTENCE . ' Use audit_seo for a current check. Pages and posts only. Needs one of the three SEO plugins to be active.',
            ['post_id' => $postId],
            ['post_id'],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getSeo']
        ));

        $registry->register(new Tool(
            'set_seo',
            'Writes SEO fields of a page in the active SEO plugin (All in One SEO, Yoast SEO or Rank Math; the same arguments for all three), with the plugin\'s own code. At least one field is required; fields you leave out stay as they are; an empty string clears a field. The answer always has the same keys, also when nothing was stored: summary (one sentence saying what happened), saved, verified, stored_fields, unchanged_fields, not_stored_fields (each {field, sent, stored, hint}), restored_fields and unrestored_fields (each {field, before, now}: fields you did not pass that changed, and whether they were put back), other_columns_changed, created_record, warnings, notes, not_supported_fields (each {field, reason}: fields the active plugin has no equivalent of, for example additional_keyphrases in Yoast SEO; they are not written), seo_plugin, and fields (the full record as read back afterwards; {} when it could not be read back). Always check verified; when it is false, read summary, not_stored_fields and warnings. Never retry a field listed in not_stored_fields with the same value; read its hint. Workflow: build the page, set_seo (title 30-60 characters and meta description 120-160 characters, both containing the focus keyphrase), then audit_seo, fix what it reports, and repeat until audit_seo reports no fail. Pages and posts only. Needs one of the three SEO plugins to be active.',
            [
                'post_id' => $postId,
                'title' => ['type' => 'string', 'description' => 'SEO title (at most 200 characters; aim for 30-60).'],
                'description' => ['type' => 'string', 'description' => 'Meta description (at most 500 characters; aim for 120-160).'],
                'focus_keyphrase' => ['type' => 'string', 'description' => 'The one search phrase this page should rank for.'],
                'additional_keyphrases' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Supporting keyphrases; replaces the existing list. All in One SEO: up to 10; Rank Math: up to 4; Yoast SEO (free): not supported.'],
                'canonical_url' => ['type' => 'string', 'description' => 'Canonical URL, a full http(s) URL.'],
                'og_title' => ['type' => 'string', 'description' => 'Open Graph (social) title.'],
                'og_description' => ['type' => 'string', 'description' => 'Open Graph (social) description.'],
                'og_image_url' => ['type' => 'string', 'description' => 'Full URL of the social share image (see import_media). Rank Math only outputs an image that is in the media library of this site.'],
                'twitter_title' => ['type' => 'string', 'description' => 'Twitter/X title.'],
                'twitter_description' => ['type' => 'string', 'description' => 'Twitter/X description.'],
                'noindex' => ['type' => 'boolean', 'description' => 'true = ask search engines not to index this page. Setting it makes the robots choice the page\'s own instead of the site or post type default.'],
                'nofollow' => ['type' => 'boolean', 'description' => 'true = ask search engines not to follow links on this page. Setting it makes the robots choice the page\'s own instead of the site or post type default.'],
            ],
            ['post_id'],
            'seo',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'setSeo']
        ));

        $registry->register(new Tool(
            'audit_seo',
            'Audits a page for SEO: the page content (heading structure and lengths, text length for the page type, links and anchor texts, images, alt texts and their variety, paragraph and sentence length, focus keyphrase, density and additional keyphrases) together with its SEO fields from the active SEO plugin (All in One SEO, Yoast SEO or Rank Math; seo_plugin says which), plus the main keyword and location from the site profile as advisory checks. Each check has id, group (basics, keywords, readability, structure), status (pass, warn, fail or skipped), message (what was found) and fix (what to do, naming the tool and module path; texts name the active SEO plugin). Group structure holds advisory hints (faq_as_text, list_as_text, gallery_as_images): content that should use a purpose-built Divi module (accordion, icon list or timeline, gallery; see get_module_starter); they only warn and are not part of the score. Also returns mcp_seo_score (0-100): this plugin\'s own score; it is NOT the All in One SEO TruSEO score (shown as aioseo_truseo_score). ' . AuditResult::AIOSEO_SCORE_SENTENCE . ' Workflow: build the page, set_seo, audit_seo, fix the checks with status fail using the fix text (update_module, set_seo, set_page_meta), then run audit_seo again, until there is no fail. EVERY page you create or review goes through set_seo and audit_seo until no check has status fail. The numbers are this plugin\'s guidelines, not official figures. Also returns headings (level, text, path), stats (words, h1, h2, h3, images, images_without_alt, internal_links, external_links, keyphrase_count, keyphrase_density) and page_type_used, plus structured_data checks (FAQ section without FAQPage, service page without Service, invalid data; advisory). Works without an SEO plugin too, but then the title and description checks are skipped. Pages and posts only: other post types (theme-builder templates, library layouts) are refused.',
            [
                'post_id' => $postId,
                'page_type' => ['type' => 'string', 'enum' => PageType::all(), 'description' => 'Word count guideline to apply: page (default), landing, service, blog, cornerstone or contact. Default: inferred (a post is a blog, a slug or title with contact is a contact page, else page).'],
            ],
            ['post_id'],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'auditSeo']
        ));
    }

    /** SEO checks make sense for pages and posts only; templates and library layouts are not pages. */
    public static function isSeoType(string $postType): bool
    {
        return $postType === 'page' || $postType === 'post';
    }

    /** @throws ToolException when the post exists but is not a page or post */
    private static function requireSeoType(int $postId): void
    {
        $post = get_post($postId);
        if ($post && !self::isSeoType((string) $post->post_type)) {
            throw new ToolException(sprintf('Post %d is of type "%s". SEO checks apply to pages and posts only (post types page and post), not to theme-builder templates or library layouts.', $postId, (string) $post->post_type));
        }
    }

    public static function getSeo(array $args): array
    {
        $id = self::postId($args);
        self::requireSeoType($id);
        return SeoStore::get($id);
    }

    public static function setSeo(array $args): array
    {
        $id = self::postId($args);
        self::requireSeoType($id);
        return SeoStore::set($id, $args);
    }

    public static function auditSeo(array $args): array
    {
        self::requireSeoType(self::postId($args));
        $loaded = ContentTools::guard(function () use ($args) {
            return PageStore::load(self::postId($args), false);
        });
        $post = $loaded['post'];
        $layout = $loaded['layout'];

        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        $facts = PageFacts::fromLayout($layout, [
            'site_host' => is_string($host) ? $host : '',
            'slug' => (string) $post->post_name,
            'post_title' => (string) $post->post_title,
            'post_status' => (string) $post->post_status,
        ]);
        $seo = SeoStore::forAudit($post);
        $profile = SiteProfile::resolved();

        try {
            $pageType = PageType::resolve(isset($args['page_type']) && is_string($args['page_type']) ? $args['page_type'] : null, (string) $post->post_type, (string) $post->post_name, (string) $post->post_title);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $result = Auditor::audit($facts, $seo, [
            'primary_keyword' => (string) $profile['primary_keyword'],
            'location' => (string) $profile['location'],
        ], ['page_type' => $pageType]);

        $out = [
            'post_id' => (int) $post->ID,
            'title' => (string) $post->post_title,
            'slug' => (string) $post->post_name,
        ] + $result->toArray() + [
            'score_note' => 'mcp_seo_score is this plugin\'s own 0-100 score. It is not the All in One SEO TruSEO score. ' . AuditResult::AIOSEO_SCORE_SENTENCE,
            'words' => $facts->wordCount,
            'page_type_used' => $pageType,
            'seo_plugin' => SeoPlugins::field() + ['plugin_seo_score' => isset($seo['plugin_seo_score']) ? $seo['plugin_seo_score'] : null],
            'aioseo' => [
                'active' => !empty($seo['available']) && SeoStore::version() !== null,
                'version' => SeoStore::version(),
                'aioseo_truseo_score' => isset($seo['aioseo_truseo_score']) ? $seo['aioseo_truseo_score'] : null,
                'note' => SeoStore::SCORE_NOTE,
            ],
        ];
        if (isset($seo['error'])) {
            $out['seo_plugin']['error'] = (string) $seo['error'];
            if (SeoStore::version() !== null) {
                $out['aioseo']['error'] = (string) $seo['error'];
            }
        }
        try {
            // advisory, not part of the score: missing or invalid per-page structured data (set_structured_data)
            $out['structured_data'] = \Divi5Mcp\Seo\StructuredData::audit(
                \Divi5Mcp\Wp\StructuredDataStore::entries((int) $post->ID),
                count(\Divi5Mcp\Seo\StructuredData::faqFromLayout($layout->roots())),
                $pageType,
                \Divi5Mcp\Wp\LocalBusinessStore::isConfigured()
            );
        } catch (\Throwable $e) {
            $out['structured_data'] = [];
        }
        // Only on a site with Elho Modules for Divi 5 and Elho SEO values for this page: who prints which tag.
        $elho = \Divi5Mcp\Wp\Elho\ElhoPages::seoAudit($post);
        if ($elho !== null) {
            $out['elho_seo'] = $elho;
        }
        if (!$layout->isComplete()) {
            $out['warning'] = 'This page could not be parsed completely (' . (string) $layout->incompleteReason() . '), so the audit may miss content.';
        }
        return $out;
    }

    /**
     * Adds seo_check (fails, warns, the top three fixes) to the response of a write tool, computed with the pure auditor
     * on the layout that was just saved (already parsed: no extra reading or writing), and points next_step at
     * audit_seo while there are fails. Does nothing when the seo group is off. Never throws.
     *
     * @param array<string, mixed> $report
     */
    public static function attachCheck(array &$report, Layout $layout, int $postId): void
    {
        try {
            if (!Settings::groupEnabled('seo') || $postId <= 0) {
                return;
            }
            $post = get_post($postId);
            if (!$post || !self::isSeoType((string) $post->post_type)) {
                return;
            }
            $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
            $facts = PageFacts::fromLayout($layout, [
                'site_host' => is_string($host) ? $host : '',
                'slug' => (string) $post->post_name,
                'post_title' => (string) $post->post_title,
                'post_status' => (string) $post->post_status,
            ]);
            $profile = SiteProfile::resolved();
            $result = Auditor::audit($facts, SeoStore::forAudit($post), [
                'primary_keyword' => (string) $profile['primary_keyword'],
                'location' => (string) $profile['location'],
            ], ['page_type' => PageType::resolve(null, (string) $post->post_type, (string) $post->post_name, (string) $post->post_title)]);
            $compact = $result->compact();
            $report['seo_check'] = $compact;
            if ($compact['fails'] > 0) {
                $report['next_step'] = 'Run audit_seo and fix every fail before reporting. ' . ContentTools::NEXT_STEP;
            }
        } catch (\Throwable $e) {
            // the SEO check is advice; a failure here never breaks a write
        }
    }

    /** @param array<string, mixed> $args */
    private static function postId(array $args): int
    {
        $id = ContentTools::intArg($args, 'post_id', 0);
        if ($id <= 0) {
            throw new ToolException('"post_id" is required: the ID of a page or post. Use list_content to find it.');
        }
        return $id;
    }
}
