<?php
namespace Divi5Mcp\SiteGround;

use Divi5Mcp\Mcp\ToolException;

/**
 * Pure rules for SiteGround Security Optimizer (sg-security 1.7.x):
 * the settings, what they do, what is recommended, which ones the AI may change (never anything that can lock the owner
 * out or that the AI's own access depends on), typed validation, hash and the overlap with this plugin's hardening
 * switches. Options are stored as "sg_security_<key>". No WordPress functions.
 */
final class SecurityRules
{
    const PREFIX = 'sg_security_';
    const LOGIN_ATTEMPTS = [5, 10];
    const WP_ADMIN = 'wp-admin > Security Optimizer';

    /**
     * key => [group, type (bool|attempts|state), settable, what, recommended (null = leave), reason, risk, lockout_risk]
     */
    const SETTINGS = [
        'lock_system_folders' => ['site_security', 'bool', true, 'Blocks direct execution of PHP files in wp-content, wp-includes and uploads (.htaccess files).', 1, 'Stops uploaded or injected PHP from running; Divi does not call PHP files there directly.', SpeedRules::TEST_AFTER, false],
        'wp_remove_version' => ['site_security', 'bool', true, 'Removes the WordPress version from the page source.', 1, 'Hides the version from scanners.', SpeedRules::SAFE, false],
        'disable_file_edit' => ['site_security', 'bool', true, 'Removes the theme and plugin file editors from wp-admin.', 1, 'A stolen admin login cannot edit PHP files; updates still work.', SpeedRules::SAFE, false],
        'disable_xml_rpc' => ['site_security', 'bool', true, 'Blocks xmlrpc.php in .htaccess.', 1, 'Common brute-force target; breaks the WordPress mobile app and Jetpack (this MCP uses the REST API, not XML-RPC).', SpeedRules::TEST_AFTER, false],
        'disable_feed' => ['site_security', 'bool', true, 'Switches off the RSS and Atom feeds.', 0, 'Keep feeds when the site has a blog or news (readers, SEO tools); switch off only on a site without posts.', SpeedRules::TEST_AFTER, false],
        'xss_protection' => ['site_security', 'bool', true, 'Sends the X-Content-Type-Options and X-XSS-Protection headers.', 1, 'Harmless extra headers.', SpeedRules::SAFE, false],
        'rest_user_enumeration' => ['site_security', 'bool', true, 'Refuses /wp-json/wp/v2/users to logged-out visitors.', 1, 'Hides login names; logged-in users and application passwords (this MCP) are not affected.', SpeedRules::SAFE, false],
        'delete_readme' => ['site_security', 'bool', false, 'Deletes readme.html after every WordPress update.', 1, 'Minor; switch it in ' . self::WP_ADMIN . ' yourself.', SpeedRules::SAFE, false],
        'disable_usernames' => ['login_security', 'bool', true, 'Refuses common login names ("admin", "administrator" ...) for NEW accounts.', 1, 'Existing accounts can still log in; it only blocks creating such names.', SpeedRules::SAFE, false],
        'login_attempts' => ['login_security', 'attempts', true, 'Blocks the login page for an IP after this many failed logins (the MCP sets 5 or 10 only; never lower or off).', 5, 'Stops password guessing; a person who mistypes 5 times waits before trying again. Application passwords (this MCP) are not counted.', SpeedRules::TEST_AFTER, true],
        'sg2fa' => ['login_security', 'bool', false, 'Two-factor authentication for administrators and editors.', 1, 'Strongly recommended, but the owner must set it up on their own phone: ' . self::WP_ADMIN . ' > Login Security.', SpeedRules::TEST_AFTER, true],
        'custom_login_url' => ['login_security', 'state', false, 'Moves wp-login.php to a secret address (shown here only as on/off).', null, 'Only the owner can choose and remember the address: ' . self::WP_ADMIN . ' > Login Security.', SpeedRules::TEST_AFTER, true],
        'login_access' => ['login_security', 'state', false, 'Allows wp-login.php only from listed IP addresses (shown here only as a count).', null, 'Wrong addresses lock everyone out: ' . self::WP_ADMIN . ' > Login Security.', SpeedRules::TEST_AFTER, true],
        'disable_activity_log' => ['activity', 'bool', false, 'Switches the activity log off.', 0, 'Keep the log: it shows logins and changes.', SpeedRules::SAFE, false],
    ];

    /** Requested names that are refused with the wp-admin instruction (settings and one-off actions). */
    const DO_IN_WP_ADMIN = [
        'sg2fa' => 'two-factor authentication',
        'two_factor' => 'two-factor authentication',
        'custom_login_url' => 'the custom login URL',
        'login_url' => 'the custom login URL',
        'login_type' => 'the custom login URL',
        'login_access' => 'login access by IP address',
        'force_password_reset' => 'forcing a password reset for all users',
        'logout_users' => 'logging out all users',
        'logout_all_users' => 'logging out all users',
    ];

    /** sg-security setting => this plugin's hardening switch that does the same. */
    const HARDENING_OVERLAP = [
        'disable_xml_rpc' => 'disable_xmlrpc',
        'wp_remove_version' => 'hide_version',
        'disable_file_edit' => 'disable_file_editor',
        'rest_user_enumeration' => 'hide_rest_users',
    ];

    /** @return string[] */
    public static function settableKeys(): array
    {
        $out = [];
        foreach (self::SETTINGS as $key => $def) {
            if ($def[2]) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /**
     * @param mixed $changes
     * @return array<string, int>
     * @throws ToolException
     */
    public static function validateChanges($changes): array
    {
        if (is_object($changes)) {
            $changes = get_object_vars($changes);
        }
        if (!is_array($changes) || $changes === [] || array_values($changes) === $changes) {
            throw new ToolException('"changes" must be a non-empty object {setting: value}. Settable: ' . implode(', ', self::settableKeys()) . '.');
        }
        $refused = [];
        foreach (array_keys($changes) as $key) {
            if (isset(self::DO_IN_WP_ADMIN[$key])) {
                $refused[] = self::DO_IN_WP_ADMIN[$key];
            }
        }
        if ($refused !== []) {
            throw new ToolException(sprintf(
                'Refused, nothing was changed: %s cannot be changed through the MCP, because it can lock the owner out or cut off this connection. Ask the owner to do it in %s > Login Security themselves (and to keep the backup codes / new address safe).',
                implode(', ', array_unique($refused)),
                self::WP_ADMIN
            ));
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset(self::SETTINGS[$key])) {
                throw new ToolException(sprintf('Unknown Security Optimizer setting "%s". Settable: %s.', $key, implode(', ', self::settableKeys())));
            }
            if (!self::SETTINGS[$key][2]) {
                throw new ToolException(sprintf('"%s" cannot be changed through the MCP: %s', $key, self::SETTINGS[$key][5]));
            }
            if (self::SETTINGS[$key][1] === 'attempts') {
                if (!is_int($value) || !in_array($value, self::LOGIN_ATTEMPTS, true)) {
                    throw new ToolException('"login_attempts" must be 5 or 10 (never lower, never off through the MCP: the owner changes that in ' . self::WP_ADMIN . ' > Login Security).');
                }
                $out[$key] = $value;
            } elseif ($value === true || $value === 1 || $value === '1') {
                $out[$key] = 1;
            } elseif ($value === false || $value === 0 || $value === '0') {
                $out[$key] = 0;
            } else {
                throw new ToolException(sprintf('"%s" must be true or false (or 1/0).', $key));
            }
        }
        return $out;
    }

    /** Dry-run / report warning for a change that can lock people out, or null. */
    public static function lockoutWarning(string $key, int $value): ?string
    {
        if ($key === 'login_attempts') {
            return sprintf('login_attempts = %d: wrong logins from one IP address get that address BLOCKED after %d tries (the owner, an editor or a customer who forgets a password is locked out for a while; application passwords such as this MCP are not counted). Tell the owner before it is switched on.', $value, $value);
        }
        return null;
    }

    /** @param mixed $value raw option value @return mixed */
    public static function readValue(string $key, $value)
    {
        $type = self::SETTINGS[$key][1];
        if ($type === 'bool') {
            return 1 === (int) (is_scalar($value) ? $value : 0) ? 1 : 0;
        }
        if ($type === 'attempts') {
            return is_numeric($value) ? (int) $value : 0;
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, int> $wanted
     * @return array<string, array{from: mixed, to: int}>
     */
    public static function diff(array $current, array $wanted): array
    {
        return SpeedRules::diff($current, $wanted);
    }

    /** @param array<string, mixed> $values */
    public static function hash(array $values): string
    {
        return SpeedRules::hash($values, []);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, array<string, array>>
     */
    public static function describe(array $values): array
    {
        $out = ['site_security' => [], 'login_security' => [], 'activity' => []];
        foreach (self::SETTINGS as $key => $def) {
            $entry = [
                'value' => array_key_exists($key, $values) ? $values[$key] : null,
                'what' => $def[3],
                'recommended' => ['value' => $def[4], 'reason' => $def[5]],
                'risk' => $def[6],
                'lockout_risk' => $def[7],
                'settable' => $def[2],
            ];
            if (!$def[2]) {
                $entry['note'] = 'Not changed through the MCP: do it in ' . self::WP_ADMIN . ' yourself.';
            }
            $out[$def[0]][$key] = $entry;
        }
        return $out;
    }

    /**
     * Hardening switches that SiteGround Security already enforces.
     *
     * @param array<string, mixed> $values sg-security values
     * @return array<string, bool> hardening id => true
     */
    public static function enforcedHardening(array $values): array
    {
        $out = [];
        foreach (self::HARDENING_OVERLAP as $key => $hardening) {
            if (($values[$key] ?? 0) === 1) {
                $out[$hardening] = true;
            }
        }
        return $out;
    }
}
