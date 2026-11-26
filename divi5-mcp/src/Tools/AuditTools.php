<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\AuditLog;

/** Reading the audit log of write and dangerous tool calls. */
final class AuditTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['site' => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_audit_log',
            'Returns the audit log of write and dangerous tool calls through this MCP server, newest first: time, user, tool, group, risk, a redacted argument summary, outcome (ok, error, preview, refused, rate_limited, did_not_finish) and duration. Use it to see what was changed and by whom. Rows are kept 180 days; rows of dangerous calls are never pruned.',
            [
                'since' => ['type' => 'string', 'description' => 'Only rows at or after this time (ISO 8601 or YYYY-MM-DD, UTC).'],
                'tool' => ['type' => 'string', 'description' => 'Only this tool name.'],
                'user' => ['type' => 'string', 'description' => 'Only this user (login or numeric ID).'],
                'risk' => ['type' => 'string', 'enum' => ['read', 'write', 'dangerous'], 'description' => 'Only this risk level (read = audited reads such as e-mail lists).'],
                'outcome' => ['type' => 'string', 'enum' => AuditLog::OUTCOMES, 'description' => 'Only this outcome; did_not_finish = the call started but never completed (e.g. the request crashed).'],
                'per_page' => ['type' => 'integer', 'description' => 'Rows per page, 1-100 (default 20).'],
                'page' => ['type' => 'integer', 'description' => 'Page number, from 1.'],
            ],
            [],
            'site',
            Tool::RISK_READ,
            'manage_options',
            [self::class, 'getAuditLog']
        ));
    }

    public static function getAuditLog(array $args): array
    {
        $filters = [];
        if (isset($args['since']) && $args['since'] !== '') {
            $time = is_string($args['since']) ? strtotime($args['since']) : false;
            if ($time === false) {
                throw new ToolException('"since" must be a date such as 2026-11-21 or 2026-11-21T10:00:00Z.');
            }
            $filters['since'] = gmdate('Y-m-d H:i:s', $time);
        }
        foreach (['tool', 'user'] as $key) {
            if (isset($args[$key]) && $args[$key] !== '') {
                if (!is_string($args[$key]) && !is_int($args[$key])) {
                    throw new ToolException(sprintf('"%s" must be text.', $key));
                }
                $filters[$key] = (string) $args[$key];
            }
        }
        $enums = ['risk' => ['read', 'write', 'dangerous'], 'outcome' => AuditLog::OUTCOMES];
        foreach ($enums as $key => $allowed) {
            if (isset($args[$key]) && $args[$key] !== '') {
                if (!in_array($args[$key], $allowed, true)) {
                    throw new ToolException(sprintf('"%s" must be one of: %s.', $key, implode(', ', $allowed)));
                }
                $filters[$key] = $args[$key];
            }
        }
        $perPage = isset($args['per_page']) ? (int) $args['per_page'] : 20;
        if ($perPage < 1 || $perPage > AuditLog::MAX_PER_PAGE) {
            throw new ToolException('"per_page" must be between 1 and 100.');
        }
        $page = isset($args['page']) ? max(1, (int) $args['page']) : 1;
        return AuditLog::query($filters, $perPage, $page);
    }
}
