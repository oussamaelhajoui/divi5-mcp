<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\SiteGround\SecurityRules;
use Divi5Mcp\SiteGround\SpeedRules;
use Divi5Mcp\Wp\SiteGround\Security as SiteGroundSecurity;
use Divi5Mcp\Wp\SiteGround\Speed as SiteGroundSpeed;

/**
 * SiteGround Speed Optimizer settings (read in group "cache", writes in group "siteground") and Security Optimizer
 * settings (group "siteground"). Every tool works without the SiteGround plugins: it then says so and how to get them.
 */
final class SiteGroundTools extends AbstractToolProvider
{
    const GROUP = 'siteground';

    public static function groups(): array
    {
        return [self::GROUP => true, 'cache' => true];
    }

    public static function supportedPlugins(): array
    {
        return [
            [
                'name' => 'SiteGround Speed Optimizer',
                'slug' => 'sg-cachepress',
                'tested' => '7.8.6',
                'summary' => 'Reads and changes caching, front-end and media settings with profiles tuned for Divi 5, purges the cache, restores earlier settings.',
            ],
            [
                'name' => 'SiteGround Security Optimizer',
                'slug' => 'sg-security',
                'tested' => '1.7.1',
                'summary' => 'Reads and changes the site-security settings and restores them; login security stays with the site owner.',
            ],
        ];
    }

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'state_hash from your latest get_speed_settings call (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];
        $restoreHt = ['type' => 'boolean', 'description' => 'true: also write back the .htaccess copy stored in that snapshot (only when the file is writable and unchanged since the settings change; the answer says why not otherwise).'];
        $list = ['type' => 'object', 'description' => 'Exclude lists: {"' . implode('" | "', array_keys(SpeedRules::LISTS)) . '": ["item", ...]}.', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]];

        $registry->register(new Tool(
            'get_speed_settings',
            'Reads SiteGround Speed Optimizer: every setting grouped (caching, environment, frontend, media) with its current value, what it does, recommended_for_divi5 (value + reason), risk (safe | test_after | can_break_layout) and whether this tool can set it; whether the site runs on SiteGround hosting (dynamic cache, Memcached and WebP need it); the exclude lists (URLs, script and style handles, lazy-load classes); state_hash and the snapshots. Changes nothing. Call it before set_speed_settings or apply_speed_profile.',
            [],
            [],
            'cache',
            Tool::RISK_READ,
            'manage_options',
            [SiteGroundSpeed::class, 'read']
        ));

        $registry->register(new Tool(
            'set_speed_settings',
            'Changes SiteGround Speed Optimizer settings from a closed list (' . implode(', ', SpeedRules::settableKeys()) . ') and edits its exclude lists. Uses the plugin\'s own code (file cache, .htaccess rules, Memcached), refuses settings that need SiteGround hosting elsewhere, snapshots the previous state, purges the cache, reads every value back ("verified"; the file cache and Memcached also need their drop-in files, otherwise they are listed under set_but_effect_unverified), keeps a copy of .htaccess before the GZIP and browser-caching rules and lists what to check on the site. combine_css / combine_javascript are known to break Divi: only with confirm_can_break_layout, on the user\'s explicit request. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}: true/false for switches; heartbeat_*_interval: 15, 30, 60, 90 or 120 seconds (0 only for the post and dashboard intervals with confirm_disable_heartbeat; never for the front end: the Divi builder needs it). combine_css / combine_javascript need confirm_can_break_layout.'],
                'confirm_disable_heartbeat' => ['type' => 'boolean', 'description' => 'true allows 0 (Heartbeat off) for heartbeat_post_interval and heartbeat_dashboard_interval, after the user agreed. Never for the front end.'],
                'confirm_can_break_layout' => ['type' => 'boolean', 'description' => 'true allows switching on combine_css / combine_javascript, which are known to break Divi; only on the user\'s explicit request.'],
                'exclude_add' => $list,
                'exclude_remove' => $list,
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            [],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SiteGroundSpeed::class, 'set']
        ));

        $registry->register(new Tool(
            'apply_speed_profile',
            'Applies a tested set of SiteGround Speed Optimizer settings for Divi 5. "safe": caching (file cache, dynamic cache on SiteGround hosting), automatic purge, GZIP, browser caching, HTML minify, emoji script off, lazy-load images (pass the hero image class in lazy_load_exclude_classes), WebP on SiteGround hosting; never CSS/JS combining. "balanced": safe + CSS minify, JS minify and deferred JS with jQuery excluded (test the site after each). Settings missing in the installed version are skipped and listed. Same snapshot, purge and read-back as set_speed_settings. Call with dry_run: true first.',
            [
                'profile' => ['type' => 'string', 'enum' => ['safe', 'balanced']],
                'lazy_load_exclude_classes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'CSS classes of images that must not be lazy-loaded, e.g. the hero image ("wp-image-123").'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['profile'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SiteGroundSpeed::class, 'applyProfile']
        ));

        $registry->register(new Tool(
            'restore_speed_settings',
            'Puts SiteGround Speed Optimizer settings and exclude lists back to a snapshot taken before an earlier set_speed_settings, apply_speed_profile or restore (index 0 = newest; get_speed_settings lists them), through the same write path. The current state becomes a new snapshot first.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'restore_htaccess' => $restoreHt,
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SiteGroundSpeed::class, 'restore']
        ));

        $secHash = ['type' => 'string', 'description' => 'state_hash from your latest get_security_settings call (required unless dry_run).'];
        $registry->register(new Tool(
            'get_security_settings',
            'Reads SiteGround Security Optimizer: every setting with what it does, current value, recommended value with reason, risk and lockout_risk (true for login settings that can lock people out), which ones this tool may change, the settings that only the owner may change in wp-admin, the overlap with apply_hardening, a 7-day activity summary (counts only: failed logins, blocked visitors), state_hash and snapshots. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [SiteGroundSecurity::class, 'read']
        ));

        $registry->register(new Tool(
            'set_security_settings',
            'Changes SiteGround Security Optimizer settings from a closed list (' . implode(', ', SecurityRules::settableKeys()) . ') with the plugin\'s own code (.htaccess for system folders and XML-RPC), snapshots the previous state and reads every value back ("verified"). Two-factor login, the custom login URL, login access by IP, forced password resets and logging out all users are refused: the owner does those in wp-admin, because they can lock people out or cut off this connection. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: true/false}; login_attempts: 5 or 10 (never lower, never off: wrong logins from one IP get blocked after that many tries).'],
                'dry_run' => $dry,
                'expected_state_hash' => $secHash,
            ],
            ['changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SiteGroundSecurity::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_security_settings',
            'Puts the SiteGround Security Optimizer settings this tool can change back to a snapshot (index 0 = newest; get_security_settings lists them). The current state becomes a new snapshot first.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'restore_htaccess' => $restoreHt,
                'dry_run' => $dry,
                'expected_state_hash' => $secHash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SiteGroundSecurity::class, 'restore']
        ));
    }

    // Guide text: the speed workflow is part of the "cache" topic (CacheTools), the security part of the "hardening"
    // topic (HardeningTools); a topic of its own would cost a line in the core guide, which has no room left.
}
