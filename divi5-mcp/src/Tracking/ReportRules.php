<?php
namespace Divi5Mcp\Tracking;

use Divi5Mcp\Mcp\ToolException;

/**
 * Search Console and Analytics reports through Site Kit (pure): the date range (at most 90 days), the closed lists of
 * dimensions and metrics, and the shape of the answer (aggregated rows only, e-mail addresses masked).
 */
final class ReportRules
{
    const MAX_DAYS = 90;
    const MAX_ROWS = 50;
    const SEARCH_DIMENSIONS = ['query', 'page', 'country', 'device', 'date'];
    /** A subset of what Site Kit also allows for a shared dashboard, so a view-only user gets the same answer. */
    const ANALYTICS_DIMENSIONS = ['date', 'pagePath', 'pageTitle', 'landingPage', 'country', 'city', 'deviceCategory', 'sessionDefaultChannelGroup', 'sessionSource', 'newVsReturning', 'eventName'];
    const ANALYTICS_METRICS = ['totalUsers', 'activeUsers', 'sessions', 'engagedSessions', 'engagementRate', 'averageSessionDuration', 'screenPageViews', 'screenPageViewsPerSession', 'sessionsPerUser', 'bounceRate', 'eventCount', 'keyEvents'];

    /**
     * @param array<string, mixed> $args start_date + end_date (YYYY-MM-DD), or days (default 28, counted back from yesterday)
     * @return array{start: string, end: string, days: int}
     * @throws ToolException
     */
    public static function range(array $args, int $now): array
    {
        $hasStart = isset($args['start_date']);
        $hasEnd = isset($args['end_date']);
        if ($hasStart !== $hasEnd) {
            throw new ToolException('Pass both start_date and end_date (YYYY-MM-DD), or "days" alone.');
        }
        if ($hasStart) {
            if (isset($args['days'])) {
                throw new ToolException('Pass either start_date and end_date, or "days", not both.');
            }
            $start = self::date($args['start_date'], 'start_date');
            $end = self::date($args['end_date'], 'end_date');
        } else {
            $days = $args['days'] ?? 28;
            if (!is_int($days) || $days < 1 || $days > self::MAX_DAYS) {
                throw new ToolException(sprintf('"days" must be a whole number from 1 to %d.', self::MAX_DAYS));
            }
            $end = gmdate('Y-m-d', $now - 86400);
            $start = gmdate('Y-m-d', $now - 86400 * $days);
        }
        $span = (int) round((strtotime($end . ' 00:00:00 UTC') - strtotime($start . ' 00:00:00 UTC')) / 86400) + 1;
        if ($span < 1) {
            throw new ToolException('start_date must not be after end_date.');
        }
        if ($span > self::MAX_DAYS) {
            throw new ToolException(sprintf('The range is %d days; at most %d days per report.', $span, self::MAX_DAYS));
        }
        if ($end > gmdate('Y-m-d', $now)) {
            throw new ToolException('end_date is in the future.');
        }
        return ['start' => $start, 'end' => $end, 'days' => $span];
    }

    private static function date($value, string $name): string
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ToolException(sprintf('"%s" must be a date as YYYY-MM-DD.', $name));
        }
        return $value;
    }

    /**
     * @param mixed $value
     * @param string[] $allowed
     * @return string[]
     * @throws ToolException
     */
    public static function listArg($value, array $allowed, string $name, array $default, int $max): array
    {
        if ($value === null) {
            return $default;
        }
        if (is_string($value)) {
            $value = [$value];
        }
        if (!is_array($value) || count($value) > $max) {
            throw new ToolException(sprintf('"%s" must be a list of at most %d out of: %s.', $name, $max, implode(', ', $allowed)));
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || !in_array($item, $allowed, true)) {
                throw new ToolException(sprintf('"%s": %s is not allowed. Allowed: %s.', $name, json_encode($item), implode(', ', $allowed)));
            }
            $out[] = $item;
        }
        return array_values(array_unique($out));
    }

    /** @throws ToolException */
    public static function limit($value): int
    {
        if ($value === null) {
            return 10;
        }
        if (!is_int($value) || $value < 1 || $value > self::MAX_ROWS) {
            throw new ToolException(sprintf('"limit" must be a whole number from 1 to %d.', self::MAX_ROWS));
        }
        return $value;
    }

    /** E-mail addresses can end up in page URLs and search queries; they are never passed on. */
    public static function mask(string $text): string
    {
        return (string) preg_replace('/[A-Z0-9._%+-]+(@|%40)[A-Z0-9.-]+\.[A-Z]{2,}/i', '[e-mail removed]', $text);
    }

    /**
     * @param mixed $rows Site Kit's searchanalytics rows: [{keys: [...], clicks, impressions, ctr, position}]
     * @param string[] $dimensions
     * @return array{rows: array<int, array<string, mixed>>, totals_of_these_rows: array{clicks: int, impressions: int}}
     */
    public static function searchRows($rows, array $dimensions, int $limit): array
    {
        $out = [];
        $clicks = 0;
        $impressions = 0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $entry = [];
            foreach ($dimensions as $i => $dimension) {
                $entry[$dimension] = self::mask(isset($row['keys'][$i]) && is_scalar($row['keys'][$i]) ? (string) $row['keys'][$i] : '');
            }
            $entry['clicks'] = (int) ($row['clicks'] ?? 0);
            $entry['impressions'] = (int) ($row['impressions'] ?? 0);
            $entry['ctr_percent'] = round(100 * (float) ($row['ctr'] ?? 0), 2);
            $entry['position'] = round((float) ($row['position'] ?? 0), 1);
            $out[] = $entry;
        }
        if (!in_array('date', $dimensions, true)) {
            usort($out, function ($a, $b) {
                return $b['clicks'] <=> $a['clicks'] ?: $b['impressions'] <=> $a['impressions'];
            });
        }
        $out = array_slice($out, 0, $limit);
        foreach ($out as $entry) {
            $clicks += $entry['clicks'];
            $impressions += $entry['impressions'];
        }
        return ['rows' => $out, 'totals_of_these_rows' => ['clicks' => $clicks, 'impressions' => $impressions]];
    }

    /**
     * @param mixed $report a GA4 runReport answer as an array
     * @return array{rows: array<int, array<string, mixed>>, totals: array<string, mixed>, row_count: int}
     */
    public static function analyticsRows($report, int $limit): array
    {
        $report = is_array($report) ? $report : [];
        $dimensions = array_column((array) ($report['dimensionHeaders'] ?? []), 'name');
        $metrics = array_column((array) ($report['metricHeaders'] ?? []), 'name');
        $read = function ($row) use ($dimensions, $metrics): array {
            $entry = [];
            foreach ($dimensions as $i => $name) {
                $entry[$name] = self::mask((string) ($row['dimensionValues'][$i]['value'] ?? ''));
            }
            foreach ($metrics as $i => $name) {
                $value = $row['metricValues'][$i]['value'] ?? null;
                $number = is_numeric($value) ? round((float) $value, 4) : null;
                $entry[$name] = $number !== null && floor($number) === $number && abs($number) < 1e15 ? (int) $number : $number;
            }
            return $entry;
        };
        $rows = [];
        foreach (array_slice((array) ($report['rows'] ?? []), 0, $limit) as $row) {
            if (is_array($row)) {
                $rows[] = $read($row);
            }
        }
        $totals = [];
        if (isset($report['totals'][0]) && is_array($report['totals'][0])) {
            $totals = array_intersect_key($read($report['totals'][0]), array_flip($metrics));
        }
        return ['rows' => $rows, 'totals' => $totals, 'row_count' => (int) ($report['rowCount'] ?? count($rows))];
    }
}
