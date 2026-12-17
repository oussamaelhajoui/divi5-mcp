<?php
namespace Divi5Mcp\Wp\Elho;

use Divi5Mcp\Elho\QuoteRules;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;

/**
 * get_elho_quote_requests_summary (counts only) and get_elho_quote_requests (masked values, group elho_entries). The
 * plugin has no storage class: the requests are read straight from its table. Nothing here changes, deletes, exports
 * or mails a request.
 */
final class ElhoQuotes
{
    /** The summary reads at most this many requests, newest first. */
    const MAX_COUNTED = 5000;

    private static function unavailable(): ?array
    {
        $version = Plugin::version();
        if ($version === null) {
            return Plugin::inactive();
        }
        if (!Plugin::tableExists()) {
            return [
                'active' => true,
                'version' => $version,
                'table_exists' => false,
                'total' => 0,
                'note' => 'The plugin\'s request table does not exist, so nothing is stored. The plugin creates it when it is activated or updated while Divi 5 is loaded; until then requests are mailed but not kept.',
            ];
        }
        return null;
    }

    /** Site time ("Y-m-d H:i:s", as the plugin stores it) to a Unix timestamp. */
    private static function time(string $stored): int
    {
        $time = strtotime(get_gmt_from_date($stored) . ' UTC');
        return $time === false ? 0 : $time;
    }

    public static function summary(array $args): array
    {
        $unavailable = self::unavailable();
        if ($unavailable !== null) {
            return $unavailable;
        }
        global $wpdb;
        $table = Plugin::table();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a constant
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        $rows = $wpdb->get_results($wpdb->prepare("SELECT created_at, page_url FROM {$table} ORDER BY created_at DESC, id DESC LIMIT %d", self::MAX_COUNTED), ARRAY_A);
        $oldest = $total > 0 ? (string) $wpdb->get_var("SELECT MIN(created_at) FROM {$table}") : null;
        // phpcs:enable
        $counted = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $counted[] = ['time' => self::time((string) $row['created_at']), 'page_url' => (string) $row['page_url']];
        }
        return ['active' => true, 'table_exists' => true, 'total' => $total] + QuoteRules::summary($counted, time()) + [
            'newest' => $counted !== [] ? (string) $rows[0]['created_at'] : null,
            'oldest' => $oldest,
            'notes' => array_values(array_filter([
                'Counts only; no names, addresses or answers of a request.',
                'The plugin stores no status and no form id with a request, so there are no counts per status; per_page is the path of the page the request was sent from.',
                $total > count($counted) ? 'Only the newest ' . count($counted) . ' of ' . $total . ' requests were counted in detail.' : null,
                'The plugin never deletes requests by itself; the owner does that per request in wp-admin > Elho Offertes, which lists the newest 200.',
                'The requests themselves: get_elho_quote_requests (group elho_entries, off by default), only when the user asks for them.',
            ])),
        ];
    }

    /** @param mixed $value @throws ToolException */
    private static function date($value, string $name): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ToolException(sprintf('"%s" must be a date as YYYY-MM-DD.', $name));
        }
        return $value;
    }

    public static function requests(array $args): array
    {
        $unavailable = self::unavailable();
        if ($unavailable !== null) {
            return $unavailable;
        }
        StrictFlag::onlyArgs($args, ['from', 'to', 'page', 'per_page', 'unmask']);
        $page = $args['page'] ?? 1;
        $perPage = $args['per_page'] ?? 10;
        if (!is_int($page) || $page < 1 || !is_int($perPage) || $perPage < 1 || $perPage > QuoteRules::MAX_PER_PAGE) {
            throw new ToolException(sprintf('"page" starts at 1 and "per_page" is 1 to %d.', QuoteRules::MAX_PER_PAGE));
        }
        $unmask = StrictFlag::arg($args, 'unmask');
        $from = self::date($args['from'] ?? null, 'from');
        $to = self::date($args['to'] ?? null, 'to');
        if ($from !== null && $to !== null && $from > $to) {
            throw new ToolException('"from" is after "to".');
        }
        global $wpdb;
        $table = Plugin::table();
        $where = '1=1';
        $params = [];
        if ($from !== null) {
            $where .= ' AND created_at >= %s';
            $params[] = $from . ' 00:00:00';
        }
        if ($to !== null) {
            $where .= ' AND created_at <= %s';
            $params[] = $to . ' 23:59:59';
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table name is the prefix plus a constant; $where holds only placeholders
        $total = (int) ($params === [] ? $wpdb->get_var("SELECT COUNT(*) FROM {$table}") : $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where}", $params)));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, created_at, customer_name, customer_email, payload, page_url FROM {$table} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
            array_merge($params, [$perPage, ($page - 1) * $perPage])
        ), ARRAY_A);
        // phpcs:enable
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[] = QuoteRules::row($row, $unmask);
        }
        return [
            'personal_data' => QuoteRules::PERSONAL_DATA_NOTE . ($unmask ? ' UNMASKED: names, e-mail addresses and answers are shown in full.' : ''),
            'active' => true,
            'masked' => !$unmask,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'requests' => $out,
            'notes' => array_values(array_filter([
                $unmask ? null : 'Masked: the name and the e-mail address, every answer of a field that asks who the visitor is (name, e-mail, phone, address, company), and e-mail addresses and phone numbers inside the other answers. unmask: true shows everything, only when the user asks for it.',
                'Dates are in the site\'s own time zone, as the plugin stores them. "page" is the path of the page the request came from.',
                'Requests cannot be changed, deleted, exported or mailed through the MCP; the owner does that in wp-admin > Elho Offertes.',
            ])),
        ];
    }
}
