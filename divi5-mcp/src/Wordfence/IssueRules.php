<?php
namespace Divi5Mcp\Wordfence;

use Divi5Mcp\Mcp\ToolException;

/**
 * Pure rules for Wordfence scan issues (table wfIssues): severity names, paging, and the shape of one issue as
 * list_wordfence_issues returns it. File contents, user names and e-mail addresses never leave this class.
 */
final class IssueRules
{
    const PER_PAGE = 20;
    const MAX_PER_PAGE = 50;
    const SCAN_PAGE = 'wp-admin > Wordfence > Scan';

    /** Wordfence severity thresholds (wfIssues::SEVERITY_*): name => [lowest, highest] stored value. */
    const SEVERITIES = [
        'critical' => [100, 255],
        'high' => [75, 99],
        'medium' => [50, 74],
        'low' => [0, 49],
    ];

    /** Statuses of the plugin (new, ignoreP = ignored until the file changes... ) as this tool names them. */
    const STATUSES = ['open' => ['new'], 'ignored' => ['ignoreP', 'ignoreC']];

    /** Issue types whose short message names a user: the description is replaced by the type label. */
    const PERSONAL_TYPES = ['easyPassword', 'easyPasswordWeak', 'suspiciousAdminUsers', 'commentBadURL'];

    /** type => [label, recommended action]. Type names are cut to 20 characters by the plugin's table. */
    const TYPES = [
        'file' => ['A file looks malicious or was changed', 'Compare the file with the original in ' . self::SCAN_PAGE . '. A changed WordPress, plugin or theme file is best replaced by reinstalling that version; a file nobody recognises is removed by the owner after a backup. Wordfence offers Repair and Delete there.'],
        'knownfile' => ['A WordPress, plugin or theme file differs from the official version', 'Check the difference in ' . self::SCAN_PAGE . '. If nobody changed the file on purpose, reinstall that WordPress, plugin or theme version (or use Repair in Wordfence).'],
        'coreUnknown' => ['Unknown file in a WordPress core folder', 'Core folders (wp-admin, wp-includes) should hold only WordPress files. The owner checks the file in ' . self::SCAN_PAGE . ' and removes it after a backup if it does not belong there.'],
        'configReadable' => ['A config, backup or log file can be read by anyone', 'Remove the file or block it on the web server. Backups and logs do not belong in a public folder.'],
        'publiclyAccessible' => ['A quarantined file can be read by anyone', 'Remove the file or block it on the web server.'],
        'wfUpgrade' => ['WordPress needs an update', 'Update WordPress in wp-admin > Dashboard > Updates after a backup.'],
        'wfPluginUpgrade' => ['A plugin needs an update', 'Update the plugin (update_plugin in the plugins group, or wp-admin > Plugins) and check the site afterwards.'],
        'wfThemeUpgrade' => ['A theme needs an update', 'Update the theme (update_theme, or wp-admin > Appearance > Themes) and check the site afterwards.'],
        'wfUpgradeError' => ['The update check failed', 'Open wp-admin > Dashboard > Updates and check again; if it keeps failing, the host blocks the connection to wordpress.org.'],
        'wfPluginVulnerable' => ['A plugin has a known vulnerability', 'Update the plugin now. If there is no fixed version, deactivate it and replace it.'],
        'wfPluginAbandoned' => ['A plugin looks abandoned', 'The plugin has had no update for years. Plan a replacement.'],
        'wfPluginRemoved' => ['A plugin was removed from wordpress.org', 'Plugins are usually removed for security or policy reasons. Deactivate it and replace it unless the author gives a good reason.'],
        'easyPassword' => ['A user has a password that is easy to guess', 'The owner opens the issue in ' . self::SCAN_PAGE . ' to see which user it is and has that user set a strong password.'],
        'easyPasswordWeak' => ['A user has a password that is easy to guess', 'The owner opens the issue in ' . self::SCAN_PAGE . ' to see which user it is and has that user set a strong password.'],
        'suspiciousAdminUsers' => ['An administrator account looks suspicious', 'The owner opens the issue in ' . self::SCAN_PAGE . ' to see the account. An administrator nobody recognises is removed, and all administrator passwords are changed.'],
        'postBadURL' => ['A post or page links to a known malware address', 'Open the post and remove the link. If nobody added it, the site may be compromised: change passwords and run a full scan.'],
        'postBadTitle' => ['A post title contains suspicious code', 'Open the post and clean the title. If nobody added the code, the site may be compromised.'],
        'commentBadURL' => ['A comment links to a known malware address', 'Remove or edit the comment in wp-admin > Comments.'],
        'optionBadURL' => ['A site option contains a known malware address', 'Find out which plugin stores that option and remove the address. If nobody added it, the site may be compromised.'],
        'database' => ['A suspicious entry in the database', 'Check the entry in ' . self::SCAN_PAGE . '.'],
        'checkGSB' => ['The site is on a Google Safe Browsing or malware list', 'Clean the site first (run a full scan, fix every issue), then ask for a review in Google Search Console.'],
        'checkSpamIP' => ['The server address is listed as a spam source', 'Ask the host to check the server; the listing can come from another site on the same server.'],
        'spamvertizeCheck' => ['The site address appears in spam e-mail', 'Usually a sign of a hacked site that sends or is advertised in spam. Run a full scan and check with the host.'],
        'checkHowGetIPs' => ['Wordfence cannot tell visitor addresses apart correctly', 'The owner sets "How does Wordfence get IPs" in wp-admin > Wordfence > All Options (it depends on the host and on a proxy or CDN in front of the site). A wrong value can block everyone at once, so this is not changed through the MCP.'],
        'diskSpace' => ['The server is low on disk space', 'Free up space (old backups, logs, unused media) or ask the host for more.'],
        'wafStatus' => ['The Wordfence firewall is switched off', 'The owner opens wp-admin > Wordfence > Firewall and follows the notice there (rebuild the configuration, or fix the permissions of wp-content/wflogs).'],
        'timelimit' => ['The scan stopped at its time limit', 'The scan did not finish. Try low resource scanning or a longer time limit (wp-admin > Wordfence > Scan > Scan Options and Scheduling > Performance Options), or exclude very large folders there.'],
        'skippedPaths' => ['Some folders were not scanned', 'Normal when "Scan files outside your WordPress installation" is off. Switch it on only when those folders must be scanned.'],
        'geoipSupport' => ['The location database cannot be read', 'The host must allow the PHP functions Wordfence needs; see the issue in ' . self::SCAN_PAGE . '.'],
        'wpscan_directoryList' => ['The web server lists the files of a folder', 'Switch directory listing off on the web server (Apache: "Options -Indexes" in .htaccess) or ask the host.'],
        'wpscan_fullPathDiscl' => ['The web server shows its folder path in error messages', 'Switch display_errors off in the PHP settings (ask the host).'],
        'wfAssistantPresent' => ['The Wordfence Assistant plugin is still installed', 'Remove Wordfence Assistant when support no longer needs it.'],
        'wfLoginSecPresent' => ['Wordfence Login Security is installed next to Wordfence', 'Wordfence already includes it. The owner removes the separate Login Security plugin.'],
    ];

    const DEFAULT_ACTION = 'Open the issue in ' . self::SCAN_PAGE . ' and follow the advice there.';

    public static function severity(int $value): string
    {
        foreach (self::SEVERITIES as $name => $range) {
            if ($value >= $range[0]) {
                return $name;
            }
        }
        return 'low';
    }

    /**
     * @param array<int|string, int> $bySeverityValue stored severity => number of issues
     * @return array{critical: int, high: int, medium: int, low: int}
     */
    public static function countsBySeverity(array $bySeverityValue): array
    {
        $out = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($bySeverityValue as $value => $count) {
            $out[self::severity((int) $value)] += (int) $count;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $args
     * @return array{statuses: string[], status: string, severity: ?array{0: int, 1: int}, severity_name: ?string, page: int, per_page: int, offset: int}
     * @throws ToolException
     */
    public static function query(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array((string) $key, ['status', 'severity', 'page', 'per_page'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Valid arguments: status, severity, page, per_page.', (string) $key));
            }
        }
        $status = $args['status'] ?? 'open';
        if (!is_string($status) || !isset(self::STATUSES[$status])) {
            throw new ToolException('"status" must be "open" (default) or "ignored".');
        }
        $severity = $args['severity'] ?? null;
        if ($severity !== null && (!is_string($severity) || !isset(self::SEVERITIES[$severity]))) {
            throw new ToolException('"severity" must be one of: ' . implode(', ', array_keys(self::SEVERITIES)) . '.');
        }
        $page = $args['page'] ?? 1;
        $perPage = $args['per_page'] ?? self::PER_PAGE;
        if (!is_int($page) || $page < 1) {
            throw new ToolException('"page" must be a whole number from 1.');
        }
        if (!is_int($perPage) || $perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new ToolException(sprintf('"per_page" must be a whole number from 1 to %d.', self::MAX_PER_PAGE));
        }
        return [
            'statuses' => self::STATUSES[$status],
            'status' => $status,
            'severity' => $severity === null ? null : self::SEVERITIES[$severity],
            'severity_name' => $severity,
            'page' => $page,
            'per_page' => $perPage,
            'offset' => ($page - 1) * $perPage,
        ];
    }

    /**
     * One issue for the answer.
     *
     * @param array<string, mixed> $row a wfIssues row; "data" is the unserialized array (or anything else)
     * @param string $root absolute path of the WordPress folder
     * @param callable $date timestamp => text
     * @return array<string, mixed>
     */
    public static function shape(array $row, string $root, callable $date): array
    {
        $type = is_scalar($row['type'] ?? null) ? (string) $row['type'] : '';
        $known = self::TYPES[$type] ?? null;
        $data = is_array($row['data'] ?? null) ? $row['data'] : [];
        $label = $known !== null ? $known[0] : 'Scan issue';
        $description = in_array($type, self::PERSONAL_TYPES, true)
            ? $label . ' (who it is about is shown only in ' . self::SCAN_PAGE . ').'
            : Redactor::text($row['shortMsg'] ?? '', $root);
        $path = null;
        foreach (['file', 'realFile'] as $field) {
            $path = Redactor::relativePath($data[$field] ?? null, $root);
            if ($path !== null) {
                break;
            }
        }
        $status = is_scalar($row['status'] ?? null) ? (string) $row['status'] : '';
        return [
            'id' => (int) ($row['id'] ?? 0),
            'type' => $type,
            'what' => $label,
            'severity' => self::severity((int) ($row['severity'] ?? 0)),
            'status' => $status === 'new' ? 'open' : 'ignored',
            'description' => $description === '' ? $label : $description,
            'path' => $path,
            'first_seen' => $date((int) ($row['time'] ?? 0)),
            'last_seen' => $date((int) ($row['lastUpdated'] ?? 0)),
            'recommended_action' => $known !== null ? $known[1] : self::DEFAULT_ACTION,
            'wordfence_offers' => ['repair' => !empty($data['canFix']), 'delete_file' => !empty($data['canDelete'])],
        ];
    }
}
