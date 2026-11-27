<?php
namespace Divi5Mcp\Wp\Mail;

use Divi5Mcp\Mail\MailRules;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\PrivateText;
use Divi5Mcp\Wp\SiteGround\SiteGround;

/**
 * get_mail_settings, set_mail_settings, restore_mail_settings and send_test_email for WP Mail SMTP (wp-mail-smtp).
 * Reads and writes go through the plugin's own WPMailSMTP\Options (which knows the wp-config.php constants and
 * encrypts the SMTP password); the test e-mail is the plugin's own WPMailSMTP\TestEmail\TestEmail. Secrets are never
 * read into an answer and never written; after every write the secrets are compared with before and the whole option
 * is put back when one changed.
 */
final class WpMailSmtp
{
    const SNAPSHOTS = 'divi5_mcp_mail_snapshots';
    const OPTION = 'wp_mail_smtp';
    const RECIPIENTS = ['admin_email', 'current_user'];

    /** Version of the active WP Mail SMTP, or null. */
    public static function version(): ?string
    {
        return defined('WPMS_PLUGIN_VER') && function_exists('wp_mail_smtp') && class_exists('WPMailSMTP\\Options') ? (string) constant('WPMS_PLUGIN_VER') : null;
    }

    public static function missing(): ToolException
    {
        return SiteGround::missing('WP Mail SMTP (wp-mail-smtp)', 'wp-mail-smtp');
    }

    private static function requireActive(): void
    {
        if (self::version() === null) {
            throw self::missing();
        }
    }

    /** @return \WPMailSMTP\Options */
    private static function options()
    {
        return \WPMailSMTP\Options::init();
    }

    /** @return array{values: array<string, mixed>, locked: string[]} the settable settings as they are in effect */
    public static function state(): array
    {
        $options = self::options();
        $values = [];
        $locked = [];
        foreach (MailRules::SETTINGS as $key => $def) {
            $values[$key] = MailRules::readValue($key, $options->get($def[0], $def[1]));
            if ($options->is_const_defined($def[0], $def[1])) {
                $locked[] = $key;
            }
        }
        return ['values' => $values, 'locked' => $locked];
    }

    private static function passwordStored(): bool
    {
        $pass = self::options()->get('smtp', 'pass');
        return is_string($pass) && $pass !== '';
    }

    /** @return array<string, array<string, mixed>> the stored option, [group][key] */
    private static function stored(): array
    {
        $raw = get_option(self::OPTION, []);
        return is_array($raw) ? $raw : [];
    }

    /**
     * Every secret value the plugin holds (stored, decrypted or from a constant), for redaction only.
     *
     * @return string[]
     */
    private static function secrets(): array
    {
        $options = self::options();
        $out = [];
        $groups = self::stored();
        foreach (MailRules::MAILERS as $mailer => $def) {
            foreach (array_keys($def[1]) as $field) {
                if ($field !== 'authorization' && !isset($groups[$mailer][$field])) {
                    $groups[$mailer][$field] = null;
                }
            }
        }
        $groups['license']['key'] = $groups['license']['key'] ?? null;
        foreach ($groups as $group => $keys) {
            if (!is_array($keys) || in_array($group, ['mail', 'general', 'debug_events', 'logs'], true)) {
                continue;
            }
            foreach (array_keys($keys) as $key) {
                $isMailer = isset(MailRules::MAILERS[$group]);
                if ($isMailer && !MailRules::isSecretField((string) $group, (string) $key)) {
                    continue;
                }
                if (!$isMailer && !preg_match('/key|secret|token|pass|webhook|sid|connections/i', (string) $key)) {
                    continue;
                }
                foreach (MailRules::strings($options->get($group, $key, false)) as $string) {
                    $out[] = $string;
                }
                foreach (MailRules::strings($keys[$key]) as $string) {
                    $out[] = $string; // the stored form too (the encrypted password)
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** A fingerprint of everything in the plugin's option except the settings this tool may change. */
    private static function untouchedFingerprint(): string
    {
        $options = self::options();
        $mine = [];
        foreach (MailRules::SETTINGS as $def) {
            $mine[$def[0] . '.' . $def[1]] = true;
        }
        $map = [];
        foreach (self::stored() as $group => $keys) {
            foreach (is_array($keys) ? array_keys($keys) : [] as $key) {
                if (!isset($mine[$group . '.' . $key])) {
                    $map[$group . '.' . $key] = $options->get($group, $key, false);
                }
            }
        }
        ksort($map);
        return hash('sha256', serialize($map));
    }

    /** @return array{slug: string, title: string, complete: ?bool, fields: array, missing: string[]} */
    private static function mailer(): array
    {
        $options = self::options();
        $slug = (string) $options->get('mail', 'mailer');
        $slug = $slug === '' ? 'mail' : $slug;
        $title = MailRules::MAILERS[$slug][0] ?? $slug;
        $complete = null;
        try {
            $core = wp_mail_smtp();
            $connection = $core->get_connections_manager()->get_primary_connection();
            $mailer = $core->get_providers()->get_mailer($slug, $core->get_processor()->get_phpmailer(), $connection);
            $complete = is_object($mailer) ? (bool) $mailer->is_mailer_complete() : null;
        } catch (\Throwable $e) {
            $complete = null;
        }
        $group = (array) $options->get_group($slug);
        $authorized = !empty($group['access_token']) || !empty($group['refresh_token']) || !empty($group['one_click_setup_credentials']);
        $fields = MailRules::fieldReport($slug, $group, $authorized);
        $missing = [];
        foreach ($fields as $field => $entry) {
            if ($entry['required'] && !$entry['configured']) {
                $missing[] = $field;
            }
        }
        return ['slug' => $slug, 'title' => $title, 'complete' => $complete, 'fields' => $fields, 'missing' => $missing];
    }

    /** The plugin's stored SPF/DKIM/DMARC check of the primary connection, or null. */
    private static function domainCheck(array $secrets): ?array
    {
        $all = get_option('wp_mail_smtp_domain_check_state', []);
        $record = is_array($all) && is_array($all['primary'] ?? null) ? $all['primary'] : null;
        if ($record === null || !in_array($record['state'] ?? '', ['issues', 'clean'], true)) {
            return null;
        }
        $checks = [];
        foreach ((array) ($record['results']['checks'] ?? []) as $check) {
            if (!is_array($check)) {
                continue;
            }
            $checks[] = [
                'type' => PrivateText::plain((string) ($check['type'] ?? ''), 60),
                'state' => PrivateText::plain((string) ($check['state'] ?? ''), 20),
                'message' => MailRules::cleanError((string) ($check['message'] ?? ''), $secrets),
            ];
        }
        return [
            'state' => (string) $record['state'],
            'had_issues_before' => !empty($record['had_issues']),
            'checked_at' => !empty($record['checked_at']) ? gmdate('Y-m-d H:i', (int) $record['checked_at']) . ' UTC' : null,
            'mailer' => PrivateText::plain((string) ($record['mailer'] ?? ''), 40),
            'checks' => $checks,
        ];
    }

    /** The last failed send of the primary connection as the plugin keeps it, or null. */
    private static function lastError(array $secrets): ?array
    {
        $all = get_option('wp_mail_smtp_email_sending_debug', []);
        $record = is_array($all) && is_array($all['primary'] ?? null) ? $all['primary'] : null;
        if ($record === null || empty($record['error_message'])) {
            return null;
        }
        return [
            'occurred_at' => !empty($record['occurred_at']) ? gmdate('Y-m-d H:i', (int) $record['occurred_at']) . ' UTC' : null,
            'during' => ($record['context'] ?? '') === 'test' ? 'test e-mail' : 'regular e-mail',
            'mailer' => PrivateText::plain((string) ($record['mailer'] ?? ''), 40),
            'error_code' => PrivateText::plain((string) ($record['error_code'] ?? ''), 60),
            'message' => MailRules::cleanError(is_scalar($record['error_message']) ? (string) $record['error_message'] : (string) wp_json_encode($record['error_message']), $secrets),
        ];
    }

    /** Counts only: sent e-mails per week (the plugin's own counter) and error events per day. Never recipients or content. */
    private static function counts(): array
    {
        global $wpdb;
        $out = ['sent_total' => null, 'sent_per_week' => new \stdClass(), 'last_sent' => null, 'error_events_per_day' => null];
        $sent = get_option('wp_mail_smtp_email_sending_sent_stat', null);
        if (is_array($sent)) {
            $out['sent_total'] = (int) ($sent['total'] ?? 0);
            $weeks = [];
            foreach (array_slice((array) ($sent['weeks'] ?? []), -8, 8, true) as $week => $count) {
                if (preg_match('/^\d{4}-W\d{2}$/', (string) $week)) {
                    $weeks[(string) $week] = (int) $count;
                }
            }
            $out['sent_per_week'] = $weeks === [] ? new \stdClass() : $weeks;
            $out['last_sent'] = !empty($sent['last_sent']) ? gmdate('Y-m-d H:i', (int) $sent['last_sent']) . ' UTC' : null;
        }
        try {
            $table = $wpdb->prefix . 'wpmailsmtp_debug_events';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
                $rows = $wpdb->get_results("SELECT DATE(created_at) AS day, COUNT(*) AS n FROM `{$table}` WHERE event_type = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) GROUP BY DATE(created_at) ORDER BY day DESC", ARRAY_A);
                $days = [];
                foreach ((array) $rows as $row) {
                    $days[(string) $row['day']] = (int) $row['n'];
                }
                $out['error_events_per_day'] = $days === [] ? new \stdClass() : $days;
            }
        } catch (\Throwable $e) {
            $out['error_events_per_day'] = null;
        }
        $out['note'] = 'Counts only (last 8 weeks sent, last 14 days error events from the plugin\'s debug events). Recipients and e-mail content are never read.';
        return $out;
    }

    private static function snapshotList(): array
    {
        $out = [];
        foreach (SiteGround::history(self::SNAPSHOTS) as $i => $entry) {
            $out[] = [
                'index' => $i,
                'time' => gmdate('Y-m-d H:i', (int) ($entry['time'] ?? 0)) . ' UTC',
                'source' => (string) ($entry['source'] ?? ''),
            ];
        }
        return $out;
    }

    public static function read(array $args): array
    {
        $version = self::version();
        if ($version === null) {
            return ['active' => false, 'note' => self::missing()->getMessage()];
        }
        $options = self::options();
        $core = wp_mail_smtp();
        $state = self::state();
        $secrets = self::secrets();
        $mailer = self::mailer();
        $passwordStored = self::passwordStored();
        $siteHost = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        $doNotSend = false;
        $isPro = false;
        try {
            $doNotSend = (bool) $core->is_blocked();
            $isPro = (bool) $core->is_pro();
        } catch (\Throwable $e) {
            $doNotSend = false;
        }
        $domainCheck = self::domainCheck($secrets);
        $lastError = self::lastError($secrets);
        $values = $state['values'];
        $fromDomain = PrivateText::emailDomain((string) $values['from_email']);
        $constantSecrets = [];
        foreach (MailRules::MAILERS[$mailer['slug']][1] ?? [] as $field => $def) {
            if ($def[0] && $field !== 'authorization' && $options->is_const_defined($mailer['slug'], $field)) {
                $constantSecrets[] = $mailer['slug'] . '.' . $field;
            }
        }
        return [
            'active' => true,
            'version' => $version,
            'pro' => $isPro,
            'mailer' => [
                'slug' => $mailer['slug'],
                'title' => $mailer['title'],
                'completely_configured' => $mailer['complete'],
                'fields' => $mailer['fields'] === [] ? new \stdClass() : $mailer['fields'],
                'missing_required' => $mailer['missing'],
                'note' => 'Secret fields show only configured true/false. The mailer type is changed by the owner in wp-admin.',
            ],
            'from' => [
                'email' => $values['from_email'],
                'name' => $values['from_name'],
                'force_email' => $values['from_email_force'],
                'force_name' => $values['from_name_force'],
                'return_path' => $values['return_path'],
                'domain' => $fromDomain,
                'domain_matches_site' => $fromDomain !== '' && MailRules::fromMatchesSite($fromDomain, $siteHost),
            ],
            'smtp' => [
                'host' => $values['smtp_host'],
                'port' => $values['smtp_port'],
                'encryption' => $values['smtp_encryption'],
                'auto_tls' => $values['smtp_auto_tls'],
                'authentication' => $values['smtp_auth'],
                'user' => $values['smtp_user'],
                'password' => ['configured' => $passwordStored],
                'used' => in_array($mailer['slug'], ['smtp', 'pepipost'], true),
            ],
            'settings' => MailRules::describe($values, $state['locked'], $passwordStored),
            'constants' => [
                'enabled' => (bool) $options->is_const_enabled(),
                'locked_settings' => $state['locked'],
                'secrets_from_constants' => $constantSecrets,
                'note' => 'With WPMS_ON true in wp-config.php, constants replace the stored values; this tool does not write those settings.',
            ],
            'do_not_send' => $doNotSend,
            'debug_events' => [
                'log_all_emails_as_debug_events' => (bool) $options->get('debug_events', 'email_debug'),
                'retention_days' => (int) $options->get('debug_events', 'retention_period'),
            ],
            'email_log' => $isPro
                ? ['available' => true, 'enabled' => (bool) $options->get('logs', 'enabled')]
                : ['available' => false, 'enabled' => false, 'note' => 'The e-mail log is a WP Mail SMTP Pro feature.'],
            'domain_check' => $domainCheck,
            'last_error' => $lastError,
            'counts' => self::counts(),
            'problems' => MailRules::problems([
                'mailer' => $mailer['slug'],
                'complete' => $mailer['complete'],
                'missing' => $mailer['missing'],
                'values' => $values,
                'site_host' => $siteHost,
                'password_stored' => $passwordStored,
                'do_not_send' => $doNotSend,
                'domain_check' => $domainCheck,
                'last_error' => $lastError,
            ]),
            'not_settable' => MailRules::NOT_SETTABLE,
            'state_hash' => MailRules::hash($values, $state['locked']),
            'snapshots' => self::snapshotList(),
            'next_step' => 'Explain the problems to the user. Changes: set_mail_settings {changes, dry_run: true} first. After a change: send_test_email (it really sends an e-mail, to the site administrator or to yourself).',
        ];
    }

    // ------------------------------------------------------------------------------------------------- writing

    /** @param array<string, mixed> $changes validated */
    private static function write(array $changes, bool $dryRun, $expectedHash, string $source, array $extra = []): array
    {
        $state = self::state();
        $hash = MailRules::hash($state['values'], $state['locked']);
        $lockedAsked = array_values(array_intersect(array_keys($changes), $state['locked']));
        if ($lockedAsked !== []) {
            throw new ToolException('Refused, nothing was changed: ' . implode(', ', $lockedAsked) . ' ' . (count($lockedAsked) === 1 ? 'is' : 'are') . ' set by a constant in wp-config.php (WPMS_ON is true), so the stored value is ignored. The owner changes it in wp-config.php.');
        }
        $diff = MailRules::diff($state['values'], $changes);
        $passwordStored = self::passwordStored();
        $refused = MailRules::passwordGuards($state['values'], $diff, $passwordStored);
        if ($refused !== []) {
            throw new ToolException('Refused, nothing was changed: ' . implode('; ', $refused) . '.');
        }
        $warnings = [];
        $after = $state['values'];
        foreach ($diff as $key => $change) {
            $after[$key] = $change['to'];
        }
        if (isset($diff['from_email'])) {
            $siteHost = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
            if (!MailRules::fromMatchesSite(PrivateText::emailDomain((string) $after['from_email']), $siteHost)) {
                $warnings[] = 'from_email: the address is on another domain than the site (' . $siteHost . '); receivers check SPF/DKIM of that domain.';
            }
            $mailer = (string) self::options()->get('mail', 'mailer');
            if (in_array($mailer, ['gmail', 'outlook', 'zoho'], true)) {
                $warnings[] = 'from_email: the mailer "' . $mailer . '" sends as the signed-in account; another from address only works when it is an alias of that account.';
            }
        }
        if (array_intersect(array_keys($diff), ['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_auto_tls', 'smtp_auth', 'smtp_user']) !== []) {
            $mailer = (string) self::options()->get('mail', 'mailer');
            if ($mailer !== 'smtp') {
                $warnings[] = 'The SMTP fields are stored, but the active mailer is "' . ($mailer === '' ? 'mail' : $mailer) . '": they are only used once the owner chooses "Other SMTP" in wp-admin.';
            }
            if (!empty($after['smtp_auth']) && !$passwordStored) {
                $warnings[] = 'SMTP authentication needs a password: the owner enters it under ' . MailRules::WP_ADMIN . '.';
            }
        }
        $report = [
            'dry_run' => $dryRun,
            'will_change' => $diff === [] ? new \stdClass() : $diff,
            'already_set' => array_values(array_diff(array_keys($changes), array_keys($diff))),
            'warnings' => $warnings,
        ] + $extra;
        if ($dryRun) {
            return $report + ['state_hash' => $hash, 'next_step' => 'Nothing was changed. Show this to the user; call again without dry_run and with expected_state_hash to apply.'];
        }
        SiteGround::assertHash($expectedHash, $hash, 'get_mail_settings');
        if ($diff === []) {
            return $report + ['note' => 'Nothing to do: everything is already set like that.', 'state_hash' => $hash];
        }

        $data = [];
        foreach ($diff as $key => $change) {
            $def = MailRules::SETTINGS[$key];
            $data[$def[0]][$def[1]] = $change['to'];
        }
        $rawBefore = get_option(self::OPTION, []);
        $fingerprint = self::untouchedFingerprint();
        SiteGround::pushSnapshot(self::SNAPSHOTS, ['values' => $state['values'], 'locked' => $state['locked']], $source);
        // The plugin's own save path: merges with the stored options, sanitizes and keeps the password encrypted.
        self::options()->set($data, false, false);
        if (self::untouchedFingerprint() !== $fingerprint) {
            update_option(self::OPTION, $rawBefore, 'no');
            throw new ToolException('The change was undone: saving through WP Mail SMTP altered a setting this tool does not manage (a password, key or sign-in). The stored options were put back exactly as they were. Change the setting in ' . MailRules::WP_ADMIN . ' instead.');
        }
        wp_cache_delete(self::OPTION, 'options');
        $now = self::state();
        $verified = [];
        foreach ($diff as $key => $change) {
            $verified[$key] = ($now['values'][$key] ?? null) === $change['to'];
        }
        return $report + [
            'verified' => $verified,
            'takes_effect' => 'From the next e-mail. send_test_email checks it (a real e-mail to the site administrator or to you).',
            'snapshot_index' => 0,
            'undo' => 'restore_mail_settings {"index": 0, "expected_state_hash": ...} puts these settings back.',
            'state_hash' => MailRules::hash($now['values'], $now['locked']),
        ];
    }

    public static function set(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['changes', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $changes = MailRules::validateChanges($args['changes'] ?? null);
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, 'set_mail_settings');
    }

    public static function restore(array $args): array
    {
        self::requireActive();
        StrictFlag::onlyArgs($args, ['index', 'dry_run', 'expected_state_hash']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $snapshot = SiteGround::snapshot(self::SNAPSHOTS, $args['index'] ?? null, 'get_mail_settings');
        $state = self::state();
        $saved = is_array($snapshot['values'] ?? null) ? $snapshot['values'] : [];
        $changes = [];
        $skipped = [];
        foreach (MailRules::settableKeys() as $key) {
            if (!array_key_exists($key, $saved)) {
                continue;
            }
            if (in_array($key, $state['locked'], true)) {
                $skipped[] = $key . ' (set by a constant in wp-config.php now)';
                continue;
            }
            if (in_array($key, (array) ($snapshot['locked'] ?? []), true)) {
                $skipped[] = $key . ' (came from a constant when the snapshot was taken, so there is no stored value to put back)';
                continue;
            }
            try {
                $changes[$key] = MailRules::restoreValue($key, $saved[$key]);
            } catch (ToolException $e) {
                $skipped[] = $key . ' (the saved value is not valid any more)';
            }
        }
        // The password guards apply to a restore as well: what they refuse stays as it is and is listed.
        $diff = MailRules::diff($state['values'], $changes);
        foreach (MailRules::passwordGuards($state['values'], $diff, self::passwordStored()) as $reason) {
            $key = (string) strstr($reason, ':', true);
            unset($changes[$key]);
            $skipped[] = $reason;
        }
        return self::write($changes, $dryRun, $args['expected_state_hash'] ?? null, 'restore_mail_settings ' . (int) $args['index'], ['restoring_index' => (int) $args['index'], 'not_restored' => $skipped]);
    }

    // ------------------------------------------------------------------------------------------------- test e-mail

    /** @return array{source: string, address: string} @throws ToolException */
    private static function recipient(array $args): array
    {
        StrictFlag::onlyArgs($args, ['recipient']);
        $source = $args['recipient'] ?? null;
        if (!is_string($source) || !in_array($source, self::RECIPIENTS, true)) {
            throw new ToolException('"recipient" must be "admin_email" (the site\'s administrator address) or "current_user" (the address of the connected WordPress user). Other addresses are not possible, so this tool cannot be used to send e-mail to third parties.');
        }
        $address = $source === 'admin_email' ? (string) get_option('admin_email') : (string) wp_get_current_user()->user_email;
        if (!is_email($address)) {
            throw new ToolException($source === 'admin_email' ? 'The site has no valid administrator e-mail address (Settings > General).' : 'The connected WordPress user has no valid e-mail address.');
        }
        return ['source' => $source, 'address' => $address];
    }

    private static function requireTestClass(): void
    {
        self::requireActive();
        if (!class_exists('WPMailSMTP\\TestEmail\\TestEmail')) {
            throw new ToolException('This WP Mail SMTP version (' . self::version() . ') has no test e-mail service the MCP can call (needs 4.9 or newer). Update the plugin, or send the test under wp-admin > WP Mail SMTP > Tools > Email Test.');
        }
        try {
            $blocked = (bool) wp_mail_smtp()->is_blocked();
        } catch (\Throwable $e) {
            $blocked = false;
        }
        if ($blocked) {
            throw new ToolException('"Do Not Send" is on in WP Mail SMTP: no e-mail leaves the site, so a test cannot succeed. The owner switches it off under ' . MailRules::WP_ADMIN . ' > Misc.');
        }
    }

    public static function previewTest(array $args): array
    {
        self::requireTestClass();
        $recipient = self::recipient($args);
        $mailer = self::mailer();
        return [
            'summary' => sprintf('Send WP Mail SMTP\'s test e-mail to %s (%s) with the mailer "%s". This really sends one e-mail.', PrivateText::maskEmail($recipient['address']), $recipient['source'], $mailer['title']),
            'recipient' => PrivateText::maskEmail($recipient['address']),
            'mailer' => $mailer['slug'],
            'mailer_completely_configured' => $mailer['complete'],
        ];
    }

    public static function sendTest(array $args): array
    {
        self::requireTestClass();
        $recipient = self::recipient($args);
        $mailer = self::mailer();
        $failure = null;
        $capture = function ($error) use (&$failure): void {
            $failure = $error;
        };
        add_action('wp_mail_failed', $capture);
        try {
            $test = new \WPMailSMTP\TestEmail\TestEmail();
            $test->as_html(true);
            $test->send($recipient['address']);
            $sent = (bool) $test->is_successful();
        } catch (\Throwable $e) {
            $sent = false;
            $failure = new \WP_Error('exception', $e->getMessage());
        } finally {
            remove_action('wp_mail_failed', $capture);
        }
        $secrets = self::secrets();
        $secrets[] = $recipient['address'];
        $out = [
            'sent' => $sent,
            'recipient' => PrivateText::maskEmail($recipient['address']),
            'recipient_source' => $recipient['source'],
            'mailer' => $mailer['slug'],
        ];
        if ($sent) {
            $out['note'] = 'The mailer accepted the e-mail. Ask the user to check the inbox and the spam folder: accepted is not yet delivered.';
        } else {
            $message = $failure instanceof \WP_Error ? (string) $failure->get_error_message() : '';
            $out['error'] = $message !== '' ? MailRules::cleanError($message, $secrets) : 'wp_mail() returned false without a reason.';
            $last = self::lastError($secrets);
            if ($last !== null) {
                $out['last_error'] = $last;
            }
            $out['next_step'] = 'get_mail_settings lists the problems with a fix for each.';
        }
        return $out;
    }
}
