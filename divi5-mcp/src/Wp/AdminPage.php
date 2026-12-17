<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Admin\GroupInfo;
use Divi5Mcp\Admin\GroupToggle;

/** Settings > Divi 5 MCP: endpoint and connect command, tool group switches, versions, recent audit log. */
final class AdminPage
{
    const SLUG = 'divi5-mcp';
    const ACTION = 'divi5_mcp_save_groups';
    const CAPABILITY = 'manage_options';

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'addPage']);
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        PsiKeyField::boot();
        OAuth\AdminSections::boot();
    }

    public static function addPage(): void
    {
        add_options_page('Divi 5 MCP', 'Divi 5 MCP', self::CAPABILITY, self::SLUG, [self::class, 'render']);
    }

    public static function save(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to change the Divi 5 MCP settings.'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $posted = isset($_POST['groups']) && is_array($_POST['groups']) ? wp_unslash($_POST['groups']) : [];
        $understood = isset($_POST['understood']) && is_array($_POST['understood']) ? wp_unslash($_POST['understood']) : [];
        $result = GroupToggle::resolve(Settings::groups(), $posted, $understood);
        SettingsWriter::saveGroups($result['groups']);
        if (!empty($_POST['protected_users_present'])) {
            $chosen = isset($_POST['protected_users']) && is_array($_POST['protected_users']) ? array_map('intval', wp_unslash($_POST['protected_users'])) : [];
            $admins = array_map('intval', (array) get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 500]));
            update_option(UserManager::PROTECTED_OPTION, array_values(array_intersect(array_unique($chosen), $admins)), false);
        }
        $args =['page' => self::SLUG, 'divi5_mcp_saved' => '1'];
        if ($result['refused'] !== []) {
            $args['divi5_mcp_refused'] = implode(',', $result['refused']);
        }
        wp_safe_redirect(add_query_arg($args, admin_url('options-general.php')));
        exit;
    }

    public static function assets(string $hook): void
    {
        if ($hook !== 'settings_page_' . self::SLUG) {
            return;
        }
        $base = plugins_url('assets/', dirname(__DIR__, 2) . '/divi5-mcp.php');
        $version = defined('DIVI5_MCP_VERSION') ? DIVI5_MCP_VERSION : '0';
        wp_enqueue_style('divi5-mcp-admin', $base . 'admin.css', [], $version);
        wp_enqueue_script('divi5-mcp-admin', $base . 'admin.js', [], $version, true);
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to view this page.'), '', ['response' => 403]);
        }
        $endpoint = rest_url(RestController::REST_NAMESPACE . RestController::ROUTE);
        $command = sprintf('claude mcp add --transport http divi5 %s --header "Authorization: Basic BASE64_OF_USERNAME:APPLICATION_PASSWORD"', $endpoint);
        $divi = DiviSupport::status();
        $groups = Settings::groups();

        echo '<div class="wrap d5m">';
        self::renderHeader($divi, $groups);
        echo '<hr class="wp-header-end">';
        self::notices();
        OAuth\AdminSections::notice();
        PsiKeyField::notice();

        echo '<nav class="d5m-tabs" aria-label="Divi 5 MCP settings">';
        foreach (['connect' => 'Connect', 'groups' => 'Tool groups', 'plugins' => 'Plugins', 'activity' => 'Activity', 'system' => 'Updates and system'] as $id => $label) {
            echo '<a href="#d5m-' . esc_attr($id) . '" data-d5m-tab="' . esc_attr($id) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';

        // Connect
        echo '<section class="d5m-panel" id="d5m-connect">';
        echo '<div class="d5m-card">';
        OAuth\AdminSections::renderGuide($endpoint);
        echo '</div><div class="d5m-card">';
        OAuth\AdminSections::renderConnections();
        echo '</div><div class="d5m-card">';
        echo '<h2>Connect an AI client</h2>';
        echo '<p class="d5m-lead">With an application password, for any MCP client or script.</p>';
        echo '<p>Endpoint: <code>' . esc_html($endpoint) . '</code></p>';
        echo '<p>Create an application password under Users &gt; Profile, then base64-encode <code>username:application-password</code> and put it in place of the placeholder:</p>';
        echo '<p><code class="d5m-cmd">' . esc_html($command) . '</code></p>';
        echo '<p>The AI acts as that WordPress user; give it an account with only the rights it needs.</p>';
        echo '<div class="d5m-note"><p><strong>Know the limits of the protection.</strong> An AI connected with an administrator account can place scripts in page content (administrators may publish unfiltered HTML). The two-step confirmation of dangerous tools (the AI shows you a preview and needs your go-ahead in the chat) protects against accidents and simple manipulation, not against a fully compromised agent. Use a dedicated account for the AI, switch on only the groups you need, and review the audit log below regularly.</p></div>';
        echo '</div><div class="d5m-card">';
        OAuth\AdminSections::renderSwitches();
        echo '</div></section>';

        // Tool groups
        echo '<section class="d5m-panel" id="d5m-groups">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        echo '<div class="d5m-card">';
        echo '<h2>Tool groups</h2>';
        echo '<p class="d5m-lead">A group that is off does not exist for the AI. Switch on only what you need.</p>';
        echo '<table class="widefat striped d5m-groups"><thead><tr><th>Group</th><th>Enabled</th><th>Notes</th></tr></thead><tbody>';
        foreach (GroupInfo::sorted($groups) as $group => $on) {
            $dangerous = in_array($group, GroupToggle::DANGEROUS, true);
            echo '<tr class="' . ($dangerous ? 'd5m-danger-row' : '') . '"><td><span class="d5m-group-label">' . esc_html(GroupInfo::label($group)) . '</span> <strong>' . esc_html($group) . '</strong>';
            if ($dangerous) {
                echo ' <span class="d5m-badge d5m-badge-danger">Dangerous</span>';
            }
            echo '</td>';
            echo '<td><label><input type="checkbox" name="groups[' . esc_attr($group) . ']" value="1"' . ($on ? ' checked' : '') . '> on</label></td><td>';
            $description = GroupInfo::description($group);
            if ($description !== '') {
                echo '<p class="d5m-group-description">' . esc_html($description) . '</p>';
            }
            if ($group === 'siteground') {
                echo '<p>These tools change <code>.htaccess</code> and <code>wp-config.php</code> through the SiteGround plugins.</p>';
            }
            if ($dangerous) {
                echo '<p style="color:#b32d2e"><strong>Dangerous:</strong> an AI with these tools can break or lock the site. Every change needs a confirmation step: the AI shows you a preview first and should wait for your go-ahead, but only switch this on when you need it.</p>';
                if ($group === 'self_update') {
                    echo '<p style="color:#b32d2e"><strong>On by default: this lets the connected AI replace this plugin\'s code. It installs the newest release or a zip you upload (update_self), or the previous version (rollback_self). The zip is checked, the site is tested afterwards and a failing version is rolled back, but the code in the zip runs with full rights.</strong></p>';
                }
                if ($group === 'theme_files') {
                    echo '<p style="color:#b32d2e"><strong>The theme_files group lets the AI write functions.php and style.css of the active child theme, so it can run any PHP code. A broken functions.php is put back automatically after a failed health check.</strong></p>';
                }
                if ($group === 'plugins') {
                    echo '<p style="color:#b32d2e"><strong>The plugins group lets the AI install, activate and update plugins, and so run any code a plugin can run on this server.</strong></p>';
                }
                if (!$on) {
                    echo '<label class="d5m-understood"><input type="checkbox" name="understood[' . esc_attr($group) . ']" value="1"> I understand the risk</label>';
                }
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        echo '</div><div class="d5m-card">';
        self::renderProtected();
        echo '</div>';
        echo '<div class="d5m-savebar">';
        submit_button('Save settings', 'primary', 'submit', false);
        echo '</div>';
        echo '</form>';
        echo '</section>';

        // Plugins
        echo '<section class="d5m-panel" id="d5m-plugins">';
        echo '<div class="d5m-card">';
        echo '<h2>Supported plugins</h2>';
        echo '<p class="d5m-lead">Besides Divi itself, the AI can read and change the settings of these plugins. A plugin that is not active is simply reported as such by its tools.</p>';
        echo '<div class="d5m-plugins">' . Updater::supportedPluginsHtml(true) . '</div>'; // escaped in SupportedPlugins::html()
        echo '</div><div class="d5m-card">';
        PsiKeyField::render();
        echo '</div></section>';

        // Activity
        echo '<section class="d5m-panel" id="d5m-activity"><div class="d5m-card">';
        self::renderLog();
        echo '</div></section>';

        // Updates and system
        echo '<section class="d5m-panel" id="d5m-system">';
        echo '<div class="d5m-card">';
        Updater::render();
        echo '</div><div class="d5m-card">';
        echo '<h2>Versions</h2><table class="widefat striped d5m-versions"><tbody>';
        $versions = [
            'Divi 5 MCP' => defined('DIVI5_MCP_VERSION') ? DIVI5_MCP_VERSION : '?',
            'WordPress' => (string) get_bloginfo('version'),
            'PHP' => PHP_VERSION,
            'Divi' => defined('ET_BUILDER_VERSION') ? (string) constant('ET_BUILDER_VERSION') : 'not active',
            'Page tools' => ($divi['available'] ? 'available: ' : 'unavailable: ') . $divi['reason'],
        ];
        foreach ($versions as $label => $value) {
            echo '<tr><th>' . esc_html($label) . '</th><td>' . esc_html($value) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '</div></section>';

        echo '</div>';
    }

    /**
     * The top of the page: name, version and where things stand at a glance.
     *
     * @param array<string, mixed> $divi
     * @param array<string, bool> $groups
     */
    private static function renderHeader(array $divi, array $groups): void
    {
        $access = OAuth\OAuthSettings::mcpOn();
        try {
            $apps = count(OAuth\OAuthStore::connections());
        } catch (\Throwable $e) {
            $apps = 0;
        }
        try {
            $apps += count(AppPasswordClients::rows());
        } catch (\Throwable $e) {
            // the count stays at the apps connected through the consent screen
        }
        $enabled = count(array_filter($groups));
        echo '<div class="d5m-header">';
        echo '<div class="d5m-brand"><span class="d5m-mark" aria-hidden="true"><svg viewBox="0 0 32 32" width="40" height="40"><rect width="32" height="32" rx="8" fill="currentColor"/><path d="M9 9h6.2c4.4 0 7.3 2.8 7.3 7s-2.9 7-7.3 7H9V9zm3.4 3v8h2.7c2.4 0 3.9-1.6 3.9-4s-1.5-4-3.9-4h-2.7z" fill="#fff"/></svg></span>';
        echo '<div><h1>Divi 5 MCP</h1><p>Let your AI assistant build and manage this Divi site.</p></div></div>';
        echo '<div class="d5m-pills">';
        echo '<span class="d5m-pill ' . ($access ? 'd5m-ok' : 'd5m-off') . '"><i></i>' . ($access ? 'MCP access on' : 'MCP access off') . '</span>';
        echo '<span class="d5m-pill"><b>' . esc_html((string) $apps) . '</b> ' . ($apps === 1 ? 'connected client' : 'connected clients') . '</span>';
        echo '<span class="d5m-pill"><b>' . esc_html((string) $enabled) . '</b> of ' . esc_html((string) count($groups)) . ' groups on</span>';
        echo '<span class="d5m-pill ' . (!empty($divi['available']) ? 'd5m-ok' : 'd5m-warn') . '"><i></i>' . (!empty($divi['available']) ? 'Page tools ready' : 'Page tools unavailable') . '</span>';
        echo '<span class="d5m-pill">v' . esc_html(defined('DIVI5_MCP_VERSION') ? DIVI5_MCP_VERSION : '?') . '</span>';
        echo '</div></div>';
    }

    private static function renderProtected(): void
    {
        echo '<h2>Protected accounts</h2>';
        echo '<p>The MCP never deletes, demotes or edits (role, e-mail, login, password, names) a protected account. Always protected: the account the AI is connected with and the user whose e-mail is the site\'s administration e-mail (Settings &gt; General). Choose more administrators to protect (Ctrl/Cmd-click for several). Every other user, administrators included, can be changed or deleted by the AI after a preview and your go-ahead.</p>';
        echo '<input type="hidden" name="protected_users_present" value="1">';
        $listed = UserManager::listedProtectedIds();
        $admins = get_users(['role' => 'administrator', 'number' => 500, 'orderby' => 'login']);
        echo '<select class="d5m-select" name="protected_users[]" multiple size="' . esc_attr((string) max(3, min(10, count($admins)))) . '" style="min-width:20em">';
        foreach ($admins as $admin) {
            echo '<option value="' . esc_attr((string) $admin->ID) . '"' . (in_array((int) $admin->ID, $listed, true) ? ' selected' : '') . '>' . esc_html($admin->user_login . ' (' . $admin->display_name . ')') . '</option>';
        }
        echo '</select>';
    }

    private static function notices(): void
    {
        Updater::notice();
        if (isset($_GET['divi5_mcp_saved'])) {
            echo '<div class="notice notice-success"><p>Tool groups saved.</p></div>';
        }
        if (isset($_GET['divi5_mcp_refused']) && is_string($_GET['divi5_mcp_refused'])) {
            $refused = sanitize_text_field(wp_unslash($_GET['divi5_mcp_refused']));
            echo '<div class="notice notice-error"><p>Not enabled (tick "I understand the risk" to switch on): ' . esc_html($refused) . '</p></div>';
        }
    }

    private static function renderLog(): void
    {
        $filters = [];
        foreach (['tool', 'user', 'outcome'] as $key) {
            $param = 'log_' . $key;
            if (isset($_GET[$param]) && is_string($_GET[$param]) && $_GET[$param] !== '') {
                $filters[$key] = sanitize_text_field(wp_unslash($_GET[$param]));
            }
        }
        echo '<h2>Audit log (last 50)</h2>';
        echo '<form class="d5m-filter" method="get" action="' . esc_url(admin_url('options-general.php')) . '"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '">';
        foreach (['tool' => 'Tool', 'user' => 'User', 'outcome' => 'Outcome'] as $key => $label) {
            echo '<label>' . esc_html($label) . ' <input type="text" name="log_' . esc_attr($key) . '" value="' . esc_attr($filters[$key] ?? '') . '"></label> ';
        }
        submit_button('Filter', 'secondary', '', false);
        echo '</form>';
        try {
            $log = AuditLog::query($filters, 50, 1);
        } catch (\Throwable $e) {
            echo '<p>The audit log could not be read.</p>';
            return;
        }
        echo '<p>' . esc_html(sprintf('%d matching rows.', $log['total'])) . '</p>';
        echo '<div class="d5m-scroll"><table class="widefat striped d5m-log"><thead><tr><th>Time (UTC)</th><th>User</th><th>Tool</th><th>Risk</th><th>Outcome</th><th>Arguments</th><th>Message</th><th>ms</th></tr></thead><tbody>';
        foreach ($log['rows'] as $row) {
            echo '<tr>';
            $outcome = $row['outcome'] === 'did_not_finish' ? 'did not finish' : $row['outcome'];
            $who = isset($row['app']) ? $row['user_login'] . ' (app: ' . $row['app'] . ')' : $row['user_login'];
            foreach ([$row['time'], $who, $row['tool'], $row['risk'], $outcome] as $cell) {
                echo '<td>' . esc_html((string) $cell) . '</td>';
            }
            echo '<td><code>' . esc_html((string) json_encode($row['arguments'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</code></td>';
            echo '<td>' . esc_html($row['message']) . '</td><td>' . esc_html((string) $row['duration_ms']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
