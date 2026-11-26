<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\SiteFiles;

/** Root text files served by WordPress (llms.txt, llms-full.txt, humans.txt, security.txt, ads.txt), group "seo". */
final class SiteFileTools extends AbstractToolProvider
{
    const NAMES = ['llms.txt', 'llms-full.txt', 'humans.txt', 'security.txt', 'ads.txt'];

    public static function groups(): array
    {
        return ['seo' => true];
    }

    /** Part of the site_tools guide topic (SiteCodeTools::guideSections). */
    public static function guideText(): string
    {
        return "Text files (group seo): llms.txt, llms-full.txt, humans.txt, security.txt (also at /.well-known/) and ads.txt, served by WordPress as plain text without writing files to the web root.\n"
                . "- list_site_files shows per file who answers (served_by: physical_file, seo_plugin, divi5_mcp or none) and checks robots.txt and the sitemap. A physical file always wins and is read-only here; All in One SEO's own llms.txt setting also wins.\n"
                . "- generate_llms_txt returns a draft in the llmstxt.org format from the site profile, the published pages (with their meta descriptions) and the business profile: show it to the user, then call it again with dry_run: false and its expected_sha256, or edit it and store it with set_site_file.\n"
                . "- set_site_file {name, content | restore_version, dry_run} stores plain text (no HTML, no PHP); remove_site_file deletes it; both keep the previous text as version 0. robots.txt and the sitemap stay with WordPress and the SEO plugin.\n";
    }

    public static function register(ToolRegistry $registry): void
    {
        $name = ['type' => 'string', 'enum' => self::NAMES];
        $registry->register(new Tool(
            'list_site_files',
            'Lists the root text files this plugin can serve (llms.txt, llms-full.txt, humans.txt, security.txt, ads.txt): stored text, a physical file in the web root (which wins), an SEO plugin that generates it, and served_by. Also a read-only check (loopback requests) of robots.txt and the sitemap: status, Sitemap: lines, whether the sitemap answers and whether robots.txt blocks everything.',
            [],
            [],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [SiteFiles::class, 'listFiles']
        ));
        $registry->register(new Tool(
            'get_site_file',
            'Returns one root text file: the stored text, the content of a physical file with that name (read-only), who serves it and the kept versions.',
            ['name' => $name],
            ['name'],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [SiteFiles::class, 'get']
        ));
        $registry->register(new Tool(
            'set_site_file',
            'Stores the plain text of a root text file, served by WordPress at /<name> with Content-Type text/plain (security.txt also at /.well-known/security.txt). Plain text only (llms.txt is Markdown): no HTML, no PHP, size limited. Refused when a physical file with that name exists (the web server serves that one). The previous text is kept: restore_version 0 puts it back. dry_run: true checks and shows warnings (security.txt needs Contact and Expires).',
            [
                'name' => $name,
                'content' => ['type' => 'string'],
                'restore_version' => ['type' => 'integer', 'description' => 'Instead of content: put back a version from get_site_file.'],
                'dry_run' => ['type' => 'boolean'],
            ],
            ['name'],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [SiteFiles::class, 'set']
        ));
        $registry->register(new Tool(
            'remove_site_file',
            'Deletes the stored text of a root text file (the URL answers 404 again unless a physical file or the SEO plugin provides it). Never deletes a physical file. The text is kept as version 0 (set_site_file restore_version).',
            ['name' => $name, 'dry_run' => ['type' => 'boolean']],
            ['name'],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [SiteFiles::class, 'remove']
        ));
        $registry->register(new Tool(
            'generate_llms_txt',
            'Builds llms.txt (llmstxt.org format) from the site profile, the tagline, the published pages grouped by parent (title, URL, meta description or excerpt), the local business profile and the languages (TranslatePress default language). dry_run (default true) only returns the text for review and its sha256; call again with dry_run: false and expected_sha256 to store exactly that text (refused when the generated text changed since).',
            [
                'dry_run' => ['type' => 'boolean', 'description' => 'Default true.'],
                'expected_sha256' => ['type' => 'string', 'description' => 'With dry_run false: the sha256 of the reviewed dry run.'],
            ],
            [],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [SiteFiles::class, 'generateLlms']
        ));
    }
}
