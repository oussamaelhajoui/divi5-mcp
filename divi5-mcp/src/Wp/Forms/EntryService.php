<?php
namespace Divi5Mcp\Wp\Forms;

use Divi5Mcp\Forms\EntryMask;
use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;

/**
 * get_form_entries_summary (counts only) and get_form_entries (values, group form_entries). Entries are only read,
 * through GFAPI::count_entries and GFAPI::get_entries; nothing here changes or deletes an entry.
 */
final class EntryService
{
    const STATUSES = ['active', 'spam', 'trash'];
    const MAX_DAYS = 92;
    const MAX_PER_PAGE = 25;
    const PERSONAL_DATA_NOTE = 'These are form submissions: personal data of the people who filled in the form. Use them only for what the user asked, do not copy them into pages, files, other tools or other conversations, and do not keep them longer than this task.';

    /** @return array{0: string, 1: string} from and to as Y-m-d @throws ToolException */
    private static function range(array $args, bool $default): array
    {
        $from = $args['from'] ?? null;
        $to = $args['to'] ?? null;
        foreach (['from' => $from, 'to' => $to] as $name => $value) {
            if ($value !== null && (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                throw new ToolException(sprintf('"%s" must be a date as YYYY-MM-DD.', $name));
            }
        }
        if ($default) {
            $to = $to ?? current_time('Y-m-d');
            $from = $from ?? gmdate('Y-m-d', strtotime($to . ' 00:00:00 UTC') - 29 * DAY_IN_SECONDS);
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw new ToolException('"from" is after "to".');
        }
        return [(string) $from, (string) $to];
    }

    public static function summary(array $args): array
    {
        if (!GravityForms::active()) {
            return ['active' => false, 'note' => GravityForms::missingNote()];
        }
        StrictFlag::onlyArgs($args, ['form_id', 'from', 'to']);
        GravityForms::need('count_entries');
        [$from, $to] = self::range($args, true);
        $days = (int) round((strtotime($to . ' 00:00:00 UTC') - strtotime($from . ' 00:00:00 UTC')) / DAY_IN_SECONDS) + 1;
        if ($days > self::MAX_DAYS) {
            throw new ToolException(sprintf('The range is %d days; at most %d days per call.', $days, self::MAX_DAYS));
        }
        $forms = isset($args['form_id']) ? [GravityForms::form($args['form_id'])] : GravityForms::forms();
        $perDay = isset($args['form_id']);
        $out = [];
        foreach ($forms as $form) {
            $id = (int) $form['id'];
            $row = ['form_id' => $id, 'title' => (string) ($form['title'] ?? ''), 'active' => !empty($form['is_active']), 'total' => [], 'in_range' => []];
            foreach (self::STATUSES as $status) {
                $row['total'][$status] = GravityForms::countEntries($id, $status);
                $row['in_range'][$status] = GravityForms::countEntries($id, $status, ['start_date' => $from . ' 00:00:00', 'end_date' => $to . ' 23:59:59']);
            }
            if ($perDay) {
                $row['per_day'] = [];
                for ($i = 0; $i < $days; $i++) {
                    $day = gmdate('Y-m-d', strtotime($from . ' 00:00:00 UTC') + $i * DAY_IN_SECONDS);
                    $count = GravityForms::countEntries($id, 'active', ['start_date' => $day . ' 00:00:00', 'end_date' => $day . ' 23:59:59']);
                    if ($count > 0) {
                        $row['per_day'][$day] = $count;
                    }
                }
            }
            $views = self::views($id, $from, $to);
            $row['views_in_range'] = $views;
            $row['conversion_percent'] = $views !== null && $views > 0 ? round(100 * $row['in_range']['active'] / $views, 1) : null;
            $out[] = $row;
        }
        return [
            'active' => true,
            'from' => $from,
            'to' => $to,
            'forms' => $out,
            'notes' => [
                'Counts only; no entry values. Days and the range follow Gravity Forms\' own reading of start_date and end_date.',
                $perDay ? 'per_day lists the days with at least one active entry.' : 'Pass form_id for the count per day.',
                'views_in_range is null when Gravity Forms stores no form views (its view counter can be switched off); conversion_percent = active entries / views.',
            ],
        ];
    }

    /** Stored form views in a date range, or null when Gravity Forms keeps none. */
    private static function views(int $formId, string $from, string $to): ?int
    {
        global $wpdb;
        try {
            if (!GravityForms::has('get_form_view_table_name', 'GFFormsModel')) {
                return null;
            }
            $table = (string) \GFFormsModel::get_form_view_table_name();
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return null;
            }
            $suppress = $wpdb->suppress_errors(true);
            $rows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table}` WHERE form_id = %d", $formId));
            $sum = $rows === 0 ? null : $wpdb->get_var($wpdb->prepare("SELECT SUM(`count`) FROM `{$table}` WHERE form_id = %d AND date_created >= %s AND date_created <= %s", $formId, $from . ' 00:00:00', $to . ' 23:59:59'));
            $failed = $wpdb->last_error !== '';
            $wpdb->suppress_errors($suppress);
            return $rows === 0 || $failed ? null : (int) $sum;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function entries(array $args): array
    {
        if (!GravityForms::active()) {
            return ['active' => false, 'note' => GravityForms::missingNote()];
        }
        StrictFlag::onlyArgs($args, ['form_id', 'status', 'from', 'to', 'page', 'per_page', 'unmask']);
        GravityForms::need('get_entries');
        $form = GravityForms::form($args['form_id'] ?? null);
        $id = (int) $form['id'];
        $status = $args['status'] ?? 'active';
        if (!in_array($status, self::STATUSES, true)) {
            throw new ToolException('"status" must be one of: ' . implode(', ', self::STATUSES) . '.');
        }
        $page = $args['page'] ?? 1;
        $perPage = $args['per_page'] ?? 10;
        if (!is_int($page) || $page < 1 || !is_int($perPage) || $perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new ToolException(sprintf('"page" starts at 1 and "per_page" is 1 to %d.', self::MAX_PER_PAGE));
        }
        $unmask = StrictFlag::arg($args, 'unmask');
        [$from, $to] = self::range($args, false);
        $criteria = ['status' => $status];
        if ($from !== '') {
            $criteria['start_date'] = $from . ' 00:00:00';
        }
        if ($to !== '') {
            $criteria['end_date'] = $to . ' 23:59:59';
        }
        $total = 0;
        $entries = \GFAPI::get_entries($id, $criteria, ['key' => 'id', 'direction' => 'DESC', 'is_numeric' => true], ['offset' => ($page - 1) * $perPage, 'page_size' => $perPage], $total);
        if (is_wp_error($entries)) {
            throw new ToolException('Gravity Forms could not read the entries: ' . $entries->get_error_message());
        }
        $out = [];
        foreach (is_array($entries) ? array_slice($entries, 0, $perPage) : [] as $entry) {
            if (is_array($entry)) {
                $out[] = EntryMask::entry($entry, $form['fields'], $unmask);
            }
        }
        return [
            'personal_data' => self::PERSONAL_DATA_NOTE . ($unmask ? ' UNMASKED: names, e-mail addresses, phone numbers, addresses and uploaded-file addresses are shown in full.' : ''),
            'form_id' => $id,
            'status' => $status,
            'masked' => !$unmask,
            'page' => $page,
            'per_page' => $perPage,
            'total' => (int) $total,
            'entries' => $out,
            'notes' => array_values(array_filter([
                $unmask ? null : 'Masked: values of e-mail, phone, name and address fields, of text fields whose label names such data, and e-mail addresses and phone numbers inside other texts; uploaded files are counted, not linked. Other answers are shown as given and can still hold personal data. unmask: true shows everything, only when the user asks for it.',
                'Never returned: the IP address, user agent, user id and payment data stored with an entry. Entries cannot be changed or deleted through the MCP.',
            ])),
        ];
    }
}
