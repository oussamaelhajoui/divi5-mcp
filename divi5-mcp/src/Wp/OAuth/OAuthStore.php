<?php
namespace Divi5Mcp\Wp\OAuth;

use Divi5Mcp\OAuth\ResourceUri;
use Divi5Mcp\OAuth\Tokens;

/**
 * Storage of OAuth clients, connections ("grants") and their codes and tokens, in three small tables.
 *
 * Tables instead of options because a code and a refresh token must be claimed exactly once: that needs one atomic
 * UPDATE ... WHERE used_at = 0, and a lookup by hash needs an index. Codes and tokens are stored as SHA-256 hashes only.
 */
final class OAuthStore
{
    const SCHEMA_OPTION = 'divi5_mcp_oauth_schema';
    const SCHEMA_VERSION = '1';
    const PRUNED_OPTION = 'divi5_mcp_oauth_pruned';

    /** Registered clients kept at most; registration is refused beyond it once nothing can be pruned. */
    const MAX_CLIENTS = 200;
    const REGISTRATIONS_PER_IP_HOUR = 20;
    const REGISTRATIONS_PER_HOUR = 60;
    /**
     * A registered client nobody approved is removed after a day. When the table is full, the oldest such clients make
     * room, but never one that was registered, or shown to an administrator for consent, within the last hour.
     */
    const UNUSED_CLIENT_TTL = 86400;
    const UNUSED_CLIENT_MIN_AGE = 3600;
    /** Set when the tables could not be created; no new attempt while it lasts. */
    const INSTALL_FAILED = 'divi5_mcp_oauth_install_failed';
    const INSTALL_RETRY_AFTER = 600;
    /** An approved client without any connection left is removed after 90 days. */
    const IDLE_CLIENT_TTL = 7776000;
    /** A rotated refresh token stays known this long, so its reuse is recognised. */
    const ROTATED_MEMORY = 1209600;

    const ERROR_RATE = 'rate';
    const ERROR_FULL = 'full';

    /** @var bool */
    private static $ready = false;

    public static function clients(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'divi5_mcp_oauth_clients';
    }

    public static function grants(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'divi5_mcp_oauth_grants';
    }

    public static function tokens(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'divi5_mcp_oauth_tokens';
    }

    public static function ensureTables(): bool
    {
        if (self::$ready) {
            return true;
        }
        global $wpdb;
        $found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'divi5_mcp_oauth_') . '%'));
        if (count((array) $found) < 3 || get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            // Callers without a login reach this: when creating the tables failed, it is not tried again for a few
            // minutes (and everything that needs them keeps answering "no").
            if (get_transient(self::INSTALL_FAILED)) {
                return false;
            }
            self::install();
            $found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'divi5_mcp_oauth_') . '%'));
            if (count((array) $found) < 3) {
                set_transient(self::INSTALL_FAILED, 1, self::INSTALL_RETRY_AFTER);
            }
        }
        self::$ready = count((array) $found) >= 3;
        return self::$ready;
    }

    private static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $clients = self::clients();
        $grants = self::grants();
        $tokens = self::tokens();
        dbDelta([
            "CREATE TABLE {$clients} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_key char(64) NOT NULL DEFAULT '',
  client_id text NOT NULL,
  kind varchar(8) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL DEFAULT '',
  redirect_uris text NOT NULL,
  created_at int(10) unsigned NOT NULL DEFAULT 0,
  authorized_at int(10) unsigned NOT NULL DEFAULT 0,
  ip_hash char(64) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY client_key (client_key),
  KEY created_at (created_at)
) {$charset};",
            "CREATE TABLE {$grants} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_ref bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  resource text NOT NULL,
  scope varchar(100) NOT NULL DEFAULT '',
  created_at int(10) unsigned NOT NULL DEFAULT 0,
  last_used int(10) unsigned NOT NULL DEFAULT 0,
  expires_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY client_ref (client_ref),
  KEY user_id (user_id)
) {$charset};",
            "CREATE TABLE {$tokens} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(8) NOT NULL DEFAULT '',
  hash char(64) NOT NULL DEFAULT '',
  grant_id bigint(20) unsigned NOT NULL DEFAULT 0,
  expires_at int(10) unsigned NOT NULL DEFAULT 0,
  used_at int(10) unsigned NOT NULL DEFAULT 0,
  data text NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY hash (hash),
  KEY grant_id (grant_id),
  KEY expires_at (expires_at)
) {$charset};",
        ]);
        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    // ------------------------------------------------------------------ clients

    /** The caller's address as a keyed hash, for the registration limit; never the address itself. */
    public static function ipHash(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
        return $ip === '' ? '' : hash_hmac('sha256', $ip, (string) wp_salt('auth'));
    }

    /**
     * Stores a dynamically registered client.
     *
     * @param string[] $redirectUris
     * @return array{client_id: string, created_at: int}|string the new client, or ERROR_RATE / ERROR_FULL
     */
    public static function registerClient(string $name, array $redirectUris)
    {
        global $wpdb;
        if (!self::ensureTables()) {
            return self::ERROR_FULL;
        }
        $clients = self::clients();
        $now = time();
        $ipHash = self::ipHash();
        $lastHour = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$clients} WHERE kind = 'dcr' AND created_at > %d", $now - HOUR_IN_SECONDS));
        $byCaller = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$clients} WHERE kind = 'dcr' AND created_at > %d AND ip_hash = %s", $now - HOUR_IN_SECONDS, $ipHash));
        if ($lastHour >= self::REGISTRATIONS_PER_HOUR || $byCaller >= self::REGISTRATIONS_PER_IP_HOUR) {
            return self::ERROR_RATE;
        }
        self::pruneClients($now);
        if ((int) $wpdb->get_var("SELECT COUNT(*) FROM {$clients}") >= self::MAX_CLIENTS) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$clients} WHERE authorized_at = 0 AND created_at < %d ORDER BY created_at ASC LIMIT 50",
                $now - self::UNUSED_CLIENT_MIN_AGE
            ));
            if ((int) $wpdb->get_var("SELECT COUNT(*) FROM {$clients}") >= self::MAX_CLIENTS) {
                return self::ERROR_FULL;
            }
        }
        $clientId = 'divi5-' . bin2hex(random_bytes(16));
        $ok = $wpdb->insert($clients, [
            'client_key' => hash('sha256', $clientId),
            'client_id' => $clientId,
            'kind' => 'dcr',
            'name' => $name,
            'redirect_uris' => (string) wp_json_encode(array_values($redirectUris)),
            'created_at' => $now,
            'authorized_at' => 0,
            'ip_hash' => $ipHash,
        ], ['%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s']);
        return $ok ? ['client_id' => $clientId, 'created_at' => $now] : self::ERROR_FULL;
    }

    /**
     * An administrator is looking at the consent form of this client: it counts as fresh again, so making room for
     * new registrations does not remove it while the form is open.
     */
    public static function touchClient(int $id): void
    {
        global $wpdb;
        if ($id > 0 && self::ensureTables()) {
            $wpdb->query($wpdb->prepare('UPDATE ' . self::clients() . ' SET created_at = %d WHERE id = %d AND authorized_at = 0', time(), $id));
        }
    }

    /** Clients nobody approved within a day, and approved clients whose last connection ended long ago. */
    private static function pruneClients(int $now): void
    {
        global $wpdb;
        $clients = self::clients();
        $grants = self::grants();
        $wpdb->query($wpdb->prepare("DELETE FROM {$clients} WHERE authorized_at = 0 AND created_at < %d", $now - self::UNUSED_CLIENT_TTL));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$clients} WHERE authorized_at > 0 AND authorized_at < %d AND id NOT IN (SELECT client_ref FROM {$grants})",
            $now - self::IDLE_CLIENT_TTL
        ));
    }

    /**
     * @return array{id: int, client_id: string, kind: string, name: string, redirect_uris: string[]}|null
     */
    public static function client(string $clientId): ?array
    {
        global $wpdb;
        if ($clientId === '' || strlen($clientId) > 600 || !self::ensureTables()) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::clients() . ' WHERE client_key = %s', hash('sha256', $clientId)), ARRAY_A);
        return is_array($row) && hash_equals((string) $row['client_id'], $clientId) ? self::clientRow($row) : null;
    }

    /** @return array{id: int, client_id: string, kind: string, name: string, redirect_uris: string[]}|null */
    private static function clientByRef(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::clients() . ' WHERE id = %d', $id), ARRAY_A);
        return is_array($row) ? self::clientRow($row) : null;
    }

    /** @return array{id: int, client_id: string, kind: string, name: string, redirect_uris: string[]} */
    private static function clientRow(array $row): array
    {
        $uris = json_decode((string) $row['redirect_uris'], true);
        return [
            'id' => (int) $row['id'],
            'client_id' => (string) $row['client_id'],
            'kind' => (string) $row['kind'],
            'name' => (string) $row['name'],
            'redirect_uris' => is_array($uris) ? array_values(array_filter($uris, 'is_string')) : [],
        ];
    }

    /**
     * Stores (or refreshes) a client that identifies itself with a metadata document; called when its owner approves it.
     *
     * @param string[] $redirectUris
     */
    private static function saveDocumentClient(string $clientId, string $name, array $redirectUris): int
    {
        global $wpdb;
        $existing = self::client($clientId);
        $uris = (string) wp_json_encode(array_values($redirectUris));
        if ($existing !== null) {
            $wpdb->update(self::clients(), ['name' => $name, 'redirect_uris' => $uris], ['id' => $existing['id']], ['%s', '%s'], ['%d']);
            return $existing['id'];
        }
        $wpdb->insert(self::clients(), [
            'client_key' => hash('sha256', $clientId),
            'client_id' => $clientId,
            'kind' => 'cimd',
            'name' => $name,
            'redirect_uris' => $uris,
            'created_at' => time(),
            'authorized_at' => 0,
            'ip_hash' => '',
        ], ['%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s']);
        return (int) $wpdb->insert_id;
    }

    // ------------------------------------------------------------------ codes and tokens

    /**
     * An authorization code for an approved request: single use, one minute, bound to client, redirect URI, PKCE
     * challenge, resource and the approving user.
     *
     * @param array{id: int, client_id: string, kind: string, name: string, redirect_uris: string[]} $client id 0 = a document client not stored yet
     */
    public static function createCode(array $client, int $userId, string $redirectUri, string $challenge, string $resource, string $scope): ?string
    {
        global $wpdb;
        if (!self::ensureTables()) {
            return null;
        }
        $ref = $client['id'] > 0 ? $client['id'] : self::saveDocumentClient($client['client_id'], $client['name'], $client['redirect_uris']);
        if ($ref < 1) {
            return null;
        }
        $now = time();
        $wpdb->update(self::clients(), ['authorized_at' => $now], ['id' => $ref], ['%d'], ['%d']);
        $code = Tokens::generate(Tokens::CODE);
        $ok = $wpdb->insert(self::tokens(), [
            'kind' => Tokens::CODE,
            'hash' => Tokens::hash($code),
            'grant_id' => 0,
            'expires_at' => $now + Tokens::CODE_TTL,
            'used_at' => 0,
            'data' => (string) wp_json_encode([
                'client_ref' => $ref,
                'user_id' => $userId,
                'redirect_uri' => $redirectUri,
                'challenge' => $challenge,
                'resource' => $resource,
                'scope' => $scope,
            ]),
        ], ['%s', '%s', '%d', '%d', '%d', '%s']);
        return $ok ? $code : null;
    }

    /** @return array<string, mixed>|null */
    private static function tokenRow(string $token, string $kind): ?array
    {
        global $wpdb;
        if (!Tokens::wellFormed($token, $kind) || !self::ensureTables()) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::tokens() . ' WHERE hash = %s AND kind = %s', Tokens::hash($token), $kind), ARRAY_A);
        return is_array($row) && Tokens::matches($token, (string) $row['hash']) ? $row : null;
    }

    /** Marks a code or refresh token as used; true only for the one request that got there first. */
    private static function claim(int $id): bool
    {
        global $wpdb;
        return $wpdb->query($wpdb->prepare('UPDATE ' . self::tokens() . ' SET used_at = %d WHERE id = %d AND used_at = 0', time(), $id)) === 1;
    }

    /**
     * Exchanges an authorization code for tokens. Null for every kind of failure (the caller answers invalid_grant
     * without saying why). A second use of a code by its own client ends the connection the first use created.
     *
     * @return array<string, mixed>|null the token response
     */
    public static function redeemCode(string $code, string $clientId, string $redirectUri, string $verifier): ?array
    {
        global $wpdb;
        $row = self::tokenRow($code, Tokens::CODE);
        $now = time();
        $state = Tokens::state($row, $now);
        if ($row === null) {
            return null;
        }
        $data = json_decode((string) $row['data'], true);
        if (!is_array($data)) {
            return null;
        }
        $client = self::clientByRef((int) ($data['client_ref'] ?? 0));
        if ($client === null) {
            return null;
        }
        // First: is this the client the code was issued to (client, redirect URI, PKCE verifier)? Someone who only
        // saw the code cannot use it up, and cannot end the connection it made by presenting it again.
        $binding = Tokens::codeBinding(
            ['client_id' => $client['client_id'], 'redirect_uri' => (string) ($data['redirect_uri'] ?? ''), 'challenge' => (string) ($data['challenge'] ?? '')],
            $clientId,
            $redirectUri,
            $verifier
        );
        if ($binding !== Tokens::OK) {
            return null;
        }
        if ($state === Tokens::REUSED || !self::claim((int) $row['id'])) {
            $fresh = $wpdb->get_row($wpdb->prepare('SELECT grant_id FROM ' . self::tokens() . ' WHERE id = %d', (int) $row['id']), ARRAY_A);
            if (is_array($fresh) && (int) $fresh['grant_id'] > 0) {
                self::revokeGrant((int) $fresh['grant_id']);
            }
            return null;
        }
        if ($state !== Tokens::OK) {
            return null;
        }
        $userId = (int) ($data['user_id'] ?? 0);
        $resource = (string) ($data['resource'] ?? '');
        if (!ResourceUri::same($resource, OAuthSettings::resource()) || !self::userMayConnect($userId)) {
            return null;
        }
        $scope = (string) ($data['scope'] ?? '');
        $ok = $wpdb->insert(self::grants(), [
            'client_ref' => $client['id'],
            'user_id' => $userId,
            'resource' => $resource,
            'scope' => $scope,
            'created_at' => $now,
            'last_used' => 0,
            'expires_at' => $now + Tokens::REFRESH_TTL,
        ], ['%d', '%d', '%s', '%s', '%d', '%d', '%d']);
        if (!$ok) {
            return null;
        }
        $grantId = (int) $wpdb->insert_id;
        $wpdb->update(self::tokens(), ['grant_id' => $grantId], ['id' => (int) $row['id']], ['%d'], ['%d']);
        $wpdb->update(self::clients(), ['authorized_at' => $now], ['id' => $client['id']], ['%d'], ['%d']);
        return self::issue($grantId, $scope, $now);
    }

    /**
     * Exchanges a refresh token for a new access token and a new refresh token. The old one is used up; presenting it
     * again (by anyone) ends the whole connection. Null for every kind of failure.
     *
     * @return array<string, mixed>|null the token response
     */
    public static function refresh(string $refreshToken, string $clientId): ?array
    {
        $row = self::tokenRow($refreshToken, Tokens::REFRESH);
        if ($row === null) {
            return null;
        }
        $now = time();
        $grantId = (int) $row['grant_id'];
        $grant = self::grant($grantId);
        if ($grant === null) {
            return null;
        }
        $state = Tokens::state($row, $now);
        if ($state === Tokens::REUSED || !self::claim((int) $row['id'])) {
            self::revokeGrant($grantId);
            return null;
        }
        $client = self::clientByRef((int) $grant['client_ref']);
        if ($state !== Tokens::OK || $client === null || !hash_equals($client['client_id'], $clientId)
            || !ResourceUri::same((string) $grant['resource'], OAuthSettings::resource()) || !self::userMayConnect((int) $grant['user_id'])) {
            self::revokeGrant($grantId);
            return null;
        }
        return self::issue($grantId, (string) $grant['scope'], $now);
    }

    /** @return array<string, mixed>|null */
    private static function issue(int $grantId, string $scope, int $now): ?array
    {
        global $wpdb;
        $access = Tokens::generate(Tokens::ACCESS);
        $refresh = Tokens::generate(Tokens::REFRESH);
        $formats = ['%s', '%s', '%d', '%d', '%d', '%s'];
        $a = $wpdb->insert(self::tokens(), ['kind' => Tokens::ACCESS, 'hash' => Tokens::hash($access), 'grant_id' => $grantId, 'expires_at' => $now + Tokens::ACCESS_TTL, 'used_at' => 0, 'data' => ''], $formats);
        $r = $wpdb->insert(self::tokens(), ['kind' => Tokens::REFRESH, 'hash' => Tokens::hash($refresh), 'grant_id' => $grantId, 'expires_at' => $now + Tokens::REFRESH_TTL, 'used_at' => 0, 'data' => ''], $formats);
        if (!$a || !$r) {
            self::revokeGrant($grantId);
            return null;
        }
        $wpdb->update(self::grants(), ['expires_at' => $now + Tokens::REFRESH_TTL], ['id' => $grantId], ['%d'], ['%d']);
        self::maybePrune($now);
        return Tokens::response($access, $refresh, $scope);
    }

    /**
     * The connection behind a valid access token, or null. A token whose user is gone or is no longer an administrator
     * ends its connection for good.
     *
     * The caller still has to compare "resource" with this site's MCP URL (BearerAuth does, as soon as WordPress can
     * build that URL).
     *
     * @return array{grant_id: int, user_id: int, app: string, resource: string}|null
     */
    public static function access(string $accessToken): ?array
    {
        global $wpdb;
        $row = self::tokenRow($accessToken, Tokens::ACCESS);
        $now = time();
        if ($row === null || Tokens::state($row, $now) !== Tokens::OK) {
            return null;
        }
        $grant = self::grant((int) $row['grant_id']);
        if ($grant === null || (int) $grant['expires_at'] <= $now) {
            return null;
        }
        if (!self::userMayConnect((int) $grant['user_id'])) {
            self::revokeGrant((int) $grant['id']);
            return null;
        }
        if ((int) $grant['last_used'] < $now - MINUTE_IN_SECONDS) {
            $wpdb->update(self::grants(), ['last_used' => $now], ['id' => (int) $grant['id']], ['%d'], ['%d']);
        }
        $client = self::clientByRef((int) $grant['client_ref']);
        return ['grant_id' => (int) $grant['id'], 'user_id' => (int) $grant['user_id'], 'app' => $client !== null ? $client['name'] : '', 'resource' => (string) $grant['resource']];
    }

    /** Only an existing user who may manage the site's options can hold a connection. */
    public static function userMayConnect(int $userId): bool
    {
        return $userId > 0 && get_userdata($userId) !== false && user_can($userId, 'manage_options');
    }

    // ------------------------------------------------------------------ connections

    /** @return array<string, mixed>|null */
    private static function grant(int $id): ?array
    {
        global $wpdb;
        if ($id < 1) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::grants() . ' WHERE id = %d', $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /**
     * The live connections, newest first, for the settings page.
     *
     * @return array<int, array{id: int, app: string, kind: string, user_id: int, created_at: int, last_used: int}>
     */
    public static function connections(): array
    {
        global $wpdb;
        if (!self::ensureTables()) {
            return [];
        }
        $grants = self::grants();
        $clients = self::clients();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT g.id, g.user_id, g.created_at, g.last_used, c.name, c.kind FROM {$grants} g LEFT JOIN {$clients} c ON c.id = g.client_ref WHERE g.expires_at > %d ORDER BY g.id DESC LIMIT 200",
            time()
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'app' => (string) $row['name'],
                'kind' => (string) $row['kind'],
                'user_id' => (int) $row['user_id'],
                'created_at' => (int) $row['created_at'],
                'last_used' => (int) $row['last_used'],
            ];
        }
        return $out;
    }

    public static function revokeGrant(int $grantId): void
    {
        global $wpdb;
        if ($grantId < 1 || !self::ensureTables()) {
            return;
        }
        $wpdb->delete(self::tokens(), ['grant_id' => $grantId], ['%d']);
        $wpdb->delete(self::grants(), ['id' => $grantId], ['%d']);
    }

    /** Ends every connection and drops every pending code. Registered clients stay (they hold no rights). */
    public static function revokeAll(): void
    {
        global $wpdb;
        if (!self::ensureTables()) {
            return;
        }
        $wpdb->query('DELETE FROM ' . self::tokens());
        $wpdb->query('DELETE FROM ' . self::grants());
    }

    public static function revokeUser(int $userId): void
    {
        global $wpdb;
        if ($userId < 1 || get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION || !self::ensureTables()) {
            return;
        }
        $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . self::grants() . ' WHERE user_id = %d', $userId));
        foreach ((array) $ids as $id) {
            self::revokeGrant((int) $id);
        }
    }

    /** The revocation endpoint (RFC 7009): an access or refresh token ends its connection. Unknown tokens are ignored. */
    public static function revokeByToken(string $token): void
    {
        foreach ([Tokens::REFRESH, Tokens::ACCESS] as $kind) {
            $row = self::tokenRow($token, $kind);
            if ($row !== null && (int) $row['grant_id'] > 0) {
                self::revokeGrant((int) $row['grant_id']);
                return;
            }
        }
    }

    /** At most once an hour: expired codes and tokens, rotated refresh tokens after two weeks, expired connections. */
    public static function maybePrune(int $now): void
    {
        global $wpdb;
        if ((int) get_option(self::PRUNED_OPTION, 0) > $now - HOUR_IN_SECONDS) {
            return;
        }
        update_option(self::PRUNED_OPTION, $now, false);
        $tokens = self::tokens();
        $grants = self::grants();
        $wpdb->query($wpdb->prepare("DELETE FROM {$tokens} WHERE expires_at < %d", $now - Tokens::CODE_MEMORY));
        $wpdb->query($wpdb->prepare("DELETE FROM {$tokens} WHERE used_at > 0 AND used_at < %d", $now - self::ROTATED_MEMORY));
        $wpdb->query($wpdb->prepare("DELETE FROM {$tokens} WHERE grant_id > 0 AND grant_id IN (SELECT id FROM {$grants} WHERE expires_at < %d)", $now));
        $wpdb->query($wpdb->prepare("DELETE FROM {$grants} WHERE expires_at < %d", $now));
        self::pruneClients($now);
    }
}
