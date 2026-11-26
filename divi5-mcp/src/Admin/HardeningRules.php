<?php
namespace Divi5Mcp\Admin;

use Divi5Mcp\Mcp\ToolException;

/**
 * Security hardening checklist and the closed allow-list of fixes apply_hardening may make. Pure: the WordPress facts
 * are gathered by Wp\HardeningService and passed in.
 */
final class HardeningRules
{
    /** Option fixes: item id => [option => value it gets]. */
    const OPTION_FIXES = [
        'close_comments_default' => ['default_comment_status' => 'closed'],
        'comment_registration' => ['comment_registration' => '1'],
        'pingbacks' => ['default_ping_status' => 'closed', 'default_pingback_flag' => '0'],
        'users_can_register' => ['users_can_register' => '0'],
        'default_role' => ['default_role' => 'subscriber'],
    ];

    /** Closes comments and pings on existing posts and pages. */
    const POSTS_FIX = 'close_comments_existing';

    /** Switches enforced by Wp\Hardening, stored as booleans in the autoloaded option divi5_mcp_hardening. */
    const SWITCHES = ['disable_xmlrpc', 'hide_rest_users', 'block_author_enumeration', 'hide_user_sitemap', 'hide_version', 'disable_file_editor', 'disable_comments'];

    /** Post IDs kept for restoring comment statuses; beyond this the change cannot be fully undone. */
    const MAX_STORED_IDS = 5000;

    /** What a fix may break, shown in the dry run and the result. */
    const WARNINGS = [
        'disable_xmlrpc' => 'Turning XML-RPC off breaks the WordPress mobile app and Jetpack, and any other service that posts through xmlrpc.php (some desktop editors, IFTTT-style integrations). Pingbacks stop as well.',
        'hide_rest_users' => 'Logged-out visitors no longer get /wp/v2/users from the REST API (401). Logged-in users, the block editor, the Divi builder and application-password clients are not affected; a public headless front end that shows author lists would be.',
        'block_author_enumeration' => 'Logged-out visitors who request ?author=N get a 404 instead of a redirect to the author archive (which shows the login name), and oEmbed answers no longer contain the author archive link. Author archive links with a name (/author/name/) keep working.',
        'hide_user_sitemap' => 'The users sitemap (wp-sitemap-users-1.xml), which lists every author archive and so the login names, is no longer generated. Posts and pages stay in the sitemap.',
        'hide_version' => 'The generator tag and the WordPress version in feeds disappear, and ?ver= on WordPress\'s own scripts and styles becomes a hash. Plugin and theme versions are not changed.',
        'disable_file_editor' => 'The theme and plugin file editors in wp-admin disappear for everyone (same effect as DISALLOW_FILE_EDIT). Updates and installs still work.',
        'disable_comments' => 'Comments and pings are closed everywhere, existing comments are no longer shown on the site, the comment feeds and the Recent Comments widget and block are switched off, and logged-out visitors get no /wp/v2/comments from the REST API. Comments stay in the database and in wp-admin > Comments; switching this off shows them again.',
        'close_comments_existing' => 'Every existing post and page stops accepting comments and pings. Posts that should keep comments must be reopened afterwards (restore_hardening puts back the previous state).',
        'close_comments_default' => 'New posts and pages start with comments closed.',
        'comment_registration' => 'Only logged-in users can comment.',
        'pingbacks' => 'New posts no longer accept or send pingbacks and trackbacks.',
        'users_can_register' => 'Visitors can no longer create an account on wp-login.php. Shops or membership sites that need self-registration must keep it on.',
        'default_role' => 'New users (self-registered or made without a role) become subscribers.',
    ];

    /** @return string[] every id apply_hardening accepts */
    public static function fixableIds(): array
    {
        return array_merge(array_keys(self::OPTION_FIXES), [self::POSTS_FIX], self::SWITCHES);
    }

    /**
     * @param mixed $items
     * @return string[] unique, valid ids in the given order
     */
    public static function validateItems($items): array
    {
        if (!is_array($items) || $items === [] || array_values($items) !== $items) {
            throw new ToolException('"items" must be a non-empty list of hardening ids. Valid ids: ' . implode(', ', self::fixableIds()) . '. audit_hardening shows which ones apply (can_fix: true).');
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_string($item) || !in_array($item, self::fixableIds(), true)) {
                throw new ToolException(sprintf(
                    'Unknown or not fixable hardening id %s. Valid ids: %s. Items with can_fix: false in audit_hardening have to be fixed by hand (see their "how").',
                    is_string($item) ? '"' . $item . '"' : 'of type ' . gettype($item),
                    implode(', ', self::fixableIds())
                ));
            }
            if (!in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * @param mixed $raw stored option value
     * @return array<string, bool> every switch, false when missing
     */
    public static function normaliseSwitches($raw): array
    {
        $out = [];
        foreach (self::SWITCHES as $switch) {
            $out[$switch] = is_array($raw) && !empty($raw[$switch]);
        }
        return $out;
    }

    /** @param mixed $raw */
    public static function anyOn($raw): bool
    {
        return in_array(true, self::normaliseSwitches($raw), true);
    }

    /** @param mixed $current @param mixed $target */
    public static function sameValue($current, $target): bool
    {
        if (is_bool($current)) {
            $current = $current ? '1' : '0';
        }
        $current = $current === null || $current === '' ? '0' : (string) $current;
        return $current === (string) $target || ((string) $target === '0' && $current === '');
    }

    /**
     * What apply_hardening would change.
     *
     * @param string[] $items validated ids
     * @param array<string, mixed> $options current values of the options in OPTION_FIXES
     * @param array<string, bool> $switches current switches
     * @param int $openPosts posts/pages with comments or pings open
     * @return array{options: array<string, array{old: mixed, new: string}>, switches: array<string, bool>, close_posts: int, unchanged: string[], changed_items: string[], warnings: string[], irreversible: bool}
     */
    public static function plan(array $items, array $options, array $switches, int $openPosts): array
    {
        $plan = ['options' => [], 'switches' => [], 'close_posts' => 0, 'unchanged' => [], 'changed_items' => [], 'warnings' => [], 'irreversible' => false];
        foreach ($items as $item) {
            $changed = false;
            if (isset(self::OPTION_FIXES[$item])) {
                foreach (self::OPTION_FIXES[$item] as $option => $value) {
                    $current = $options[$option] ?? null;
                    if (!self::sameValue($current, $value)) {
                        $plan['options'][$option] = ['old' => $current, 'new' => $value];
                        $changed = true;
                    }
                }
            } elseif ($item === self::POSTS_FIX) {
                if ($openPosts > 0) {
                    $plan['close_posts'] = $openPosts;
                    $plan['irreversible'] = $openPosts > self::MAX_STORED_IDS;
                    $changed = true;
                }
            } elseif (in_array($item, self::SWITCHES, true) && empty($switches[$item])) {
                $plan['switches'][$item] = true;
                $changed = true;
            }
            if ($changed) {
                $plan['changed_items'][] = $item;
                $plan['warnings'][] = $item . ': ' . self::WARNINGS[$item];
            } else {
                $plan['unchanged'][] = $item;
            }
        }
        if ($plan['irreversible']) {
            $plan['warnings'][] = sprintf(
                'close_comments_existing: %d posts/pages are affected; only the first %d IDs are stored, so restore_hardening cannot reopen the rest. Pass confirm_irreversible: true to go ahead.',
                $openPosts,
                self::MAX_STORED_IDS
            );
        }
        return $plan;
    }

    private static function item(string $id, string $title, string $status, $current, string $recommended, bool $canFix, string $how): array
    {
        return ['id' => $id, 'title' => $title, 'status' => $status, 'current' => $current, 'recommended' => $recommended, 'can_fix' => $canFix, 'how' => $how];
    }

    private static function fixHow(string $id): string
    {
        return sprintf('apply_hardening {"items": ["%s"]} (try "dry_run": true first; restore_hardening undoes it).', $id);
    }

    /** @param mixed $value */
    private static function on($value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on' || $value === 'true';
    }

    /**
     * Status of a loopback check: 2xx = reachable, 401/403/404/410 = blocked, anything else or no answer = unknown.
     *
     * @param array{status?: int}|null $result
     */
    public static function reachable(?array $result): ?bool
    {
        if ($result === null || empty($result['status'])) {
            return null;
        }
        $status = (int) $result['status'];
        if ($status >= 200 && $status < 300) {
            return true;
        }
        return in_array($status, [401, 403, 404, 410], true) ? false : null;
    }

    /**
     * The checklist.
     *
     * @param array<string, mixed> $f facts (see Wp\HardeningService::facts())
     * @return array<int, array{id: string, title: string, status: string, current: mixed, recommended: string, can_fix: bool, how: string}>
     */
    public static function evaluate(array $f): array
    {
        $o = (array) ($f['options'] ?? []);
        $sw = self::normaliseSwitches($f['switches'] ?? []);
        $c = (array) ($f['constants'] ?? []);
        $loop = (array) ($f['loopback'] ?? []);
        $openPosts = (int) ($f['open_posts'] ?? 0);
        $commentsOpenByDefault = ($o['default_comment_status'] ?? 'open') === 'open';
        $items = [];

        $items[] = self::item('close_comments_default', 'New posts accept comments', $commentsOpenByDefault ? 'warn' : 'ok', (string) ($o['default_comment_status'] ?? ''), 'closed (unless the site uses comments)', true, self::fixHow('close_comments_default'));
        $items[] = self::item('close_comments_existing', 'Existing posts and pages that accept comments or pings', $openPosts > 0 ? 'warn' : 'ok', $openPosts . ' posts/pages', '0 (unless the site uses comments)', true, self::fixHow('close_comments_existing'));
        $items[] = self::item('comment_registration', 'Users must be logged in to comment', self::on($o['comment_registration'] ?? '0') ? 'ok' : 'warn', self::on($o['comment_registration'] ?? '0'), 'true', true, self::fixHow('comment_registration'));
        $items[] = self::item('comment_moderation', 'Every comment is held for approval', self::on($o['comment_moderation'] ?? '0') ? 'ok' : 'warn', self::on($o['comment_moderation'] ?? '0'), 'true', false, 'update_settings {"comment_moderation": true} (settings group), or wp-admin > Settings > Discussion > "Comment must be manually approved".');
        $oldClosed = self::on($o['close_comments_for_old_posts'] ?? '0');
        $items[] = self::item('close_comments_for_old_posts', 'Comments close automatically on old posts', $oldClosed || (!$commentsOpenByDefault && $openPosts === 0) ? 'ok' : 'warn', $oldClosed, 'true when comments are used', false, 'wp-admin > Settings > Discussion > "Automatically close comments on posts older than 14 days".');
        $pingsClosed = ($o['default_ping_status'] ?? 'open') === 'closed' && !self::on($o['default_pingback_flag'] ?? '1');
        $items[] = self::item('pingbacks', 'Pingbacks and trackbacks', $pingsClosed ? 'ok' : 'warn', ['default_ping_status' => (string) ($o['default_ping_status'] ?? ''), 'default_pingback_flag' => self::on($o['default_pingback_flag'] ?? '0')], 'closed / off', true, self::fixHow('pingbacks'));
        $sitewide = $sw['disable_comments'] ? 'ok' : (($commentsOpenByDefault || $openPosts > 0) ? 'warn' : 'ok');
        $items[] = self::item('disable_comments', 'Comments switched off site-wide (only for sites that do not use comments)', $sitewide, $sw['disable_comments'] ? 'switched off by this plugin' : 'comments possible', 'off when the site does not use comments', true, self::fixHow('disable_comments'));

        $register = self::on($o['users_can_register'] ?? '0');
        $role = (string) ($o['default_role'] ?? 'subscriber');
        $items[] = self::item('users_can_register', 'Anyone can register an account', $register ? ($role !== 'subscriber' ? 'fail' : 'warn') : 'ok', $register, 'false (unless the site needs self-registration)', true, self::fixHow('users_can_register'));
        $items[] = self::item('default_role', 'Role of new users', $role === 'subscriber' ? 'ok' : ($register ? 'fail' : 'warn'), $role, 'subscriber', true, self::fixHow('default_role'));

        $admins = array_values(array_map('strval', (array) ($f['admins'] ?? [])));
        $items[] = self::item('administrators', 'Administrator accounts', count($admins) > 3 ? 'warn' : 'ok', ['count' => count($admins), 'logins' => $admins], 'as few as possible; one per person, none shared', false, 'Review them in wp-admin > Users > Administrator and demote or delete accounts nobody needs (update_user and delete_user can do it after a preview, except for protected accounts).');
        $adminName = (string) ($f['admin_login_role'] ?? '');
        $items[] = self::item('admin_username', 'A user is named "admin"', $adminName === '' ? 'ok' : ($adminName === 'administrator' ? 'fail' : 'warn'), $adminName === '' ? 'no' : 'yes (role ' . $adminName . ')', 'no user named "admin"', false, 'Create a new administrator with a personal login name, log in with it, then delete "admin" in wp-admin > Users and give its content to the new account. Login names cannot be renamed in WordPress.');
        $appPasswords = (array) ($f['app_passwords'] ?? []);
        $most = $appPasswords === [] ? 0 : max(array_map('intval', $appPasswords));
        $items[] = self::item('application_passwords', 'Application passwords of administrators', $most > 3 ? 'warn' : 'ok', $appPasswords === [] ? new \stdClass() : $appPasswords, 'only the ones in use (one per connected tool)', false, 'wp-admin > Users > Profile > Application Passwords: revoke the ones nobody uses. The one the AI uses is listed there too.');

        $xmlrpc = !empty($f['xmlrpc_enabled']);
        $xmlrpcStatus = $xmlrpc ? 'warn' : 'ok';
        $xmlrpcCurrent = $xmlrpc ? 'enabled' : 'disabled';
        if (!empty(((array) ($f['siteground_security'] ?? []))['disable_xmlrpc'])) {
            // SiteGround blocks xmlrpc.php in .htaccess: the WordPress filter says nothing about that, only a request does.
            $open = self::xmlrpcOpen($loop['xmlrpc'] ?? null);
            $xmlrpcStatus = $open === null ? ($xmlrpc ? 'unknown' : 'ok') : ($open ? 'warn' : 'ok');
            $xmlrpcCurrent = $open === null ? ($xmlrpc ? 'not checked' : 'disabled') : ($open ? 'xmlrpc.php answers an anonymous request' : 'xmlrpc.php refuses an anonymous request');
        }
        $items[] = self::item('disable_xmlrpc', 'XML-RPC (xmlrpc.php) accepts logins', $xmlrpcStatus, $xmlrpcCurrent, 'disabled unless the WordPress mobile app or Jetpack is used', true, self::fixHow('disable_xmlrpc'));
        $rest = self::reachable($loop['rest_users'] ?? null);
        $restStatus = $sw['hide_rest_users'] || $rest === false ? 'ok' : ($rest === true ? 'warn' : 'unknown');
        $items[] = self::item('hide_rest_users', 'Logged-out visitors can list users via /wp-json/wp/v2/users', $restStatus, $sw['hide_rest_users'] ? 'hidden by this plugin' : self::loopText($loop['rest_users'] ?? null), 'hidden for logged-out visitors', true, self::fixHow('hide_rest_users'));
        $author = $loop['author'] ?? null;
        $authorStatus = 'unknown';
        if ($sw['block_author_enumeration']) {
            $authorStatus = 'ok';
        } elseif (is_array($author) && !empty($author['status'])) {
            $leaks = ((int) $author['status'] >= 300 && (int) $author['status'] < 400 && strpos((string) ($author['location'] ?? ''), '/author/') !== false) || (int) $author['status'] === 200;
            $authorStatus = $leaks ? 'warn' : 'ok';
        }
        $sitemapExposed = !empty($f['user_sitemap']) && !$sw['hide_user_sitemap'];
        if ($authorStatus === 'ok' && $sitemapExposed) {
            $authorStatus = 'warn'; // the users sitemap still lists every author archive (login names)
        }
        $items[] = self::item('block_author_enumeration', 'Logged-out visitors can find login names with ?author=1', $authorStatus, $sw['block_author_enumeration'] ? 'blocked by this plugin' : self::loopText($author), 'blocked for logged-out visitors', true, self::fixHow('block_author_enumeration'));

        $items[] = self::item('hide_user_sitemap', 'The users sitemap (wp-sitemap-users-*.xml) lists login names', $sitemapExposed ? 'warn' : 'ok', $sw['hide_user_sitemap'] ? 'hidden by this plugin' : (!empty($f['user_sitemap']) ? 'listed' : 'not generated'), 'not generated', true, self::fixHow('hide_user_sitemap') . ' Feeds still show display names (not logins).');

        $editorOff = !empty($c['DISALLOW_FILE_EDIT']) || $sw['disable_file_editor'];
        $editorStatus = $editorOff ? 'ok' : 'warn';
        $editorCurrent = !empty($c['DISALLOW_FILE_EDIT']) ? 'off (DISALLOW_FILE_EDIT)' : ($sw['disable_file_editor'] ? 'off (this plugin)' : 'on');
        if (!$editorOff && !empty(((array) ($f['siteground_security'] ?? []))['disable_file_editor'])) {
            // SiteGround blocks the editor from its own hooks, not always through the constant: a REST request cannot tell.
            $editorStatus = 'unknown';
            $editorCurrent = 'not measurable from here (SiteGround Security switch is on, the constant is not set)';
        }
        $items[] = self::item('disable_file_editor', 'Theme and plugin file editor in wp-admin', $editorStatus, $editorCurrent, 'off', true, self::fixHow('disable_file_editor') . ' Or add define(\'DISALLOW_FILE_EDIT\', true); to wp-config.php.');
        $items[] = self::item('file_mods', 'File changes from wp-admin (DISALLOW_FILE_MODS)', 'ok', !empty($c['DISALLOW_FILE_MODS']) ? 'blocked: no installs or updates from wp-admin or the MCP' : 'allowed', 'allowed unless updates are deployed another way', false, 'Only set define(\'DISALLOW_FILE_MODS\', true); in wp-config.php when someone keeps WordPress, plugins and themes up to date another way: it also blocks updates in wp-admin and the MCP plugin tools.');

        $debug = !empty($c['WP_DEBUG']);
        $display = $debug && !empty($c['WP_DEBUG_DISPLAY']);
        $items[] = self::item('debug_display', 'PHP errors shown to visitors (WP_DEBUG / WP_DEBUG_DISPLAY)', $display ? 'fail' : ($debug ? 'warn' : 'ok'), ['WP_DEBUG' => $debug, 'WP_DEBUG_DISPLAY' => !empty($c['WP_DEBUG_DISPLAY'])], 'WP_DEBUG false on a live site; never WP_DEBUG_DISPLAY true', false, 'Edit wp-config.php (hosting file manager or SFTP): define(\'WP_DEBUG\', false); and define(\'WP_DEBUG_DISPLAY\', false);');
        $logOn = !empty($c['WP_DEBUG_LOG']);
        $log = self::reachable($loop['debug_log'] ?? null);
        $logStatus = !$logOn || $log === false ? 'ok' : ($log === true ? 'fail' : 'unknown');
        $items[] = self::item('debug_log', 'The debug log can be downloaded by anyone', $logStatus, $logOn ? self::loopText($loop['debug_log'] ?? null) : 'WP_DEBUG_LOG off', 'WP_DEBUG_LOG off, or a log path outside the web root', false, 'In wp-config.php set define(\'WP_DEBUG_LOG\', false); or a path outside the web root such as define(\'WP_DEBUG_LOG\', \'/home/USER/logs/wp-debug.log\'); then delete wp-content/debug.log with the file manager.');

        $u = (array) ($f['updates'] ?? []);
        $pending = (int) ($u['plugins'] ?? 0) + (int) ($u['themes'] ?? 0) + (!empty($u['core']) ? 1 : 0);
        $items[] = self::item('updates', 'Pending updates (from WordPress\'s last check)', $pending > 0 ? 'warn' : 'ok', ['core' => !empty($u['core']) ? (string) $u['core'] : false, 'plugins' => (int) ($u['plugins'] ?? 0), 'themes' => (int) ($u['themes'] ?? 0)], 'none', false, 'wp-admin > Dashboard > Updates (make a backup first). Plugins from WordPress.org can also be updated with update_plugin (plugins group).');
        $a = (array) ($f['auto_updates'] ?? []);
        $items[] = self::item('auto_updates', 'Automatic updates', ($a['core'] ?? 'minor') === 'off' ? 'warn' : 'ok', $a === [] ? new \stdClass() : $a, 'core security releases on; plugins by choice', false, 'Core security releases update automatically unless wp-config.php sets AUTOMATIC_UPDATER_DISABLED or WP_AUTO_UPDATE_CORE false: remove those. Per plugin: wp-admin > Plugins > "Enable auto-updates".');

        $home = (string) ($o['home'] ?? '');
        $siteurl = (string) ($o['siteurl'] ?? '');
        $https = stripos($home, 'https://') === 0 && stripos($siteurl, 'https://') === 0;
        $items[] = self::item('https', 'The site and wp-admin use HTTPS', $https ? 'ok' : 'fail', ['home' => $home, 'siteurl' => $siteurl, 'FORCE_SSL_ADMIN' => !empty($c['FORCE_SSL_ADMIN'])], 'https for home and siteurl', false, 'Install a certificate in the hosting panel (most hosts offer a free one), then change both addresses in wp-admin > Settings > General to https:// and add define(\'FORCE_SSL_ADMIN\', true); to wp-config.php.');
        $generator = !empty($f['generator']) && !$sw['hide_version'];
        $generatorCurrent = $sw['hide_version'] ? 'hidden by this plugin' : ($generator ? 'shown' : 'not shown');
        if (!empty(((array) ($f['siteground_security'] ?? []))['hide_version'])) {
            // SiteGround hides the tag from its own hooks, which a REST request does not run: only a page request shows it.
            $emitted = isset($loop['generator']) && is_array($loop['generator']) && array_key_exists('emitted', $loop['generator']) ? (bool) $loop['generator']['emitted'] : null;
            $generator = $emitted === true;
            $generatorCurrent = $emitted === null ? 'not checked' : ($emitted ? 'shown' : 'not shown');
        }
        $items[] = self::item('hide_version', 'WordPress version shown in the page source (generator tag)', $generator ? 'warn' : 'ok', $generatorCurrent, 'hidden', true, self::fixHow('hide_version'));
        $readme = self::reachable($loop['readme'] ?? null);
        $items[] = self::item('readme_html', 'readme.html (shows that the site runs WordPress) is reachable', $readme === true ? 'warn' : ($readme === false ? 'ok' : 'unknown'), self::loopText($loop['readme'] ?? null), 'not reachable', false, 'Delete readme.html from the WordPress folder with the file manager (WordPress puts it back on core updates), or block it in the web server configuration.');
        $items[] = self::item('directory_listing', 'Folders without an index file list their contents', 'unknown', 'not checked', 'listing off', false, 'Open https://YOUR-SITE/wp-content/uploads/ in a browser: when you see a file list, add "Options -Indexes" to .htaccess (Apache) or ask the host to switch directory listing off.');
        $security = array_values(array_map('strval', (array) ($f['security_plugins'] ?? [])));
        $items[] = self::item('security_plugin', 'A security plugin is active', $security === [] ? 'warn' : 'ok', $security === [] ? 'none found' : implode(', ', $security), 'one security or login-protection plugin (or the host\'s own protection)', false, 'Install and activate one well-known security or login-limiting plugin in wp-admin > Plugins (or with install_plugin in the plugins group), or confirm that the host protects logins.');
        $prefix = (string) ($f['table_prefix'] ?? 'wp_');
        $items[] = self::item('table_prefix', 'Database table prefix', $prefix === 'wp_' ? 'warn' : 'ok', $prefix, 'not the default wp_ (minor; only matters against automated SQL-injection attacks)', false, 'Changing the prefix of a running site means renaming every table and some option and user-meta keys; only do it with a backup and a dedicated tool or the host. Not worth the risk on its own.');
        return self::withSiteGround($items, (array) ($f['siteground_security'] ?? []));
    }

    /**
     * Items that SiteGround Security already enforces are ok, and the advice is to keep using its switch rather than
     * this plugin's (no double enforcement).
     *
     * @param array<int, array> $items
     * @param array<string, bool> $enforced hardening id => true
     * @return array<int, array>
     */
    private static function withSiteGround(array $items, array $enforced): array
    {
        foreach ($items as $i => $item) {
            if (!empty($enforced[$item['id']])) {
                if ($item['status'] === 'warn' || $item['status'] === 'fail') {
                    // A measured result wins: the plugin's switch may be on while the server ignores the rule.
                    $items[$i]['note'] = 'SiteGround Security reports this as enforced but the live check disagrees.';
                    continue;
                }
                $items[$i]['status'] = 'ok';
                $items[$i]['current'] = 'enforced by SiteGround Security';
                $items[$i]['how'] = 'Already done by SiteGround Security Optimizer: keep its switch on (get_security_settings) and leave this plugin\'s switch off.';
            }
        }
        return $items;
    }

    /** xmlrpc.php answers GET with 405 (accepts POST only) when it is active; a block in .htaccess gives 403/404. */
    public static function xmlrpcOpen(?array $result): ?bool
    {
        if ($result === null || empty($result['status'])) {
            return null;
        }
        return in_array((int) $result['status'], [200, 405], true);
    }

    /** @param array{status?: int, error?: string}|null $result */
    private static function loopText(?array $result): string
    {
        if ($result === null) {
            return 'not checked';
        }
        if (!empty($result['status'])) {
            return 'HTTP ' . (int) $result['status'] . ' for an anonymous request';
        }
        return 'no answer (' . (string) ($result['error'] ?? 'unknown') . ')';
    }

    /**
     * Summary counts per status.
     *
     * @param array<int, array{status: string}> $items
     * @return array<string, int>
     */
    public static function counts(array $items): array
    {
        $out = ['ok' => 0, 'warn' => 0, 'fail' => 0, 'unknown' => 0];
        foreach ($items as $item) {
            $out[$item['status']] = ($out[$item['status']] ?? 0) + 1;
        }
        return $out;
    }

    /**
     * Which loopback checks to run (at most 3), most useful first; switches that already decide an item save a request.
     *
     * @param array<string, bool> $switches
     * @return string[] among xmlrpc, rest_users, debug_log, author, readme
     */
    public static function loopbackPlan(array $switches, bool $debugLogInWebRoot): array
    {
        $plan = [];
        if (!empty($switches['siteground_disable_xmlrpc'])) {
            $plan[] = 'xmlrpc'; // SiteGround's .htaccess block is only proven by a request
        }
        if (!empty($switches['siteground_hide_version'])) {
            $plan[] = 'generator'; // SiteGround's hooks do not run in a REST request: look at a real page
        }
        if (empty($switches['hide_rest_users'])) {
            $plan[] = 'rest_users';
        }
        if ($debugLogInWebRoot) {
            $plan[] = 'debug_log';
        }
        if (empty($switches['block_author_enumeration'])) {
            $plan[] = 'author';
        }
        $plan[] = 'readme';
        return array_slice($plan, 0, 3);
    }

    /**
     * IDs to store for restoring comment statuses, capped at MAX_STORED_IDS.
     *
     * @param array<int, array{id: int, comment_status: string, ping_status: string}> $rows
     * @return array{ids: int[], comment_open: int[], ping_open: int[], complete: bool}
     */
    public static function postState(array $rows): array
    {
        $kept = array_slice($rows, 0, self::MAX_STORED_IDS);
        $out = ['ids' => [], 'comment_open' => [], 'ping_open' => [], 'complete' => count($rows) <= self::MAX_STORED_IDS];
        foreach ($kept as $row) {
            $id = (int) $row['id'];
            $out['ids'][] = $id;
            if ($row['comment_status'] === 'open') {
                $out['comment_open'][] = $id;
            }
            if ($row['ping_status'] === 'open') {
                $out['ping_open'][] = $id;
            }
        }
        return $out;
    }

    /**
     * Why restoring a snapshot with these option values is refused, or null. Registration is never turned on together
     * with a privileged default role, and turning it on at all needs allow_registration_on.
     *
     * @param array<string, mixed> $snapshotOptions option values the snapshot would put back
     */
    public static function restoreProblem(array $snapshotOptions, bool $allowRegistrationOn, string $currentRole = 'subscriber', bool $currentRolePrivileged = false, ?bool $snapshotRolePrivileged = null): ?string
    {
        if (!array_key_exists('users_can_register', $snapshotOptions) || !self::on($snapshotOptions['users_can_register'])) {
            return null;
        }
        if (array_key_exists('default_role', $snapshotOptions)) {
            $role = (string) $snapshotOptions['default_role'];
            $privileged = $snapshotRolePrivileged !== null ? $snapshotRolePrivileged : $role === 'administrator';
        } else {
            $role = $currentRole;
            $privileged = $currentRolePrivileged;
        }
        if ($privileged) {
            return sprintf('Refused: this snapshot would turn registration on while new users get the role "%s", which can manage the site. That combination is never restored; fix the role in wp-admin > Settings > General.', $role);
        }
        if (!$allowRegistrationOn) {
            return 'This snapshot turns registration ON again (anyone can create an account). Pass allow_registration_on: true only when the user wants that.';
        }
        return null;
    }
}