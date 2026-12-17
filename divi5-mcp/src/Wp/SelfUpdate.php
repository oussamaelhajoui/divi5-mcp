<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Admin\HealthCheck;
use Divi5Mcp\Admin\PluginZip;
use Divi5Mcp\Admin\ReleaseInfo;
use Divi5Mcp\Guard\Guard;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\Transport;

/**
 * update_self / rollback_self: installs a new version of this plugin from a zip uploaded through
 * get_upload_link {"purpose": "plugin_update"}, with a health check and automatic rollback.
 *
 * Every working copy lives in wp-content/divi5-mcp-rollback/ (deny .htaccess and index.php), NOT in wp-content/upgrade,
 * which WordPress empties before every update. Sub-folders have random names:
 * - work-<r>/: the private copy of the uploaded zip and the extracted new version;
 * - swap-<r>/divi5-mcp: the running version while the new one is checked;
 * - backup-<r>/divi5-mcp: the single kept previous version (rollback_self); its name is in the option STATE_backup.
 * The folder must be on the same filesystem as the plugins folder (checked with a rename probe).
 *
 * The health check sends a one-time token to the plugin's /health route: the NEW code answers by building the full
 * tool registry and the transport in-process. Everything this request needs after the swap is loaded before it
 * (preload()), so the answer of a successful call is produced by the old code that is already in memory.
 */
final class SelfUpdate
{
    const PRIVATE_DIR = 'divi5-mcp-private';
    const ROOT_DIR = 'divi5-mcp-rollback';
    const LOCK = 'divi5_mcp_self_update_lock';
    const STATE = 'divi5_mcp_self_update';
    const BACKUP = 'divi5_mcp_self_update_backup';
    const HEALTH_OPTION = 'divi5_mcp_health_token';
    const HEALTH_HEADER = 'X-Divi5-Health-Token';
    const LOCK_SECONDS = 600;
    const UPLOAD_MAX_AGE = 3600;

    /** @var string|null the SHA-256 the confirmation code was bound to in this request (set by binding()) */
    private static $boundSha = null;

    // ------------------------------------------------------------------ folders

    /** Creates a folder with deny rules. */
    private static function protectDir(string $dir): void
    {
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            throw new ToolException('The server could not create the folder ' . $dir . '.');
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
    }

    public static function root(): string
    {
        $dir = WP_CONTENT_DIR . '/' . self::ROOT_DIR;
        self::protectDir($dir);
        return $dir;
    }

    private static function random(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** A rename between the rollback folder and the plugins folder must work (same filesystem), else nothing is swapped. */
    private static function sameFilesystem(): void
    {
        $probe = self::root() . '/probe-' . self::random();
        $target = WP_PLUGIN_DIR . '/.divi5-mcp-probe-' . self::random();
        if (!@mkdir($probe)) {
            throw new ToolException('The folder wp-content/' . self::ROOT_DIR . ' is not writable, so the plugin cannot update itself.');
        }
        $ok = @rename($probe, $target);
        if ($ok) {
            @rename($target, $probe);
        }
        @rmdir($probe);
        @rmdir($target);
        if (!$ok) {
            throw new ToolException('wp-content/' . self::ROOT_DIR . ' and the plugins folder are not on the same disk (a rename between them failed), so the plugin cannot swap its folder safely. Update it in wp-admin > Plugins > Add New > Upload Plugin instead.');
        }
    }

    // ------------------------------------------------------------------ uploads

    public static function privateDir(): string
    {
        $uploads = wp_upload_dir(null, false);
        return trailingslashit((string) $uploads['basedir']) . self::PRIVATE_DIR;
    }

    public static function uploadId($value): string
    {
        if (!is_string($value) || preg_match('/^[0-9a-f]{32}$/', $value) !== 1) {
            throw new ToolException('"upload_id" must be the 32-character id returned by the upload (get_upload_link {"purpose": "plugin_update"}).');
        }
        return $value;
    }

    public static function uploadPath(string $id): string
    {
        return self::privateDir() . '/' . self::uploadId($id) . '.zip';
    }

    /**
     * Stores an uploaded zip outside the media library (never an attachment) under a random name.
     *
     * @param array $file one entry of $_FILES
     * @return array{upload_id: string, bytes: int, sha256: string, next_step: string}
     */
    public static function storeUpload(array $file): array
    {
        $name = isset($file['name']) && is_string($file['name']) ? $file['name'] : '';
        if (strtolower(substr($name, -4)) !== '.zip') {
            throw new ToolException('Only a .zip file is accepted for a plugin update.');
        }
        $source = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';
        if ($source === '' || !is_uploaded_file($source)) {
            throw new ToolException('The upload could not be read (no uploaded file).');
        }
        $size = (int) @filesize($source);
        if ($size <= 0 || $size > PluginZip::MAX_ZIP_BYTES) {
            throw new ToolException('The zip is larger than the maximum of 20 MB for a plugin update.');
        }
        $magic = (string) @file_get_contents($source, false, null, 0, 4);
        if ($magic !== "PK\x03\x04") {
            throw new ToolException('The file is not a zip archive.');
        }
        $dir = self::privateDir();
        self::protectDir($dir);
        self::pruneUploads();
        $id = bin2hex(random_bytes(16));
        $target = $dir . '/' . $id . '.zip';
        if (!@move_uploaded_file($source, $target)) {
            throw new ToolException('The upload could not be stored on the server.');
        }
        @chmod($target, 0600);
        return [
            'upload_id' => $id,
            'bytes' => $size,
            'sha256' => (string) hash_file('sha256', $target),
            'next_step' => 'Call update_self {"upload_id": "' . $id . '"} to see the preview (the zip is kept for an hour).',
        ];
    }

    /** Zips older than an hour are removed (on upload, on preview and daily). */
    public static function pruneUploads(): void
    {
        $dir = self::privateDir();
        foreach ((array) glob($dir . '/*.zip') as $old) {
            if (is_string($old) && (int) @filemtime($old) < time() - self::UPLOAD_MAX_AGE) {
                @unlink($old);
            }
        }
    }

    // ------------------------------------------------------------------ checks

    public static function pluginDir(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function currentVersion(): string
    {
        return defined('DIVI5_MCP_VERSION') ? (string) DIVI5_MCP_VERSION : '0';
    }

    private static function pluginName(): string
    {
        $code = (string) @file_get_contents(self::pluginDir() . '/divi5-mcp.php', false, null, 0, 8192);
        $name = PluginZip::header($code)['name'];
        return $name !== '' ? $name : 'Divi 5 MCP';
    }

    private static function environment(): void
    {
        if (!current_user_can('update_plugins') || !current_user_can('install_plugins')) {
            throw new ToolException('Updating this plugin needs the update_plugins and install_plugins capabilities.');
        }
        if (function_exists('wp_is_file_mod_allowed') && !wp_is_file_mod_allowed('divi5_mcp_self_update')) {
            throw new ToolException('File changes are disabled on this site (DISALLOW_FILE_MODS), so the plugin cannot update itself. Update it in the hosting file manager instead.');
        }
        if (!function_exists('get_filesystem_method')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $method = get_filesystem_method([], WP_PLUGIN_DIR);
        if ($method !== 'direct') {
            throw new ToolException(sprintf('WordPress cannot write plugin files directly on this server (filesystem method "%s" would ask for FTP credentials), so the plugin cannot update itself. Update it with wp-admin > Plugins > Add New > Upload Plugin or the hosting file manager.', (string) $method));
        }
        if (!class_exists('ZipArchive')) {
            throw new ToolException('The PHP zip extension (ZipArchive) is not available on this server; refused.');
        }
        self::sameFilesystem();
    }

    // ------------------------------------------------------------------ newest release

    /** update_self without upload_id: the newest published release is the source. */
    private static function fromRelease(array $args): bool
    {
        return !array_key_exists('upload_id', $args) || $args['upload_id'] === null;
    }

    /**
     * The private file name of the release download. It has the shape of an upload id and cannot be guessed (it is
     * derived from the site's secret keys), like the random names of uploaded zips.
     */
    private static function releaseId(): string
    {
        return substr(hash_hmac('sha256', 'divi5-mcp release download', wp_salt('auth')), 0, 32);
    }

    /**
     * The newest release, read fresh from the release location.
     *
     * @return array{version:string,download_url:string,sha256:string,changelog:string}
     */
    private static function newestRelease(): array
    {
        if (Updater::url() === '') {
            throw new ToolException('Update checks are switched off on this site (DIVI5_MCP_UPDATE_URL), so the newest release cannot be looked up. Update with a zip instead: get_upload_link {"purpose": "plugin_update"}, then update_self {"upload_id": ...}.');
        }
        $info = Updater::remote(true);
        if ($info === null) {
            throw new ToolException('The release information could not be read from ' . Updater::url() . ' (the site may not be able to reach it). Try again later, or update with a zip: get_upload_link {"purpose": "plugin_update"}, then update_self {"upload_id": ...}.');
        }
        if (!ReleaseInfo::isNewer(self::currentVersion(), $info)) {
            throw new ToolException(sprintf('Nothing to do: this site runs Divi 5 MCP %s and the newest release is %s.', self::currentVersion(), $info['version']));
        }
        return $info;
    }

    /**
     * Downloads the release zip into the private folder and checks it against the checksum of the release.
     *
     * @param array{version:string,download_url:string,sha256:string,changelog:string} $info
     */
    private static function downloadRelease(array $info, string $target): void
    {
        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $file = download_url($info['download_url'], 300);
        if (is_wp_error($file)) {
            throw new ToolException('The release zip could not be downloaded from ' . $info['download_url'] . ': ' . $file->get_error_message() . ' Nothing was changed.');
        }
        try {
            $size = (int) @filesize($file);
            if ($size <= 0 || $size > PluginZip::MAX_ZIP_BYTES) {
                throw new ToolException('The release zip is empty or larger than 20 MB; refused. Nothing was changed.');
            }
            if (!hash_equals($info['sha256'], (string) hash_file('sha256', $file))) {
                throw new ToolException('The downloaded release zip does not match the checksum of the release. Nothing was changed.');
            }
            self::protectDir(self::privateDir());
            if (!@copy($file, $target)) {
                throw new ToolException('The release zip could not be stored on the server.');
            }
            @chmod($target, 0600);
        } finally {
            @unlink($file);
        }
    }

    /**
     * @param bool $download true for the preview (fetch the release zip now); false for the confirmed call, which
     *                       only accepts the zip the preview fetched
     * @return array{upload_id: string, path: string, report: array, allow_downgrade: bool, release: ?array}
     */
    private static function plan(array $args, bool $download = false): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, ['upload_id', 'allow_downgrade'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: upload_id, allow_downgrade.', (string) $key));
            }
        }
        self::environment();
        $allow = $args['allow_downgrade'] ?? false;
        if (!is_bool($allow)) {
            throw new ToolException('"allow_downgrade" must be true or false.');
        }
        $release = null;
        if (self::fromRelease($args)) {
            $release = self::newestRelease();
            $id = self::releaseId();
            $path = self::uploadPath($id);
            if ($download) {
                self::downloadRelease($release, $path);
            } elseif (!is_file($path) || !hash_equals($release['sha256'], (string) hash_file('sha256', $path))) {
                throw new ToolException('The release zip of the preview is no longer on the server, or a newer release was published since. Nothing was changed; call update_self again for a fresh preview.');
            }
            $allow = false; // a release is only ever installed when it is newer
        } else {
            $id = self::uploadId($args['upload_id']);
            $path = self::uploadPath($id);
        }
        $report = PluginZip::inspect($path, self::pluginName(), self::currentVersion(), $allow);
        if ($release !== null && $report['version'] !== $release['version']) {
            throw new ToolException(sprintf('The release says version %s but its zip holds version %s; refused. Nothing was changed.', $release['version'], $report['version']));
        }
        return ['upload_id' => $id, 'path' => $path, 'report' => $report, 'allow_downgrade' => $allow, 'release' => $release];
    }

    /** Confirmation binding of update_self: the SHA-256 of the uploaded zip (remembered for the handler of this request). */
    public static function binding(array $args): string
    {
        if (self::fromRelease($args)) {
            // Without a zip of the user the code is bound to the checksum of the newest release.
            $info = Updater::url() === '' ? null : Updater::remote(true);
            $sha = $info === null ? 'no-release' : $info['sha256'];
            self::$boundSha = $sha;
            return $sha;
        }
        try {
            $path = self::uploadPath(self::uploadId($args['upload_id'] ?? null));
        } catch (ToolException $e) {
            return 'invalid';
        }
        $sha = is_file($path) ? (string) hash_file('sha256', $path) : 'missing';
        self::$boundSha = $sha;
        return $sha;
    }

    public static function preview(array $args): array
    {
        self::pruneUploads();
        $plan = self::plan($args, true);
        $r = $plan['report'];
        $current = self::currentVersion();
        $release = $plan['release'];
        return [
            'summary' => sprintf(
                $release !== null
                    ? 'REPLACE THE CODE OF THIS PLUGIN: version %s -> %s, the newest release, downloaded from ' . $release['download_url'] . ' and checked against the checksum of the release (%d files, %s unpacked, SHA-256 %s). This is the same update wp-admin > Plugins offers. Its PHP runs on the server with full rights.'
                    : 'REPLACE THE CODE OF THIS PLUGIN: version %s -> %s from the uploaded zip (%d files, %s unpacked, SHA-256 %s). Arbitrary PHP in this zip runs on the server with full rights; confirm only when the user made or trusts this zip.',
                $current,
                $r['version'],
                $r['files'],
                size_format($r['bytes_uncompressed']),
                $r['sha256']
            ),
            'source' => $release !== null ? 'release' : 'uploaded zip',
            'changelog' => $release !== null ? $release['changelog'] : null,
            'current_version' => $current,
            'new_version' => $r['version'],
            'files' => $r['files'],
            'sha256' => $r['sha256'],
            'top_level_entries' => $r['top_level'],
            'warnings' => array_values(array_filter([
                version_compare($r['version'], $current, '<') ? 'THIS IS A DOWNGRADE.' : null,
                'After the swap the new code must answer the plugin\'s health route with its full tool list (update_self and rollback_self included) and the front page must load; otherwise the old version is put back automatically.',
                'After a successful update the MCP client must reconnect: its list of tools is cached.',
            ])),
            'undo' => 'rollback_self puts the previous version back (one previous version is kept).',
        ];
    }

    // ------------------------------------------------------------------ lock

    private static function lock(): void
    {
        if (add_option(self::LOCK, time(), '', false)) {
            return;
        }
        $since = (int) get_option(self::LOCK, 0);
        if ($since > 0 && $since > time() - self::LOCK_SECONDS) {
            throw new ToolException('Another update or rollback of this plugin is running; try again in a few minutes.');
        }
        delete_option(self::LOCK);
        if (!add_option(self::LOCK, time(), '', false)) {
            throw new ToolException('Another update or rollback of this plugin is running; try again in a few minutes.');
        }
    }

    private static function unlock(): void
    {
        delete_option(self::LOCK);
    }

    /** The swap must not stop half-way because the client went away or PHP's time limit hit. */
    private static function keepRunning(): void
    {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
    }

    // ------------------------------------------------------------------ extraction

    /**
     * Streams every entry into $dest with byte counters: no entry may write more than its declared size, and the total
     * stays within PluginZip::MAX_UNCOMPRESSED. Paths are checked again with PluginZip::entryPath().
     */
    private static function extract(string $zipPath, string $dest): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new ToolException('The zip could not be opened for extraction.');
        }
        $total = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    throw new ToolException('An entry of the zip cannot be read.');
                }
                $path = PluginZip::entryPath((string) $stat['name']);
                $target = $dest . '/' . rtrim($path, '/');
                if (substr($path, -1) === '/') {
                    if (!is_dir($target) && !wp_mkdir_p($target)) {
                        throw new ToolException('A folder of the zip could not be created.');
                    }
                    continue;
                }
                if (!is_dir(dirname($target)) && !wp_mkdir_p(dirname($target))) {
                    throw new ToolException('A folder of the zip could not be created.');
                }
                $in = $zip->getStream((string) $stat['name']);
                $out = @fopen($target, 'xb');
                if ($in === false || $out === false) {
                    throw new ToolException('An entry of the zip could not be extracted.');
                }
                $written = 0;
                $declared = (int) $stat['size'];
                try {
                    while (!feof($in)) {
                        $chunk = fread($in, 65536);
                        if ($chunk === false) {
                            throw new ToolException('An entry of the zip could not be read.');
                        }
                        $written += strlen($chunk);
                        $total += strlen($chunk);
                        if ($written > $declared || $total > PluginZip::MAX_UNCOMPRESSED) {
                            throw new ToolException('The zip unpacks to more data than it declares or than 60 MB; refused (zip-bomb guard).');
                        }
                        fwrite($out, $chunk);
                    }
                } finally {
                    fclose($in);
                    fclose($out);
                }
            }
        } finally {
            $zip->close();
        }
    }

    // ------------------------------------------------------------------ health check

    /** Loads every class the rest of this request may need, so nothing is read from the new files after the swap. */
    private static function preload(): void
    {
        foreach ([
            HealthCheck::class, Loopback::class, PluginZip::class, ToolException::class, AuditLog::class,
            \Divi5Mcp\Guard\ArgumentRedactor::class, \Divi5Mcp\Guard\LogCap::class, \Divi5Mcp\Guard\CallObserver::class,
            CacheService::class, Settings::class, DbRateLimiter::class, OptionConfirmationStore::class, Notifier::class,
            \Divi5Mcp\Guard\Confirmation::class, Transport::class, \Divi5Mcp\Mcp\Tool::class, Hardening::class,
        ] as $class) {
            class_exists($class) || interface_exists($class);
        }
    }

    /** Invalidates every PHP file of $dir in OPcache, then resets it (best effort). */
    private static function resetOpcache(string $dir): void
    {
        if (function_exists('opcache_invalidate') && is_dir($dir)) {
            try {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                        @opcache_invalidate($file->getPathname(), true);
                    }
                }
            } catch (\Throwable $e) {
                // fall through to the reset
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        global $wp_filesystem;
        if (isset($wp_filesystem) && $wp_filesystem && function_exists('wp_opcache_invalidate_directory')) {
            try {
                wp_opcache_invalidate_directory($dir);
            } catch (\Throwable $e) {
                // best effort
            }
        }
    }

    /** Permission of the /health route: the one-time token from the header (stored hashed, 60 s, single use). */
    public static function healthPermission($request)
    {
        $token = $request instanceof \WP_REST_Request ? (string) $request->get_header(str_replace('-', '_', strtolower(self::HEALTH_HEADER))) : '';
        $stored = get_option(self::HEALTH_OPTION, null);
        $valid = $token !== '' && is_array($stored) && isset($stored['hash'], $stored['expires'])
            && (int) $stored['expires'] >= time() && hash_equals((string) $stored['hash'], hash('sha256', $token));
        if (!$valid || !delete_option(self::HEALTH_OPTION)) {
            return new \WP_Error('divi5_mcp_health_denied', 'Not allowed.', ['status' => 401]);
        }
        return true;
    }

    /** The /health answer of the code on disk: version, tool count and the two self-update tools. No user data. */
    public static function healthAnswer($request): \WP_REST_Response
    {
        nocache_headers();
        $registry = RestController::registry();
        $transport = new Transport($registry, new Guard(new WpAccess()), ['name' => 'divi5-mcp', 'version' => DIVI5_MCP_VERSION]);
        $reply = $transport->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'health', 'version' => '1']]]);
        return new \WP_REST_Response([
            'version' => (string) ($reply['result']['serverInfo']['version'] ?? ''),
            'tools' => count($registry->all()),
            'has_update_self' => $registry->get('update_self') !== null,
            'has_rollback_self' => $registry->get('rollback_self') !== null,
        ], 200);
    }

    /**
     * Front page plus the /health route of the new code (one-time token). Healthy only when the front page is not a
     * 5xx and the new code reports $expectedVersion with update_self and rollback_self registered.
     */
    public static function healthCheck(string $expectedVersion): array
    {
        $results = [];
        $home = Loopback::get(add_query_arg('divi5_mcp_health', (string) time(), home_url('/')), 15);
        unset($home['body']);
        $results[] = $home;
        $token = bin2hex(random_bytes(16));
        update_option(self::HEALTH_OPTION, ['hash' => hash('sha256', $token), 'expires' => time() + 60], false);
        $health = Loopback::request('POST', rest_url(RestController::REST_NAMESPACE . '/health'), 15, [self::HEALTH_HEADER => $token, 'Content-Type' => 'application/json'], '{}');
        delete_option(self::HEALTH_OPTION);
        $answer = json_decode((string) ($health['body'] ?? ''), true);
        unset($health['body']);
        $results[] = $health;
        $verdict = HealthCheck::verdict($results);
        $problem = self::healthProblem($answer, (int) ($health['status'] ?? 0), $expectedVersion);
        if ($problem !== null) {
            $verdict['healthy'] = false;
            $verdict['failed'][] = $problem;
        }
        return $verdict + ['checked' => $results, 'reported' => is_array($answer) ? $answer : null];
    }

    /** Pure: what is wrong with the health answer, or null. */
    public static function healthProblem($answer, int $status, string $expectedVersion): ?string
    {
        if ($status !== 200 || !is_array($answer)) {
            return sprintf('the new code did not answer its health route (HTTP %d)', $status);
        }
        if ((string) ($answer['version'] ?? '') !== $expectedVersion) {
            return sprintf('the new code reports version %s instead of %s', (string) ($answer['version'] ?? '?'), $expectedVersion);
        }
        if (empty($answer['has_update_self']) || empty($answer['has_rollback_self'])) {
            return 'the new code does not register update_self and rollback_self, so it could not be updated or rolled back through the MCP';
        }
        return null;
    }

    private static function audit(string $outcome, string $message): void
    {
        try {
            (new AuditLog())->finished(null, ['tool' => 'update_self', 'group' => 'self_update', 'risk' => 'dangerous', 'arguments' => [], 'outcome' => $outcome, 'message' => $message, 'duration_ms' => 0]);
        } catch (\Throwable $e) {
            // never break the update because of the log
        }
    }

    private static function removeTree(string $dir): void
    {
        if ($dir === '' || !file_exists($dir)) {
            return;
        }
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }
            self::removeTree($dir . '/' . $entry);
        }
        @rmdir($dir);
    }

    /**
     * Puts $newDir in place of the running plugin folder, checks the site and keeps or reverts. On a failure the
     * failed version is moved back to $newDir; when that is impossible both copies are kept and reported.
     *
     * @return array{healthy: bool, health: array, previous: string, swap_home: string, kept?: string}
     */
    private static function swap(string $newDir, string $expectedVersion): array
    {
        $plugin = self::pluginDir();
        $swapHome = self::root() . '/swap-' . self::random();
        if (!wp_mkdir_p($swapHome)) {
            throw new ToolException('A temporary folder in wp-content/' . self::ROOT_DIR . ' could not be created.');
        }
        $previous = $swapHome . '/divi5-mcp';
        self::preload();
        if (!@rename($plugin, $previous)) {
            self::removeTree($swapHome);
            throw new ToolException('The running plugin folder could not be moved aside (rename failed). Nothing was changed.');
        }
        if (!@rename($newDir, $plugin)) {
            @rename($previous, $plugin);
            self::removeTree($swapHome);
            throw new ToolException('The new version could not be moved into place; the running version was put back. Nothing was changed.');
        }
        self::resetOpcache($plugin);
        try {
            $health = self::healthCheck($expectedVersion);
        } catch (\Throwable $e) {
            $health = ['healthy' => false, 'failed' => ['the health check itself failed: ' . $e->getMessage()], 'notes' => [], 'checked' => []];
        }
        if ($health['healthy']) {
            return ['healthy' => true, 'health' => $health, 'previous' => $previous, 'swap_home' => $swapHome];
        }
        $kept = '';
        if (!@rename($plugin, $newDir)) {
            $kept = $swapHome . '/failed';
            if (!@rename($plugin, $kept)) {
                throw new ToolException('CRITICAL: the new version failed and could not be moved away. The previous version is in ' . $previous . '; move it to ' . $plugin . ' with the hosting file manager.');
            }
        }
        if (!@rename($previous, $plugin)) {
            throw new ToolException('CRITICAL: the new version failed and the previous one could not be moved back. Move the folder ' . $previous . ' to ' . $plugin . ' with the hosting file manager.');
        }
        self::resetOpcache($plugin);
        if ($kept === '') {
            self::removeTree($swapHome);
        }
        return ['healthy' => false, 'health' => $health, 'previous' => '', 'swap_home' => $swapHome, 'kept' => $kept];
    }

    /** @return array{dir: string, version: string, main_sha: string}|null the kept backup */
    private static function backupInfo(): ?array
    {
        $info = get_option(self::BACKUP, null);
        if (!is_array($info) || !isset($info['dir']) || preg_match('/^backup-[0-9a-f]{16}$/', (string) $info['dir']) !== 1) {
            return null;
        }
        $dir = WP_CONTENT_DIR . '/' . self::ROOT_DIR . '/' . $info['dir'] . '/divi5-mcp';
        if (!is_file($dir . '/divi5-mcp.php')) {
            return null;
        }
        $header = PluginZip::header((string) @file_get_contents($dir . '/divi5-mcp.php', false, null, 0, 8192));
        return ['dir' => $dir, 'version' => $header['version'], 'main_sha' => (string) hash_file('sha256', $dir . '/divi5-mcp.php')];
    }

    /**
     * Keeps $previous as the single backup in a new random folder, then removes the older backup. When the move fails
     * nothing is deleted and the path is returned.
     */
    private static function keepBackup(string $previous, string $swapHome, string $version): string
    {
        $home = self::root() . '/backup-' . self::random();
        if (!wp_mkdir_p($home) || !@rename($previous, $home . '/divi5-mcp')) {
            return $previous;
        }
        self::protectDir($home);
        $old = get_option(self::BACKUP, null);
        update_option(self::BACKUP, ['dir' => basename($home), 'version' => $version, 'time' => time()], false);
        if (is_array($old) && isset($old['dir']) && preg_match('/^backup-[0-9a-f]{16}$/', (string) $old['dir']) === 1 && $old['dir'] !== basename($home)) {
            self::removeTree(WP_CONTENT_DIR . '/' . self::ROOT_DIR . '/' . $old['dir']);
        }
        self::removeTree($swapHome);
        return $home . '/divi5-mcp';
    }

    // ------------------------------------------------------------------ update

    public static function update(array $args): array
    {
        $plan = self::plan($args);
        $bound = self::$boundSha !== null ? self::$boundSha : (string) hash_file('sha256', $plan['path']);
        $from = self::currentVersion();
        self::lock();
        $work = '';
        try {
            self::keepRunning();
            $work = self::root() . '/work-' . self::random();
            if (!wp_mkdir_p($work)) {
                throw new ToolException('A temporary folder in wp-content/' . self::ROOT_DIR . ' could not be created.');
            }
            // One private copy of the zip; only that copy is validated and extracted.
            $copy = $work . '/upload.zip';
            if (!@copy($plan['path'], $copy)) {
                throw new ToolException('The uploaded zip could not be copied for the update.');
            }
            $r = PluginZip::inspect($copy, self::pluginName(), $from, $plan['allow_downgrade']);
            if (!hash_equals($bound, $r['sha256'])) {
                throw new ToolException('The uploaded zip changed after the preview (its SHA-256 differs from the confirmed one); nothing was changed. Call update_self again for a fresh preview.');
            }
            $free = function_exists('disk_free_space') ? @disk_free_space($work) : false;
            if (is_numeric($free) && (float) $free < 2 * $r['bytes_uncompressed'] + 10485760) {
                throw new ToolException(sprintf('Not enough free disk space for the update (%s free, about %s needed).', size_format((float) $free), size_format(2 * $r['bytes_uncompressed'] + 10485760)));
            }
            self::audit('update_started', sprintf('update_self %s -> %s, zip sha256 %s', $from, $r['version'], $r['sha256']));
            if (!hash_equals($bound, (string) hash_file('sha256', $copy))) {
                throw new ToolException('The copy of the zip changed before extraction; nothing was changed.');
            }
            $unpacked = $work . '/new';
            self::extract($copy, $unpacked);
            if (!is_file($unpacked . '/' . PluginZip::MAIN)) {
                throw new ToolException('The extracted zip has no ' . PluginZip::MAIN . '.');
            }
            $result = self::swap($unpacked . '/divi5-mcp', $r['version']);
            if (!$result['healthy']) {
                self::audit('update_finished', sprintf('update_self %s -> %s ROLLED BACK (%s), zip sha256 %s', $from, $r['version'], implode('; ', $result['health']['failed']), $r['sha256']));
                return [
                    'updated' => false,
                    'rolled_back' => true,
                    'version' => $from,
                    'failed' => $result['health']['failed'],
                    'health_check' => $result['health'],
                    'kept_failed_copy' => $result['kept'] ?? '',
                    'next_step' => 'The new version did not pass the health check, so the previous version was put back automatically. Tell the user; the uploaded zip is kept for an hour for inspection.',
                ];
            }
            $backup = self::keepBackup($result['previous'], $result['swap_home'], $from);
            @unlink($plan['path']);
            update_option(self::STATE, ['from' => $from, 'to' => $r['version'], 'sha256' => $r['sha256'], 'time' => time()], false);
            self::audit('update_finished', sprintf('update_self %s -> %s OK, zip sha256 %s', $from, $r['version'], $r['sha256']));
            return [
                'updated' => true,
                'rolled_back' => false,
                'previous_version' => $from,
                'version' => $r['version'],
                'sha256' => $r['sha256'],
                'health_check' => $result['health'],
                'backup' => 'The previous version ' . $from . ' is kept in ' . $backup . '; rollback_self puts it back.',
                'next_step' => 'Tell the user to reconnect the MCP client (or restart it): the list of tools is cached and may have changed.',
            ];
        } finally {
            if ($work !== '') {
                self::removeTree($work);
            }
            self::unlock();
        }
    }

    // ------------------------------------------------------------------ rollback

    /** @return array{dir: string, version: string, main_sha: string} */
    private static function planRollback(array $args): array
    {
        if ($args !== []) {
            throw new ToolException('rollback_self takes no arguments.');
        }
        self::environment();
        $backup = self::backupInfo();
        if ($backup === null) {
            throw new ToolException('There is no kept previous version to roll back to (one is kept after a successful update_self).');
        }
        return $backup;
    }

    /** Confirmation binding of rollback_self: the backup's main file hash and version. */
    public static function rollbackBinding(array $args): string
    {
        $backup = self::backupInfo();
        return $backup === null ? 'none' : $backup['version'] . '|' . $backup['main_sha'];
    }

    public static function previewRollback(array $args): array
    {
        $plan = self::planRollback($args);
        return [
            'summary' => sprintf('REPLACE THE CODE OF THIS PLUGIN with the kept previous version: %s -> %s. The site is checked afterwards; on a failure the current version is put back.', self::currentVersion(), $plan['version']),
            'current_version' => self::currentVersion(),
            'previous_version' => $plan['version'],
            'warnings' => ['After a successful rollback the MCP client must reconnect: its list of tools is cached.'],
            'undo' => 'The current version becomes the kept backup, so rollback_self again goes forward.',
        ];
    }

    public static function rollback(array $args): array
    {
        $plan = self::planRollback($args);
        $from = self::currentVersion();
        self::lock();
        try {
            self::keepRunning();
            self::audit('update_started', sprintf('rollback_self %s -> %s', $from, $plan['version']));
            $staged = self::root() . '/work-' . self::random();
            if (!wp_mkdir_p($staged) || !@rename($plan['dir'], $staged . '/divi5-mcp')) {
                @rmdir($staged);
                throw new ToolException('The kept previous version could not be moved; nothing was changed.');
            }
            $result = self::swap($staged . '/divi5-mcp', $plan['version']);
            if (!$result['healthy']) {
                // The backup is the only copy of that version: put it back, and never delete it when that fails.
                $restored = is_dir($staged . '/divi5-mcp') && @rename($staged . '/divi5-mcp', $plan['dir']);
                if ($restored) {
                    self::removeTree($staged);
                }
                self::audit('update_finished', sprintf('rollback_self %s -> %s ROLLED BACK (%s)', $from, $plan['version'], implode('; ', $result['health']['failed'])));
                return [
                    'rolled_back' => true,
                    'version' => $from,
                    'failed' => $result['health']['failed'],
                    'health_check' => $result['health'],
                    'backup_kept_at' => $restored ? $plan['dir'] : ($result['kept'] !== '' ? $result['kept'] : $staged . '/divi5-mcp'),
                ];
            }
            $backup = self::keepBackup($result['previous'], $result['swap_home'], $from);
            self::removeTree($staged);
            self::audit('update_finished', sprintf('rollback_self %s -> %s OK', $from, $plan['version']));
            return [
                'restored' => true,
                'previous_version' => $from,
                'version' => $plan['version'],
                'health_check' => $result['health'],
                'backup' => 'Version ' . $from . ' is now the kept backup (' . $backup . ').',
                'next_step' => 'Tell the user to reconnect the MCP client: the list of tools is cached.',
            ];
        } finally {
            self::unlock();
        }
    }
}
