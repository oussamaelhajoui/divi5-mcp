<?php
namespace Divi5Mcp\Wp;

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

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to view this page.'), '', ['response' => 403]);
        }
        $endpoint = rest_url(RestController::REST_NAMESPACE . RestController::ROUTE);
        $command = sprintf('claude mcp add --transport http divi5 %s --header "Authorization: Basic BASE64_OF_USERNAME:APPLICATION_PASSWORD"', $endpoint);

        echo '<div class="wrap"><h1>Divi 5 MCP</h1>';
        self::notices();
        Updater::render();

        echo '<h2>Connect an AI client</h2>';
        echo '<p>Endpoint: <code>' . esc_html($endpoint) . '</code></p>';
        echo '<p>Create an application password under Users &gt; Profile, then base64-encode <code>username:application-password</code> and put it in place of the placeholder:</p>';
        echo '<p><code>' . esc_html($command) . '</code></p>';
        echo '<p>The AI acts as that WordPress user; give it an account with only the rights it needs.</p>';
        echo '<p><strong>Know the limits of the protection.</strong> An AI connected with an administrator account can place scripts in page content (administrators may publish unfiltered HTML). The two-step confirmation of dangerous tools (the AI shows you a preview and needs your go-ahead in the chat) protects against accidents and simple manipulation, not against a fully compromised agent. Use a dedicated account for the AI, switch on only the groups you need, and review the audit log below regularly.</p>';

        OAuth\AdminSections::render($endpoint);

        echo '<h2>Tool groups</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        echo '<table class="widefat striped"><thead><tr><th>Group</th><th>Enabled</th><th>Notes</th></tr></thead><tbody>';
        foreach (Settings::groups() as $group => $on) {
            $dangerous = in_array($group, GroupToggle::DANGEROUS, true);
            echo '<tr><td><strong>' . esc_html($group) . '</strong></td>';
            echo '<td><label><input type="checkbox" name="groups[' . esc_attr($group) . ']" value="1"' . ($on ? ' checked' : '') . '> on</label></td><td>';
            if ($group === 'siteground') {
                echo '<p>These tools change <code>.htaccess</code> and <code>wp-config.php</code> through the SiteGround plugins.</p>';
            }
            if ($dangerous) {
                echo '<p style="color:#b32d2e"><strong>Dangerous:</strong> an AI with these tools can break or lock the site. Every change needs a confirmation step: the AI shows you a preview first and should wait for your go-ahead, but only switch this on when you need it.</p>';
                if ($group === 'self_update') {
                    echo '<p style="color:#b32d2e"><strong>On by default: this lets the connected AI replace this plugin\'s code. It installs a zip you upload (update_self) or the previous version (rollback_self). The zip is checked, the site is tested afterwards and a failing version is rolled back, but the code in the zip runs with full rights.</strong></p>';
                }
                if ($group === 'theme_files') {
                    echo '<p style="color:#b32d2e"><strong>The theme_files group lets the AI write functions.php and style.css of the active child theme, so it can run any PHP code. A broken functions.php is put back automatically after a failed health check.</strong></p>';
                }
                if ($group === 'plugins') {
                    echo '<p style="color:#b32d2e"><strong>The plugins group lets the AI install, activate and update plugins, and so run any code a plugin can run on this server.</strong></p>';
                }
                if (!$on) {
                    echo '<label><input type="checkbox" name="understood[' . esc_attr($group) . ']" value="1"> I understand the risk</label>';
                }
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        self::renderProtected();
        submit_button('Save settings');
        echo '</form>';
        PsiKeyField::notice();
        PsiKeyField::render();

        $divi = DiviSupport::status();
        echo '<h2>Versions</h2><table class="widefat striped"><tbody>';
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

        echo '<h2>Supported plugins</h2>';
        echo '<p>Besides Divi itself, the AI can read and change the settings of these plugins. A plugin that is not active is simply reported as such by its tools.</p>';
        echo Updater::supportedPluginsHtml(true); // escaped in SupportedPlugins::html()

        self::renderLog();
        echo '</div>';
    }

    private static function renderProtected(): void
    {
        echo '<h2>Protected accounts</h2>';
        echo '<p>The MCP never deletes, demotes or edits (role, e-mail, login, password, names) a protected account. Always protected: the account the AI is connected with and the user whose e-mail is the site\'s administration e-mail (Settings &gt; General). Choose more administrators to protect (Ctrl/Cmd-click for several). Every other user, administrators included, can be changed or deleted by the AI after a preview and your go-ahead.</p>';
        echo '<input type="hidden" name="protected_users_present" value="1">';
        $listed = UserManager::listedProtectedIds();
        $admins = get_users(['role' => 'administrator', 'number' => 500, 'orderby' => 'login']);
        echo '<select name="protected_users[]" multiple size="' . esc_attr((string) max(3, min(10, count($admins)))) . '" style="min-width:20em">';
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
        echo '<form method="get" action="' . esc_url(admin_url('options-general.php')) . '"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '">';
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
        echo '<table class="widefat striped"><thead><tr><th>Time (UTC)</th><th>User</th><th>Tool</th><th>Risk</th><th>Outcome</th><th>Arguments</th><th>Message</th><th>ms</th></tr></thead><tbody>';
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
        echo '</tbody></table>';
    }
}
