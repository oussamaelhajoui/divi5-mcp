<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Mcp\UploadToken;
use Divi5Mcp\Wp\Settings;
use Divi5Mcp\Wp\UploadLink;

/** get_upload_link: a short-lived link a shell command on the user's computer can post files to. */
final class UploadTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_upload_link',
            'Creates a short-lived upload link for media files that are on the USER\'S COMPUTER (import_media only fetches public URLs, and file contents cannot travel through tool arguments). Prepare the files first (descriptive file names, real alt texts; look at each picture), call this, then run ONE shell command per file (or the helper script scripts/powershell/upload-media.ps1 / scripts/sh/upload-media.sh with a manifest) that posts the file with the returned token in the header ' . UploadToken::HEADER . ': multipart fields file, filename, alt, optional title, caption, max_width, quality (video only). SVG is accepted when an SVG upload plugin is active; MP4, MOV and M4V are converted to WebM when the server has ffmpeg. The upload goes through the same pipeline as import_media (WebP conversion, resize, size and type limits, filename and alt rules) into this site\'s media library, as the WordPress user who requested the link. Never ask for or use a WordPress password. The token is shown once, works for max_files uploads (1-200, default 60) until ttl_minutes (5-120, default 30) have passed, and must not be shared. Use import_media for files on a public URL. With purpose "plugin_update" the link instead takes ONE .zip (max 20 MB) with a new version of this plugin for update_self: it is stored privately on the server (never in the media library) and the answer contains an upload_id.',
            [
                'max_files' => ['type' => 'integer', 'description' => 'How many files the link may upload, 1-200. Default 60.'],
                'ttl_minutes' => ['type' => 'integer', 'description' => 'Minutes the link stays valid, 5-120. Default 30.'],
                'purpose' => ['type' => 'string', 'enum' => ['media', 'plugin_update'], 'description' => '"media" (default) or "plugin_update" (one .zip for update_self).'],
            ],
            [],
            'pages',
            Tool::RISK_WRITE,
            'upload_files',
            [self::class, 'getUploadLink']
        ));
    }

    public static function getUploadLink(array $args): array
    {
        $purpose = $args['purpose'] ?? 'media';
        if ($purpose === 'plugin_update') {
            return self::pluginUpdateLink($args);
        }
        if ($purpose !== 'media') {
            throw new ToolException('"purpose" must be "media" or "plugin_update".');
        }
        try {
            $max = UploadToken::clamp(isset($args['max_files']) ? $args['max_files'] : null, UploadToken::MAX_FILES, 'max_files');
            $ttl = UploadToken::clamp(isset($args['ttl_minutes']) ? $args['ttl_minutes'] : null, UploadToken::TTL_MINUTES, 'ttl_minutes');
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $user = get_current_user_id();
        if ($user <= 0) {
            throw new ToolException('No WordPress user is connected.');
        }
        $made = UploadLink::create($user, $max, $ttl);
        $url = rest_url('divi5-mcp/v1/upload');
        $expiresAt = gmdate('c', $made['expires']);
        $iniUpload = (int) wp_convert_hr_to_bytes((string) ini_get('upload_max_filesize'));
        $iniPost = (int) wp_convert_hr_to_bytes((string) ini_get('post_max_size'));
        $serverMb = $iniUpload > 0 && $iniPost > 0 ? round(min($iniUpload, $iniPost) / 1048576, 1) : null;
        return [
            'upload_url' => $url,
            'token_header' => UploadToken::HEADER,
            'token' => $made['token'],
            'expires_at' => $expiresAt,
            'remaining' => $max,
            'fields' => [
                'file' => 'required, exactly one file per request (multipart field)',
                'filename' => 'required, descriptive name without extension, 3-6 hyphenated lowercase words (same rules as import_media)',
                'alt' => 'required for images, a real description of at least 8 characters, not the file name',
                'title' => 'optional',
                'caption' => 'optional',
                'max_width' => 'optional, 320-2560, default 1920 (longest side)',
                'quality' => 'optional, "web" (default) or "high": only for videos converted to WebM',
            ],
            'limits' => ['images_mb' => 15, 'videos_mb' => 60, 'server_upload_limit_mb' => $serverMb],
            'example_curl' => UploadToken::curlExample($url, $made['token']),
            'example_powershell' => UploadToken::powershellExample($url, $made['token']),
            'note' => sprintf('This link uploads into this site\'s media library as the WordPress user who requested it, works for %d files until %s, and should not be shared. The response of every upload is JSON with attachment_id and url, or {error, rule}. Use --form-string (curl) for every text field, so a value that starts with "@" is not read as a file. ' . UploadToken::COMMAND_LINE_WARNING, $max, $expiresAt),
        ];
    }

    /** A one-file link for a plugin zip (update_self). */
    private static function pluginUpdateLink(array $args): array
    {
        if (!Settings::groupEnabled('self_update')) {
            throw new ToolException('Plugin self-updates are switched off on this site (tool group "self_update" in Settings > Divi 5 MCP).');
        }
        if (!current_user_can('update_plugins') || !current_user_can('install_plugins')) {
            throw new ToolException('A plugin update link needs the update_plugins and install_plugins capabilities.');
        }
        try {
            $ttl = UploadToken::clamp(isset($args['ttl_minutes']) ? $args['ttl_minutes'] : null, UploadToken::TTL_MINUTES, 'ttl_minutes');
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $made = UploadLink::create(get_current_user_id(), 1, $ttl, 'plugin_update');
        $url = rest_url('divi5-mcp/v1/upload');
        $expiresAt = gmdate('c', $made['expires']);
        return [
            'purpose' => 'plugin_update',
            'upload_url' => $url,
            'token_header' => UploadToken::HEADER,
            'token' => $made['token'],
            'expires_at' => $expiresAt,
            'remaining' => 1,
            'fields' => ['file' => 'required: the .zip with the folder divi5-mcp/ (max 20 MB)'],
            'example_curl' => 'curl -sS -H "' . UploadToken::HEADER . ': ' . $made['token'] . '" -F "file=@C:/path/divi5-mcp.zip" "' . $url . '"',
            'example_powershell' => 'curl.exe -sS -H "' . UploadToken::HEADER . ': ' . $made['token'] . '" -F "file=@C:\\path\\divi5-mcp.zip" "' . $url . '"',
            'note' => sprintf('Works for one zip until %s; the answer is JSON with upload_id (then call update_self {"upload_id": ...}) or {error, rule}. The zip is stored privately, not in the media library. Do not share the token.', $expiresAt),
        ];
    }
}