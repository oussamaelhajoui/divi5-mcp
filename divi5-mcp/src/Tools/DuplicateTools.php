<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\PageDuplicator;

/** duplicate_page (group "pages"). */
final class DuplicateTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'duplicate_page',
            'Makes a working copy of a page or post as a new DRAFT: the same layout, page CSS, Divi page settings, page template, featured image and (copy_seo, default true) the All in One SEO fields and structured data. The copy never gets the source\'s slug and is never published. Returns post_id, content_hash and a preview hint. Use this for a new page based on an existing one (not clone_as_draft, which is a test tool). Undo: trash_content on the copy.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the page or post to copy.'],
                'title' => ['type' => 'string', 'description' => 'Title of the copy (default: "<title> (copy)").'],
                'slug' => ['type' => 'string', 'description' => 'Slug for the copy; must differ from the source. Default: made from the title when it is published.'],
                'parent' => ['type' => 'integer', 'description' => 'Parent page ID of the copy (0 = none; default: the source\'s parent).'],
                'copy_seo' => ['type' => 'boolean', 'description' => 'Copy the SEO fields and structured data too (default true).'],
            ],
            ['post_id'],
            'pages',
            Tool::RISK_WRITE,
            'edit_pages',
            [PageDuplicator::class, 'duplicate']
        ));
    }
}
