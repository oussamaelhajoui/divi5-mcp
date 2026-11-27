<?php
namespace Divi5Mcp\Tests\Wordfence;

use Divi5Mcp\Wordfence\StatusRules;
use PHPUnit\Framework\TestCase;

final class StatusRulesTest extends TestCase
{
    /** @return array<string, mixed> a healthy site */
    private static function facts(array $over = []): array
    {
        return $over + [
            'licence_key_installed' => true,
            'licence_status' => 'free',
            'licence_conflict' => false,
            'firewall_readable' => true,
            'firewall_status' => 'enabled',
            'learning_until' => null,
            'protection' => 'extended',
            'rules_age_days' => 3,
            'brute_force_enabled' => true,
            'application_passwords_disabled' => false,
            'scheduled_scans' => true,
            'last_result' => 'ok',
            'scan_failure' => null,
            'last_scan_age_days' => 1,
            'issues_critical' => 0,
            'issues_high' => 0,
            'alert_recipients' => 1,
            'live_traffic_all' => false,
        ];
    }

    /** @return string[] */
    private static function ids(array $over): array
    {
        return array_column(StatusRules::problems(self::facts($over)), 'id');
    }

    public function testHealthySiteHasNoProblems(): void
    {
        $this->assertSame([], StatusRules::problems(self::facts()));
    }

    public function testFreshInstall(): void
    {
        $problems = StatusRules::problems(self::facts([
            'licence_key_installed' => false,
            'firewall_status' => 'learning-mode',
            'learning_until' => '2026-12-03 10:00 UTC',
            'protection' => 'basic',
            'rules_age_days' => null,
            'application_passwords_disabled' => true,
            'last_result' => 'never',
            'last_scan_age_days' => null,
            'alert_recipients' => 0,
        ]));
        $this->assertSame(['no_licence', 'firewall_learning', 'basic_protection', 'application_passwords_off', 'no_alert_recipients'], array_column($problems, 'id'));
        $this->assertSame(['critical', 'info', 'info', 'warning', 'warning'], array_column($problems, 'severity'));
        $this->assertStringContainsString('2026-12-03 10:00 UTC', $problems[1]['problem']);
        $this->assertStringContainsString('The MCP never enters a licence key', $problems[0]['fix']);
        foreach ($problems as $problem) {
            $this->assertSame(['id', 'severity', 'problem', 'fix'], array_keys($problem));
            $this->assertNotSame('', $problem['fix']);
        }
    }

    /** @dataProvider single */
    public function testSingleProblems(array $over, array $expected): void
    {
        $this->assertSame($expected, self::ids($over));
    }

    public static function single(): array
    {
        return [
            'expired licence' => [['licence_status' => 'paid-expired'], ['licence_expired']],
            'deleted licence' => [['licence_status' => 'paid-deleted'], ['licence_deleted']],
            'licence conflict' => [['licence_conflict' => true], ['licence_conflict']],
            'firewall config unreadable' => [['firewall_readable' => false, 'firewall_status' => 'unknown', 'protection' => 'basic'], ['firewall_config']],
            'firewall off' => [['firewall_status' => 'disabled'], ['firewall_disabled']],
            'learning without an end' => [['firewall_status' => 'learning-mode'], ['firewall_learning']],
            'old rules' => [['rules_age_days' => 36], ['rules_old']],
            'rules just in time' => [['rules_age_days' => 35], []],
            'brute force off' => [['brute_force_enabled' => false], ['brute_force_off']],
            'scheduled scans off' => [['scheduled_scans' => false], ['scheduled_scans_off']],
            'scan failed' => [['last_result' => 'failed', 'scan_failure' => 'The scan reached its time limit.'], ['scan_failed']],
            'never scanned' => [['last_result' => 'never', 'last_scan_age_days' => null], ['never_scanned']],
            'old scan' => [['last_scan_age_days' => 9], ['scan_old']],
            'old scan but one is running' => [['last_scan_age_days' => 9, 'last_result' => 'running'], []],
            'critical issues' => [['last_result' => 'issues_found', 'issues_critical' => 2, 'issues_high' => 1], ['open_issues']],
            'only medium and low issues' => [['last_result' => 'issues_found'], []],
            'live traffic' => [['live_traffic_all' => true], ['live_traffic_all']],
        ];
    }

    public function testSeverityOfOpenIssuesAndLearningMode(): void
    {
        $this->assertSame('critical', StatusRules::problems(self::facts(['issues_critical' => 1]))[0]['severity']);
        $this->assertSame('warning', StatusRules::problems(self::facts(['issues_high' => 4]))[0]['severity']);
        $this->assertSame('warning', StatusRules::problems(self::facts(['firewall_status' => 'learning-mode']))[0]['severity']);
        $this->assertStringContainsString('reached its time limit', StatusRules::problems(self::facts(['last_result' => 'failed', 'scan_failure' => 'The scan reached its time limit.']))[0]['problem']);
    }

    public function testScanResultAndFailureTexts(): void
    {
        $this->assertSame('never', StatusRules::lastResult(null, false, 0, false));
        $this->assertSame('never', StatusRules::lastResult('', false, 3, false));
        $this->assertSame('ok', StatusRules::lastResult('ok', false, 0, false));
        $this->assertSame('issues_found', StatusRules::lastResult('ok', false, 2, false));
        $this->assertSame('failed', StatusRules::lastResult('There was an error starting the scan', false, 0, false));
        $this->assertSame('failed', StatusRules::lastResult('ok', false, 0, true));
        $this->assertSame('running', StatusRules::lastResult('ok', true, 0, true));
        $this->assertNull(StatusRules::scanFailure(false));
        $this->assertNull(StatusRules::scanFailure(''));
        $this->assertStringContainsString('loopback', (string) StatusRules::scanFailure('callbackfailed'));
        $this->assertSame('The scan failed (somethingNew).', StatusRules::scanFailure('somethingNew'));
        $this->assertSame('The scan failed ([ip]).', StatusRules::scanFailure('198.51.100.7'));
    }

    public function testRateLimitsAndBlockCounts(): void
    {
        $this->assertSame(['per_minute' => null, 'action' => null], StatusRules::rateLimit('DISABLED', 'throttle'));
        $this->assertSame(['per_minute' => 240, 'action' => 'block'], StatusRules::rateLimit('240', 'block'));
        $this->assertSame(['per_minute' => 60, 'action' => 'throttle'], StatusRules::rateLimit(60, 'something'));
        $this->assertSame(['per_minute' => null, 'action' => null], StatusRules::rateLimit(null, null));
        $counts = StatusRules::blockCounts([1 => 2, '7' => 5, 42 => 1]);
        $this->assertSame(2, $counts['manual_ip']);
        $this->assertSame(5, $counts['login_lockout']);
        $this->assertSame(1, $counts['other']);
        $this->assertSame(0, $counts['country']);
        $this->assertSame(array_values(StatusRules::BLOCK_TYPES), array_keys(StatusRules::blockCounts([])));
    }
}
