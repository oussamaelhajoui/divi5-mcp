<?php
namespace Divi5Mcp\Wp\OAuth;

use Divi5Mcp\OAuth\ClientRules;
use Divi5Mcp\OAuth\IpRules;

/**
 * Finds the client behind a client_id at the authorization endpoint: a registered one from the store, or one that
 * identifies itself with the https URL of a metadata document, which is fetched here.
 *
 * The fetch is the only request this plugin makes to an address chosen by a stranger, so it is narrow: https on port
 * 443 only, a host name whose every address is public (never this site, never an internal or loopback address), the
 * connection pinned to the address that was checked, no redirects, five seconds, 32 KB.
 */
final class ClientDirectory
{
    const TIMEOUT = 5;
    const MAX_BYTES = 32768;
    /** A fetched document is reused this long (the consent form is shown, then posted). Errors are never cached. */
    const CACHE_SECONDS = 300;

    /** Document clients need cURL: only there can the connection be pinned to the checked address. */
    public static function documentsSupported(): bool
    {
        return OAuthSettings::documentsOn() && function_exists('curl_init') && defined('CURLOPT_RESOLVE');
    }

    /**
     * @return array{id: int, client_id: string, kind: string, name: string, redirect_uris: string[]}|string the client, or
     *         a sentence saying why there is none (shown to the person at the consent screen, never redirected)
     */
    public static function find(string $clientId)
    {
        if ($clientId === '') {
            return 'The request names no client (client_id is missing).';
        }
        if (ClientRules::isIssuedId($clientId)) {
            $client = OAuthStore::client($clientId);
            return $client !== null ? $client : 'This app is not registered on this site (any more). Remove the connection in the app and add it again.';
        }
        if (!ClientRules::isDocumentId($clientId)) {
            return 'The client_id is not one this site issued and not an https URL.';
        }
        if (!self::documentsSupported()) {
            return 'This site does not accept apps that identify themselves with a metadata document (switched off, or PHP has no cURL).';
        }
        $problem = ClientRules::documentUrlProblem($clientId);
        if ($problem !== null) {
            return ucfirst($problem) . '.';
        }
        $cacheKey = 'divi5_mcp_cimd_' . md5($clientId);
        $cached = get_transient($cacheKey);
        if (is_array($cached) && isset($cached['client_id'], $cached['name'], $cached['redirect_uris']) && $cached['client_id'] === $clientId) {
            return self::record($clientId, (string) $cached['name'], (array) $cached['redirect_uris']);
        }
        $document = self::fetch($clientId);
        if (is_string($document)) {
            return $document;
        }
        $checked = ClientRules::document($document, $clientId);
        if (isset($checked['error'])) {
            return (string) $checked['description'];
        }
        set_transient($cacheKey, ['client_id' => $clientId, 'name' => $checked['name'], 'redirect_uris' => $checked['redirect_uris']], self::CACHE_SECONDS);
        return self::record($clientId, $checked['name'], $checked['redirect_uris']);
    }

    /**
     * @param string[] $redirectUris
     * @return array{id: int, client_id: string, kind: string, name: string, redirect_uris: string[]}
     */
    private static function record(string $clientId, string $name, array $redirectUris): array
    {
        $stored = OAuthStore::client($clientId);
        return ['id' => $stored !== null ? $stored['id'] : 0, 'client_id' => $clientId, 'kind' => 'cimd', 'name' => $name, 'redirect_uris' => array_values($redirectUris)];
    }

    /** @return array<string, mixed>|string the decoded document, or why it could not be fetched */
    private static function fetch(string $url)
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $own = strtolower((string) parse_url(home_url(), PHP_URL_HOST));
        if ($host === '' || $host === $own) {
            return 'The client metadata URL points at this site itself.';
        }
        $addresses = gethostbynamel($host);
        // Test stacks have no public names to resolve; production never consults this filter.
        if (defined('DIVI5_MCP_TESTING')) {
            $addresses = apply_filters('divi5_mcp_oauth_resolve', $addresses, $host);
        }
        $ip = IpRules::pick($addresses);
        if ($ip === null) {
            return 'The client metadata URL does not resolve to a public address.';
        }
        $pinned = false;
        $pin = function ($handle) use ($host, $ip, &$pinned) {
            $pinned = curl_setopt($handle, CURLOPT_RESOLVE, [$host . ':443:' . $ip]);
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
                curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            }
        };
        add_action('http_api_curl', $pin, 99);
        try {
            $response = wp_remote_get($url, [
                'timeout' => self::TIMEOUT,
                'redirection' => 0,
                'limit_response_size' => self::MAX_BYTES + 1,
                'reject_unsafe_urls' => true,
                'sslverify' => true,
                'headers' => ['Accept' => 'application/json'],
                'user-agent' => 'divi5-mcp (client metadata fetch)',
            ]);
        } finally {
            remove_action('http_api_curl', $pin, 99);
        }
        // The fixture of the test stack answers instead of cURL and says whether to count that as pinned.
        if (defined('DIVI5_MCP_TESTING')) {
            $pinned = (bool) apply_filters('divi5_mcp_oauth_pinned', $pinned, $host);
        }
        // Another transport than cURL (or a failed pin) may have connected to an address that was not checked:
        // whatever came back is not used.
        if (!$pinned) {
            return 'The client metadata document was not fetched over a connection this site could pin to a checked address, so it is not used. Switch off "Apps may identify themselves with a metadata document" under Settings > Divi 5 MCP and connect the app again; it then registers itself instead.';
        }
        if (is_wp_error($response)) {
            return 'The client metadata document could not be fetched. If this server cannot make outgoing https requests, switch off "Apps may identify themselves with a metadata document" under Settings > Divi 5 MCP and connect the app again; it then registers itself instead.';
        }
        if ((int) wp_remote_retrieve_response_code($response) !== 200) {
            return 'The client metadata URL did not answer with status 200 (redirects are not followed).';
        }
        $body = (string) wp_remote_retrieve_body($response);
        if (strlen($body) > self::MAX_BYTES) {
            return 'The client metadata document is larger than 32 KB.';
        }
        $document = json_decode($body, true);
        return is_array($document) ? $document : 'The client metadata document is not valid JSON.';
    }
}
