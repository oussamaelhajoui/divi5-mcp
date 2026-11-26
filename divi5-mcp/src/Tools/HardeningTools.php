<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Admin\HardeningRules;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\HardeningService;

/** Security hardening checklist and reversible fixes (group "hardening", on by default). */
final class HardeningTools extends AbstractToolProvider
{
    const GROUP = 'hardening';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'audit_hardening',
            'Security checklist of this WordPress site: comments and pingbacks, registration and default role, administrator accounts, application passwords, XML-RPC, user enumeration (REST and ?author=), file editor, debug settings and log, pending and automatic updates, HTTPS, version exposure, readme.html, a security plugin, table prefix. Each item: id, title, status (ok|warn|fail|unknown), current, recommended, can_fix and how. Makes at most 3 short anonymous loopback requests. Changes nothing. Call this before apply_hardening.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'audit']
        ));

        $registry->register(new Tool(
            'apply_hardening',
            'Applies hardening fixes by id (only items with can_fix: true in audit_hardening): ' . implode(', ', HardeningRules::fixableIds()) . '. Always call it with dry_run: true first and show the warnings to the user (turning XML-RPC off breaks the WordPress mobile app and Jetpack). Everything it changes is saved as a snapshot first; restore_hardening undoes it. It only ever turns registration OFF.',
            [
                'items' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => HardeningRules::fixableIds()], 'description' => 'Hardening ids to apply.'],
                'dry_run' => ['type' => 'boolean', 'description' => 'true: report what would change and its side effects; change nothing.'],
                'confirm_irreversible' => ['type' => 'boolean', 'description' => 'Needed when close_comments_existing affects more than ' . HardeningRules::MAX_STORED_IDS . ' posts (the rest cannot be reopened by restore_hardening).'],
            ],
            ['items'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [HardeningService::class, 'apply']
        ));

        $registry->register(new Tool(
            'restore_hardening',
            'Puts back the state saved before an apply_hardening (or restore_hardening) call: the options, the plugin\'s hardening switches and the comment status of the posts it closed. index 0 = newest; audit_hardening lists the snapshots. The current state becomes a new snapshot first.',
            ['index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'], 'allow_registration_on' => ['type' => 'boolean', 'description' => 'Needed when the snapshot turns registration on again (only when the user wants that; never with a privileged default role).']],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [HardeningService::class, 'restore']
        ));
    }

    public static function audit(array $args): array
    {
        return HardeningService::audit() + ['snapshots' => HardeningService::snapshotList()];
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'hardening',
            'title' => 'Hardening',
            'order' => 9600,
            'text' => 'Security checklist and reversible fixes. Use audit_hardening, apply_hardening and restore_hardening. Start with audit_hardening and explain the warn and fail items in plain words. For items with can_fix: true, call apply_hardening with dry_run: true, show the user every warning (XML-RPC off breaks the WordPress mobile app and Jetpack; disable_comments hides existing comments; close_comments_existing closes comments on every post and page) and apply only what the user agrees to. Do not switch off comments or registration on a site that uses them (shops, communities). Everything applied is snapshotted; restore_hardening {"index": 0} undoes the last change. Items with can_fix: false (wp-config constants, updates, a security plugin, the "admin" login name, HTTPS, table prefix) need the steps in "how"; never claim they were fixed. The fixes never affect logged-in users, the block editor, the Divi builder or application-password clients. When SiteGround Security Optimizer is active, prefer SiteGround Security\'s switch (set_security_settings) for XML-RPC, the WordPress version, the file editor and the REST user list; audit_hardening shows those as "enforced by SiteGround Security". SiteGround Security: get_security_settings, explain the recommendations, set_security_settings with dry_run first; restore_security_settings undoes. Never try to set two-factor login, the login URL, IP restrictions, password resets or log-outs: the owner does those in wp-admin > Security Optimizer.',
        ]];
    }
}
