<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\UserManager;

/** User administration (group "users", off until an administrator switches it on). */
final class UserTools extends AbstractToolProvider
{
    const GROUP = 'users';

    public static function groups(): array
    {
        return [self::GROUP => false];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register((new Tool(
            'list_users',
            'Lists users: ID, login, display name, roles, registration date and protected (true = a protected account that the MCP never changes or deletes). E-mail addresses only with include_email: true (needs edit_users; that read is written to the audit log). Never returns passwords or tokens. Call this before update_user or delete_user.',
            [
                'include_email' => ['type' => 'boolean', 'description' => 'Also return e-mail addresses (default false; logged).'],
                'role' => ['type' => 'string', 'description' => 'Only users with this role.'],
                'search' => ['type' => 'string', 'description' => 'Part of the login or display name.'],
                'per_page' => ['type' => 'integer', 'description' => '1-100, default 50.'],
                'page' => ['type' => 'integer', 'description' => 'Page number, from 1.'],
            ],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'list_users',
            [UserManager::class, 'listUsers']
        ))->withAuditWhen(function (array $args) {
            return !empty($args['include_email']);
        }));

        $registry->register((new Tool(
            'create_user',
            'Creates a user with any role you may assign, administrator included (never more capable than you; never network/super-admin rights). A role that can manage the site shows THIS GRANTS FULL CONTROL OF THE SITE and the role\'s capabilities in the preview: show it to the user and wait for their go-ahead. By default no password is set or returned: WordPress generates one and, with send_notification, the user gets WordPress\'s own set-password e-mail (always sent for a role that can manage the site). Only when the user explicitly asks in the chat: pass the password they gave as \"password\", or generate_password: true (the server makes one and returns it once in the confirmed result).',
            [
                'login' => ['type' => 'string', 'description' => 'User name.'],
                'email' => ['type' => 'string', 'description' => 'E-mail address.'],
                'role' => ['type' => 'string', 'description' => 'Role slug, e.g. editor or author.'],
                'display_name' => ['type' => 'string'],
                'send_notification' => ['type' => 'boolean', 'description' => 'Send the set-password e-mail (default false; always true for a role that can manage the site).'],
                'password' => ['type' => 'string', 'description' => 'Only on the user\'s explicit request: the password they gave (at least 12 characters, not the login or e-mail, not a common pattern). Never shown in previews or logs.'],
                'generate_password' => ['type' => 'boolean', 'description' => 'Only on the user\'s explicit request: the server generates a strong password and returns it once.'],
            ],
            ['login', 'email', 'role'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'create_users',
            [UserManager::class, 'create'],
            [UserManager::class, 'previewCreate']
        )));

        $registry->register((new Tool(
            'update_user',
            'Changes the role or names of a user: promote (administrator included), demote or rename. Promoting to a role that can manage the site or demoting an administrator is stated in capitals in the preview. E-mail addresses, logins and passwords are never changed here. Protected accounts (your own account, the user with the site\'s administration e-mail, and accounts listed under Protected accounts in Settings > Divi 5 MCP; list_users marks them protected: true) are refused.',
            [
                'user_id' => ['type' => 'integer'],
                'role' => ['type' => 'string', 'description' => 'New role slug.'],
                'display_name' => ['type' => 'string'],
                'first_name' => ['type' => 'string'],
                'last_name' => ['type' => 'string'],
            ],
            ['user_id'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'edit_users',
            [UserManager::class, 'update'],
            [UserManager::class, 'previewUpdate']
        )));

        $registry->register((new Tool(
            'delete_user',
            'Deletes a user permanently, administrators included (the preview says so in capitals). When the user owns content, reassign_to is required and receives it (content is never deleted). Protected accounts (see update_user) are refused.',
            [
                'user_id' => ['type' => 'integer'],
                'reassign_to' => ['type' => 'integer', 'description' => 'ID of the user who receives the content (required when the user owns content).'],
            ],
            ['user_id'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'delete_users',
            [UserManager::class, 'delete'],
            [UserManager::class, 'previewDelete']
        )));

        $registry->register(new Tool(
            'set_user_password',
            'Sets a new password for a user. Use ONLY when the user explicitly asks for it in the chat. Pass "password" (exactly as the user gave it) or generate: true (the server makes a 24-character password and returns it ONCE in the confirmed result: show it to the user once; it is not stored anywhere readable and not logged). The password never appears in the preview, errors or the audit log. All of the user\'s sessions end; revoke_application_passwords: true also revokes their application passwords. Protected accounts (your own account, the user with the site\'s administration e-mail, accounts listed under Protected accounts) are refused: they change their password in wp-admin.',
            [
                'user_id' => ['type' => 'integer'],
                'password' => ['type' => 'string', 'description' => 'The password the user gave (at least 12 characters, not the login or e-mail, not a common pattern).'],
                'generate' => ['type' => 'boolean', 'description' => 'true: generate a strong password and return it once.'],
                'revoke_application_passwords' => ['type' => 'boolean', 'description' => 'Also revoke all application passwords of this user (default false).'],
            ],
            ['user_id'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'edit_users',
            [UserManager::class, 'setPassword'],
            [UserManager::class, 'previewPassword']
        ));
    }
}