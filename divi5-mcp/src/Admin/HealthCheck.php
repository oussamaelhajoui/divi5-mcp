<?php
namespace Divi5Mcp\Admin;

/** Verdict over loopback results after a plugin change. Pure. */
final class HealthCheck
{
    /**
     * A 5xx answer or no answer at all (status 0: timeout, connection refused) is a failure. When a result names an
     * expected status (wp-login.php: 200) and gets another non-5xx status, that is only noted: a security plugin may
     * have moved the login page.
     *
     * @param array<int, array{url: string, status?: int, error?: string, expect?: int}> $results
     * @return array{healthy: bool, failed: string[], notes: string[]}
     */
    public static function verdict(array $results): array
    {
        $failed = [];
        $notes = [];
        foreach ($results as $result) {
            $status = isset($result['status']) ? (int) $result['status'] : 0;
            if ($status === 0) {
                $failed[] = sprintf('%s gave no answer (%s)', $result['url'], $result['error'] ?? 'no response');
            } elseif ($status >= 500) {
                $failed[] = sprintf('%s answered HTTP %d', $result['url'], $status);
            } elseif (isset($result['expect']) && $status !== (int) $result['expect']) {
                $notes[] = sprintf('%s answered HTTP %d instead of %d (a moved login page is fine)', $result['url'], $status, (int) $result['expect']);
            }
        }
        return ['healthy' => $failed === [], 'failed' => $failed, 'notes' => $notes];
    }
}
