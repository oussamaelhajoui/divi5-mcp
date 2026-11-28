<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Media\FfmpegCommand;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\UploadToken;
use Divi5Mcp\Tools\MediaTools;

/** One-time upload links: token storage (hash only, in a transient) and the multipart upload route. */
final class UploadLink
{
    const PROBLEM = 'The upload link is invalid, expired or used up.';

    /** @return array{token: string, expires: int} */
    public static function create(int $userId, int $maxFiles, int $ttlMinutes, string $purpose = 'media'): array
    {
        $token = UploadToken::generate();
        $hash = UploadToken::hash($token);
        $expires = time() + $ttlMinutes * 60;
        TempStore::set(UploadToken::key($hash), UploadToken::record($hash, $userId, $maxFiles, $expires, $purpose), $ttlMinutes * 60);
        return ['token' => $token, 'expires' => $expires];
    }

    /** @return array<string, mixed>|null the stored record when the token is valid right now */
    public static function find(string $token): ?array
    {
        if (!UploadToken::isWellFormed($token)) {
            return null;
        }
        $record = TempStore::get(UploadToken::key(UploadToken::hash($token)));
        return UploadToken::denial($record, $token, time()) === null ? (array) $record : null;
    }

    /** Decrements the remaining count (read, modify, write) and returns the record as it is afterwards; null when not valid. */
    public static function consume(string $token): ?array
    {
        $record = self::find($token);
        if ($record === null) {
            return null;
        }
        $record['remaining'] = (int) $record['remaining'] - 1;
        self::save($token, $record);
        return $record;
    }

    public static function refund(string $token): void
    {
        $record = TempStore::get(UploadToken::key(UploadToken::hash($token)));
        if (is_array($record) && isset($record['remaining'], $record['expires'])) {
            $record['remaining'] = (int) $record['remaining'] + 1;
            self::save($token, $record);
        }
    }

    /** @param array<string, mixed> $record */
    private static function save(string $token, array $record): void
    {
        $ttl = max(1, (int) $record['expires'] - time());
        TempStore::set(UploadToken::key(UploadToken::hash($token)), $record, $ttl);
    }

    public static function token(\WP_REST_Request $request): string
    {
        $value = $request->get_header('x_divi5_upload_token');
        return is_string($value) ? trim($value) : '';
    }

    /** @return true|\WP_Error */
    public static function permission(\WP_REST_Request $request)
    {
        nocache_headers();
        // Upload links are part of MCP access: off there, off here, whatever the spelling of the route.
        if (!OAuth\OAuthSettings::mcpOn()) {
            return new \WP_Error('divi5_mcp_disabled', OAuth\OAuthSettings::DISABLED_MESSAGE, ['status' => 403]);
        }
        $record = self::find(self::token($request));
        if ($record === null) {
            return new \WP_Error('divi5_mcp_upload_denied', self::PROBLEM, ['status' => 401]);
        }
        if (($record['purpose'] ?? 'media') === 'plugin_update') {
            // A zip for update_self: the self_update group and the plugin-update capabilities decide.
            if (!Settings::groupEnabled('self_update')) {
                return new \WP_Error('divi5_mcp_upload_denied', 'Plugin updates through upload links are switched off on this site (tool group "self_update").', ['status' => 403]);
            }
            wp_set_current_user((int) $record['user_id']);
            if (!current_user_can('update_plugins') || !current_user_can('install_plugins')) {
                return new \WP_Error('divi5_mcp_upload_denied', 'The WordPress user behind this upload link may not update plugins.', ['status' => 403]);
            }
            return true;
        }
        // Uploads belong to the "pages" tool group (get_upload_link is in it): switched off there, switched off here.
        if (!Settings::groupEnabled('pages')) {
            return new \WP_Error('divi5_mcp_upload_denied', 'Uploads through upload links are switched off on this site (tool group "pages").', ['status' => 403]);
        }
        wp_set_current_user((int) $record['user_id']);
        if (!current_user_can('upload_files')) {
            return new \WP_Error('divi5_mcp_upload_denied', 'The WordPress user behind this upload link may no longer upload files.', ['status' => 403]);
        }
        return true;
    }

    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        nocache_headers();
        $token = self::token($request);
        $record = self::consume($token);
        if ($record === null) {
            return self::error(self::PROBLEM, 'token', 401);
        }
        $remaining = (int) $record['remaining'];
        $temps = [];
        try {
            $data = ($record['purpose'] ?? 'media') === 'plugin_update'
                ? self::processZip($request)
                : self::process($request, $token, $temps, $remaining);
            $data['remaining'] = $remaining;
            $response = new \WP_REST_Response($data, 200);
        } catch (ToolException $e) {
            $rule = self::rule($e->getMessage());
            $response = self::error($e->getMessage(), $rule[0], $rule[1], $remaining);
        } catch (\Throwable $e) {
            $response = self::error('The upload could not be processed on the server.', 'server', 500, $remaining);
        }
        foreach ($temps as $file) {
            if (is_string($file) && $file !== '') {
                @unlink($file);
            }
        }
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    /**
     * @param string[] $temps
     * @return array<string, mixed>
     */
    private static function process(\WP_REST_Request $request, string $token, array &$temps, int &$remaining): array
    {
        $files = $request->get_file_params();
        $params = $request->get_body_params();
        $file = isset($files['file']) && is_array($files['file']) ? $files['file'] : null;
        if ($file === null || (isset($file['error']) && (int) $file['error'] === UPLOAD_ERR_NO_FILE)) {
            self::refund($token);
            $remaining++;
            $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
            $limit = (int) wp_convert_hr_to_bytes((string) ini_get('post_max_size'));
            if ($limit > 0 && $length > $limit) {
                throw new ToolException(sprintf('The request is larger than the server allows (post_max_size is %s), so no file arrived. Upload a smaller file (images up to 15 MB, videos up to 60 MB, within the server limits).', ini_get('post_max_size')));
            }
            throw new ToolException('No file was sent. Post one multipart field named "file".');
        }
        if (count($files) !== 1 || is_array($file['name'])) {
            throw new ToolException('Send exactly one file per request, in the multipart field "file".');
        }
        $error = isset($file['error']) ? (int) $file['error'] : 0;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new ToolException(sprintf('The file is larger than the server allows (upload_max_filesize is %s). Images may be up to 15 MB and videos up to 60 MB; shrink the file.', ini_get('upload_max_filesize')));
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new ToolException('The upload did not complete (PHP upload error ' . $error . '). Try again.');
        }

        $rawName = isset($params['filename']) && is_string($params['filename']) ? trim($params['filename']) : '';
        $alt = isset($params['alt']) && is_string($params['alt']) ? trim($params['alt']) : '';
        if ($rawName === '') {
            throw new ToolException('"filename" is required. ' . MediaRules::FILENAME_RULE);
        }
        $slug = sanitize_title($rawName);
        $problem = MediaRules::filenameProblem($slug);
        if ($problem !== null) {
            throw new ToolException($problem);
        }
        $profile = SiteProfile::resolved();
        $slug = SiteProfile::withBrand($slug, $profile['brand_in_filenames'] ? $profile['brand_slug'] : '');
        $problem = MediaRules::altProblem($alt, $slug);
        if ($problem !== null) {
            throw new ToolException($problem);
        }
        try {
            $maxWidth = MediaRules::maxWidth(isset($params['max_width']) && $params['max_width'] !== '' ? $params['max_width'] : null);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        try {
            $quality = FfmpegCommand::quality(isset($params['quality']) && $params['quality'] !== '' ? $params['quality'] : null);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $title = isset($params['title']) && is_string($params['title']) && trim($params['title']) !== '' ? sanitize_text_field($params['title']) : MediaRules::humanize($slug);
        $caption = isset($params['caption']) && is_string($params['caption']) ? sanitize_textarea_field($params['caption']) : '';

        $source = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';
        if ($source === '' || !is_uploaded_file($source)) {
            throw new ToolException('The upload could not be read (no uploaded file).');
        }
        if ((int) @filesize($source) > MediaRules::MAX_VIDEO_BYTES) {
            throw new ToolException('The file is larger than 60 MB, the maximum for videos (images: 15 MB).');
        }
        foreach (['file.php', 'media.php', 'image.php'] as $include) {
            require_once ABSPATH . 'wp-admin/includes/' . $include;
        }
        $tmp = wp_tempnam($slug);
        if (!is_string($tmp) || $tmp === '') {
            throw new ToolException('The server could not create a temporary file.');
        }
        $temps[] = $tmp;
        if (!@move_uploaded_file($source, $tmp)) {
            throw new ToolException('The upload could not be moved to a temporary file.');
        }
        return MediaTools::processFile($tmp, PHP_INT_MAX, $slug, $alt, $title, $caption, $maxWidth, $temps, true, $quality);
    }

    /** A zip for update_self: stored privately, never in the media library. */
    private static function processZip(\WP_REST_Request $request): array
    {
        $files = $request->get_file_params();
        $file = isset($files['file']) && is_array($files['file']) ? $files['file'] : null;
        if ($file === null || count($files) !== 1 || is_array($file['name'] ?? null)) {
            throw new ToolException('Send exactly one .zip file in the multipart field "file".');
        }
        $error = isset($file['error']) ? (int) $file['error'] : 0;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new ToolException(sprintf('The zip is larger than the server allows (upload_max_filesize is %s).', ini_get('upload_max_filesize')));
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new ToolException('The upload did not complete (PHP upload error ' . $error . '). Try again.');
        }
        return SelfUpdate::storeUpload($file);
    }

    /** @return array{0: string, 1: int} rule name and HTTP status for a refusal message */
    private static function rule(string $message): array
    {
        if (strpos($message, '"alt"') !== false) {
            return ['alt', 400];
        }
        if (strpos($message, '"quality"') !== false) {
            return ['quality', 400];
        }
        if (strpos($message, 'max_width') !== false) {
            return ['max_width', 400];
        }
        if (stripos($message, 'filename') !== false || stripos($message, 'file name') !== false) {
            return ['filename', 400];
        }
        if (stripos($message, 'SVG') !== false || stripos($message, 'Animated GIF') !== false || stripos($message, 'cannot be imported') !== false || stripos($message, 'does not accept') !== false) {
            return ['type', 415];
        }
        if (stripos($message, 'could not be opened') !== false) {
            return ['image', 415];
        }
        if (stripos($message, 'maximum') !== false || stripos($message, 'larger than') !== false || stripos($message, 'megapixels') !== false || stripos($message, 'allows') !== false) {
            return ['size', 413];
        }
        if (stripos($message, 'No file was sent') !== false || stripos($message, 'exactly one file') !== false) {
            return ['file', 400];
        }
        return ['upload', 400];
    }

    private static function error(string $message, string $rule, int $status, ?int $remaining = null): \WP_REST_Response
    {
        $body = ['error' => $message, 'rule' => $rule];
        if ($remaining !== null) {
            $body['remaining'] = $remaining;
        }
        $response = new \WP_REST_Response($body, $status);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }
}
