<?php
namespace Divi5Mcp\Wp;

/**
 * Plain e-mails about sensitive user changes made through the MCP: one to the site's administration e-mail, and for
 * a password change a neutral notice to the user. Never contains a password. The filter divi5_mcp_notify_admin
 * (return false) switches the administrator e-mail off.
 */
final class Notifier
{
    /** Pure: the subject and body of the administrator e-mail. */
    public static function adminText(string $action, string $login, string $actor, int $time): array
    {
        $line = sprintf('Divi 5 MCP: %s on user %s by %s at %s UTC', $action, $login, $actor, gmdate('Y-m-d H:i', $time));
        return ['subject' => $line, 'body' => $line . ".\n\nThis change was made by an AI assistant connected through the Divi 5 MCP plugin. The audit log is in Settings > Divi 5 MCP.\n"];
    }

    public static function admin(string $action, string $login): bool
    {
        try {
            if (!apply_filters('divi5_mcp_notify_admin', true, $action, $login)) {
                return false;
            }
            $to = (string) get_option('admin_email', '');
            if (!is_email($to)) {
                return false;
            }
            $actor = (string) wp_get_current_user()->user_login;
            $text = self::adminText($action, $login, $actor, time());
            return (bool) wp_mail($to, $text['subject'], $text['body']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** A site-level change (for example a theme update) to the administration e-mail; same switch as admin(). */
    public static function event(string $what): bool
    {
        try {
            if (!apply_filters('divi5_mcp_notify_admin', true, $what, '')) {
                return false;
            }
            $to = (string) get_option('admin_email', '');
            if (!is_email($to)) {
                return false;
            }
            $line = sprintf('Divi 5 MCP: %s by %s at %s UTC', $what, (string) wp_get_current_user()->user_login, gmdate('Y-m-d H:i'));
            return (bool) wp_mail($to, $line, $line . ".\n\nThis change was made by an AI assistant connected through the Divi 5 MCP plugin. The audit log is in Settings > Divi 5 MCP.\n");
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** WordPress-style notice to the user that their password was changed (no password in it). */
    public static function passwordChanged(\WP_User $user): bool
    {
        try {
            if (!is_email((string) $user->user_email)) {
                return false;
            }
            $site = wp_specialchars_decode((string) get_option('blogname'), ENT_QUOTES);
            $body = sprintf("Hi %s,\n\nThe password of your account on %s was changed by an administrator. All your logins were ended.\n\nIf you did not ask for this, contact the site administrator at %s.\n", (string) $user->user_login, $site, (string) get_option('admin_email'));
            return (bool) wp_mail((string) $user->user_email, sprintf('[%s] Password changed', $site), $body);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
