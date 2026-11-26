<?php
namespace Divi5Mcp\Admin;

/**
 * The release file (JSON) the plugin fetches to learn about a newer version:
 * {"version": "1.2.3", "download_url": "https://…/divi5-mcp.zip", "sha256": "…64 hex…", "changelog": "…"}. Pure.
 */
final class ReleaseInfo
{
    /** https always; http only for local testing (localhost, 127.0.0.1, *.test, *.localhost). */
    public static function urlAllowed(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            return false;
        }
        if ($parts['scheme'] === 'https') {
            return true;
        }
        return $parts['scheme'] === 'http'
            && (in_array($parts['host'], ['localhost', '127.0.0.1'], true) || (bool) preg_match('/\.(test|localhost)$/', $parts['host']));
    }

    /**
     * Null for anything that is not a complete, well-formed release: a release without a checksum is never offered,
     * because the download could then not be verified.
     *
     * @return array{version:string,download_url:string,sha256:string,changelog:string}|null
     */
    public static function parse(string $json): ?array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        $version = is_string($data['version'] ?? null) ? $data['version'] : '';
        $download = is_string($data['download_url'] ?? null) ? $data['download_url'] : '';
        $sha = is_string($data['sha256'] ?? null) ? strtolower($data['sha256']) : '';
        if (!preg_match('/^\d+(\.\d+){1,3}$/', $version) || !self::urlAllowed($download) || !preg_match('/^[a-f0-9]{64}$/', $sha)) {
            return null;
        }
        $changelog = is_string($data['changelog'] ?? null) ? trim(strip_tags($data['changelog'])) : '';
        return [
            'version' => $version,
            'download_url' => $download,
            'sha256' => $sha,
            'changelog' => function_exists('mb_substr') ? mb_substr($changelog, 0, 3000) : substr($changelog, 0, 3000),
        ];
    }

    /** @param array{version:string} $info */
    public static function isNewer(string $current, array $info): bool
    {
        return version_compare($info['version'], $current, '>');
    }
}
