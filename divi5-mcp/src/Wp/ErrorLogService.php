<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Site\ErrorLog;

/**
 * get_error_log: the tail of the PHP error log this site writes to, only when that file lies inside the WordPress
 * folder, wp-content or uploads (never an arbitrary path), redacted and grouped; plus what WordPress itself recorded
 * (recovery mode, paused plugins/themes, overdue cron events). Never edits wp-config.php.
 */
final class ErrorLogService
{
    const TAIL_BYTES = 2097152;

    /** @return string[] resolved folders a log may live in */
    private static function allowedDirs(): array
    {
        $dirs = [ABSPATH, WP_CONTENT_DIR];
        try {
            $u = wp_upload_dir(null, false);
            if (!empty($u['basedir'])) {
                $dirs[] = (string) $u['basedir'];
            }
        } catch (\Throwable $e) {
            // ignore
        }
        $out = [];
        foreach ($dirs as $d) {
            $r = realpath((string) $d);
            if (is_string($r) && $r !== '' && $r !== '/') {
                $out[] = $r;
            }
        }
        return array_values(array_unique($out));
    }

    private static function root(): string
    {
        $r = realpath(ABSPATH);
        return is_string($r) ? $r . '/' : ABSPATH;
    }

    /** @return array<string, mixed> where PHP writes, whether this tool may read it, and the logging switches */
    public static function source(): array
    {
        $debugLog = defined('WP_DEBUG_LOG') ? WP_DEBUG_LOG : false;
        $info = [
            'wp_debug' => defined('WP_DEBUG') && WP_DEBUG,
            'wp_debug_log' => $debugLog === true || (is_string($debugLog) && $debugLog !== '' && $debugLog !== '0' && strtolower($debugLog) !== 'false'),
            'wp_debug_display' => !defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY,
            'php_log_errors' => (bool) ini_get('log_errors'),
            'php_display_errors' => (string) ini_get('display_errors'),
        ];
        $ini = (string) ini_get('error_log');
        $path = $ini;
        $kind = 'php error_log';
        if ($path === '' && $info['wp_debug_log']) {
            $path = is_string($debugLog) && !in_array(strtolower($debugLog), ['1', 'true'], true) ? $debugLog : WP_CONTENT_DIR . '/debug.log';
            $kind = 'WP_DEBUG_LOG (not active: WP_DEBUG is off)';
        } elseif ($info['wp_debug_log'] && $info['wp_debug']) {
            $kind = 'WP_DEBUG_LOG';
        }
        $info['kind'] = $kind;
        if ($path === '' || in_array(strtolower($path), ['syslog', '/dev/stderr', '/dev/stdout'], true)) {
            $info['readable'] = false;
            $info['reason'] = $path === '' ? 'PHP has no error_log file set: errors go to the web server\'s own log, which this tool does not read.' : 'PHP logs to ' . $path . ', which this tool does not read.';
            return $info;
        }
        $abs = $path;
        if ($abs[0] !== '/' && preg_match('#^[A-Za-z]:[\\\\/]#', $abs) !== 1) {
            $abs = rtrim(ABSPATH, '/') . '/' . $abs;
        }
        $real = file_exists($abs) ? realpath($abs) : realpath(dirname($abs));
        $resolved = is_string($real) ? ($real . (file_exists($abs) ? '' : '/' . basename($abs))) : '';
        if ($resolved === '' || !ErrorLog::insideAllowed($resolved, self::allowedDirs())) {
            $info['readable'] = false;
            $info['reason'] = 'PHP writes its log outside the WordPress folder, wp-content and uploads; this tool never reads files there (the path is not shown). Check the hosting panel\'s error log, or set WP_DEBUG_LOG to a file inside wp-content.';
            return $info;
        }
        $info['readable'] = true;
        $info['path'] = ErrorLog::redact($resolved, self::root());
        $info['exists'] = is_file($resolved);
        $info['bytes'] = $info['exists'] ? (int) @filesize($resolved) : 0;
        $info['modified'] = $info['exists'] ? gmdate('Y-m-d H:i:s', (int) @filemtime($resolved)) . ' UTC' : null;
        $info['__file'] = $resolved;
        return $info;
    }

    /** @throws ToolException */
    private static function since($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new ToolException('"since" must be text: a duration such as "30m", "24h" or "7d", or a date/time such as "2026-11-22 10:00".');
        }
        if (preg_match('/^(\d{1,4})\s*([mhd])$/i', trim($value), $m) === 1) {
            $mult = ['m' => 60, 'h' => 3600, 'd' => 86400][strtolower($m[2])];
            return time() - (int) $m[1] * $mult;
        }
        $t = strtotime($value);
        if ($t === false) {
            throw new ToolException('"since" is not understood; use "30m", "24h", "7d" or a date such as "2026-11-22 10:00" (UTC).');
        }
        return $t;
    }

    public static function get(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, ['since', 'level', 'contains', 'plugin', 'theme', 'include_health'], true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed: since, level, contains, plugin, theme, include_health.', (string) $key));
            }
        }
        $filter = ['since' => self::since($args['since'] ?? null)];
        $levels = $args['level'] ?? [];
        $levels = is_string($levels) ? [$levels] : (is_array($levels) ? $levels : []);
        foreach ($levels as $l) {
            if (!in_array($l, ErrorLog::LEVELS, true)) {
                throw new ToolException('"level" must be one or more of: ' . implode(', ', ErrorLog::LEVELS) . '.');
            }
        }
        $filter['levels'] = array_values($levels);
        if (isset($args['contains']) && is_string($args['contains']) && $args['contains'] !== '') {
            $filter['contains'] = substr($args['contains'], 0, 200);
        }
        foreach (['plugin' => 'plugins', 'theme' => 'themes'] as $arg => $folder) {
            if (isset($args[$arg]) && $args[$arg] !== '') {
                if (!is_string($args[$arg]) || preg_match('/^[a-zA-Z0-9_.-]{1,100}$/', $args[$arg]) !== 1) {
                    throw new ToolException(sprintf('"%s" must be a %s folder name (slug), e.g. "all-in-one-seo-pack".', $arg, $arg));
                }
                if (isset($filter['path'])) {
                    throw new ToolException('Pass plugin or theme, not both.');
                }
                $filter['path'] = '/' . $folder . '/' . $args[$arg] . '/';
            }
        }

        $src = self::source();
        $out = ['logging' => $src];
        unset($out['logging']['__file']);
        if (empty($src['readable'])) {
            $out['groups'] = [];
            $out['how_to_enable'] = self::howTo();
        } elseif (empty($src['exists'])) {
            $out['groups'] = [];
            $out['note'] = 'The log file does not exist yet: nothing was logged since logging was switched on (or it was emptied).';
        } else {
            $text = self::tail((string) $src['__file']);
            $entries = ErrorLog::filter(ErrorLog::parse($text), $filter, self::root());
            $grouped = ErrorLog::group($entries, self::root());
            $out['filters'] = array_filter(['since' => $filter['since'] ? gmdate('Y-m-d H:i:s', $filter['since']) . ' UTC' : null, 'level' => $filter['levels'] ?: null, 'contains' => $filter['contains'] ?? null, 'path' => $filter['path'] ?? null]);
            $out['entries_matched'] = count($entries);
            $out['scanned_bytes'] = strlen($text);
            $out['groups'] = $grouped['groups'];
            $out['truncated'] = $grouped['truncated'];
            if ((int) $src['bytes'] > self::TAIL_BYTES) {
                $out['note'] = sprintf('Only the last %d MB of the %d MB log were read.', self::TAIL_BYTES / 1048576, (int) ceil($src['bytes'] / 1048576));
            }
            if (!$src['wp_debug'] && !$src['php_log_errors']) {
                $out['how_to_enable'] = self::howTo();
            }
        }
        if (!array_key_exists('include_health', $args) || filter_var($args['include_health'], FILTER_VALIDATE_BOOLEAN)) {
            $out['wordpress'] = self::health($out['groups']);
        }
        if (($src['php_display_errors'] ?? '') !== '' && !in_array(strtolower((string) $src['php_display_errors']), ['0', 'off', 'false', 'stderr'], true)) {
            $out['warning'] = 'display_errors is on: PHP errors are printed into pages for visitors. Set define(\'WP_DEBUG_DISPLAY\', false) in wp-config.php.';
        }
        $out['redaction'] = 'Paths are relative to the WordPress folder; e-mail addresses, keys, tokens, passwords and URL query strings are removed.';
        return $out;
    }

    private static function howTo(): array
    {
        return [
            'The tool does not edit wp-config.php; the site owner (or the host) adds these lines above "That\'s all, stop editing!":',
            "define('WP_DEBUG', true);",
            "define('WP_DEBUG_LOG', true); // writes wp-content/debug.log",
            "define('WP_DEBUG_DISPLAY', false); // never show errors to visitors",
            'Switch WP_DEBUG off again after the investigation. A path outside wp-content (WP_DEBUG_LOG set to a file elsewhere) is not read by this tool.',
        ];
    }

    private static function tail(string $file): string
    {
        $size = (int) @filesize($file);
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            throw new ToolException('The log file exists but cannot be read by the web server.');
        }
        try {
            if ($size > self::TAIL_BYTES) {
                fseek($fh, $size - self::TAIL_BYTES);
                fgets($fh); // drop the partial first line
            }
            $text = (string) stream_get_contents($fh);
        } finally {
            fclose($fh);
        }
        return $text;
    }

    /** @param array<int, array<string, mixed>> $groups */
    private static function health(array $groups): array
    {
        $out = [];
        try {
            $out['recovery_mode'] = [
                'active_session' => function_exists('wp_recovery_mode') && wp_recovery_mode()->is_active(),
                'last_email_sent' => ($t = (int) get_option('recovery_mode_email_last_sent', 0)) > 0 ? gmdate('Y-m-d H:i:s', $t) . ' UTC' : null,
                'note' => 'WordPress e-mails the admin a recovery-mode link when a plugin or theme causes a fatal error; last_email_sent shows when that last happened.',
            ];
        } catch (\Throwable $e) {
            $out['recovery_mode'] = null;
        }
        $out['paused_extensions'] = self::paused();
        $out['cron'] = self::cron();
        $lastFatal = null;
        foreach ($groups as $g) {
            if (in_array($g['level'], ['fatal', 'parse'], true)) {
                $lastFatal = $g;
                break;
            }
        }
        if ($lastFatal === null && $out['paused_extensions'] !== []) {
            $lastFatal = $out['paused_extensions'][0];
        }
        $out['last_fatal'] = $lastFatal;
        return $out;
    }

    /** Plugins and themes WordPress paused after a fatal error (stored per recovery-mode session). */
    private static function paused(): array
    {
        global $wpdb;
        $out = [];
        try {
            $rows = (array) $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '%\\_paused\\_extensions' LIMIT 20", ARRAY_A);
            foreach ($rows as $row) {
                $value = maybe_unserialize($row['option_value']);
                if (!is_array($value)) {
                    continue;
                }
                foreach (['plugin', 'theme'] as $type) {
                    foreach ((array) ($value[$type] ?? []) as $slug => $error) {
                        if (!is_array($error)) {
                            continue;
                        }
                        $out[] = [
                            'type' => $type,
                            'slug' => (string) $slug,
                            'level' => ErrorLog::levelOf((int) ($error['type'] ?? 0)),
                            'message' => ErrorLog::clip(ErrorLog::redact((string) ($error['message'] ?? ''), self::root()), 400),
                            'file' => ErrorLog::redact((string) ($error['file'] ?? ''), self::root()),
                            'line' => (int) ($error['line'] ?? 0),
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return array_slice($out, 0, 20);
    }

    private static function cron(): array
    {
        try {
            $crons = function_exists('_get_cron_array') ? _get_cron_array() : [];
            $now = time();
            $overdue = [];
            foreach (is_array($crons) ? $crons : [] as $ts => $hooks) {
                if ((int) $ts > $now - 600) {
                    continue;
                }
                foreach ((array) $hooks as $hook => $events) {
                    foreach ((array) $events as $event) {
                        $overdue[] = ['hook' => (string) $hook, 'due' => gmdate('Y-m-d H:i:s', (int) $ts) . ' UTC', 'overdue_minutes' => (int) floor(($now - (int) $ts) / 60), 'schedule' => is_array($event) && !empty($event['schedule']) ? (string) $event['schedule'] : 'single'];
                    }
                }
            }
            return [
                'disable_wp_cron' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
                'overdue_events' => count($overdue),
                'examples' => array_slice($overdue, 0, 15),
                'note' => 'Events more than 10 minutes past due: WordPress cron did not run them (no visits, DISABLE_WP_CRON without a server cron, or a fatal error in the hook). WordPress does not store why an event failed.',
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
