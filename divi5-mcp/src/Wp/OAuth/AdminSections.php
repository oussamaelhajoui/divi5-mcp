<?php
namespace Divi5Mcp\Wp\OAuth;

use Divi5Mcp\Wp\AdminPage;

/**
 * The parts of Settings > Divi 5 MCP about connecting: the two switches, "Connect an app" (one block per client) and
 * "Connected apps" with Revoke. Every action is an admin-post request with a nonce, for manage_options only.
 */
final class AdminSections
{
    const SWITCHES = 'divi5_mcp_oauth_switches';
    const REVOKE = 'divi5_mcp_oauth_revoke';
    const REVOKE_ALL = 'divi5_mcp_oauth_revoke_all';

    public static function boot(): void
    {
        add_action('admin_post_' . self::SWITCHES, [self::class, 'saveSwitches']);
        add_action('admin_post_' . self::REVOKE, [self::class, 'revoke']);
        add_action('admin_post_' . self::REVOKE_ALL, [self::class, 'revokeAll']);
    }

    private static function guard(string $action): void
    {
        if (!current_user_can(AdminPage::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to change the Divi 5 MCP settings.'), '', ['response' => 403]);
        }
        check_admin_referer($action);
    }

    private static function done(string $notice): void
    {
        wp_safe_redirect(add_query_arg(['page' => AdminPage::SLUG, 'divi5_mcp_oauth' => $notice], admin_url('options-general.php')));
        exit;
    }

    public static function saveSwitches(): void
    {
        self::guard(self::SWITCHES);
        update_option(OAuthSettings::ACCESS_OPTION, !empty($_POST['mcp_access']) ? 'on' : 'off', true);
        update_option(OAuthSettings::OAUTH_OPTION, !empty($_POST['oauth']) ? 'on' : 'off', true);
        update_option(OAuthSettings::DOCUMENTS_OPTION, !empty($_POST['documents']) ? 'on' : 'off', true);
        self::done('switches');
    }

    public static function revoke(): void
    {
        self::guard(self::REVOKE);
        OAuthStore::revokeGrant(isset($_POST['grant']) && is_string($_POST['grant']) ? (int) $_POST['grant'] : 0);
        self::done('revoked');
    }

    public static function revokeAll(): void
    {
        self::guard(self::REVOKE_ALL);
        OAuthStore::revokeAll();
        self::done('revoked_all');
    }

    /** The notice after one of this class's actions; printed at the top of the settings page. */
    public static function notice(): void
    {
        $notice = isset($_GET['divi5_mcp_oauth']) && is_string($_GET['divi5_mcp_oauth']) ? $_GET['divi5_mcp_oauth'] : '';
        $messages = ['switches' => 'Access settings saved.', 'revoked' => 'The connection was ended.', 'revoked_all' => 'All connections were ended.'];
        if (isset($messages[$notice])) {
            echo '<div class="notice notice-success"><p>' . esc_html($messages[$notice]) . '</p></div>';
        }
    }

    /** All three parts in one go; AdminPage::render() places them itself. */
    public static function render(string $endpoint): void
    {
        self::notice();
        self::renderSwitches();
        self::renderGuide($endpoint);
        self::renderConnections();
    }

    public static function renderSwitches(): void
    {
        echo '<h2>MCP access</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SWITCHES) . '">';
        wp_nonce_field(self::SWITCHES);
        echo '<p class="d5m-lead">Who may reach the MCP endpoint of this site.</p>';
        echo '<p class="d5m-switch-row"><label><input type="checkbox" name="mcp_access" value="1"' . (OAuthSettings::mcpOn() ? ' checked' : '') . '> <strong>MCP access</strong></label><br>';
        echo 'Off: the MCP endpoint, upload links and the connection endpoints answer every caller with an error, whether it uses an application password or a connected app. Connections are kept and work again when you switch it back on.</p>';
        echo '<p class="d5m-switch-row"><label><input type="checkbox" name="oauth" value="1"' . (OAuthSettings::oauthOn() ? ' checked' : '') . '> <strong>Apps may connect without an application password</strong></label><br>';
        echo 'Off: only application passwords work. Apps that are connected already are refused until you switch it back on.</p>';
        echo '<p class="d5m-switch-row"><label><input type="checkbox" name="documents" value="1"' . (OAuthSettings::documentsOn() ? ' checked' : '') . '> <strong>Apps may identify themselves with a metadata document</strong></label><br>';
        echo 'An app can name itself by an https address where its name and return addresses are published; this server fetches that document (public https hosts only) when you are asked to allow the app. Off: this server fetches nothing and apps register themselves here instead. Switch it off if connecting fails because this server cannot make outgoing https requests.</p>';
        submit_button('Save access settings', 'secondary', 'submit', false);
        echo '</form>';
    }

    /**
     * How to connect each client. Sources (read 2026-11-28):
     * - Claude web/desktop: claude.com/docs/connectors/building/authentication and
     *   support.claude.com/en/articles/11175166-getting-started-with-custom-connectors-using-remote-mcp
     * - Claude Code: code.claude.com/docs/en/mcp
     * - ChatGPT: developers.openai.com/apps-sdk/deploy/connect-chatgpt and developers.openai.com/apps-sdk/build/auth
     * - Codex: developers.openai.com/codex/mcp
     * - Cursor: cursor.com/docs/context/mcp
     */
    public static function renderGuide(string $endpoint): void
    {
        echo '<h2>Connect an app</h2>';
        $problem = OAuthSettings::problem();
        if ($problem !== null) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($problem) . ' Until then, connect with an application password (below).</p></div>';
            return;
        }
        $url = '<code>' . esc_html($endpoint) . '</code>';
        echo '<p class="d5m-lead">No password needed: paste the address in the app, log in here and click Allow.</p>';
        echo '<p><code class="d5m-cmd d5m-endpoint">' . esc_html($endpoint) . '</code></p>';
        echo '<p>These apps need only the address of this site\'s MCP endpoint: ' . $url . '. The app opens this site in your browser, you log in as an administrator and click Allow. No password is copied anywhere. The app then acts as the administrator who clicked Allow.</p>';
        echo '<p>Claude and ChatGPT connect from their own servers, so this site must be reachable from the internet over https (not a local or password-protected staging site). Claude Code, Codex and Cursor connect from your own computer.</p>';

        echo '<div class="d5m-apps"><div class="d5m-app">';
        echo '<h3>Claude (web and desktop app)</h3>';
        echo '<ol><li>In Claude open <em>Customize &gt; Connectors</em>, choose <em>+ Add</em> and then <em>Add custom connector</em>. (On Team and Enterprise plans an owner adds it under <em>Organization settings &gt; Connectors</em>.)</li>';
        echo '<li>Give it a name and paste ' . $url . ' as the URL. Leave the OAuth client fields empty and choose <em>Add</em>.</li>';
        echo '<li>Choose <em>Connect</em>; log in here and click <em>Allow</em>.</li></ol>';

        echo '</div><div class="d5m-app">';
        echo '<h3>ChatGPT</h3>';
        echo '<ol><li>In ChatGPT open the plugins page (chatgpt.com/plugins), choose <em>+</em> and then <em>Add custom MCP server</em>. Custom MCP servers need developer mode, which your plan or workspace must allow.</li>';
        echo '<li>Give it a name, paste ' . $url . ' as the URL, choose OAuth as the authentication and create it.</li>';
        echo '<li>Log in here and click <em>Allow</em>.</li></ol>';

        echo '</div><div class="d5m-app">';
        echo '<h3>Claude Code</h3>';
        echo '<p><code class="d5m-cmd">' . esc_html('claude mcp add --transport http divi5 ' . $endpoint) . '</code></p>';
        echo '<p>Then type <code>/mcp</code> inside Claude Code, choose <em>divi5</em> and <em>Authenticate</em>.</p>';

        echo '</div><div class="d5m-app">';
        echo '<h3>Codex</h3>';
        echo '<p><code class="d5m-cmd">' . esc_html('codex mcp add divi5 --url ' . $endpoint) . '</code></p><p><code class="d5m-cmd">codex mcp login divi5</code></p>';

        echo '</div><div class="d5m-app">';
        echo '<h3>Cursor</h3>';
        echo '<p>Add this to <code>.cursor/mcp.json</code> in your project (or <code>~/.cursor/mcp.json</code> for all projects); Cursor then asks you to log in:</p>';
        echo '<pre class="d5m-cmd"><code>' . esc_html((string) wp_json_encode(['mcpServers' => ['divi5' => ['url' => $endpoint]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</code></pre>';

        echo '</div><div class="d5m-app">';
        echo '<h3>Application password</h3>';
        echo '<p>Every other MCP client, and scripts, can keep using a WordPress application password as described under "Connect an AI client" below.</p>';
        echo '</div></div>';
    }

    public static function renderConnections(): void
    {
        self::renderOAuthConnections();
        self::renderAppPasswordClients();
    }

    /** Clients that called the MCP endpoint with a WordPress application password in the last 30 days. */
    private static function renderAppPasswordClients(): void
    {
        try {
            $rows = \Divi5Mcp\Wp\AppPasswordClients::rows();
        } catch (\Throwable $e) {
            $rows = [];
        }
        echo '<h3 class="d5m-subhead">Connected with an application password</h3>';
        if ($rows === []) {
            echo '<p class="d5m-empty">No client has used an application password in the last 30 days. A client shows up here after its next call.</p>';
            return;
        }
        echo '<p>These clients called the MCP tools with a WordPress application password in the last 30 days. To end one, revoke its application password on the profile of that user.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Application password</th><th>User</th><th>Last used (UTC)</th><th></th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td>' . esc_html($row['name'] !== '' ? $row['name'] : 'Unnamed') . '</td>';
            echo '<td>' . esc_html($row['user_login']) . '</td>';
            echo '<td>' . esc_html(gmdate('Y-m-d H:i', $row['last_used'])) . '</td>';
            echo '<td><a class="button button-small" href="' . esc_url(get_edit_user_link($row['user_id']) . '#application-passwords-section') . '">Manage</a></td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function renderOAuthConnections(): void
    {
        echo '<h2>Connected apps</h2>';
        try {
            $connections = OAuthStore::connections();
        } catch (\Throwable $e) {
            echo '<p>The connections could not be read.</p>';
            return;
        }
        if ($connections === []) {
            echo '<p class="d5m-empty">No app is connected. Apps that connect through the consent screen appear here.</p>';
            return;
        }
        echo '<p>Each app below can use the MCP tools as the user shown, until you revoke it. The app name is what the app calls itself.</p>';
        echo '<table class="widefat striped"><thead><tr><th>App</th><th>User</th><th>Connected on (UTC)</th><th>Last used (UTC)</th><th></th></tr></thead><tbody>';
        foreach ($connections as $connection) {
            $user = get_userdata($connection['user_id']);
            echo '<tr><td>' . esc_html($connection['app'] !== '' ? $connection['app'] : 'Unknown app') . '</td>';
            echo '<td>' . esc_html($user ? (string) $user->user_login : 'deleted user') . '</td>';
            echo '<td>' . esc_html(gmdate('Y-m-d H:i', $connection['created_at'])) . '</td>';
            echo '<td>' . esc_html($connection['last_used'] > 0 ? gmdate('Y-m-d H:i', $connection['last_used']) : 'never') . '</td><td>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
            echo '<input type="hidden" name="action" value="' . esc_attr(self::REVOKE) . '">';
            echo '<input type="hidden" name="grant" value="' . esc_attr((string) $connection['id']) . '">';
            wp_nonce_field(self::REVOKE);
            submit_button('Revoke', 'small delete', 'submit', false);
            echo '</form></td></tr>';
        }
        echo '</tbody></table>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:8px">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::REVOKE_ALL) . '">';
        wp_nonce_field(self::REVOKE_ALL);
        submit_button('Revoke all', 'delete', 'submit', false);
        echo '</form>';
    }
}
