<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Media\FfmpegCommand;
use Divi5Mcp\Media\SvgSafety;
use Divi5Mcp\Media\WebpInfo;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\FfmpegLock;
use Divi5Mcp\Wp\FfmpegRunner;
use Divi5Mcp\Wp\MediaRules;
use Divi5Mcp\Wp\SiteProfile;

/** Brings images and videos into this site's media library. */
final class MediaTools extends AbstractToolProvider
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
            'import_media',
            'Downloads an image or video from a public http/https URL into this site\'s media library and returns its attachment_id and url. Always use it before putting a picture in a module or background: never hotlink external URLs. Rules: "filename" is required and must describe what is in the picture (for example "witte-marmeren-badkamer-tegels"; generic names such as "image-1" or "photo" are refused); "alt" is required and must be a real description of at least 8 characters (accessibility and SEO). Images are converted to WebP, resized down so the longest side is at most max_width (default 1920, 320-2560) and saved at quality 82; animated GIFs are refused; SVG is accepted only when an SVG upload plugin is active on this site and the file passes this plugin\'s own strict allow-list check (plain SVG graphics elements only; refused: scripts, HTML elements, foreignObject, metadata, editor data such as inkscape or sodipodi, external references, CSS that fetches something, up to 512 KB; export a "plain" or optimised SVG). That check is the gate: a sanitiser plugin on the site is an extra layer, the site\'s upload filters run first and the file is checked again after them; it is stored without changes (response svg: true; warnings say when it contains <title> or <desc> text, which is public); JPEG, PNG, WebP, GIF and AVIF are accepted, up to 15 MB and 50 megapixels. Videos (up to 60 MB): WebM is stored as it is; MP4, MOV and M4V are converted to WebM (VP9 + Opus) with a WebP poster image (poster_id, poster_url) when the server has ffmpeg (response converted_to_webm; one conversion runs at a time, so a second call gets "retry in a minute"; at most 150 seconds in total, warnings say when the conversion or the poster was skipped for time), otherwise an MP4 is kept with a warning (their alt is stored as description/caption). File names: short, lowercase, hyphenated, plain ASCII, in the site\'s language, 3-6 words describing what the picture shows (maximum 80 characters); add a place name or material only when true for that picture, a number when several pictures are similar, the brand only for logo or brand images, and never the same keyword prefix on every file (the brand is appended automatically only when brand_in_filenames is on in the site profile; the stored name is filename_final). Alt: one natural sentence describing the picture; include the primary keyword or town only when it truthfully describes it; no keyword lists; never start with "image of" or "foto van"; purely decorative images may have an empty alt in page modules, but every imported item still gets a descriptive alt here. Respect and credit image licences: only import media you may use. Use the returned url and attachment_id in image and background attributes. Only public URLs work here: for files on the user\'s computer use get_upload_link, and check list_media first for a photo that is already uploaded.',
            [
                'url' => ['type' => 'string', 'description' => 'Public http or https URL of the image or video.'],
                'alt' => ['type' => 'string', 'description' => 'Required. Real description of what the media shows (at least 8 characters), used for accessibility and SEO.'],
                'filename' => ['type' => 'string', 'description' => 'Required. Short descriptive file name without extension, 3-6 hyphenated lowercase ASCII words (at least 2), for example "witte-marmeren-badkamer-tegels".'],
                'title' => ['type' => 'string', 'description' => 'Optional media title. Default: the filename as words.'],
                'caption' => ['type' => 'string', 'description' => 'Optional caption.'],
                'max_width' => ['type' => 'integer', 'description' => 'Longest side in pixels after resizing (never enlarged; videos at most 1920). 320 to 2560, default 1920.'],
                'quality' => ['type' => 'string', 'enum' => ['web', 'high'], 'description' => 'Videos converted to WebM only: "web" (default, smaller) or "high".'],
            ],
            ['url', 'alt', 'filename'],
            'pages',
            Tool::RISK_WRITE,
            'upload_files',
            [self::class, 'importMedia']
        ));
    }

    public static function guideSections(): array
    {
        return [[
            'id' => 'media_svg_video',
            'title' => '',
            'order' => 1005,
            'text' => "- SVG: accepted only when an SVG upload plugin is active and the file passes this plugin's allow-list (plain SVG graphics only: no scripts, event handlers, foreignObject, external references, editor data or DOCTYPE; max 512 KB; export a \"plain\" or optimised SVG). It is stored unchanged (svg: true in the response). Use it as a mask or background with a same-site url(/wp-content/uploads/...svg).\n"
                . "- Video: with ffmpeg on the server, MP4/MOV/M4V (max 60 MB) become WebM (quality \"web\" or \"high\", max_width up to 1920) plus a WebP poster (poster_id, poster_url). One conversion at a time (otherwise retry in a minute). Without ffmpeg or when conversion fails an MP4 is kept with a warning; MOV and M4V are refused.\n\n",
        ], [
            'id' => 'images',
            'core' => true,
            'title' => '10. Images',
            'order' => 1000,
            'text' => "- Before importing anything, call list_media and LOOK at the candidates (open thumbnail_url). Reuse a suitable existing photo (real photos of the business beat stock); add a missing alt with update_media. trash_media removes an unused item.\n"
                . "- Files on the user's computer: get_upload_link, then ONE shell command per file (example_curl / example_powershell) or scripts/powershell/upload-media.ps1 / scripts/sh/upload-media.sh with a manifest. Never ask for a WordPress password.\n"
                . "- Images and videos must live in THIS site's media library: import_media first, then use the returned url and attachment_id. Never hotlink external URLs.\n"
                . "- File names: 3-6 lowercase hyphenated ASCII words in the site's language describing the picture; place, material or brand only when true for that picture; never the same keyword prefix on every file.\n"
                . "- Use the image close to its display size (smaller max_width for small images); avoid large background videos; the hero image is not lazy-loaded.\n"
                . "- Alt text: one natural sentence describing the picture; the keyword or town only when true; never \"image of\". Decorative images in modules may have an empty alt. Respect image licences.\n\n",
        ]];
    }

    public static function importMedia(array $args): array
    {
        $url = isset($args['url']) && is_string($args['url']) ? trim($args['url']) : '';
        $alt = isset($args['alt']) && is_string($args['alt']) ? trim($args['alt']) : '';
        $rawName = isset($args['filename']) && is_string($args['filename']) ? trim($args['filename']) : '';
        if ($url === '') {
            throw new ToolException('"url" is required: a public http or https address of an image or video.');
        }
        $problem = MediaRules::urlProblem($url);
        if ($problem !== null) {
            throw new ToolException($problem);
        }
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
            $maxWidth = MediaRules::maxWidth(isset($args['max_width']) ? $args['max_width'] : null);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        try {
            $quality = FfmpegCommand::quality(isset($args['quality']) ? $args['quality'] : null);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $title = isset($args['title']) && is_string($args['title']) && trim($args['title']) !== '' ? sanitize_text_field($args['title']) : MediaRules::humanize($slug);
        $caption = isset($args['caption']) && is_string($args['caption']) ? sanitize_textarea_field($args['caption']) : '';

        foreach (['file.php', 'media.php', 'image.php'] as $include) {
            require_once ABSPATH . 'wp-admin/includes/' . $include;
        }

        $temps = [];
        try {
            return self::import($url, $slug, $alt, $title, $caption, $maxWidth, $temps, $quality);
        } finally {
            foreach ($temps as $file) {
                if (is_string($file) && $file !== '') {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * @param string[] $temps every temporary file created; the caller removes them
     * @return array<string, mixed>
     */
    private static function import(string $url, string $slug, string $alt, string $title, string $caption, int $maxWidth, array &$temps, string $quality = 'web'): array
    {
        // Stop reading at the limit of the kind the URL suggests (one byte over, so a cut-off download is recognised below).
        // An SVG (by its file extension) is read up to 1 MB, never up to the video limit.
        $svgCap = SvgSafety::downloadCapForUrl($url);
        $cap = $svgCap !== null ? $svgCap : MediaRules::downloadLimit($url);
        $limit = static function (array $args) use ($cap) {
            $args['limit_response_size'] = $cap;
            return $args;
        };
        add_filter('http_request_args', $limit, 99);
        try {
            $tmp = download_url($url, 60);
        } finally {
            remove_filter('http_request_args', $limit, 99);
        }
        if (is_wp_error($tmp)) {
            throw new ToolException('The file could not be downloaded from "' . $url . '": ' . $tmp->get_error_message() . ' Check that the URL is public and points straight at an image or video file.');
        }
        $temps[] = $tmp;

        return self::processFile($tmp, $cap, $slug, $alt, $title, $caption, $maxWidth, $temps, false, $quality);
    }

    /**
     * The part of an import that is the same for a downloaded file and an uploaded one: size limits, type sniffing and
     * allow-list, pixel cap, SVG and animated GIF refusal, conversion to WebP and resize, storing in the media library.
     *
     * @param string $tmp a temporary file this request owns (it is moved into the library)
     * @param int $cap size at which a download counts as cut off (PHP_INT_MAX for an upload)
     * @param bool $keepWebp keep an already-WebP image that fits max_width byte for byte (uploads)
     * @param string[] $temps every temporary file created; the caller removes them
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function processFile(string $tmp, int $cap, string $slug, string $alt, string $title, string $caption, int $maxWidth, array &$temps, bool $keepWebp, string $quality = 'web'): array
    {
        $bytes = (int) @filesize($tmp);
        if ($bytes >= $cap) {
            // The cap was one byte over the limit, so reaching it means the file was cut off.
            if ($cap === SvgSafety::DOWNLOAD_CAP) {
                throw new ToolException('The SVG is larger than 1 MB (the download was cut off), so it was not stored. SVG files may be at most 512 KB; export an optimised SVG.');
            }
            throw new ToolException(sprintf('The download was cut off at %.0f MB, so the file is incomplete and was not stored. Use a smaller file (images up to 15 MB, videos up to 60 MB).', ($cap - 1) / 1048576));
        }
        // The kind is decided from the sniffed MIME type first: a JPEG, PNG or WebP with "<svg" in its metadata is a picture.
        $mime = self::detectMime($tmp);
        $head = (string) @file_get_contents($tmp, false, null, 0, 65536);
        if (SvgSafety::isCandidate($mime, $head)) {
            return self::processSvg($tmp, $bytes, $slug, $alt, $title, $caption);
        }

        $isVideo = isset(MediaRules::VIDEO_TYPES[$mime]) || isset(MediaRules::CONVERTIBLE_VIDEO_TYPES[$mime]);
        $isImage = isset(MediaRules::IMAGE_TYPES[$mime]);
        if (!$isVideo && !$isImage) {
            throw new ToolException(sprintf(
                'The file is %s, which cannot be imported. Valid: images (%s) and videos (%s).',
                $mime !== '' ? '"' . $mime . '"' : 'not a recognised image or video',
                implode(', ', array_keys(MediaRules::IMAGE_TYPES)),
                implode(', ', array_keys(MediaRules::VIDEO_TYPES))
            ));
        }
        $ext = $isImage ? MediaRules::IMAGE_TYPES[$mime] : (MediaRules::VIDEO_TYPES[$mime] ?? MediaRules::CONVERTIBLE_VIDEO_TYPES[$mime]);
        $check = wp_check_filetype_and_ext($tmp, $slug . '.' . $ext);
        if (empty($check['type'])) {
            throw new ToolException('WordPress does not accept this file as a ' . $ext . ' file (it may be corrupt or not allowed on this site).');
        }

        $warnings = [];
        $metadataStripped = false;
        $posterPath = null;
        $convertedWebm = false;
        if ($isVideo) {
            if ($bytes > MediaRules::MAX_VIDEO_BYTES) {
                throw new ToolException(sprintf('The video is %s; the maximum is 60 MB. Compress it (WebM) and try again.', self::sizeText($bytes, $cap)));
            }
            $path = $tmp;
            $finalExt = $ext;
            $finalMime = $mime;
            $width = 0;
            $height = 0;
            $converted = false;
            if ($mime !== 'video/webm') {
                $webm = self::convertVideo($tmp, $slug, $maxWidth, $quality, $temps, $warnings);
                if ($webm !== null) {
                    $path = $webm['path'];
                    $finalExt = 'webm';
                    $finalMime = 'video/webm';
                    $convertedWebm = true;
                    $posterPath = $webm['poster'];
                } elseif ($mime !== 'video/mp4') {
                    throw new ToolException('This ' . $ext . ' video could not be converted to WebM on this server (' . ($warnings === [] ? 'no ffmpeg' : implode(' ', $warnings)) . '), and only MP4 and WebM are kept as they are. Convert it to WebM or MP4 and try again.');
                } else {
                    array_unshift($warnings, 'Stored as MP4; WebM is preferred — convert the file to WebM before importing when possible (this server could not convert the video).');
                }
            }
        } else {
            if ($bytes > MediaRules::MAX_IMAGE_BYTES) {
                throw new ToolException(sprintf('The image is %s; the maximum is 15 MB. Use a smaller image.', self::sizeText($bytes, $cap)));
            }
            $dimensions = self::imageDimensions($tmp);
            if ($dimensions === null) {
                throw new ToolException('The file could not be opened as an image (it may be corrupt, incomplete or an unsupported format), so it was not stored. Use a JPEG, PNG, WebP, GIF or AVIF file.');
            }
            if (MediaRules::tooManyPixels($dimensions[0], $dimensions[1])) {
                throw new ToolException(sprintf(
                    'The image is %d x %d pixels (%.0f megapixels); the maximum is %d megapixels, because larger images can exhaust the server\'s memory when they are resized. Use a smaller version of the picture.',
                    $dimensions[0],
                    $dimensions[1],
                    $dimensions[0] * $dimensions[1] / 1000000,
                    MediaRules::MAX_IMAGE_MEGAPIXELS
                ));
            }
            if ($mime === 'image/gif' && MediaRules::isAnimatedGif((string) file_get_contents($tmp))) {
                throw new ToolException('Animated GIFs are refused: converting would drop the animation. Import a video (WebM) or a still image instead.');
            }
            $keepBytes = $keepWebp && $mime === 'image/webp' && max($dimensions[0], $dimensions[1]) <= $maxWidth;
            if ($keepBytes && WebpInfo::fileHasMetadata($tmp)) {
                // EXIF or XMP (which can hold GPS coordinates), or a container that cannot be parsed: re-encode instead.
                $keepBytes = false;
            }
            if ($keepBytes) {
                // Already WebP, small enough and without metadata: keep the bytes, but make sure the file really opens.
                $opened = wp_get_image_editor($tmp);
                if (is_wp_error($opened)) {
                    throw new ToolException('The file could not be opened as an image: ' . $opened->get_error_message());
                }
                $conv = ['path' => $tmp, 'ext' => 'webp', 'mime' => 'image/webp', 'width' => $dimensions[0], 'height' => $dimensions[1]];
            } else {
                $conv = self::convertImage($tmp, $slug, $ext, $mime, $maxWidth, $temps, $warnings);
            }
            $path = $conv['path'];
            $finalExt = $conv['ext'];
            $finalMime = $conv['mime'];
            $width = $conv['width'];
            $height = $conv['height'];
            $converted = $finalMime === 'image/webp';
            $metadataStripped = self::ensureNoMetadata($path, $finalMime, $warnings);
        }

        $storedBytes = (int) @filesize($path);
        $postData = ['post_title' => $title];
        if ($isVideo) {
            $description = sanitize_textarea_field($alt);
            $postData['post_content'] = $description;
            $postData['post_excerpt'] = $caption !== '' ? $caption : $description;
        } elseif ($caption !== '') {
            $postData['post_excerpt'] = $caption;
        }
        $file = ['name' => $slug . '.' . $finalExt, 'tmp_name' => $path];
        // wp_insert_post (behind media_handle_sideload) expects slashed data.
        $id = media_handle_sideload($file, 0, null, wp_slash($postData));
        if (is_wp_error($id)) {
            throw new ToolException('WordPress could not add the file to the media library: ' . $id->get_error_message());
        }
        $id = (int) $id;
        if (!$isVideo) {
            update_post_meta($id, '_wp_attachment_image_alt', wp_slash(sanitize_text_field($alt)));
        }

        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta) && !empty($meta['width'])) {
            $width = (int) $meta['width'];
            $height = (int) $meta['height'];
        }
        $attached = get_attached_file($id);
        $posterId = null;
        $posterUrl = null;
        if ($posterPath !== null) {
            try {
                $poster = self::processFile($posterPath, PHP_INT_MAX, $slug . '-poster', $alt, $title . ' (poster)', '', $maxWidth, $temps, false);
                $posterId = (int) $poster['attachment_id'];
                $posterUrl = (string) $poster['url'];
            } catch (\Throwable $e) {
                $warnings[] = 'The poster image could not be stored: ' . $e->getMessage();
            }
        }
        $final = [
            'attachment_id' => $id,
            'url' => (string) wp_get_attachment_url($id),
            'width' => $width,
            'height' => $height,
            'mime_type' => (string) get_post_mime_type($id),
            'filesize' => is_string($attached) && is_file($attached) ? (int) filesize($attached) : $storedBytes,
            'filename_final' => is_string($attached) ? basename($attached) : $slug . '.' . $finalExt,
            'alt' => $alt,
            'original_bytes' => $bytes,
            'stored_bytes' => $storedBytes,
            'converted_to_webp' => $converted,
            'converted_to_webm' => $convertedWebm,
            'svg' => false,
            'metadata_stripped' => $metadataStripped,
            'warnings' => $warnings,
        ];
        if ($isVideo) {
            $final['bytes_before'] = $bytes;
            $final['bytes_after'] = $storedBytes;
            $final['poster_id'] = $posterId;
            $final['poster_url'] = $posterUrl;
            $final['alt_stored_as'] = 'attachment description and caption (videos have no alt field)';
        }
        return $final;
    }

    /**
     * Converts a video to WebM (and takes a poster frame) when ffmpeg can run. Null (with a warning saying why) otherwise.
     *
     * @param string[] $temps
     * @param string[] $warnings
     * @return array{path: string, poster: ?string}|null
     */
    private static function convertVideo(string $tmp, string $slug, int $maxWidth, string $quality, array &$temps, array &$warnings): ?array
    {
        if (!FfmpegRunner::available()) {
            $warnings[] = 'Conversion to WebM skipped: ffmpeg is not available on this server (or proc_open is disabled).';
            return null;
        }
        // One conversion at a time: a second one would double the CPU load and the memory of a shared host.
        if (!FfmpegLock::acquire()) {
            throw new ToolException('Another video conversion is running on this server. Retry in a minute.');
        }
        FfmpegRunner::registerCleanup();
        try {
            $started = microtime(true);
            // wp_tempnam creates the (unpredictable) output files; ffmpeg overwrites them (-y).
            $out = wp_tempnam($slug . '-conv.webm');
            if (!is_string($out) || $out === '' || !is_file($out)) {
                $warnings[] = 'Conversion to WebM skipped: no temporary file could be created; the original file is kept.';
                return null;
            }
            $temps[] = $out;
            FfmpegRunner::track($out);
            if (function_exists('set_time_limit')) {
                @set_time_limit(FfmpegCommand::TOTAL_SECONDS + 60);
            }
            $seconds = FfmpegCommand::timeLeft($started, microtime(true), FfmpegCommand::TIMEOUT_SECONDS);
            $run = FfmpegRunner::run(FfmpegCommand::video($tmp, $out, $maxWidth, $quality), $seconds);
            if (!$run['ok'] || !is_file($out) || (int) filesize($out) <= 0) {
                $warnings[] = 'Conversion to WebM failed' . ($run['error'] !== '' ? ' (' . $run['error'] . ')' : '') . '; the original file is kept.'
                    . ($run['timed_out'] ? ' The conversion was skipped for time: it is limited to ' . FfmpegCommand::TIMEOUT_SECONDS . ' seconds.' : '');
                return null;
            }
            $poster = wp_tempnam($slug . '-frame.png');
            $frameOk = false;
            if (is_string($poster) && $poster !== '' && is_file($poster)) {
                $temps[] = $poster;
                FfmpegRunner::track($poster);
                foreach ([1, 0] as $at) {
                    // A video shorter than one second has no frame at 1 s: the second pass takes the first frame.
                    $seconds = FfmpegCommand::timeLeft($started, microtime(true), FfmpegCommand::POSTER_TIMEOUT_SECONDS);
                    if ($seconds === 0) {
                        $warnings[] = 'The poster image was skipped for time: the whole conversion is limited to ' . FfmpegCommand::TOTAL_SECONDS . ' seconds.';
                        break;
                    }
                    $frame = FfmpegRunner::run(FfmpegCommand::poster($tmp, $poster, $maxWidth, $at), $seconds);
                    if ($frame['ok'] && is_file($poster) && (int) filesize($poster) > 0) {
                        $frameOk = true;
                        break;
                    }
                }
            }
            return ['path' => $out, 'poster' => $frameOk ? $poster : null];
        } catch (\Throwable $e) {
            $warnings[] = 'Conversion to WebM failed (' . $e->getMessage() . '); the original file is kept.';
            return null;
        } finally {
            FfmpegLock::release();
        }
    }

    /** True when WordPress allows SVG uploads for the current user (an SVG plugin is active and permits this user). */
    public static function svgAllowed(): bool
    {
        try {
            return in_array('image/svg+xml', array_map('strval', array_values((array) get_allowed_mime_types())), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Stores an SVG: only when WordPress allows SVG for this user and the file passes SvgSafety (this plugin's own
     * allow-list check is the gate; a sanitiser plugin on the site is an extra layer, never relied upon). The site's own
     * upload filters are run explicitly first (they may refuse the file or rewrite it), then the file is checked AGAIN as the
     * filters left it, and once more as it is stored.
     *
     * @return array<string, mixed>
     * @throws ToolException
     */
    private static function processSvg(string $tmp, int $bytes, string $slug, string $alt, string $title, string $caption): array
    {
        // The size is known before the file is read.
        if ($bytes > SvgSafety::MAX_BYTES) {
            throw new ToolException(sprintf('The SVG is %.0f KB; the maximum is 512 KB. Export an optimised SVG (no embedded images, no editor data).', $bytes / 1024));
        }
        if (!self::svgAllowed()) {
            throw new ToolException('This site does not allow SVG uploads. Activate an SVG upload plugin (for example "Safe SVG" or "Easy SVG") and retry.');
        }
        $source = (string) @file_get_contents($tmp);
        $check = SvgSafety::check($source);
        if (!$check['safe']) {
            throw new ToolException('The SVG was refused because it is not safe: ' . implode(' ', $check['problems']) . ' Remove these parts or export a plain SVG (no scripts, no external references, no editor data, up to 512 KB).');
        }

        // The site's upload filters (a sanitiser plugin hooks in here) run before storing; a refusal is final.
        $file = ['name' => $slug . '.svg', 'type' => 'image/svg+xml', 'tmp_name' => $tmp, 'error' => 0, 'size' => $bytes];
        foreach (['wp_handle_upload_prefilter', 'wp_handle_sideload_prefilter'] as $hook) {
            $result = apply_filters($hook, $file);
            if (!is_array($result)) {
                throw new ToolException('The SVG was refused: the site\'s upload filter (' . $hook . ') returned an unexpected result.');
            }
            if (!empty($result['error'])) {
                throw new ToolException('The SVG was refused by the site\'s upload filters (' . $hook . '): ' . (is_string($result['error']) ? $result['error'] : 'no reason given') . '.');
            }
            if (isset($result['tmp_name']) && $result['tmp_name'] !== $tmp) {
                throw new ToolException('The SVG was refused: the site\'s upload filter (' . $hook . ') replaced the file, which cannot be checked.');
            }
            $file = $result;
        }
        // A filter may have rewritten the file: check what it left, not what was downloaded.
        clearstatcache(true, $tmp);
        $filteredBytes = (int) @filesize($tmp);
        if ($filteredBytes > SvgSafety::MAX_BYTES) {
            throw new ToolException('The SVG was refused: it is larger than 512 KB after the site\'s upload filters ran.');
        }
        $source = (string) @file_get_contents($tmp);
        $check = SvgSafety::check($source);
        if (!$check['safe']) {
            throw new ToolException('The SVG was refused because what the site\'s upload filters left is not safe: ' . implode(' ', $check['problems']));
        }

        $checked = wp_check_filetype_and_ext($tmp, $slug . '.svg');
        if (empty($checked['type'])) {
            throw new ToolException('WordPress does not accept this file as an svg file (the site\'s upload rules or SVG plugin rejected it).');
        }
        $postData = ['post_title' => $title];
        if ($caption !== '') {
            $postData['post_excerpt'] = $caption;
        }
        $id = media_handle_sideload(['name' => $slug . '.svg', 'tmp_name' => $tmp], 0, null, wp_slash($postData));
        if (is_wp_error($id)) {
            throw new ToolException('WordPress could not add the SVG to the media library: ' . $id->get_error_message());
        }
        $id = (int) $id;
        // The sideload runs the upload filters once more; check the file that is really stored.
        $stored = get_attached_file($id);
        $storedSource = is_string($stored) && is_file($stored) && (int) filesize($stored) <= SvgSafety::MAX_BYTES ? (string) @file_get_contents($stored) : '';
        $storedCheck = SvgSafety::check($storedSource);
        if (!$storedCheck['safe']) {
            wp_delete_attachment($id, true);
            throw new ToolException('The SVG was refused: the stored file is not safe (' . implode(' ', $storedCheck['problems']) . ') and was removed again.');
        }
        $source = $storedSource;
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash(sanitize_text_field($alt)));
        $dims = SvgSafety::dimensions($source);
        $attached = get_attached_file($id);
        return [
            'attachment_id' => $id,
            'url' => (string) wp_get_attachment_url($id),
            'width' => $dims[0],
            'height' => $dims[1],
            'mime_type' => (string) get_post_mime_type($id),
            'filesize' => is_string($attached) && is_file($attached) ? (int) filesize($attached) : $bytes,
            'filename_final' => is_string($attached) ? basename($attached) : $slug . '.svg',
            'alt' => $alt,
            'original_bytes' => $bytes,
            'stored_bytes' => is_string($attached) && is_file($attached) ? (int) filesize($attached) : $bytes,
            'converted_to_webp' => false,
            'converted_to_webm' => false,
            'svg' => true,
            'metadata_stripped' => false,
            'warnings' => array_merge(
                ['SVG stored after this plugin\'s own safety check (no WebP conversion, no resize). It can be used in an image module, or as a mask or background with a same-site url(/wp-content/uploads/...svg).'],
                $storedCheck['notes']
            ),
        ];
    }

    /**
     * Resizes down and converts to WebP; falls back to the original format
     * (with a warning) when WebP cannot be written.
     *
     * @param string[] $temps
     * @param string[] $warnings
     * @return array{path: string, ext: string, mime: string, width: int, height: int}
     */
    private static function convertImage(string $tmp, string $slug, string $ext, string $mime, int $maxWidth, array &$temps, array &$warnings): array
    {
        $editor = wp_get_image_editor($tmp);
        if (is_wp_error($editor)) {
            throw new ToolException('The file could not be opened as an image: ' . $editor->get_error_message());
        }
        $size = $editor->get_size();
        $w = (int) $size['width'];
        $h = (int) $size['height'];
        if (max($w, $h) > $maxWidth) {
            $resized = $w >= $h ? $editor->resize($maxWidth, null) : $editor->resize(null, $maxWidth);
            if (is_wp_error($resized)) {
                $warnings[] = 'The image could not be resized (' . $resized->get_error_message() . '); stored at its original dimensions.';
            } else {
                $size = $editor->get_size();
                $w = (int) $size['width'];
                $h = (int) $size['height'];
            }
        }
        $editor->set_quality(82);

        $dir = trailingslashit(get_temp_dir());
        if (wp_image_editor_supports(['mime_type' => 'image/webp'])) {
            $out = $dir . wp_unique_filename($dir, $slug . '.webp');
            $temps[] = $out;
            $saved = $editor->save($out, 'image/webp');
            if (!is_wp_error($saved) && isset($saved['path']) && is_file($saved['path'])) {
                $temps[] = $saved['path'];
                return ['path' => $saved['path'], 'ext' => 'webp', 'mime' => 'image/webp', 'width' => $w, 'height' => $h];
            }
        }

        $warnings[] = 'This server cannot write WebP; stored as ' . $mime . ' instead.';
        $out = $dir . wp_unique_filename($dir, $slug . '.' . $ext);
        $temps[] = $out;
        $saved = $editor->save($out, $mime);
        if (!is_wp_error($saved) && isset($saved['path']) && is_file($saved['path'])) {
            $temps[] = $saved['path'];
            return ['path' => $saved['path'], 'ext' => $ext, 'mime' => $mime, 'width' => $w, 'height' => $h];
        }
        // Last resort: the downloaded file itself, renamed on import.
        return ['path' => $tmp, 'ext' => $ext, 'mime' => $mime, 'width' => $w, 'height' => $h];
    }

    /**
     * True when the file about to be stored is a WebP without EXIF or XMP. When the re-encode left metadata in (an image
     * library may keep it when nothing is resized) it is removed here. False for other formats and when the check or the
     * removal failed, or when the file is not a WebP (a warning says so).
     *
     * @param string[] $warnings
     */
    private static function ensureNoMetadata(string $path, string $mime, array &$warnings): bool
    {
        if ($mime !== 'image/webp') {
            // JPEG, PNG, GIF or AVIF (this server could not write WebP): metadata cannot be checked or removed here.
            $warnings[] = 'Metadata (EXIF, e.g. GPS location) may still be present in this file.';
            return false;
        }
        try {
            if (!WebpInfo::fileHasMetadata($path)) {
                return true;
            }
            $size = (int) @filesize($path);
            if ($size > 0 && $size <= MediaRules::MAX_IMAGE_BYTES) {
                $bytes = @file_get_contents($path);
                $clean = is_string($bytes) ? WebpInfo::stripMetadata($bytes) : null;
                if ($clean !== null && @file_put_contents($path, $clean) !== false && !WebpInfo::fileHasMetadata($path)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            // reported below
        }
        $warnings[] = 'The stored WebP may still carry EXIF or XMP metadata (for example the location where the photo was taken); it could not be removed. Remove the metadata from the file and import it again if that matters.';
        return false;
    }

    /** "12.3 MB", or "larger than 15.0 MB" when the download was cut off at the cap. */
    private static function sizeText(int $bytes, int $cap): string
    {
        return $bytes >= $cap ? sprintf('larger than %.1f MB', ($cap - 1) / 1048576) : sprintf('%.1f MB', $bytes / 1048576);
    }

    /** @return array{0: int, 1: int}|null width and height from the file header, without decoding the image */
    private static function imageDimensions(string $file): ?array
    {
        try {
            $info = function_exists('wp_getimagesize') ? wp_getimagesize($file) : @getimagesize($file);
            if (is_array($info) && isset($info[0], $info[1]) && (int) $info[0] > 0 && (int) $info[1] > 0) {
                return [(int) $info[0], (int) $info[1]];
            }
        } catch (\Throwable $e) {
            // unreadable header: the image editor reports the problem
        }
        return null;
    }

    public static function detectMime(string $file): string
    {
        try {
            if (function_exists('finfo_open')) {
                $info = finfo_open(FILEINFO_MIME_TYPE);
                if ($info) {
                    $mime = (string) finfo_file($info, $file);
                    finfo_close($info);
                    if ($mime !== '') {
                        return strtolower($mime);
                    }
                }
            }
            if (function_exists('mime_content_type')) {
                return strtolower((string) mime_content_type($file));
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return '';
    }
}
