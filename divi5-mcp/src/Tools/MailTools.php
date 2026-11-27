<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mail\MailRules;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Mail\WpMailSmtp;
use Divi5Mcp\Wp\Settings;

/**
 * WP Mail SMTP (group "mail"): read the mail setup with its problems, change the sender and the non-secret SMTP
 * fields, send the plugin's test e-mail to the administrator or the connected user. Secrets are never read or written.
 * Every tool works without the plugin: it then says so and how to get it.
 */
final class MailTools extends AbstractToolProvider
{
    const GROUP = 'mail';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    /** @return array<int, array{name: string, slug: string, tested: string, summary: string}> */
    public static function supportedPlugins(): array
    {
        return [[
            'name' => 'WP Mail SMTP',
            'slug' => 'wp-mail-smtp',
            'tested' => '4.10.5',
            'summary' => 'Reads the mail setup with a list of problems and fixes (mailer, sender, SMTP fields, DNS check, last error), changes the sender and the non-secret SMTP fields with a restorable snapshot, and sends the plugin\'s test e-mail to the site administrator or the connected user; passwords and API keys are never read or written.',
        ]];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP) || WpMailSmtp::version() === null) {
            return [];
        }
        return [[
            'id' => 'mail',
            'title' => 'E-mail delivery (WP Mail SMTP)',
            'order' => 1250,
            'text' => "Checking and repairing how the site sends e-mail with WP Mail SMTP: sender, SMTP fields, test e-mail.\n"
                . "1. get_mail_settings first. It gives the mailer and whether it is completely configured, the sender, the SMTP fields, constants from wp-config.php, the plugin's stored DNS check, the last send error and \"problems\", each with a fix. Explain the problems to the user in plain words.\n"
                . "2. Secrets stay with the owner: passwords, API keys, client secrets, OAuth sign-ins and the licence key are shown only as configured true/false and can never be set here. Tell the user to enter them under wp-admin > WP Mail SMTP > Settings. Switching the mailer type is also the owner's step.\n"
                . "3. set_mail_settings {changes, dry_run: true} changes from_email, from_name, from_email_force, from_name_force, return_path and, for \"Other SMTP\", smtp_host, smtp_port, smtp_encryption (none | ssl | tls), smtp_auto_tls, smtp_auth, smtp_user. Show the dry run, then repeat with expected_state_hash. Settings that a wp-config.php constant overrides are locked. While an SMTP password is stored, the host cannot be changed and the encryption cannot be set to none. Undo: restore_mail_settings {index: 0}.\n"
                . "4. send_test_email {recipient: \"admin_email\" | \"current_user\"} really sends one e-mail (dangerous tool: preview first, then the confirmation code after the user agreed). No other recipient is possible. \"sent: true\" means the mailer accepted it; ask the user to look in the inbox and spam folder.\n"
                . "- A from address on the site's own domain with SPF and DKIM set at the DNS provider is what makes mail arrive; the default PHP mailer is the usual reason for mail in spam.\n"
                . "- These tools never read e-mail content or recipients; only counts (sent per week, error events per day).\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'state_hash from your latest get_mail_settings call (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];

        $registry->register(new Tool(
            'get_mail_settings',
            'Reads WP Mail SMTP: active mailer and whether it is completely configured (per field configured true/false; never the value of a password, API key, client secret, token or licence key), from e-mail and name with their force switches, return path, the SMTP host, port, encryption, authentication and user name, which settings wp-config.php constants override, debug-event and e-mail-log status, the plugin\'s stored SPF/DKIM/DMARC check, the last send error (addresses removed), counts of sent e-mails and error events, and "problems" with a fix for each. Changes nothing; never reads e-mail content or recipients.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [WpMailSmtp::class, 'read']
        ));

        $registry->register(new Tool(
            'set_mail_settings',
            'Changes WP Mail SMTP settings from a closed list (' . implode(', ', MailRules::settableKeys()) . ') through the plugin\'s own save code, snapshots the previous values and reads every value back ("verified"). Refused: any secret (the owner enters passwords and keys in wp-admin), switching the mailer, settings that a wp-config.php constant overrides, and changing the SMTP host or switching encryption off while a password is stored. Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}. from_email: one address; from_name: text; from_email_force, from_name_force, return_path, smtp_auto_tls, smtp_auth: true/false; smtp_host: server name; smtp_port: 1-65535; smtp_encryption: none | ssl | tls; smtp_user: text.'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [WpMailSmtp::class, 'set']
        ));

        $registry->register(new Tool(
            'restore_mail_settings',
            'Puts the WP Mail SMTP settings this tool can change back to a snapshot taken before an earlier set_mail_settings or restore (index 0 = newest; get_mail_settings lists them). The current values become a new snapshot first; settings locked by a constant or by the stored-password rule are left as they are and listed.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [WpMailSmtp::class, 'restore']
        ));

        $registry->register(new Tool(
            'send_test_email',
            'Sends WP Mail SMTP\'s own test e-mail and returns whether the mailer accepted it or the error (addresses removed). The recipient is only the site\'s administrator address or the address of the connected WordPress user, shown masked; no other address is possible.',
            [
                'recipient' => ['type' => 'string', 'enum' => WpMailSmtp::RECIPIENTS, 'description' => 'admin_email: the site\'s administrator address (Settings > General). current_user: the address of the WordPress user this connection uses.'],
            ],
            ['recipient'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [WpMailSmtp::class, 'sendTest'],
            [WpMailSmtp::class, 'previewTest']
        ));
    }
}
