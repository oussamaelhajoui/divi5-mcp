<?php
namespace Divi5Mcp\Wp\Offerte;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Offerte\RequestRules;

/**
 * get_offerte_requests_summary (counts only) and get_offerte_requests (masked values, group offerte_entries). Requests
 * are read through the plugin's own Storage class; nothing here changes, deletes or sends a request or a quote.
 */
final class OfferteRequests
{
    private static function unavailable(): ?array
    {
        $version = Wizard::version();
        if ($version === null) {
            return ['active' => false, 'note' => Wizard::missingNote()];
        }
        if (!Wizard::hasStorage()) {
            return ['active' => true, 'version' => $version, 'note' => 'This version of Offerte Wizard has no request storage these tools can read.'];
        }
        return null;
    }

    public static function summary(array $args): array
    {
        $unavailable = self::unavailable();
        if ($unavailable !== null) {
            return $unavailable;
        }
        $type = Wizard::requestPostType();
        $query = new \WP_Query([
            'post_type' => $type,
            'post_status' => 'private',
            'posts_per_page' => RequestRules::MAX_COUNTED,
            'orderby' => 'date',
            'order' => 'DESC',
            'fields' => 'ids',
        ]);
        $ids = array_map('intval', (array) $query->posts);
        update_meta_cache('post', $ids);
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = ['status' => Wizard::requestStatus($id), 'time' => (int) get_post_time('U', true, $id), 'data' => Wizard::requestData($id)];
        }
        $counts = wp_count_posts($type);
        $total = (int) $query->found_posts;
        return ['active' => true, 'total' => $total] + RequestRules::summary($rows, time()) + [
            'in_trash' => isset($counts->trash) ? (int) $counts->trash : 0,
            'statuses' => RequestRules::STATUSES,
            'size_choices' => RequestRules::SIZE_CHOICES,
            'notes' => array_values(array_filter([
                'Counts only; no names, addresses or other values of a request.',
                $total > count($ids) ? 'Only the newest ' . count($ids) . ' of ' . $total . ' requests were counted in detail.' : null,
                'per_size_choice is how the visitor gave the sizes; which reading method (AI or text) read a floor plan is not stored with a request.',
                'The values themselves: get_offerte_requests (group offerte_entries, off by default), only when the user asks for them.',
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
        StrictFlag::onlyArgs($args, ['status', 'from', 'to', 'page', 'per_page', 'unmask']);
        $status = $args['status'] ?? null;
        if ($status !== null && !isset(RequestRules::STATUSES[$status])) {
            throw new ToolException('"status" must be one of: ' . implode(', ', array_keys(RequestRules::STATUSES)) . '.');
        }
        $page = $args['page'] ?? 1;
        $perPage = $args['per_page'] ?? 10;
        if (!is_int($page) || $page < 1 || !is_int($perPage) || $perPage < 1 || $perPage > RequestRules::MAX_PER_PAGE) {
            throw new ToolException(sprintf('"page" starts at 1 and "per_page" is 1 to %d.', RequestRules::MAX_PER_PAGE));
        }
        $unmask = StrictFlag::arg($args, 'unmask');
        $from = self::date($args['from'] ?? null, 'from');
        $to = self::date($args['to'] ?? null, 'to');
        if ($from !== null && $to !== null && $from > $to) {
            throw new ToolException('"from" is after "to".');
        }
        $query = [
            'post_type' => Wizard::requestPostType(),
            'post_status' => 'private',
            'posts_per_page' => $perPage,
            'paged' => $page,
            'orderby' => 'date',
            'order' => 'DESC',
            'fields' => 'ids',
        ];
        if ($from !== null || $to !== null) {
            $range = ['inclusive' => true];
            if ($from !== null) {
                $range['after'] = $from . ' 00:00:00';
            }
            if ($to !== null) {
                $range['before'] = $to . ' 23:59:59';
            }
            $query['date_query'] = [$range];
        }
        if ($status !== null) {
            // A request without a stored status counts as new, like the plugin's Storage::status().
            $query['meta_query'] = $status === 'nieuw'
                ? ['relation' => 'OR', ['key' => '_ow_status', 'value' => $status], ['key' => '_ow_status', 'compare' => 'NOT EXISTS']]
                : [['key' => '_ow_status', 'value' => $status]];
        }
        $result = new \WP_Query($query);
        $out = [];
        foreach (array_slice(array_map('intval', (array) $result->posts), 0, $perPage) as $id) {
            $data = Wizard::requestData($id);
            if ($data === null) {
                $out[] = ['id' => $id, 'unreadable' => 'The stored request could not be read.'];
                continue;
            }
            $quote = json_decode((string) get_post_meta($id, '_ow_quote', true), true);
            $out[] = RequestRules::row($data, [
                'id' => $id,
                'date' => (string) get_post_field('post_date', $id),
                'status' => Wizard::requestStatus($id),
                'sent_at' => (int) get_post_meta($id, '_ow_sent_at', true),
                'quote' => is_array($quote) ? $quote : null,
            ], $unmask);
        }
        return [
            'personal_data' => RequestRules::PERSONAL_DATA_NOTE . ($unmask ? ' UNMASKED: names, e-mail addresses, phone numbers and addresses are shown in full.' : ''),
            'active' => true,
            'masked' => !$unmask,
            'page' => $page,
            'per_page' => $perPage,
            'total' => (int) $result->found_posts,
            'requests' => $out,
            'notes' => array_values(array_filter([
                $unmask ? null : 'Masked: the name, e-mail address, phone number, street, postcode and city, and e-mail addresses and phone numbers inside the remarks. The job details and the price indication are shown as stored. unmask: true shows everything, only when the user asks for it.',
                'Never returned: the uploaded floor plan and its file name, and the text of the mail stored with the request. Requests and quotes cannot be changed, deleted or sent through the MCP; the owner does that in wp-admin > Offerte-aanvragen.',
            ])),
        ];
    }
}
