<?php
namespace Divi5Mcp\Perf;

/**
 * Compact sections of a PageSpeed Insights v5 / Lighthouse report: summary, opportunities, console, network,
 * accessibility, seo, diagnostics. Each failed audit carries fix_hint (FixHints). Handles the Lighthouse 10-12 shapes
 * (networkRequestTime/networkEndTime and startTime/endTime, layout-shifts and layout-shift-elements). Pure.
 */
final class LighthouseReport
{
    const SECTIONS = ['summary', 'opportunities', 'console', 'network', 'accessibility', 'seo', 'diagnostics'];
    const CATEGORIES = ['performance', 'accessibility', 'best-practices', 'seo'];
    const MAX_ITEMS = 10;
    const MAX_NODES = 5;
    const MAX_TEXT = 300;
    /** Bytes the sections of one answer may take (pretty-printed JSON, as the transport sends it). */
    const BUDGET = 18000;
    /** The main list of each section: offset/limit page it, and the hint names the offset of the next page. */
    const PAGED = ['opportunities' => 'savings', 'console' => 'errors', 'network' => 'top', 'accessibility' => 'failed', 'seo' => 'failed', 'diagnostics' => ''];
    /** Further lists rows may be trimmed from when an answer is over budget. */
    const TRIMMABLE = [['opportunities', 'render_blocking'], ['opportunities', 'unused_css'], ['opportunities', 'unused_javascript'], ['opportunities', 'cls_culprits'], ['opportunities', 'long_tasks'], ['opportunities', 'third_parties'], ['network', 'failed']];
    const FIELD = [
        'LARGEST_CONTENTFUL_PAINT_MS' => 'lcp_ms',
        'CUMULATIVE_LAYOUT_SHIFT_SCORE' => 'cls',
        'INTERACTION_TO_NEXT_PAINT' => 'inp_ms',
        'FIRST_CONTENTFUL_PAINT_MS' => 'fcp_ms',
        'EXPERIMENTAL_TIME_TO_FIRST_BYTE' => 'ttfb_ms',
    ];

    /**
     * @param array<string, mixed> $json decoded PSI response
     * @param string[] $sections
     * @param array{network_sort?: string, network_top?: int, offset?: int, limit?: int|null, budget?: int} $options
     *        offset/limit page the main list of every requested section (PAGED); budget caps the bytes (BUDGET)
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when there is no Lighthouse result
     */
    public static function build(array $json, array $sections, array $options = []): array
    {
        $lh = isset($json['lighthouseResult']) && is_array($json['lighthouseResult']) ? $json['lighthouseResult'] : null;
        if ($lh === null || !isset($lh['audits']) || !is_array($lh['audits'])) {
            $msg = $lh !== null && isset($lh['runtimeError']['message']) ? ' Lighthouse said: ' . self::str($lh['runtimeError']['message']) : '';
            throw new \InvalidArgumentException('The PageSpeed answer has no Lighthouse result.' . $msg);
        }
        $offset = max(0, (int) ($options['offset'] ?? 0));
        $limit = isset($options['limit']) ? max(1, min(60, (int) $options['limit'])) : null;
        $out = [];
        foreach ($sections as $section) {
            switch ($section) {
                case 'summary':
                    $out['summary'] = self::summary($json, $lh);
                    break;
                case 'opportunities':
                    $out['opportunities'] = self::opportunities($lh, $offset, $limit);
                    break;
                case 'console':
                    $out['console'] = self::console($lh, $offset, $limit);
                    break;
                case 'network':
                    $top = max(1, min(60, (int) ($options['network_top'] ?? 25)));
                    $out['network'] = self::network($lh, $options['network_sort'] ?? 'size', $offset, $limit ?? $top);
                    break;
                case 'accessibility':
                    $out['accessibility'] = self::failedAudits($lh, 'accessibility', $offset, $limit);
                    break;
                case 'seo':
                    $out['seo'] = self::failedAudits($lh, 'seo', $offset, $limit);
                    break;
                case 'diagnostics':
                    $out['diagnostics'] = self::diagnostics($lh, $offset, $limit);
                    break;
            }
        }
        $warnings = isset($lh['runWarnings']) && is_array($lh['runWarnings']) ? array_values(array_map([self::class, 'str'], $lh['runWarnings'])) : [];
        if ($warnings !== []) {
            $out['run_warnings'] = array_slice($warnings, 0, 5);
        }
        return self::fit($out, (int) ($options['budget'] ?? self::BUDGET), $offset, count($sections));
    }

    /**
     * Size of a value as the transport sends it (pretty-printed JSON).
     *
     * @param mixed $value
     */
    public static function bytes($value): int
    {
        return strlen((string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Trims an answer to the byte budget: first fewer offending nodes per failed audit, then the last rows of the
     * largest list, until it fits. Says what was left out and how to get it.
     */
    private static function fit(array $out, int $budget, int $offset, int $sectionCount): array
    {
        if (self::bytes($out) <= $budget) {
            return $out;
        }
        $nodesCut = false;
        foreach (['accessibility', 'seo'] as $s) {
            foreach (isset($out[$s]['failed']) ? $out[$s]['failed'] : [] as $i => $a) {
                if (count($a['nodes']) > 2) {
                    $out[$s]['failed'][$i]['nodes'] = array_slice($a['nodes'], 0, 2);
                    $nodesCut = true;
                }
            }
        }
        $lists = self::TRIMMABLE;
        foreach (self::PAGED as $s => $k) {
            $lists[] = [$s, $k];
        }
        $omitted = [];
        $note = static function () use (&$out, &$omitted, $budget, $offset, $sectionCount, $nodesCut): array {
            $next = [];
            foreach (self::PAGED as $s => $k) {
                $label = $k === '' ? $s : $s . '.' . $k;
                if (isset($omitted[$label])) {
                    $next[] = ['section' => $s, 'offset' => $offset + count($k === '' ? $out[$s] : $out[$s][$k])];
                }
            }
            return [
                'budget_bytes' => $budget,
                'omitted_rows' => $omitted === [] ? new \stdClass() : $omitted,
                'next_pages' => $next,
                'how_to_get_the_rest' => ($sectionCount > 1 ? 'Ask for one section at a time (section: "accessibility"). ' : '')
                    . 'Page a section with offset and limit (next_pages gives the offset of the rows left out); for network use network_top/network_sort.'
                    . ($nodesCut ? ' Failed audits show at most 2 offending elements here; ask for that section alone with a smaller limit to see more.' : ''),
            ];
        };
        for ($guard = 0; $guard < 3000 && self::bytes($out + ['truncated' => $note()]) > $budget; $guard++) {
            $best = null;
            $bestBytes = 0;
            foreach ($lists as $pair) {
                list($s, $k) = $pair;
                $list = $k === '' ? ($out[$s] ?? null) : ($out[$s][$k] ?? null);
                if (is_array($list) && $list !== [] && array_keys($list) === range(0, count($list) - 1)) {
                    $b = self::bytes($list);
                    if ($b > $bestBytes) {
                        $best = $pair;
                        $bestBytes = $b;
                    }
                }
            }
            if ($best === null) {
                break;
            }
            list($s, $k) = $best;
            if ($k === '') {
                array_pop($out[$s]);
            } else {
                array_pop($out[$s][$k]);
            }
            $label = $k === '' ? $s : $s . '.' . $k;
            $omitted[$label] = ($omitted[$label] ?? 0) + 1;
        }
        $out['truncated'] = $note();
        return $out;
    }

    private static function audit(array $lh, string $id): ?array
    {
        return isset($lh['audits'][$id]) && is_array($lh['audits'][$id]) ? $lh['audits'][$id] : null;
    }

    private static function items(?array $audit): array
    {
        return $audit !== null && isset($audit['details']['items']) && is_array($audit['details']['items']) ? $audit['details']['items'] : [];
    }

    private static function summary(array $json, array $lh): array
    {
        $scores = [];
        foreach (self::CATEGORIES as $cat) {
            $c = $lh['categories'][$cat] ?? null;
            $scores[$cat] = is_array($c) && isset($c['score']) && is_numeric($c['score']) ? (int) round((float) $c['score'] * 100) : null;
        }
        $lab = [];
        foreach (PsiParser::METRICS + ['interaction-to-next-paint' => 'inp_ms', 'server-response-time' => 'ttfb_ms'] as $id => $key) {
            $a = self::audit($lh, $id);
            if ($a !== null && isset($a['numericValue']) && is_numeric($a['numericValue'])) {
                $lab[$key] = $key === 'cls' ? round((float) $a['numericValue'], 3) : (int) round((float) $a['numericValue']);
            }
        }
        $field = null;
        foreach (['loadingExperience' => 'page', 'originLoadingExperience' => 'origin'] as $k => $scope) {
            if ($field !== null || !isset($json[$k]['metrics']) || !is_array($json[$k]['metrics']) || $json[$k]['metrics'] === []) {
                continue;
            }
            $field = ['scope' => $scope, 'overall' => self::str($json[$k]['overall_category'] ?? '')];
            foreach (self::FIELD as $metric => $key) {
                $m = $json[$k]['metrics'][$metric] ?? null;
                if (is_array($m) && isset($m['percentile'])) {
                    $v = (float) $m['percentile'];
                    $field[$key] = ['p75' => $key === 'cls' ? round($v / 100, 3) : (int) $v, 'category' => self::str($m['category'] ?? '')];
                }
            }
        }
        return [
            'scores' => $scores,
            'lab' => $lab,
            'field' => $field ?? 'No field data (CrUX) for this URL or origin: not enough real visits.',
            'final_url' => self::str($lh['finalDisplayedUrl'] ?? ($lh['finalUrl'] ?? '')),
            'form_factor' => self::str($lh['configSettings']['formFactor'] ?? ''),
            'lighthouse_version' => self::str($lh['lighthouseVersion'] ?? ''),
        ];
    }

    private static function opportunities(array $lh, int $offset = 0, ?int $limit = null): array
    {
        $out = [];
        // Savings opportunities (classic audits and the newer insights).
        $list = [];
        foreach ($lh['audits'] as $id => $a) {
            if (!is_array($a) || self::passed($a)) {
                continue;
            }
            $ms = isset($a['details']['overallSavingsMs']) && is_numeric($a['details']['overallSavingsMs']) ? (int) round((float) $a['details']['overallSavingsMs']) : 0;
            $bytes = isset($a['details']['overallSavingsBytes']) && is_numeric($a['details']['overallSavingsBytes']) ? (int) round((float) $a['details']['overallSavingsBytes']) : 0;
            if (($a['details']['type'] ?? '') !== 'opportunity' && $ms <= 0 && $bytes <= 0) {
                continue;
            }
            if ($ms <= 0 && $bytes <= 0) {
                continue;
            }
            $list[] = self::head((string) $id, $a) + ['savings_ms' => $ms, 'savings_bytes' => $bytes, 'resources' => self::resources(self::items($a), 5)];
        }
        usort($list, static function (array $x, array $y): int {
            return [$y['savings_ms'], $y['savings_bytes']] <=> [$x['savings_ms'], $x['savings_bytes']];
        });
        $out['savings_total'] = count($list);
        $out['savings'] = array_slice($list, $offset, $limit ?? self::MAX_ITEMS);

        $out['render_blocking'] = self::resources(self::items(self::audit($lh, 'render-blocking-resources')), self::MAX_ITEMS);
        $out['unused_css'] = self::resources(self::items(self::audit($lh, 'unused-css-rules')), 5);
        $out['unused_javascript'] = self::resources(self::items(self::audit($lh, 'unused-javascript')), 5);
        $out['lcp'] = self::lcp($lh);
        $out['cls_culprits'] = self::cls($lh);
        $long = [];
        foreach (array_slice(self::items(self::audit($lh, 'long-tasks')), 0, self::MAX_ITEMS) as $t) {
            $long[] = ['url' => self::url($t['url'] ?? ''), 'duration_ms' => (int) round((float) ($t['duration'] ?? 0)), 'start_ms' => (int) round((float) ($t['startTime'] ?? 0))];
        }
        $out['long_tasks'] = $long;
        $third = [];
        foreach (array_slice(self::items(self::audit($lh, 'third-party-summary')), 0, self::MAX_ITEMS) as $t) {
            $entity = $t['entity'] ?? '';
            $third[] = ['entity' => is_array($entity) ? self::str($entity['text'] ?? '') : self::str($entity), 'transfer_bytes' => (int) ($t['transferSize'] ?? 0), 'blocking_ms' => (int) round((float) ($t['blockingTime'] ?? 0)), 'main_thread_ms' => (int) round((float) ($t['mainThreadTime'] ?? 0))];
        }
        $out['third_parties'] = $third;
        $out['fix_hints'] = [
            'render_blocking' => FixHints::hint('render-blocking-resources'),
            'lcp' => FixHints::hint('largest-contentful-paint-element'),
            'cls' => FixHints::hint('layout-shifts'),
            'third_parties' => FixHints::hint('third-party-summary'),
        ];
        return $out;
    }

    private static function lcp(array $lh): ?array
    {
        $a = self::audit($lh, 'largest-contentful-paint-element');
        if ($a === null) {
            return null;
        }
        $element = null;
        $phases = [];
        foreach (self::items($a) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['node'])) {
                $element = self::node($item['node']);
            }
            foreach ((array) ($item['items'] ?? []) as $sub) {
                if (!is_array($sub)) {
                    continue;
                }
                if (isset($sub['node']) && $element === null) {
                    $element = self::node($sub['node']);
                }
                if (isset($sub['phase'])) {
                    $phases[self::str($sub['phase'])] = (int) round((float) ($sub['timing'] ?? 0));
                }
            }
        }
        $lcpMs = self::audit($lh, 'largest-contentful-paint');
        return ['element' => $element, 'phases_ms' => $phases === [] ? null : $phases, 'lcp_ms' => $lcpMs !== null && isset($lcpMs['numericValue']) ? (int) round((float) $lcpMs['numericValue']) : null, 'fix_hint' => FixHints::hint('largest-contentful-paint-element')];
    }

    private static function cls(array $lh): array
    {
        $out = [];
        foreach (['layout-shifts', 'layout-shift-elements'] as $id) {
            foreach (self::items(self::audit($lh, $id)) as $item) {
                if (!is_array($item) || !isset($item['node'])) {
                    continue;
                }
                $out[] = ['element' => self::node($item['node']), 'score' => round((float) ($item['score'] ?? ($item['cumulativeLayoutShiftMainFrame'] ?? 0)), 4)];
            }
            if ($out !== []) {
                break;
            }
        }
        usort($out, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'];
        });
        return array_slice($out, 0, self::MAX_ITEMS);
    }

    private static function console(array $lh, int $offset = 0, ?int $limit = null): array
    {
        $a = self::audit($lh, 'errors-in-console');
        $errors = [];
        foreach (self::items($a) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $loc = isset($item['sourceLocation']) && is_array($item['sourceLocation']) ? $item['sourceLocation'] : [];
            $errors[] = [
                'source' => self::str($item['source'] ?? ''),
                'message' => self::clip(self::str($item['description'] ?? ($item['text'] ?? ''))),
                'url' => self::url($loc['url'] ?? ($item['url'] ?? '')),
                'line' => isset($loc['line']) ? (int) $loc['line'] + 1 : null,
            ];
        }
        $issues = [];
        foreach (self::items(self::audit($lh, 'inspector-issues')) as $item) {
            if (is_array($item) && isset($item['issueType'])) {
                $issues[] = self::str($item['issueType']);
            }
        }
        return [
            'error_count' => count($errors),
            'errors' => array_slice($errors, $offset, $limit ?? 30),
            'inspector_issues' => array_values(array_unique($issues)),
            'fix_hint' => $errors === [] ? null : FixHints::hint('errors-in-console'),
            'note' => 'Errors logged while Lighthouse loaded the page once, without interaction. For errors during clicks and scrolling use your own browser tooling.',
        ];
    }

    private static function network(array $lh, string $sort, int $offset, int $top): array
    {
        $top = max(1, min(60, $top));
        $rows = [];
        $types = [];
        $total = 0;
        foreach (self::items(self::audit($lh, 'network-requests')) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $status = (int) ($r['statusCode'] ?? 0);
            $size = (int) round((float) ($r['transferSize'] ?? 0));
            $type = self::str($r['resourceType'] ?? 'Other');
            $start = (float) ($r['networkRequestTime'] ?? ($r['startTime'] ?? 0));
            $end = (float) ($r['networkEndTime'] ?? ($r['endTime'] ?? 0));
            $failed = $status >= 400 || $status === 0 || (isset($r['finished']) && $r['finished'] === false);
            $rows[] = ['url' => self::url($r['url'] ?? ''), 'type' => $type, 'status' => $status, 'transfer_bytes' => $size, 'start_ms' => (int) round($start), 'end_ms' => (int) round($end), 'priority' => self::str($r['priority'] ?? ''), 'failed' => $failed];
            $types[$type] = ['requests' => ($types[$type]['requests'] ?? 0) + 1, 'transfer_bytes' => ($types[$type]['transfer_bytes'] ?? 0) + $size];
            $total += $size;
        }
        $failed = array_values(array_filter($rows, static function ($r) {
            return $r['failed'];
        }));
        $rest = array_values(array_filter($rows, static function ($r) {
            return !$r['failed'];
        }));
        usort($rest, $sort === 'start'
            ? static function (array $a, array $b): int {
                return $a['start_ms'] <=> $b['start_ms'];
            }
            : static function (array $a, array $b): int {
                return $b['transfer_bytes'] <=> $a['transfer_bytes'];
            });
        uasort($types, static function (array $a, array $b): int {
            return $b['transfer_bytes'] <=> $a['transfer_bytes'];
        });
        return [
            'requests' => count($rows),
            'transfer_bytes' => $total,
            'per_type' => $types === [] ? new \stdClass() : $types,
            'failed' => array_slice($failed, 0, 20),
            'top' => array_slice($rest, $offset, $top),
            'sorted_by' => $sort === 'start' ? 'start' : 'size',
            'note' => 'Times are milliseconds from navigation start in Lighthouse\'s simulated load.',
        ];
    }

    private static function failedAudits(array $lh, string $category, int $offset = 0, ?int $limit = null): array
    {
        $cat = $lh['categories'][$category] ?? null;
        if (!is_array($cat)) {
            return ['score' => null, 'failed' => [], 'note' => 'This category was not requested or not returned.'];
        }
        $failed = [];
        foreach ((array) ($cat['auditRefs'] ?? []) as $ref) {
            $id = is_array($ref) ? self::str($ref['id'] ?? '') : '';
            $a = $id !== '' ? self::audit($lh, $id) : null;
            if ($a === null || self::passed($a)) {
                continue;
            }
            $nodes = [];
            foreach (self::items($a) as $item) {
                if (is_array($item) && isset($item['node'])) {
                    $nodes[] = self::node($item['node']);
                } elseif (is_array($item) && isset($item['source']['url'])) {
                    $nodes[] = ['url' => self::url($item['source']['url'])];
                }
                if (count($nodes) >= self::MAX_NODES) {
                    break;
                }
            }
            $failed[] = self::head($id, $a) + ['weight' => (float) ($ref['weight'] ?? 0), 'items' => count(self::items($a)), 'nodes' => $nodes];
        }
        usort($failed, static function (array $x, array $y): int {
            return $y['weight'] <=> $x['weight'];
        });
        return ['score' => isset($cat['score']) && is_numeric($cat['score']) ? (int) round((float) $cat['score'] * 100) : null, 'failed_total' => count($failed), 'failed' => array_slice($failed, $offset, $limit ?? 15)];
    }

    private static function diagnostics(array $lh, int $offset = 0, ?int $limit = null): array
    {
        $out = [];
        foreach (['performance', 'best-practices'] as $category) {
            foreach ((array) ($lh['categories'][$category]['auditRefs'] ?? []) as $ref) {
                $id = is_array($ref) ? self::str($ref['id'] ?? '') : '';
                $a = $id !== '' ? self::audit($lh, $id) : null;
                if ($a === null || self::passed($a) || in_array($id, ['errors-in-console', 'network-requests'], true)) {
                    continue;
                }
                if ($category === 'performance' && ($ref['group'] ?? '') !== 'diagnostics' && ($ref['group'] ?? '') !== 'insights') {
                    continue;
                }
                $out[] = self::head($id, $a) + ['category' => $category];
            }
        }
        usort($out, static function (array $x, array $y): int {
            return ($x['score'] ?? 1) <=> ($y['score'] ?? 1);
        });
        return array_slice($out, $offset, $limit ?? 15);
    }

    /** An audit that passed, does not apply or is informative only. */
    private static function passed(array $a): bool
    {
        $mode = self::str($a['scoreDisplayMode'] ?? '');
        if (in_array($mode, ['notApplicable', 'manual', 'error', 'informative'], true)) {
            return true;
        }
        return !isset($a['score']) || !is_numeric($a['score']) || (float) $a['score'] >= 0.9;
    }

    private static function head(string $id, array $a): array
    {
        return [
            'id' => $id,
            'title' => self::str($a['title'] ?? $id),
            'score' => isset($a['score']) && is_numeric($a['score']) ? round((float) $a['score'], 2) : null,
            'display_value' => self::str($a['displayValue'] ?? ''),
            'fix_hint' => FixHints::hint($id),
            'can_fix_with_mcp' => FixHints::fixable($id),
        ];
    }

    private static function resources(array $items, int $max): array
    {
        $out = [];
        foreach ($items as $i) {
            if (!is_array($i) || !isset($i['url'])) {
                continue;
            }
            $row = ['url' => self::url($i['url'])];
            foreach (['totalBytes' => 'total_bytes', 'wastedBytes' => 'wasted_bytes', 'wastedMs' => 'wasted_ms'] as $k => $name) {
                if (isset($i[$k]) && is_numeric($i[$k])) {
                    $row[$name] = (int) round((float) $i[$k]);
                }
            }
            $out[] = $row;
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    private static function node($node): array
    {
        $node = is_array($node) ? $node : [];
        return array_filter([
            'selector' => self::clip(self::str($node['selector'] ?? ''), 200),
            'snippet' => self::clip(self::str($node['snippet'] ?? ''), 200),
            'label' => self::clip(self::str($node['nodeLabel'] ?? ''), 120),
        ], static function ($v) {
            return $v !== '';
        });
    }

    private static function url($url): string
    {
        $url = is_array($url) ? self::str($url['value'] ?? '') : self::str($url);
        if (strpos($url, 'data:') === 0) {
            return substr($url, 0, 40) . '...';
        }
        return self::clip($url, 200);
    }

    private static function clip(string $s, int $max = self::MAX_TEXT): string
    {
        if (function_exists('mb_strlen') && mb_strlen($s, 'UTF-8') > $max) {
            return mb_substr($s, 0, $max, 'UTF-8') . '...';
        }
        return $s;
    }

    /** @param mixed $v */
    private static function str($v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
