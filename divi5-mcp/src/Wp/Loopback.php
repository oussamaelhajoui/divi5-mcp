<?php
namespace Divi5Mcp\Wp;

/**
 * Anonymous loopback requests to this site (no cookies, no credentials), as the plugin health check makes them. The
 * divi5_mcp_loopback_urls filter may rewrite the URL (test stacks reach the site under another host name).
 */
final class Loopback
{
    /**
     * @param array<string, string> $headers
     * @return array{url: string, status?: int, error?: string, body?: string, location?: string}
     */
    public static function request(string $method, string $url, int $timeout = 5, array $headers = [], ?string $body = null): array
    {
        $mapped = (array) apply_filters('divi5_mcp_loopback_urls', [$url]);
        $target = isset($mapped[0]) ? (string) $mapped[0] : $url;
        $args = [
            'method' => $method,
            'timeout' => $timeout,
            'redirection' => 0,
            'sslverify' => (bool) apply_filters('https_local_ssl_verify', false),
            'headers' => $headers + ['Cache-Control' => 'no-cache'],
            'limit_response_size' => 200000,
        ];
        if ($body !== null) {
            $args['body'] = $body;
        }
        $result = ['url' => $url];
        try {
            $response = wp_remote_request($target, $args);
        } catch (\Throwable $e) {
            return $result + ['error' => $e->getMessage()];
        }
        if (is_wp_error($response)) {
            return $result + ['error' => $response->get_error_message()];
        }
        $result['status'] = (int) wp_remote_retrieve_response_code($response);
        $result['body'] = (string) wp_remote_retrieve_body($response);
        $location = wp_remote_retrieve_header($response, 'location');
        if (is_string($location) && $location !== '') {
            $result['location'] = $location;
        }
        return $result;
    }

    /** @return array{url: string, status?: int, error?: string, body?: string, location?: string} */
    public static function get(string $url, int $timeout = 5): array
    {
        return self::request('GET', $url, $timeout);
    }
}
