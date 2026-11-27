<?php
namespace Divi5Mcp\Wordfence;

use Divi5Mcp\Mcp\ToolException;

/**
 * Pure rules for the Wordfence settings that block people or let them in (Wordfence 9.1.x).
 *
 * Three classes, decided per setting:
 * - TIGHTEN: may only be made stricter, with tighten_wordfence_protection (dangerous, two-step confirmation), within
 *   floors that keep a real user from being locked out by one mistake. Never loosened or switched off.
 * - OWNER_ONLY: never changed through the MCP (two-factor login, who is blocked or allowlisted, how visitor addresses
 *   are detected, alert recipients, the licence key, what the scan skips ...).
 * - Everything in SettingsRules: ordinary settings, changed with set_wordfence_settings.
 *
 * No WordPress functions.
 */
final class ProtectionRules
{
    const ON = 'on';
    const LADDER = 'ladder';
    const DOWN = 'down';
    const UP = 'up';
    const RATE = 'rate';

    const UNLIMITED = 'DISABLED';
    const ALL_OPTIONS = 'wp-admin > Wordfence > All Options';

    const FAILURES = [200, 100, 50, 40, 30, 20, 10, 9, 8, 7, 6, 5];
    const MINUTES = [5, 10, 30, 60, 120, 240, 360, 720, 1440];
    /** Wordfence's own screen warns below 120 page views and below 60 not-found pages per minute. */
    const VIEWS = [1920, 960, 480, 240, 120];
    const NOT_FOUND = [1920, 960, 480, 240, 120, 60];

    /**
     * key => [area, kind, values, what, warning]
     * ON: only true. LADDER: [[loosest ... strictest], [values the MCP may set]]. DOWN / RATE: a lower number is
     * stricter. UP: a higher number is stricter. The lists are the values Wordfence's own screen offers, cut at the floor.
     */
    const TIGHTEN = [
        'wafStatus' => ['firewall', self::LADDER, [['disabled', 'learning-mode', 'enabled'], ['enabled']], 'Firewall mode: disabled, learning-mode (records what the site does and blocks nothing) or enabled (blocks attacks).', 'An enabled firewall can block real requests it takes for attacks: saving a page with scripts or unusual HTML in the Divi builder, form submissions, and calls of this MCP that carry such content. Wordfence normally learns for a week first; enabling it earlier raises that risk. What gets blocked wrongly is allowlisted by the owner in wp-admin > Wordfence > Firewall.'],
        'loginSecurityEnabled' => ['brute_force', self::ON, null, 'Brute force protection: locks an address out after too many failed logins.', 'Anyone who mistypes a password too often is locked out for the lockout time, the owner included.'],
        'loginSec_maxFailures' => ['brute_force', self::DOWN, self::FAILURES, 'Failed logins before an address is locked out.', 'A lower number locks out real users who mistype sooner; shops and membership sites notice first. The MCP never sets less than 5.'],
        'loginSec_maxForgotPasswd' => ['brute_force', self::DOWN, self::FAILURES, 'Lost-password requests before an address is locked out.', 'A lower number locks out real users who ask for a new password several times. The MCP never sets less than 5.'],
        'loginSec_countFailMins' => ['brute_force', self::UP, self::MINUTES, 'Minutes over which failed logins are counted.', 'A longer period also counts old mistakes, so real users reach the limit sooner.'],
        'loginSec_lockoutMins' => ['brute_force', self::UP, self::MINUTES, 'Minutes a locked-out address stays locked out.', 'A locked-out user (the owner too) waits this long, or the owner unblocks the address in wp-admin > Wordfence > Firewall > Blocking. The MCP never sets more than one day.'],
        'loginSec_strongPasswds_enabled' => ['brute_force', self::ON, null, 'Demands a strong password when a password is set.', 'Users must pick a stronger password the next time they change it.'],
        'loginSec_strongPasswds' => ['brute_force', self::LADDER, [['pubs', 'all'], ['all']], 'Who must use a strong password: pubs (administrators and publishers) or all.', 'Customers and subscribers must pick a strong password too.'],
        'loginSec_breachPasswds_enabled' => ['brute_force', self::ON, null, 'Refuses logins with a password that is known from data breaches.', 'An administrator whose password is on a breach list cannot log in until the password is reset by e-mail.'],
        'loginSec_breachPasswds' => ['brute_force', self::LADDER, [['admins', 'pubs'], ['pubs']], 'For whom breached passwords are refused: admins, or pubs (everyone who can publish).', 'Editors and authors with a breached password cannot log in until they reset it by e-mail.'],
        'loginSec_maskLoginErrors' => ['brute_force', self::ON, null, 'Login errors do not say whether the user name exists.', 'Users no longer see whether the name or the password was wrong.'],
        'loginSec_blockAdminReg' => ['brute_force', self::ON, null, 'Refuses registering the user name "admin".', 'Existing accounts are not affected.'],
        'loginSec_disableAuthorScan' => ['brute_force', self::ON, null, 'Hides user names from ?author=N, the REST user list, oEmbed and the user sitemap for logged-out visitors.', 'A public front end that lists authors through the REST API stops working for logged-out visitors. Same effect as the hardening switches hide_rest_users, block_author_enumeration and hide_user_sitemap; use one of the two.'],
        'loginSec_disableOEmbedAuthor' => ['brute_force', self::ON, null, 'Removes the author from oEmbed answers.', 'Embeds of this site on other sites no longer show the author.'],
        'other_WFNet' => ['brute_force', self::ON, null, 'Takes part in the Wordfence network: addresses that attack other sites are blocked here too.', 'Addresses of attackers on this site are sent to Wordfence.'],
        'firewallEnabled' => ['rate_limiting', self::ON, null, 'Rate limiting and advanced blocking.', 'Switches on the rate limits and the blocking rules the owner made; visitors and crawlers over a limit are slowed down or blocked.'],
        'autoBlockScanners' => ['rate_limiting', self::ON, null, 'Blocks addresses that probe for vulnerabilities at once.', 'A security scanner the owner runs against the site is blocked too.'],
        'maxGlobalRequests' => ['rate_limiting', self::RATE, self::VIEWS, 'Requests per minute from one address before it is throttled or blocked (DISABLED = no limit).', 'Applies to everyone, logged-in editors and this MCP included, and building a page makes many requests: too low a limit slows or blocks real work. The MCP never sets less than 120 per minute and never changes whether a limit throttles or blocks.'],
        'maxRequestsCrawlers' => ['rate_limiting', self::RATE, self::VIEWS, 'Page views per minute of one crawler.', 'Search engine crawlers over the limit are slowed down or blocked, which can hurt indexing (verified Google crawlers are exempt by default).'],
        'max404Crawlers' => ['rate_limiting', self::RATE, self::NOT_FOUND, '"Not found" pages per minute of one crawler.', 'On a site with many broken links, crawlers reach this limit.'],
        'maxRequestsHumans' => ['rate_limiting', self::RATE, self::VIEWS, 'Page views per minute of one visitor.', 'An office or school shares one address: many people there look like one fast visitor.'],
        'max404Humans' => ['rate_limiting', self::RATE, self::NOT_FOUND, '"Not found" pages per minute of one visitor.', 'A page with many missing images or files makes real visitors reach this limit.'],
        'disableCodeExecutionUploads' => ['general', self::ON, null, 'Stops PHP files in the uploads folder from running (a rule in wp-content/uploads/.htaccess).', 'A plugin that runs PHP from the uploads folder stops working (rare). Works on Apache and LiteSpeed only.'],
        'other_hideWPVersion' => ['general', self::ON, null, 'Hides the WordPress version (generator tag off, readme.html renamed).', 'Same effect as the hardening switch hide_version; use one of the two.'],
    ];

    /** key => [area, what it is, why the owner does it]. Never changed through the MCP. */
    const OWNER_ONLY = [
        // firewall
        'learningModeGracePeriod' => ['firewall', 'the end date of learning mode', 'learning mode lets attacks through'],
        'learningModeGracePeriodEnabled' => ['firewall', 'the automatic end of learning mode', 'learning mode lets attacks through'],
        'wafRules' => ['firewall', 'switching single firewall rules on or off', 'a rule that is off stops nothing'],
        'whitelistedURLParams' => ['firewall', 'the allowlisted URLs and parameters of the firewall', 'an allowlisted address is not checked any more'],
        'disableWAFBlacklistBlocking' => ['firewall', 'the real-time IP blocklist (Premium)', 'switching it off lets known attackers in'],
        'disableWAFIPBlocking' => ['firewall', 'delaying IP and country blocking until WordPress has loaded', 'it weakens blocking'],
        'avoid_php_input' => ['firewall', 'a firewall compatibility switch', 'it changes what the firewall can inspect'],
        'ajaxWatcherDisabled_front' => ['firewall', 'the front-end monitor for blocked background requests', 'it is part of how the firewall reports false alarms'],
        'ajaxWatcherDisabled_admin' => ['firewall', 'the wp-admin monitor for blocked background requests', 'it is part of how the firewall reports false alarms'],
        // brute force and login
        'loginSec_lockInvalidUsers' => ['brute_force', 'locking out at once on an unknown user name', 'one typo in the user name locks the owner out'],
        'loginSec_userBlacklist' => ['brute_force', 'the user names that are blocked at once', 'it decides who can log in'],
        'loginSec_disableApplicationPasswords' => ['brute_force', 'whether WordPress application passwords are allowed', 'it decides who can log in, and switching them off cuts this MCP connection'],
        'loginSec_requireAdminTwoFactor' => ['login_security', 'two-factor login', 'only the owner can set up and keep the second factor'],
        'loginSec_enableSeparateTwoFactor' => ['login_security', 'two-factor login', 'only the owner can set up and keep the second factor'],
        'allowLegacy2FA' => ['login_security', 'two-factor login', 'only the owner can set up and keep the second factor'],
        // rate limiting and blocking
        'maxGlobalRequests_action' => ['rate_limiting', 'whether that limit throttles or blocks', 'blocking instead of slowing down locks real visitors out'],
        'maxRequestsCrawlers_action' => ['rate_limiting', 'whether that limit throttles or blocks', 'blocking instead of slowing down locks crawlers out'],
        'max404Crawlers_action' => ['rate_limiting', 'whether that limit throttles or blocks', 'blocking instead of slowing down locks crawlers out'],
        'maxRequestsHumans_action' => ['rate_limiting', 'whether that limit throttles or blocks', 'blocking instead of slowing down locks real visitors out'],
        'max404Humans_action' => ['rate_limiting', 'whether that limit throttles or blocks', 'blocking instead of slowing down locks real visitors out'],
        'blockedTime' => ['rate_limiting', 'how long an address stays blocked', 'a long block keeps a wrongly blocked user out'],
        'neverBlockBG' => ['rate_limiting', 'how Google\'s crawlers are treated', 'a wrong choice blocks Google or lets fake crawlers through'],
        'allowed404s' => ['rate_limiting', 'the addresses that do not count as "not found"', 'it loosens rate limiting'],
        'bannedURLs' => ['blocking', 'the addresses that block a visitor at once', 'a wrong pattern blocks real visitors'],
        'whitelisted' => ['blocking', 'the allowlisted IP addresses', 'an allowlisted address passes every check'],
        'whitelistedServices' => ['blocking', 'the allowlisted services', 'an allowlisted service passes every check'],
        'other_blockBadPOST' => ['blocking', 'blocking form posts without browser headers', 'it blocks tools and services that post to the site'],
        'cbl_countries' => ['blocking', 'country blocking (Premium)', 'it blocks whole countries, the owner abroad included'],
        'cbl_action' => ['blocking', 'country blocking (Premium)', 'it blocks whole countries, the owner abroad included'],
        'cbl_loggedInBlocked' => ['blocking', 'country blocking (Premium)', 'it blocks whole countries, the owner abroad included'],
        'cbl_loginFormBlocked' => ['blocking', 'country blocking (Premium)', 'it blocks whole countries, the owner abroad included'],
        'cbl_restOfSiteBlocked' => ['blocking', 'country blocking (Premium)', 'it blocks whole countries, the owner abroad included'],
        'cbl_redirURL' => ['blocking', 'country blocking (Premium)', 'it blocks whole countries, the owner abroad included'],
        'cbl_bypassRedirURL' => ['blocking', 'the bypass address of country blocking', 'it lets people around a block'],
        'cbl_bypassRedirDest' => ['blocking', 'the bypass address of country blocking', 'it lets people around a block'],
        'cbl_bypassViewURL' => ['blocking', 'the bypass address of country blocking', 'it lets people around a block'],
        // general
        'howGetIPs' => ['general', 'how Wordfence detects visitor addresses', 'a wrong value makes every visitor look like one address (everyone is blocked at once) or lets attackers fake theirs'],
        'howGetIPs_trusted_proxies' => ['general', 'the trusted proxies', 'a wrong value lets attackers fake their address'],
        'howGetIPs_trusted_proxy_preset' => ['general', 'the trusted proxies', 'a wrong value lets attackers fake their address'],
        'alertEmails' => ['general', 'the addresses that get the alerts', 'the owner decides who is told about security events'],
        'apiKey' => ['general', 'the licence key', 'it is a secret the owner enters'],
        'scan_exclude' => ['scan', 'the files the scan skips', 'malware in a skipped folder is never found'],
        'scan_include_extra' => ['scan', 'extra scan signatures', 'a wrong pattern floods the results or stops the scan'],
        'liveTraf_ignoreUsers' => ['live_traffic', 'the users left out of the traffic log', 'it holds user names'],
        'liveTraf_ignoreIPs' => ['live_traffic', 'the addresses left out of the traffic log', 'it holds IP addresses'],
        'liveTraf_ignoreUA' => ['live_traffic', 'the browser left out of the traffic log', 'it hides traffic from the log'],
        'deleteTablesOnDeact' => ['general', 'deleting all Wordfence data on deactivation', 'it deletes data'],
        'ssl_verify' => ['general', 'checking the certificate of the Wordfence servers', 'switching it off weakens the connection to Wordfence'],
        'startScansRemotely' => ['general', 'starting scans through the Wordfence servers', 'it is a troubleshooting switch'],
        'debugOn' => ['general', 'debug mode', 'it is a troubleshooting switch that writes details to the log'],
    ];

    /** Other names people ask for (lower case, "_" for "-" and spaces) => [what it is, why the owner does it]. */
    const ALIASES = [
        'two_factor' => ['two-factor login', 'only the owner can set up and keep the second factor'],
        '2fa' => ['two-factor login', 'only the owner can set up and keep the second factor'],
        'twofactor' => ['two-factor login', 'only the owner can set up and keep the second factor'],
        'enable_2fa' => ['two-factor login', 'only the owner can set up and keep the second factor'],
        'require_2fa' => ['two-factor login', 'only the owner can set up and keep the second factor'],
        'passkeys' => ['passkey login', 'only the owner can set up and keep the passkey'],
        'enable_passkeys' => ['passkey login', 'only the owner can set up and keep the passkey'],
        'captcha' => ['the login CAPTCHA', 'it needs Google keys the owner enters, and a wrong setup blocks every login'],
        'recaptcha' => ['the login CAPTCHA', 'it needs Google keys the owner enters, and a wrong setup blocks every login'],
        'enable_auth_captcha' => ['the login CAPTCHA', 'it needs Google keys the owner enters, and a wrong setup blocks every login'],
        'recaptcha_site_key' => ['the login CAPTCHA keys', 'they are secrets the owner enters'],
        'recaptcha_secret' => ['the login CAPTCHA keys', 'they are secrets the owner enters'],
        'xmlrpc' => ['XML-RPC login', 'it decides who can log in'],
        'xmlrpc_enabled' => ['XML-RPC login', 'it decides who can log in'],
        'allow_xml_rpc' => ['XML-RPC login', 'it decides who can log in'],
        'application_passwords' => ['whether WordPress application passwords are allowed', 'it decides who can log in, and switching them off cuts this MCP connection'],
        'login_url' => ['the login address', 'only the owner can choose and remember it'],
        'block_ip' => ['blocking an IP address', 'a wrong address blocks real visitors or the owner'],
        'unblock_ip' => ['unblocking an IP address', 'it lets a blocked address back in'],
        'blocked_ips' => ['the blocked IP addresses', 'a wrong address blocks real visitors or the owner'],
        'block_country' => ['country blocking (Premium)', 'it blocks whole countries, the owner abroad included'],
        'country_blocking' => ['country blocking (Premium)', 'it blocks whole countries, the owner abroad included'],
        'block_pattern' => ['blocking by pattern (address range, host name, browser, referrer)', 'a wrong pattern blocks real visitors'],
        'allowlist' => ['the allowlisted IP addresses', 'an allowlisted address passes every check'],
        'allowlist_ip' => ['the allowlisted IP addresses', 'an allowlisted address passes every check'],
        'whitelist' => ['the allowlisted IP addresses', 'an allowlisted address passes every check'],
        'whitelist_ip' => ['the allowlisted IP addresses', 'an allowlisted address passes every check'],
        'license' => ['the licence key', 'it is a secret the owner enters'],
        'licence' => ['the licence key', 'it is a secret the owner enters'],
        'license_key' => ['the licence key', 'it is a secret the owner enters'],
        'licence_key' => ['the licence key', 'it is a secret the owner enters'],
        'api_key' => ['the licence key', 'it is a secret the owner enters'],
        'apikey' => ['the licence key', 'it is a secret the owner enters'],
        'alert_emails' => ['the addresses that get the alerts', 'the owner decides who is told about security events'],
        'alert_email' => ['the addresses that get the alerts', 'the owner decides who is told about security events'],
        'learning_mode' => ['putting the firewall in learning mode', 'learning mode lets attacks through'],
        'disable_firewall' => ['switching the firewall off', 'it removes the protection'],
        'central' => ['the Wordfence Central connection', 'it gives another account control over this site\'s security'],
        'wordfence_central' => ['the Wordfence Central connection', 'it gives another account control over this site\'s security'],
        'repair' => ['repairing a file from a scan issue', 'changing files on a live site needs the owner'],
        'repair_file' => ['repairing a file from a scan issue', 'changing files on a live site needs the owner'],
        'delete_file' => ['deleting a file from a scan issue', 'changing files on a live site needs the owner'],
        'ignore' => ['ignoring a scan issue', 'an ignored issue is not reported again'],
        'ignore_issue' => ['ignoring a scan issue', 'an ignored issue is not reported again'],
    ];

    /**
     * Wordfence switch => the apply_hardening switches that do the same (checked against Wordfence 9.1.1: with the
     * first one on, logged-out visitors get 401 from /wp/v2/users, 404 from ?author=N and no users sitemap; with the
     * second one the generator tag is gone).
     */
    const HARDENING_OVERLAP = [
        'loginSec_disableAuthorScan' => ['hide_rest_users', 'block_author_enumeration', 'hide_user_sitemap'],
        'other_hideWPVersion' => ['hide_version'],
    ];

    /**
     * Hardening switches Wordfence already enforces.
     *
     * @param array<string, mixed> $values Wordfence values (1 = on)
     * @return array<string, bool> hardening id => true
     */
    public static function enforcedHardening(array $values): array
    {
        $out = [];
        foreach (self::HARDENING_OVERLAP as $key => $switches) {
            if (($values[$key] ?? 0) === 1) {
                foreach ($switches as $switch) {
                    $out[$switch] = true;
                }
            }
        }
        return $out;
    }

    /** @return string[] */
    public static function tightenKeys(): array
    {
        return array_keys(self::TIGHTEN);
    }

    /** @return array{0: string, 1: string}|null [what it is, why] */
    public static function ownerOnly(string $key): ?array
    {
        if (isset(self::OWNER_ONLY[$key])) {
            return [self::OWNER_ONLY[$key][1], self::OWNER_ONLY[$key][2]];
        }
        if (strpos($key, 'whitelistedServices.') === 0) {
            return [self::OWNER_ONLY['whitelistedServices'][1], self::OWNER_ONLY['whitelistedServices'][2]];
        }
        if (isset(self::TIGHTEN[$key]) || isset(SettingsRules::SETTINGS[$key])) {
            return null;
        }
        $alias = strtolower((string) preg_replace('/[\s\-.]+/', '_', trim($key)));
        if (isset(self::ALIASES[$alias])) {
            return self::ALIASES[$alias];
        }
        if (preg_match('/2fa|two_?factor|totp|passkey/', $alias) === 1) {
            return self::ALIASES['two_factor'];
        }
        if (strpos($alias, 'captcha') !== false) {
            return self::ALIASES['captcha'];
        }
        foreach (self::OWNER_ONLY as $name => $def) {
            if (strtolower($name) === strtolower($key)) {
                return [$def[1], $def[2]];
            }
        }
        return null;
    }

    /**
     * Why a setting name is refused by a tool, or null when that tool handles it.
     *
     * @param string $tool set_wordfence_settings | tighten_wordfence_protection
     */
    public static function refusal(string $key, string $tool): ?string
    {
        $owner = self::ownerOnly($key);
        if ($owner !== null) {
            return sprintf('"%s" (%s) is not changed through the MCP, because %s. The owner does it in wp-admin > Wordfence.', $key, $owner[0], $owner[1]);
        }
        if ($tool === 'set_wordfence_settings' && isset(self::TIGHTEN[$key])) {
            return sprintf('"%s" decides what Wordfence blocks: it can only be made stricter, with tighten_wordfence_protection (dangerous tool, two steps). Loosening it or switching it off is for the owner in %s.', $key, self::ALL_OPTIONS);
        }
        if ($tool === 'tighten_wordfence_protection' && isset(SettingsRules::SETTINGS[$key])) {
            return sprintf('"%s" is an ordinary setting: change it with set_wordfence_settings.', $key);
        }
        return null;
    }

    /**
     * The stored value in this tool's form.
     *
     * @param mixed $raw
     * @return int|string|null null when it cannot be read
     */
    public static function normalise(string $key, $raw)
    {
        $kind = self::TIGHTEN[$key][1];
        if ($kind === self::ON) {
            return $raw === true || $raw === 1 || $raw === '1' ? 1 : 0;
        }
        if ($raw === null || $raw === false || $raw === '') {
            return null;
        }
        if ($kind === self::LADDER) {
            return is_string($raw) && in_array($raw, self::TIGHTEN[$key][2][0], true) ? $raw : null;
        }
        if ($kind === self::RATE && is_string($raw) && strtoupper($raw) === self::UNLIMITED) {
            return self::UNLIMITED;
        }
        return is_numeric($raw) ? (int) $raw : null;
    }

    /** The value as Wordfence's own save routine expects it. @param int|string $value @return bool|int|string */
    public static function forPlugin(string $key, $value)
    {
        return self::TIGHTEN[$key][1] === self::ON ? true : $value;
    }

    /**
     * Values the MCP may set that are stricter than the current one (strictest last).
     *
     * @param int|string|null $current
     * @return array<int, int|string|bool>
     */
    public static function stricterValues(string $key, $current): array
    {
        $def = self::TIGHTEN[$key];
        if ($current === null) {
            return [];
        }
        switch ($def[1]) {
            case self::ON:
                return $current === 1 ? [] : [true];
            case self::LADDER:
                $rank = array_search($current, $def[2][0], true);
                return array_values(array_filter($def[2][1], static function ($value) use ($def, $rank) {
                    return array_search($value, $def[2][0], true) > $rank;
                }));
            case self::UP:
                return array_values(array_filter($def[2], static function ($value) use ($current) {
                    return $value > $current;
                }));
            default:
                return array_values(array_filter($def[2], static function ($value) use ($current) {
                    return $current === self::UNLIMITED || $value < $current;
                }));
        }
    }

    /**
     * @param mixed $changes
     * @param array<string, int|string|null> $current value of every TIGHTEN setting (null = cannot be read)
     * @return array{changes: array<string, int|string>, already: string[]}
     * @throws ToolException
     */
    public static function validateTighten($changes, array $current): array
    {
        if (is_object($changes)) {
            $changes = get_object_vars($changes);
        }
        if (!is_array($changes) || $changes === [] || array_values($changes) === $changes) {
            throw new ToolException('"changes" must be a non-empty object {setting: value}. get_wordfence_settings lists what can be tightened under "protection".');
        }
        $refused = [];
        foreach (array_keys($changes) as $key) {
            $reason = self::refusal((string) $key, 'tighten_wordfence_protection');
            if ($reason !== null) {
                $refused[] = $reason;
            }
        }
        if ($refused !== []) {
            throw new ToolException('Refused, nothing was changed. ' . implode(' ', array_unique($refused)));
        }
        $out = [];
        $already = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset(self::TIGHTEN[$key])) {
                throw new ToolException(sprintf('Unknown setting "%s". This tool tightens: %s. Anything else about blocking is done by the owner in %s.', $key, implode(', ', self::tightenKeys()), self::ALL_OPTIONS));
            }
            $now = $current[$key] ?? null;
            if ($now === null) {
                throw new ToolException(sprintf('The current value of "%s" cannot be read, so it is not changed. The owner checks it in %s.', $key, self::ALL_OPTIONS));
            }
            $def = self::TIGHTEN[$key];
            $loosens = sprintf('Refused, nothing was changed: "%s" from %s to %s would loosen protection or switch it off. That is not offered through the MCP; the owner does it in %s.', $key, json_encode($now), json_encode($value), self::ALL_OPTIONS);
            if ($def[1] === self::ON) {
                if ($value === false || $value === 0 || $value === '0') {
                    throw new ToolException($loosens);
                }
                if ($value !== true && $value !== 1 && $value !== '1') {
                    throw new ToolException(sprintf('"%s" can only be set to true.', $key));
                }
                $parsed = 1;
            } elseif ($def[1] === self::LADDER) {
                if (!is_string($value) || !in_array($value, $def[2][0], true)) {
                    throw new ToolException(sprintf('"%s" must be one of: %s.', $key, implode(', ', $def[2][1])));
                }
                if (array_search($value, $def[2][0], true) < array_search($now, $def[2][0], true)) {
                    throw new ToolException($loosens);
                }
                if (!in_array($value, $def[2][1], true)) {
                    throw new ToolException(sprintf('"%s" can only be set to %s through the MCP; "%s" is for the owner in wp-admin > Wordfence.', $key, implode(' or ', $def[2][1]), $value));
                }
                $parsed = $value;
            } else {
                if (is_string($value) && strtoupper($value) === self::UNLIMITED && $def[1] === self::RATE) {
                    throw new ToolException($loosens);
                }
                if (!is_int($value)) {
                    throw new ToolException(sprintf('"%s" must be one of: %s.', $key, implode(', ', $def[2])));
                }
                $stricter = $def[1] === self::UP ? $value > $now : ($now === self::UNLIMITED || $value < $now);
                if ($value !== $now && !$stricter) {
                    throw new ToolException($loosens);
                }
                if (!in_array($value, $def[2], true)) {
                    throw new ToolException(sprintf('"%s" must be one of: %s (the MCP does not go beyond these; other values are for the owner).', $key, implode(', ', $def[2])));
                }
                $parsed = $value;
            }
            if ($parsed === $now) {
                $already[] = $key;
            } else {
                $out[$key] = $parsed;
            }
        }
        return ['changes' => $out, 'already' => $already];
    }

    /**
     * @param array<string, int|string> $changes validated
     * @return string[]
     */
    public static function warnings(array $changes): array
    {
        $out = [];
        foreach (array_keys($changes) as $key) {
            $out[] = $key . ': ' . self::TIGHTEN[$key][4];
        }
        return $out;
    }

    /**
     * The "protection" part of get_wordfence_settings. Short form: the current value and the stricter values of what
     * can be tightened, and the names of what only the owner changes. Detailed form: also what each one does, its side
     * effect and why the owner-only ones stay with the owner. Values of owner-only settings are never part of it.
     *
     * @param array<string, int|string|null> $current
     * @return array{can_be_tightened: array<string, array<string, mixed>>, owner_only: array<int|string, mixed>}
     */
    public static function describe(array $current, bool $detail = true): array
    {
        $tighten = [];
        foreach (self::TIGHTEN as $key => $def) {
            $now = $current[$key] ?? null;
            if (!$detail) {
                $tighten[$key] = ['value' => $now, 'stricter_values' => self::stricterValues($key, $now)];
                continue;
            }
            $tighten[$key] = [
                'area' => $def[0],
                'value' => $now,
                'what' => $def[3],
                'stricter_values' => self::stricterValues($key, $now),
                'side_effect' => $def[4],
            ];
        }
        if (!$detail) {
            return ['can_be_tightened' => $tighten, 'owner_only' => array_keys(self::OWNER_ONLY)];
        }
        $owner = [];
        foreach (self::OWNER_ONLY as $key => $def) {
            $owner[$key] = ['area' => $def[0], 'what' => $def[1], 'why' => $def[2]];
        }
        return ['can_be_tightened' => $tighten, 'owner_only' => $owner];
    }

    /**
     * Every setting with how the MCP treats it (for documentation and tests).
     *
     * @return array<string, string> setting => write | dangerous_tighten_only | owner_only
     */
    public static function classification(): array
    {
        $out = [];
        foreach (array_keys(SettingsRules::SETTINGS) as $key) {
            $out[$key] = 'write';
        }
        foreach (array_keys(self::TIGHTEN) as $key) {
            $out[$key] = 'dangerous_tighten_only';
        }
        foreach (array_keys(self::OWNER_ONLY) as $key) {
            $out[$key] = 'owner_only';
        }
        return $out;
    }
}
