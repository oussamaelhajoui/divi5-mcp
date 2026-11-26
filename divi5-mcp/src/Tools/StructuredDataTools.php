<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Settings;
use Divi5Mcp\Wp\StructuredDataStore;

/** Per-page structured data (group "seo"): FAQPage, Service, HowTo, Article and validated custom JSON-LD. */
final class StructuredDataTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['seo' => true];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled('seo')) {
            return [];
        }
        return [[
            'id' => 'schema',
            'title' => 'Schema',
            'order' => 1120,
            'text' => "JSON-LD per page.\n"
                . "- FAQ: put the questions on the page in an accordion, then set_structured_data {post_id, type: \"faq\", from_page: true}; the schema follows the accordion. Never mark up questions that are not visible.\n"
                . "- Service pages: set_structured_data {type: \"service\", name, description, service_type, area_served}; the provider links to the business profile (set_business_profile).\n"
                . "- Steps: type \"howto\" {name, steps: [{name, text}], total_time: PT2H}. Posts: type \"article\". Anything else: type \"custom\" with one JSON-LD object (no \"<\", no Organization/WebSite/BreadcrumbList: the SEO plugin prints those).\n"
                . "- validate_structured_data checks without storing; get_structured_data shows the output and checks; audit_seo reports a missing FAQPage or Service schema. Undo: restore_structured_data.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $post = ['type' => 'integer', 'description' => 'ID of the page or post.'];
        $typed = [
            'post_id' => $post,
            'type' => ['type' => 'string', 'enum' => ['faq', 'service', 'howto', 'article', 'custom'], 'description' => 'faq (FAQPage), service, howto, article, or custom (one validated JSON-LD object).'],
            'from_page' => ['type' => 'boolean', 'description' => 'faq only: take the questions and answers from the page\'s accordion and toggle modules (recommended; the schema then follows the page).'],
            'questions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['question' => ['type' => 'string'], 'answer' => ['type' => 'string']]], 'description' => 'faq without from_page: [{question, answer}]; each must be visible on the page.'],
            'name' => ['type' => 'string', 'description' => 'service / howto: name (default: the page title).'],
            'description' => ['type' => 'string', 'description' => 'service / howto / article: short description.'],
            'service_type' => ['type' => 'string', 'description' => 'service: the kind of service, e.g. "Tiling".'],
            'area_served' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'service: places served, e.g. ["Eindhoven", "Veldhoven"].'],
            'url' => ['type' => 'string', 'description' => 'service: URL (default: the page).'],
            'steps' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'text' => ['type' => 'string']]], 'description' => 'howto: 2-30 steps {name, text}.'],
            'total_time' => ['type' => 'string', 'description' => 'howto: ISO 8601 duration, e.g. PT2H.'],
            'headline' => ['type' => 'string', 'description' => 'article: headline (default: the title; at most 110 characters).'],
            'article_type' => ['type' => 'string', 'enum' => ['Article', 'BlogPosting', 'NewsArticle']],
            'image_url' => ['type' => 'string', 'description' => 'article: full image URL.'],
            'author' => ['type' => 'string', 'description' => 'article: author name (default: the post author).'],
            'custom' => ['type' => 'object', 'description' => 'custom: one JSON-LD object with @type (or {"@graph": [...]}); at most 20 KB; no "<".'],
        ];
        $registry->register(new Tool(
            'get_structured_data',
            'Shows the per-page structured data of a page or post: the stored entries, the JSON-LD nodes that are output now (an FAQ from_page entry is rebuilt from the current accordions), how it is printed (inside All in One SEO\'s graph, or its own script), checks (FAQ section without FAQPage, service page without Service, invalid data) and the history.',
            ['post_id' => $post],
            ['post_id'],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [StructuredDataStore::class, 'get']
        ));
        $registry->register(new Tool(
            'set_structured_data',
            'Adds or replaces ONE structured data entry of a page or post (one per type; custom per @type). FAQ: from_page: true takes the questions from the accordion/toggle modules; given questions must be visible on the page. Service: provider = the site\'s business profile. Output once in the head as JSON-LD (inside All in One SEO\'s graph when active, without duplicating a type it prints). dry_run: true shows the node only. Undo: restore_structured_data.',
            $typed + ['dry_run' => ['type' => 'boolean', 'description' => 'true: build and validate, store nothing.']],
            ['post_id', 'type'],
            'seo',
            Tool::RISK_WRITE,
            'edit_posts',
            [StructuredDataStore::class, 'set']
        ));
        $registry->register(new Tool(
            'validate_structured_data',
            'Builds and validates a structured data entry for a page without storing it (same arguments as set_structured_data): valid, problems, the node and its size. For custom JSON-LD: valid JSON object, @type on every node, no "<", at most 20 KB.',
            $typed,
            ['post_id', 'type'],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [StructuredDataStore::class, 'validate']
        ));
        $registry->register(new Tool(
            'remove_structured_data',
            'Removes the structured data of one type from a page (type: faq, service, howto, article, custom or "custom:<@type>"), or all of it when type is left out. Undo: restore_structured_data.',
            ['post_id' => $post, 'type' => ['type' => 'string', 'description' => 'Type to remove; leave out to remove all.']],
            ['post_id'],
            'seo',
            Tool::RISK_WRITE,
            'edit_posts',
            [StructuredDataStore::class, 'remove']
        ));
        $registry->register(new Tool(
            'restore_structured_data',
            'Puts an earlier state of a page\'s structured data back (history of 10 per page; index 0 = before the latest change). The current state is kept first, so a restore can be undone.',
            ['post_id' => $post, 'index' => ['type' => 'integer', 'description' => 'History index (get_structured_data history), default 0.']],
            ['post_id'],
            'seo',
            Tool::RISK_WRITE,
            'edit_posts',
            [StructuredDataStore::class, 'restore']
        ));
    }
}
