<?php
namespace Divi5Mcp\Wp\OAuth;

use Divi5Mcp\OAuth\AuthorizeRules;
use Divi5Mcp\OAuth\Metadata;
use Divi5Mcp\OAuth\RedirectUri;
use Divi5Mcp\Wp\Settings;

/**
 * The authorization endpoint's screen in wp-admin (admin-post.php): a logged-in administrator sees which app asks for
 * access and allows or denies it.
 *
 * The browser is sent to the client only after the administrator answered the form, and only to a redirect URI that is
 * registered for that client; every problem before that is shown here (never an automatic redirect). The form carries
 * a nonce made for this user, this exact request and the moment it was shown, and the page may not be framed.
 */
final class ConsentScreen
{
    const SHOW = 'divi5_mcp_authorize';
    const DECIDE = 'divi5_mcp_authorize_decide';
    const CAPABILITY = 'manage_options';
    /** A consent form can be answered for ten minutes. */
    const FORM_TTL = 600;
    const CLOCK_SKEW = 60;

    public static function register(): void
    {
        add_action('admin_post_' . self::SHOW, [self::class, 'show']);
        add_action('admin_post_nopriv_' . self::SHOW, [self::class, 'login']);
        add_action('admin_post_' . self::DECIDE, [self::class, 'decide']);
        add_action('admin_post_nopriv_' . self::DECIDE, [self::class, 'loggedOut']);
    }

    /**
     * The address of the screen for an authorization request.
     *
     * @param array<string, string> $fields from AuthorizeRules::fields()
     */
    public static function url(array $fields): string
    {
        $query = ['action' => self::SHOW];
        foreach ($fields as $name => $value) {
            if ($value !== '') {
                $query[$name] = $value;
            }
        }
        return admin_url('admin-post.php') . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** Not logged in: the normal WordPress login, which comes back to this address. */
    public static function login(): void
    {
        if (isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) !== 'GET') {
            self::loggedOut();
        }
        auth_redirect();
        exit;
    }

    public static function loggedOut(): void
    {
        self::page('You are logged out', '<p>Your login ended before you answered. Go back to the app and start connecting again.</p>', 403);
    }

    private static function nonceAction(array $fields, int $shownAt): string
    {
        return 'divi5_mcp_consent_' . AuthorizeRules::requestKey($fields) . '_' . $shownAt;
    }

    /**
     * Everything that must hold before the form is shown AND before a decision counts. Ends the request with a page
     * or a redirect when it does not.
     *
     * @param array<string, string> $fields
     * @return array{id: int, client_id: string, kind: string, name: string, redirect_uris: string[]} the client
     */
    private static function checked(array $fields): array
    {
        if (!OAuthSettings::available()) {
            self::page('Connecting is switched off', '<p>' . esc_html((string) OAuthSettings::problem()) . '</p>', 403);
        }
        if (!current_user_can(self::CAPABILITY)) {
            $user = wp_get_current_user();
            self::page(
                'Only an administrator can connect an app',
                '<p>You are logged in as <strong>' . esc_html((string) $user->user_login) . '</strong>, who may not manage this site\'s settings. '
                . 'Nothing was connected.</p><p><a href="' . esc_url(wp_logout_url(self::url($fields))) . '">Log in with another account</a></p>',
                403
            );
        }
        $client = ClientDirectory::find($fields['client_id']);
        if (is_string($client)) {
            self::page('This app cannot be connected', '<p>' . esc_html($client) . '</p>', 400);
        }
        // Never redirect to an address that is not registered for this client: the problem is shown here instead.
        if (RedirectUri::match($fields['redirect_uri'], $client['redirect_uris']) === null) {
            self::page('This app cannot be connected', '<p>The address the app wants to return to is not one it registered on this site. Nothing was connected.</p>', 400);
        }
        $problem = AuthorizeRules::problem($fields, OAuthSettings::resource());
        if ($problem !== null) {
            // Shown here, with a link back to the app, instead of an automatic redirect: a link to this endpoint
            // must not work as a redirector to whatever address someone registered.
            $link = self::result($fields, ['error' => $problem['error'], 'error_description' => $problem['description']]);
            self::page(
                'This app cannot be connected',
                '<p>The app <strong>' . esc_html($client['name']) . '</strong> sent a request this site cannot accept: ' . esc_html($problem['description']) . ' Nothing was connected.</p>'
                . '<p><a rel="noreferrer" href="' . esc_url($link) . '">Return to the app at ' . esc_html(RedirectUri::displayHost($fields['redirect_uri'])) . '</a></p>',
                400
            );
        }
        return $client;
    }

    /** GET, logged in: the consent form. */
    public static function show(): void
    {
        if (isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) !== 'GET') {
            self::page('Not possible', '<p>Start connecting from the app.</p>', 405);
        }
        $fields = AuthorizeRules::fields(wp_unslash($_GET));
        $client = self::checked($fields);
        // A consent in progress: the client must not be pruned to make room while this form is open.
        OAuthStore::touchClient($client['id']);
        $user = wp_get_current_user();
        $shownAt = time();
        $host = RedirectUri::displayHost($fields['redirect_uri']);
        $local = RedirectUri::isLoopback($fields['redirect_uri']);
        $groups = array_keys(array_filter(Settings::groups()));
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);

        $html = '<p class="lead">The app <strong>' . esc_html($client['name']) . '</strong> wants to connect to <strong>' . esc_html($site) . '</strong>.</p>';
        $html .= '<table>';
        $html .= '<tr><th>App</th><td>' . esc_html($client['name']) . '<br><small>The name is what the app calls itself; this site cannot verify it.</small></td></tr>';
        if ($client['kind'] === 'cimd') {
            $html .= '<tr><th>Identified by</th><td><code>' . esc_html($client['client_id']) . '</code></td></tr>';
        }
        $html .= '<tr><th>Returns to</th><td><code>' . esc_html($host) . '</code>'
            . ($local ? '<br><small>An app on the computer you are using right now. Any program on this computer could have started this request.</small>' : '') . '</td></tr>';
        $html .= '<tr><th>Acts as</th><td>' . esc_html((string) $user->user_login) . ' (' . esc_html((string) $user->display_name) . ')</td></tr>';
        $html .= '<tr><th>Site</th><td><code>' . esc_html((string) home_url()) . '</code></td></tr>';
        $html .= '</table>';
        $html .= '<p class="warn"><strong>If you allow this, the app can act on this site as ' . esc_html((string) $user->user_login)
            . ', with all of that user\'s rights, within the tool groups that are switched on under Settings &gt; Divi 5 MCP.</strong> '
            . 'It can read and change pages, media and settings without asking you each time. Allow it only if you started connecting this app yourself, just now.</p>';
        $html .= '<p><small>Tool groups switched on now: ' . esc_html($groups === [] ? 'none' : implode(', ', $groups)) . '. You can end the connection at any time under Settings &gt; Divi 5 MCP &gt; Connected apps.</small></p>';
        $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr(self::DECIDE) . '">';
        $html .= '<input type="hidden" name="shown_at" value="' . esc_attr((string) $shownAt) . '">';
        $html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::nonceAction($fields, $shownAt))) . '">';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        $html .= '<p class="buttons"><button type="submit" name="decision" value="deny" class="deny">Deny</button> '
            . '<button type="submit" name="decision" value="allow" class="allow">Allow</button></p>';
        $html .= '</form>';
        self::page('Connect an app', $html, 200);
    }

    /** POST, logged in: the answer to the form. */
    public static function decide(): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper((string) $_SERVER['REQUEST_METHOD']) !== 'POST') {
            self::page('Not possible', '<p>Start connecting from the app.</p>', 405);
        }
        $fields = AuthorizeRules::fields(wp_unslash($_POST));
        $shownAt = isset($_POST['shown_at']) && is_string($_POST['shown_at']) && ctype_digit($_POST['shown_at']) ? (int) $_POST['shown_at'] : 0;
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce']) ? $_POST['_wpnonce'] : '';
        $now = time();
        // A form "shown in the future" is allowed up to a minute: the clock of a server can be set back a little between
        // showing and answering, and two servers behind a load balancer rarely agree to the second.
        if ($shownAt > $now + self::CLOCK_SKEW || $shownAt < $now - self::FORM_TTL || wp_verify_nonce($nonce, self::nonceAction($fields, $shownAt)) === false) {
            self::page('This form has expired', '<p>Nothing was connected. Go back to the app and start connecting again.</p>', 403);
        }
        $client = self::checked($fields);
        $decision = isset($_POST['decision']) && is_string($_POST['decision']) ? $_POST['decision'] : '';
        if ($decision !== 'allow') {
            self::back($fields, ['error' => 'access_denied', 'error_description' => 'The site owner denied the request.']);
        }
        $code = OAuthStore::createCode(
            $client,
            get_current_user_id(),
            $fields['redirect_uri'],
            $fields['code_challenge'],
            OAuthSettings::resource(),
            Metadata::grantedScope($fields['scope'])
        );
        if ($code === null) {
            self::back($fields, ['error' => 'server_error', 'error_description' => 'The site could not store the authorization.']);
        }
        self::back($fields, ['code' => $code]);
    }

    /**
     * The client's (already verified) redirect URI with the result, the state as it came and this server's issuer
     * (RFC 9207).
     *
     * @param array<string, string> $fields
     * @param array<string, string> $result
     */
    private static function result(array $fields, array $result): string
    {
        if ($fields['state'] !== '') {
            $result['state'] = $fields['state'];
        }
        $result['iss'] = OAuthSettings::issuer();
        return RedirectUri::withParams($fields['redirect_uri'], $result);
    }

    /**
     * Sends the browser back to the client after the administrator answered the form (Allow or Deny).
     *
     * @param array<string, string> $fields
     * @param array<string, string> $result
     */
    private static function back(array $fields, array $result): void
    {
        self::protect();
        // Not wp_safe_redirect: the target is another host by design, and it was matched against the client's registered URIs.
        wp_redirect(self::result($fields, $result), 302, 'divi5-mcp');
        exit;
    }

    private static function protect(): void
    {
        nocache_headers();
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'");
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
    }

    /** A page of its own, without the admin menu, other plugins' notices or any script. Ends the request. */
    private static function page(string $title, string $html, int $status): void
    {
        self::protect();
        status_header($status);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . esc_html($title) . '</title><style>'
            . 'body{background:#f0f0f1;color:#1d2327;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;margin:0;padding:24px}'
            . 'main{background:#fff;border:1px solid #c3c4c7;max-width:560px;margin:5vh auto;padding:24px 28px}'
            . 'h1{font-size:22px;margin:0 0 16px}table{border-collapse:collapse;width:100%;margin:12px 0}'
            . 'th,td{text-align:left;vertical-align:top;padding:8px 6px;border-top:1px solid #dcdcde}th{width:30%;font-weight:600}'
            . 'code{word-break:break-all}small{color:#50575e}.warn{background:#fcf0f1;border-left:4px solid #b32d2e;padding:10px 12px}'
            . '.buttons{text-align:right;margin:20px 0 0}button{font-size:15px;padding:8px 18px;border-radius:3px;cursor:pointer}'
            . '.allow{background:#2271b1;border:1px solid #2271b1;color:#fff}.deny{background:#f6f7f7;border:1px solid #8c8f94;color:#1d2327}'
            . '</style></head><body><main><h1>' . esc_html($title) . '</h1>' . $html . '</main></body></html>';
        exit;
    }
}
