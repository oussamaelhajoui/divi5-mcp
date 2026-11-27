<?php
namespace Divi5Mcp\Mail;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\PrivateText;

/**
 * Pure rules for WP Mail SMTP (wp-mail-smtp 4.10.x): the settings the MCP may change (sender and the non-secret SMTP
 * fields), which fields of each mailer are secrets, typed validation, the guards that keep a stored SMTP password from
 * being sent to another server or without encryption, the problem list and secret redaction. The plugin keeps its
 * settings in one option, "wp_mail_smtp", as [group][key]. No WordPress functions.
 */
final class MailRules
{
    const WP_ADMIN = 'wp-admin > WP Mail SMTP > Settings';
    const ENCRYPTIONS = ['none', 'ssl', 'tls'];
    const SECRET_REMOVED = '[secret removed]';

    /** key => [option group, option key, type, what it does, recommendation] */
    const SETTINGS = [
        'from_email' => ['mail', 'from_email', 'email', 'The address e-mails are sent from.', 'An existing address on the site\'s own domain that the mail service may send for (SPF/DKIM), not a free webmail address.'],
        'from_name' => ['mail', 'from_name', 'name', 'The sender name shown in the inbox.', 'The site or company name.'],
        'from_email_force' => ['mail', 'from_email_force', 'bool', 'Uses the from address for every e-mail, also when another plugin sets its own.', 'true: one sender address that passes SPF/DKIM.'],
        'from_name_force' => ['mail', 'from_name_force', 'bool', 'Uses the from name for every e-mail, also when another plugin sets its own.', 'false, unless plugins send with odd sender names.'],
        'return_path' => ['mail', 'return_path', 'bool', 'Sets the return path (where bounces go) to the from address.', 'true, so bounce messages arrive in a mailbox that is read.'],
        'smtp_host' => ['smtp', 'host', 'host', 'SMTP server name (mailer "Other SMTP").', 'The server name the mail provider documents.'],
        'smtp_port' => ['smtp', 'port', 'port', 'SMTP port.', '587 with tls, 465 with ssl; 25 is often blocked.'],
        'smtp_encryption' => ['smtp', 'encryption', 'encryption', 'Encryption of the SMTP connection: none, ssl or tls.', 'tls (port 587) or ssl (port 465); never none with a password.'],
        'smtp_auto_tls' => ['smtp', 'autotls', 'bool', 'Switches to TLS by itself when the server offers it.', 'true.'],
        'smtp_auth' => ['smtp', 'auth', 'bool', 'Logs in on the SMTP server with user name and password.', 'true for almost every provider.'],
        'smtp_user' => ['smtp', 'user', 'user', 'SMTP user name (the password is entered by the owner in wp-admin).', 'The login the mail provider gave, often the full e-mail address.'],
    ];

    /** Argument names that are secrets or lead to one: refused with the wp-admin instruction. */
    const SECRET_NAMES = [
        'pass', 'password', 'smtp_pass', 'smtp_password', 'api_key', 'apikey', 'secret_key', 'client_id', 'client_secret',
        'access_token', 'refresh_token', 'auth_code', 'server_api_token', 'token', 'license', 'license_key', 'key', 'webhook', 'webhook_url',
    ];

    /** What this tool never changes, with the reason. */
    const NOT_SETTABLE = [
        'mailer' => 'Switching the mailer (PHP mail, Other SMTP, Gmail, SendLayer, ...) is left to the owner: the new mailer needs its own password, API key or sign-in, which only the owner can enter, and a wrong switch stops all e-mail. ' . self::WP_ADMIN . '.',
        'passwords_api_keys_oauth' => 'The SMTP password, API keys, client secrets, OAuth sign-ins and the licence key are never read or written by the MCP. The owner enters them under ' . self::WP_ADMIN . '.',
        'smtp_host_with_stored_password' => 'While an SMTP password is stored, the SMTP host cannot be changed and the encryption cannot be set to none: the stored password would go to another server or travel unencrypted. The owner changes those in wp-admin.',
        'do_not_send' => 'The "Do Not Send" switch, alerts, e-mail log, backup connection and smart routing: ' . self::WP_ADMIN . ' (some are WP Mail SMTP Pro).',
    ];

    /**
     * mailer slug => [title, [field => [secret, required]]]. Fields not listed here are treated as secrets.
     * "authorization" is not an option: it stands for a completed OAuth sign-in.
     */
    const MAILERS = [
        'mail' => ['Default (PHP mail)', []],
        'smtp' => ['Other SMTP', ['host' => [false, true], 'port' => [false, true], 'encryption' => [false, false], 'autotls' => [false, false], 'auth' => [false, false], 'user' => [false, false], 'pass' => [true, false]]],
        'sendlayer' => ['SendLayer', ['api_key' => [true, true]]],
        'smtpcom' => ['SMTP.com', ['api_key' => [true, true], 'channel' => [false, true]]],
        'sendinblue' => ['Brevo', ['api_key' => [true, true], 'domain' => [false, false]]],
        'amazonses' => ['Amazon SES', ['client_id' => [true, true], 'client_secret' => [true, true], 'region' => [false, true]]],
        'gmail' => ['Google / Gmail', ['client_id' => [true, true], 'client_secret' => [true, true], 'authorization' => [true, true]]],
        'mailgun' => ['Mailgun', ['api_key' => [true, true], 'domain' => [false, true], 'region' => [false, false]]],
        'mailjet' => ['Mailjet', ['api_key' => [true, true], 'secret_key' => [true, true]]],
        'mailersend' => ['MailerSend', ['api_key' => [true, true], 'has_pro_plan' => [false, false]]],
        'mandrill' => ['Mandrill', ['api_key' => [true, true]]],
        'outlook' => ['Microsoft 365 / Outlook', ['client_id' => [true, true], 'client_secret' => [true, true], 'authorization' => [true, true]]],
        'postmark' => ['Postmark', ['server_api_token' => [true, true], 'message_stream' => [false, false]]],
        'resend' => ['Resend', ['api_key' => [true, true]]],
        'sendgrid' => ['SendGrid', ['api_key' => [true, true], 'domain' => [false, false]]],
        'sparkpost' => ['SparkPost', ['api_key' => [true, true], 'region' => [false, false]]],
        'zoho' => ['Zoho Mail', ['domain' => [false, true], 'client_id' => [true, true], 'client_secret' => [true, true], 'authorization' => [true, true]]],
        'elasticemail' => ['Elastic Email', ['api_key' => [true, true]]],
        'smtp2go' => ['SMTP2GO', ['api_key' => [true, true]]],
        'pepipost' => ['Pepipost SMTP', ['host' => [false, true], 'port' => [false, true], 'encryption' => [false, false], 'auth' => [false, false], 'user' => [false, false], 'pass' => [true, false]]],
        'pepipostapi' => ['Pepipost API', ['api_key' => [true, true]]],
    ];

    /** @return string[] */
    public static function settableKeys(): array
    {
        return array_keys(self::SETTINGS);
    }

    /** Whether an option key holds a secret. Unknown keys count as secrets. */
    public static function isSecretField(string $mailer, string $field): bool
    {
        $fields = self::MAILERS[$mailer][1] ?? [];
        return !isset($fields[$field]) || $fields[$field][0];
    }

    /**
     * Typed validation of {setting: value}.
     *
     * @param mixed $changes
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function validateChanges($changes): array
    {
        if (is_object($changes)) {
            $changes = get_object_vars($changes);
        }
        if (!is_array($changes) || $changes === []) {
            throw new ToolException('"changes" must be an object {setting: value}. Settable: ' . implode(', ', self::settableKeys()) . '.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = is_string($key) ? $key : (string) $key;
            $lower = strtolower($key);
            if (!isset(self::SETTINGS[$key])) {
                if (in_array($lower, self::SECRET_NAMES, true) || preg_match('/pass|secret|token|api_?key|licen[cs]e/', $lower)) {
                    throw new ToolException(sprintf('"%s" is a secret. This tool never accepts or returns passwords, API keys, client secrets, tokens or licence keys: the owner enters them under %s. Nothing was changed.', $key, self::WP_ADMIN));
                }
                if ($lower === 'mailer' || $lower === 'mail_mailer') {
                    throw new ToolException('Refused, nothing was changed: ' . self::NOT_SETTABLE['mailer']);
                }
                throw new ToolException(sprintf('Unknown setting "%s". Settable: %s. Nothing was changed.', $key, implode(', ', self::settableKeys())));
            }
            $out[$key] = self::validateValue($key, $value);
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return mixed
     * @throws ToolException
     */
    public static function validateValue(string $key, $value)
    {
        $type = self::SETTINGS[$key][2];
        switch ($type) {
            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                if ($value === 'true' || $value === 'false') {
                    return $value === 'true';
                }
                throw new ToolException(sprintf('%s must be true or false.', $key));
            case 'email':
                if (!is_string($value) || strlen($value) > 254 || preg_match('/[\s<>]/', trim($value)) || filter_var(trim($value), FILTER_VALIDATE_EMAIL) === false) {
                    throw new ToolException(sprintf('%s must be one valid e-mail address (no name, no brackets).', $key));
                }
                return trim($value);
            case 'name':
                if (!is_string($value)) {
                    throw new ToolException(sprintf('%s must be text.', $key));
                }
                if (preg_match('/[\x00-\x08\x0A-\x1F\x7F<>]/', $value)) {
                    throw new ToolException(sprintf('%s may not contain line breaks, control characters, < or >.', $key));
                }
                $name = trim((string) preg_replace('/\s+/u', ' ', $value));
                if ($name === '' || strlen($name) > 150) {
                    throw new ToolException(sprintf('%s must be 1 to 150 characters.', $key));
                }
                return $name;
            case 'host':
                if (!is_string($value) || !self::isHost(trim($value))) {
                    throw new ToolException(sprintf('%s must be a server name such as smtp.example.com or an IP address (no protocol, no port, no path).', $key));
                }
                return strtolower(trim($value));
            case 'port':
                if (is_string($value) && preg_match('/^[0-9]{1,5}$/', $value)) {
                    $value = (int) $value;
                }
                if (!is_int($value) || $value < 1 || $value > 65535) {
                    throw new ToolException(sprintf('%s must be a number from 1 to 65535.', $key));
                }
                return $value;
            case 'encryption':
                if (!is_string($value) || !in_array($value, self::ENCRYPTIONS, true)) {
                    throw new ToolException(sprintf('%s must be one of: %s.', $key, implode(', ', self::ENCRYPTIONS)));
                }
                return $value;
            default: // user
                if (!is_string($value) || strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                    throw new ToolException(sprintf('%s must be text of at most 255 characters without line breaks.', $key));
                }
                return trim($value);
        }
    }

    /**
     * A value from a snapshot: like validateValue(), and also the plugin's empty defaults (no host, port 0, no name).
     *
     * @param mixed $value
     * @return mixed
     * @throws ToolException
     */
    public static function restoreValue(string $key, $value)
    {
        $type = self::SETTINGS[$key][2];
        if (($type === 'host' && $value === '') || ($type === 'port' && $value === 0) || ($type === 'name' && $value === '')) {
            return $value;
        }
        return self::validateValue($key, $value);
    }

    public static function isHost(string $host): bool
    {
        if ($host === '' || strlen($host) > 253) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return (bool) preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*$/', $host)
            && !preg_match('/^[0-9.]+$/', $host);
    }

    /**
     * A stored value in the type the tools use.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function readValue(string $key, $value)
    {
        switch (self::SETTINGS[$key][2]) {
            case 'bool':
                return $value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'on' || $value === 'yes';
            case 'port':
                return is_numeric($value) ? (int) $value : 0;
            case 'encryption':
                return is_string($value) && in_array($value, ['ssl', 'tls'], true) ? $value : 'none';
            default:
                return is_scalar($value) ? (string) $value : '';
        }
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $wanted
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $current, array $wanted): array
    {
        $out = [];
        foreach ($wanted as $key => $value) {
            if (!array_key_exists($key, $current) || $current[$key] !== $value) {
                $out[$key] = ['from' => $current[$key] ?? null, 'to' => $value];
            }
        }
        return $out;
    }

    /**
     * Why a change is refused because of a stored SMTP password; [] when it is fine.
     *
     * @param array<string, mixed> $current every setting
     * @param array<string, array{from: mixed, to: mixed}> $diff
     * @return string[]
     */
    public static function passwordGuards(array $current, array $diff, bool $passwordStored): array
    {
        if (!$passwordStored) {
            return [];
        }
        $out = [];
        if (isset($diff['smtp_host'])) {
            $out[] = 'smtp_host: an SMTP password is stored, and with another host that password would be sent to the new server. The owner changes the host (and enters the password again) under ' . self::WP_ADMIN;
        }
        $after = $current;
        foreach ($diff as $key => $change) {
            $after[$key] = $change['to'];
        }
        $weaker = (isset($diff['smtp_encryption']) && $diff['smtp_encryption']['to'] === 'none')
            || (isset($diff['smtp_auto_tls']) && $diff['smtp_auto_tls']['to'] === false && ($after['smtp_encryption'] ?? 'none') === 'none');
        if ($weaker) {
            $out[] = (isset($diff['smtp_encryption']) ? 'smtp_encryption' : 'smtp_auto_tls') . ': an SMTP password is stored, and without encryption it would travel in plain text. Keep ssl or tls; the owner can change this under ' . self::WP_ADMIN;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $values
     * @param string[] $locked
     */
    public static function hash(array $values, array $locked = []): string
    {
        ksort($values);
        sort($locked);
        return substr(sha1((string) json_encode([$values, array_values($locked)])), 0, 16);
    }

    /**
     * @param array<string, mixed> $values
     * @param string[] $locked keys set by a constant in wp-config.php
     * @return array<string, array<string, mixed>>
     */
    public static function describe(array $values, array $locked, bool $passwordStored): array
    {
        $out = [];
        foreach (self::SETTINGS as $key => $def) {
            $isLocked = in_array($key, $locked, true);
            $entry = [
                'value' => $values[$key] ?? null,
                'what' => $def[3],
                'recommended' => $def[4],
                'settable' => !$isLocked,
            ];
            if ($isLocked) {
                $entry['locked'] = 'Set by a constant in wp-config.php (WPMS_ON is true); the value in the database is ignored and this tool does not write it.';
            } elseif ($key === 'smtp_host' && $passwordStored) {
                $entry['settable'] = false;
                $entry['locked'] = self::NOT_SETTABLE['smtp_host_with_stored_password'];
            }
            $out[$key] = $entry;
        }
        return $out;
    }

    /**
     * Per field of the active mailer: configured yes/no; the value only for fields that are not secrets.
     *
     * @param array<string, mixed> $group the mailer's option group (effective values)
     * @return array<string, array<string, mixed>>
     */
    public static function fieldReport(string $mailer, array $group, bool $authorized = false): array
    {
        $out = [];
        foreach (self::MAILERS[$mailer][1] ?? [] as $field => $def) {
            if ($field === 'authorization') {
                $out[$field] = ['configured' => $authorized, 'required' => true, 'secret' => true];
                continue;
            }
            $value = $group[$field] ?? null;
            $configured = !($value === null || $value === '' || $value === [] || $value === false || $value === 0);
            if (is_bool($value)) {
                $configured = true; // a switch always has a value
            }
            $entry = ['configured' => $configured, 'required' => $def[1], 'secret' => $def[0]];
            if ($field === 'pass') {
                $entry['required'] = !empty($group['auth']);
            }
            if (!$def[0]) {
                $entry['value'] = is_scalar($value) ? $value : null;
            }
            $out[$field] = $entry;
        }
        return $out;
    }

    /** Whether the from domain is the site's domain or a parent/child of it ("www." ignored). */
    public static function fromMatchesSite(string $fromDomain, string $siteHost): bool
    {
        $from = strtolower(trim($fromDomain, " ."));
        $site = strtolower(trim((string) preg_replace('/:\d+$/', '', $siteHost), " ."));
        $site = strpos($site, 'www.') === 0 ? substr($site, 4) : $site;
        if ($from === '' || $site === '') {
            return false;
        }
        return $from === $site
            || substr($site, -strlen('.' . $from)) === '.' . $from
            || substr($from, -strlen('.' . $site)) === '.' . $site;
    }

    /**
     * The problem list of get_mail_settings.
     *
     * @param array{mailer: string, complete: ?bool, missing: string[], values: array<string, mixed>, site_host: string,
     *     password_stored: bool, do_not_send: bool, domain_check: ?array, last_error: ?array} $facts
     * @return array<int, array{id: string, severity: string, problem: string, fix: string}>
     */
    public static function problems(array $facts): array
    {
        $out = [];
        $add = function (string $id, string $severity, string $problem, string $fix) use (&$out): void {
            $out[] = ['id' => $id, 'severity' => $severity, 'problem' => $problem, 'fix' => $fix];
        };
        $mailer = $facts['mailer'];
        $values = $facts['values'];
        if (!empty($facts['do_not_send'])) {
            $add('do_not_send', 'high', '"Do Not Send" is on: WP Mail SMTP blocks every e-mail of the site.', 'The owner switches it off under ' . self::WP_ADMIN . ' > Misc, unless it is on on purpose (staging site).');
        }
        if ($mailer === 'mail') {
            $add('default_php_mailer', 'high', 'The mailer is the default PHP mailer: e-mails leave through the web server without authentication and often land in spam or are dropped.', 'The owner chooses a mail service (SMTP of the mailbox provider, or a transactional service) under ' . self::WP_ADMIN . ' and enters its password or API key there. With "Other SMTP" this tool can fill in host, port, encryption and user name first.');
        } elseif ($facts['complete'] === false) {
            $add('mailer_incomplete', 'high', 'The mailer "' . $mailer . '" is not completely configured' . ($facts['missing'] !== [] ? ' (missing: ' . implode(', ', $facts['missing']) . ')' : '') . ', so e-mails fail.', 'Secrets and sign-ins: the owner, under ' . self::WP_ADMIN . '. Host, port, encryption and user name of "Other SMTP": set_mail_settings.');
        }
        $fromDomain = PrivateText::emailDomain((string) ($values['from_email'] ?? ''));
        if ($fromDomain === '') {
            $add('from_email_missing', 'high', 'No valid from address is set.', 'set_mail_settings {"changes": {"from_email": "..."}} with an existing address on the site\'s domain.');
        } elseif (!self::fromMatchesSite($fromDomain, (string) $facts['site_host'])) {
            $add('from_domain_differs', 'medium', 'The from address is on another domain than the site (' . $fromDomain . ' instead of ' . $facts['site_host'] . '). Receivers check SPF/DKIM of the from domain; a free webmail domain usually fails.', 'Use an address on the site\'s domain, or make sure the from domain\'s DNS allows the mail service (SPF, DKIM).');
        }
        if (empty($values['from_email_force']) && $mailer !== 'mail') {
            $add('from_email_not_forced', 'low', 'Other plugins can send with their own from address, which the mail service may refuse.', 'set_mail_settings {"changes": {"from_email_force": true}}.');
        }
        if ($mailer === 'smtp') {
            $enc = (string) ($values['smtp_encryption'] ?? 'none');
            $port = (int) ($values['smtp_port'] ?? 0);
            if (!empty($values['smtp_auth'])) {
                if (empty($facts['password_stored'])) {
                    $add('smtp_password_missing', 'high', 'SMTP authentication is on but no password is stored.', 'The owner enters the SMTP password under ' . self::WP_ADMIN . '.');
                }
                if ((string) ($values['smtp_user'] ?? '') === '') {
                    $add('smtp_user_missing', 'high', 'SMTP authentication is on but the user name is empty.', 'set_mail_settings {"changes": {"smtp_user": "..."}}.');
                }
                if ($enc === 'none' && empty($values['smtp_auto_tls'])) {
                    $add('smtp_unencrypted', 'high', 'The SMTP login is sent without encryption.', 'set_mail_settings {"changes": {"smtp_encryption": "tls", "smtp_port": 587}} (or ssl with 465), as the provider documents.');
                }
            }
            if (($port === 465 && $enc === 'tls') || ($port === 587 && $enc === 'ssl')) {
                $add('smtp_port_encryption_mismatch', 'medium', 'Port ' . $port . ' with encryption "' . $enc . '" is an unusual pair (465 goes with ssl, 587 with tls).', 'Check the provider\'s documentation and correct it with set_mail_settings.');
            }
        }
        $check = $facts['domain_check'] ?? null;
        if ($mailer !== 'mail') {
            if (!is_array($check) || ($check['state'] ?? 'unknown') === 'unknown') {
                $add('no_dns_check_result', 'low', 'No SPF/DKIM/DMARC result is stored: WP Mail SMTP has not checked the sending domain yet.', 'The owner sends a test e-mail under wp-admin > WP Mail SMTP > Tools > Email Test; the plugin then checks the DNS records and this tool shows the result. send_test_email only sends, it does not run that check.');
            } elseif (($check['state'] ?? '') === 'issues') {
                $add('dns_check_issues', 'medium', 'WP Mail SMTP\'s domain check found SPF, DKIM or DMARC issues (see domain_check.checks).', 'Correct the DNS records at the domain\'s DNS provider as the checks describe, then let the owner repeat the test e-mail in wp-admin.');
            }
        }
        if (is_array($facts['last_error'] ?? null)) {
            $add('last_send_failed', 'high', 'The last e-mail failed (see last_error).', 'Fix what the error names, then send_test_email. The plugin clears the error after the next successful send.');
        }
        return $out;
    }

    /**
     * Replaces every known secret value (6 characters or longer) in a text.
     *
     * @param string[] $secrets
     */
    public static function redact(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 6 && strpos($text, $secret) !== false) {
                $text = str_replace($secret, self::SECRET_REMOVED, $text);
            }
        }
        return $text;
    }

    /**
     * Every string in a nested option value (for the list of secrets to redact).
     *
     * @param mixed $value
     * @return string[]
     */
    public static function strings($value): array
    {
        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }
        if (is_int($value) || is_float($value)) {
            return [];
        }
        $out = [];
        if (is_array($value) || is_object($value)) {
            foreach ((array) $value as $item) {
                foreach (self::strings($item) as $string) {
                    $out[] = $string;
                }
            }
        }
        return $out;
    }

    /** An error text of the plugin, safe to return: plain text, no addresses, no secrets, cut to 500 bytes. */
    public static function cleanError(string $text, array $secrets = []): string
    {
        return PrivateText::stripEmails(PrivateText::plain(self::redact($text, $secrets), 500));
    }
}
