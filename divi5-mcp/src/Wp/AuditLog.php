<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Guard\ArgumentRedactor;
use Divi5Mcp\Guard\CallObserver;
use Divi5Mcp\Guard\LogCap;

/**
 * The audit log: one row per write or dangerous tool call, per refused attempt, and per audited read, in
 * {prefix}divi5_mcp_log. A row is written as "started" before the handler runs and completed afterwards, so a call that
 * crashed the request stays visible as "did not finish". Arguments are redacted; the client IP is stored only as an
 * HMAC with a site salt. Rows older than 180 days are pruned at most once a day, never rows of dangerous calls.
 * Calls refused by the hourly limit are logged at most once a minute per user.
 */
final class AuditLog implements CallObserver
{
    const TABLE = 'divi5_mcp_log';
    const SCHEMA_OPTION = 'divi5_mcp_log_schema';
    const SCHEMA_VERSION = '3';
    const SALT_OPTION = 'divi5_mcp_log_salt';
    const PRUNED_OPTION = 'divi5_mcp_log_pruned';
    const RETENTION_DAYS = 180;
    const MAX_PER_PAGE = 100;
    const UNFINISHED_AFTER = 300;
    const OUTCOMES = ['started', 'did_not_finish', 'ok', 'error', 'preview', 'refused', 'rate_limited', 'log_limit'];

    /** @var bool */
    private static $ready = false;
    /** @var string|null */
    private static $requestId = null;
    /** @var array<int, int> non-dangerous rows per user today, counted once per request */
    private static $today = [];

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /** Creates or upgrades the log and rate tables (activation hook, and lazily before the first write). */
    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $rate = DbRateLimiter::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta([
            "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_login varchar(60) NOT NULL DEFAULT '',
  tool varchar(64) NOT NULL DEFAULT '',
  tool_group varchar(32) NOT NULL DEFAULT '',
  risk varchar(16) NOT NULL DEFAULT '',
  arguments text NOT NULL,
  outcome varchar(16) NOT NULL DEFAULT '',
  message varchar(500) NOT NULL DEFAULT '',
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  ip_hash char(64) NOT NULL DEFAULT '',
  request_id varchar(32) NOT NULL DEFAULT '',
  app varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY tool (tool)
) {$charset};",
            "CREATE TABLE {$rate} (
  user_id bigint(20) unsigned NOT NULL,
  window_start int(10) unsigned NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (user_id,window_start)
) {$charset};",
        ]);
        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
        self::$ready = true;
    }

    public static function ensureTables(): bool
    {
        if (self::$ready) {
            return true;
        }
        global $wpdb;
        $exists = function (string $table) use ($wpdb): bool {
            return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
        };
        if (!$exists(self::table()) || !$exists(DbRateLimiter::table()) || get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            self::install();
        }
        self::$ready = $exists(self::table()) && $exists(DbRateLimiter::table());
        return self::$ready;
    }

    public function started(array $event): ?int
    {
        try {
            return $this->insert($event);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function finished(?int $id, array $event): void
    {
        try {
            if ($id !== null) {
                global $wpdb;
                $wpdb->update(self::table(), [
                    'outcome' => substr((string) ($event['outcome'] ?? ''), 0, 16),
                    'message' => ArgumentRedactor::clip((string) ($event['message'] ?? ''), 300),
                    'duration_ms' => max(0, (int) ($event['duration_ms'] ?? 0)),
                ], ['id' => $id], ['%s', '%s', '%d'], ['%d']);
                return;
            }
            if (($event['outcome'] ?? '') === 'rate_limited') {
                $flag = 'divi5_mcp_rl_' . get_current_user_id();
                if (get_transient($flag)) {
                    return;
                }
                set_transient($flag, 1, MINUTE_IN_SECONDS);
                $event['message'] = (string) ($event['message'] ?? '') . ' (further refused calls of this user are logged at most once a minute)';
            }
            $this->insert($event);
        } catch (\Throwable $e) {
            // Never break a tool call because of the log.
        }
    }

    private function insert(array $event): ?int
    {
        global $wpdb;
        if (!self::ensureTables()) {
            return null;
        }
        $user = wp_get_current_user();
        $risk = (string) ($event['risk'] ?? '');
        $limitRow = false;
        if ($risk !== 'dangerous') {
            $uid = (int) $user->ID;
            if (!isset(self::$today[$uid])) {
                self::$today[$uid] = (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM ' . self::table() . " WHERE user_id = %d AND risk <> 'dangerous' AND created_at >= %s",
                    $uid,
                    gmdate('Y-m-d 00:00:00')
                ));
            }
            $cap = defined('DIVI5_MCP_TESTING') ? (int) apply_filters('divi5_mcp_daily_log_cap', LogCap::DAILY) : LogCap::DAILY;
            $flag = 'divi5_mcp_logcap_' . $uid;
            $decision = LogCap::decide($risk, self::$today[$uid], $cap, (bool) get_transient($flag));
            if ($decision === LogCap::SKIP) {
                return null;
            }
            if ($decision === LogCap::LIMIT_ROW) {
                set_transient($flag, 1, HOUR_IN_SECONDS);
                $limitRow = true;
                $event = [
                    'tool' => (string) ($event['tool'] ?? ''),
                    'group' => (string) ($event['group'] ?? ''),
                    'risk' => $risk,
                    'arguments' => [],
                    'outcome' => 'log_limit',
                    'message' => sprintf('Log limit reached: %d audit rows of this user today. Further non-dangerous calls (which still run) are not logged until tomorrow; this notice repeats at most once an hour. Dangerous calls are always logged.', $cap),
                    'duration_ms' => 0,
                ];
            }
            self::$today[$uid]++;
        }
        $ok = $wpdb->insert(self::table(), [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'user_id' => (int) $user->ID,
            'user_login' => substr((string) $user->user_login, 0, 60),
            'tool' => substr((string) ($event['tool'] ?? ''), 0, 64),
            'tool_group' => substr((string) ($event['group'] ?? ''), 0, 32),
            'risk' => substr((string) ($event['risk'] ?? ''), 0, 16),
            'arguments' => ArgumentRedactor::encode(is_array($event['arguments'] ?? null) ? $event['arguments'] : []),
            'outcome' => substr((string) ($event['outcome'] ?? ''), 0, 16),
            'message' => ArgumentRedactor::clip((string) ($event['message'] ?? ''), 300),
            'duration_ms' => max(0, (int) ($event['duration_ms'] ?? 0)),
            'ip_hash' => self::ipHash(),
            'request_id' => self::requestId(),
            // The connected app behind an OAuth call; empty for application passwords.
            'app' => OAuth\BearerAuth::appName(),
        ], ['%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']);
        $id = $ok ? (int) $wpdb->insert_id : null;
        self::maybePrune();
        return $limitRow ? null : $id; // the limit notice is never completed by finished()
    }

    private static function ipHash(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
        if ($ip === '') {
            return '';
        }
        $salt = get_option(self::SALT_OPTION);
        if (!is_string($salt) || strlen($salt) < 32) {
            $salt = bin2hex(random_bytes(32));
            update_option(self::SALT_OPTION, $salt, false);
        }
        return hash_hmac('sha256', $ip, $salt);
    }

    private static function requestId(): string
    {
        if (self::$requestId === null) {
            self::$requestId = bin2hex(random_bytes(8));
        }
        return self::$requestId;
    }

    /** By age only, and never the rows of dangerous calls. */
    private static function maybePrune(): void
    {
        global $wpdb;
        $last = (int) get_option(self::PRUNED_OPTION, 0);
        if ($last > time() - DAY_IN_SECONDS) {
            return;
        }
        update_option(self::PRUNED_OPTION, time(), false);
        $table = self::table();
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE created_at < %s AND risk <> %s",
            gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS),
            'dangerous'
        ));
        $rate = DbRateLimiter::table();
        $wpdb->query($wpdb->prepare("DELETE FROM {$rate} WHERE window_start < %d", time() - DAY_IN_SECONDS));
        // Daily: expired confirmation records and plugin-update zips older than an hour.
        try {
            (new OptionConfirmationStore())->pruneExpired();
            TempStore::pruneExpired();
            SelfUpdate::pruneUploads();
        } catch (\Throwable $e) {
            // never break the log
        }
    }

    /**
     * Newest first. A row still "started" after UNFINISHED_AFTER seconds is reported as "did_not_finish".
     *
     * @param array{since?: string, tool?: string, user?: string|int, risk?: string, outcome?: string} $filters
     * @return array{total: int, page: int, per_page: int, rows: array}
     */
    public static function query(array $filters, int $perPage, int $page): array
    {
        global $wpdb;
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, $page);
        if (!self::ensureTables()) {
            return ['total' => 0, 'page' => $page, 'per_page' => $perPage, 'rows' => []];
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::UNFINISHED_AFTER);
        $where = ['1=1'];
        $params = [];
        if (isset($filters['since']) && $filters['since'] !== '') {
            $where[] = 'created_at >= %s';
            $params[] = (string) $filters['since'];
        }
        foreach (['tool' => 'tool', 'risk' => 'risk'] as $key => $column) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $where[] = $column . ' = %s';
                $params[] = (string) $filters[$key];
            }
        }
        if (isset($filters['outcome']) && $filters['outcome'] !== '') {
            if ($filters['outcome'] === 'did_not_finish') {
                $where[] = "outcome = 'started' AND created_at < %s";
                $params[] = $cutoff;
            } elseif ($filters['outcome'] === 'started') {
                $where[] = "outcome = 'started' AND created_at >= %s";
                $params[] = $cutoff;
            } else {
                $where[] = 'outcome = %s';
                $params[] = (string) $filters['outcome'];
            }
        }
        if (isset($filters['user']) && $filters['user'] !== '') {
            if (is_int($filters['user']) || ctype_digit((string) $filters['user'])) {
                $where[] = 'user_id = %d';
                $params[] = (int) $filters['user'];
            } else {
                $where[] = 'user_login = %s';
                $params[] = (string) $filters['user'];
            }
        }
        $table = self::table();
        $sqlWhere = implode(' AND ', $where);
        $countSql = "SELECT COUNT(*) FROM {$table} WHERE {$sqlWhere}";
        $total = (int) $wpdb->get_var($params === [] ? $countSql : $wpdb->prepare($countSql, $params));
        $rowsSql = "SELECT id, created_at, user_id, user_login, tool, tool_group, risk, arguments, outcome, message, duration_ms, request_id, app FROM {$table} WHERE {$sqlWhere} ORDER BY id DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($rowsSql, array_merge($params, [$perPage, ($page - 1) * $perPage])), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $arguments = json_decode((string) $row['arguments'], true);
            $outcome = (string) $row['outcome'];
            if ($outcome === 'started' && (string) $row['created_at'] < $cutoff) {
                $outcome = 'did_not_finish';
            }
            $entry = [
                'id' => (int) $row['id'],
                'time' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
                'user_id' => (int) $row['user_id'],
                'user_login' => (string) $row['user_login'],
                'tool' => (string) $row['tool'],
                'group' => (string) $row['tool_group'],
                'risk' => (string) $row['risk'],
                'arguments' => is_array($arguments) && $arguments !== [] ? $arguments : new \stdClass(),
                'outcome' => $outcome,
                'message' => (string) $row['message'],
                'duration_ms' => (int) $row['duration_ms'],
                'request_id' => (string) $row['request_id'],
            ];
            // Only calls made by a connected app carry its name; rows of application-password calls keep their shape.
            if ((string) ($row['app'] ?? '') !== '') {
                $entry['app'] = (string) $row['app'];
            }
            $out[] = $entry;
        }
        return ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'rows' => $out];
    }
}
