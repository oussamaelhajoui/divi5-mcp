<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\ErrorLogService;

/** get_error_log (group "inspect"): the PHP error log tail and what WordPress recorded about fatal errors and cron. */
final class ErrorLogTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['inspect' => true];
    }

    /** Part of the site_tools guide topic (SiteCodeTools::guideSections). */
    public static function guideText(): string
    {
        return "Error log (group inspect): get_error_log {since: \"24h\", level, contains, plugin, theme} returns the newest PHP errors of this site grouped by message with a count, plus WordPress's own records (recovery-mode e-mail, paused plugins/themes, overdue cron events, the last fatal). Paths are relative and secrets removed.\n"
                . "- When logging is off the answer says so and gives the wp-config.php lines for the owner; never claim you switched it on.\n"
                . "- Every tool result can carry php_notices: warnings PHP raised while that tool ran. When a write returns php_notices, check the page (and get_error_log) before continuing.\n";
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_error_log',
            'Returns the tail of the PHP error log this site writes to (only when it is inside the WordPress folder, wp-content or uploads), newest first, grouped by identical message with a count, at most 200 groups / 20 KB. Filters: since ("30m", "24h", "7d" or a UTC date), level (fatal, parse, warning, notice, deprecated, other), contains (text), plugin or theme (folder slug). Paths become relative; e-mail addresses, keys, tokens, passwords and query strings are removed. Also lists what WordPress recorded: recovery-mode e-mail, paused plugins/themes, overdue cron events and the last fatal error. When logging is off it says how the owner switches it on (this tool never edits wp-config.php).',
            [
                'since' => ['type' => 'string', 'description' => '"30m", "24h", "7d" or a date/time (UTC).'],
                'level' => ['type' => ['string', 'array'], 'items' => ['type' => 'string', 'enum' => ['fatal', 'parse', 'warning', 'notice', 'deprecated', 'other']], 'description' => 'One level or a list.'],
                'contains' => ['type' => 'string'],
                'plugin' => ['type' => 'string', 'description' => 'Plugin folder slug: only entries from wp-content/plugins/<slug>/.'],
                'theme' => ['type' => 'string', 'description' => 'Theme folder slug: only entries from wp-content/themes/<slug>/.'],
                'include_health' => ['type' => 'boolean', 'description' => 'Default true: add the WordPress section (recovery mode, paused extensions, cron).'],
            ],
            [],
            'inspect',
            Tool::RISK_READ,
            'manage_options',
            [ErrorLogService::class, 'get']
        ));
    }
}
