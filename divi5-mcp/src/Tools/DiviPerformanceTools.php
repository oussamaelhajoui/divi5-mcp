<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Perf\DiviPerformance;
use Divi5Mcp\Wp\DiviPerformanceService;

/** Divi's own performance options and the style-flash diagnosis (group "performance"). */
final class DiviPerformanceTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['performance' => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_divi_performance_settings',
            'Reads Divi\'s Performance options (Theme Options > General > Performance, and Static CSS File Generation): ' . implode(', ', array_keys(DiviPerformance::SETTINGS)) . '. Each with label, value (stored, or the assumed Divi default), and what it does for a flash of default styles / CLS. Also unknown performance-like keys and the snapshots.',
            [],
            [],
            'performance',
            Tool::RISK_READ,
            'manage_options',
            [DiviPerformanceService::class, 'get']
        ));
        $registry->register(new Tool(
            'set_divi_performance_settings',
            'Changes Divi Performance options site-wide, e.g. {"changes": {"critical_css": "off"}} or {"critical_threshold_height": "High"}. Toggles take "on"/"off". Saved through Divi\'s own et_update_option(); the previous values are snapshotted (restore_divi_performance_settings) and afterwards Divi\'s static CSS and the page caches are cleared site-wide (purge_cache everything). Use dry_run: true first and run diagnose_style_flash to find the right switch.',
            [
                'changes' => ['type' => 'object', 'description' => 'setting => value. Settings: ' . implode(', ', array_keys(DiviPerformance::SETTINGS)) . '.'],
                'dry_run' => ['type' => 'boolean'],
            ],
            ['changes'],
            'performance',
            Tool::RISK_WRITE,
            'manage_options',
            [DiviPerformanceService::class, 'set']
        ));
        $registry->register(new Tool(
            'restore_divi_performance_settings',
            'Puts back the Divi Performance values saved before a set_divi_performance_settings (or restore) call; index 0 = newest. Clears Divi\'s static CSS and the caches afterwards.',
            ['index' => ['type' => 'integer']],
            ['index'],
            'performance',
            Tool::RISK_WRITE,
            'manage_options',
            [DiviPerformanceService::class, 'restore']
        ));
        $registry->register(new Tool(
            'diagnose_style_flash',
            'Diagnoses a "flash of default styles" (page first paints with Divi\'s default blue buttons/colours, then switches; causes CLS) from one anonymous request of a PUBLISHED page: render-blocking vs deferred stylesheets (preload/onload, media swap, moved to the body), whether the module/preset CSS and the global colour/variable CSS (:root, --gcid-) come before the first module, Divi Critical CSS, optimizers that rewrote CSS (SiteGround combine/minify, Autoptimize, WP Rocket, LiteSpeed, ...), and a verdict with the setting to change. Read-only.',
            [
                'post_id' => ['type' => 'integer'],
                'url' => ['type' => 'string'],
            ],
            [],
            'performance',
            Tool::RISK_READ,
            'edit_posts',
            [DiviPerformanceService::class, 'diagnose']
        ));
    }
}
