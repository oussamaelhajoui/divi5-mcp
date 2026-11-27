<?php
namespace Divi5Mcp\Tests\Wordfence;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Wordfence\IssueRules;
use PHPUnit\Framework\TestCase;

final class IssueRulesTest extends TestCase
{
    private static function date(): callable
    {
        return static function (int $timestamp): ?string {
            return $timestamp > 0 ? 't' . $timestamp : null;
        };
    }

    public function testSeverityNamesFollowThePluginThresholds(): void
    {
        $this->assertSame('critical', IssueRules::severity(100));
        $this->assertSame('high', IssueRules::severity(99));
        $this->assertSame('high', IssueRules::severity(75));
        $this->assertSame('medium', IssueRules::severity(74));
        $this->assertSame('medium', IssueRules::severity(50));
        $this->assertSame('low', IssueRules::severity(49));
        $this->assertSame('low', IssueRules::severity(25));
        $this->assertSame('low', IssueRules::severity(0));
        $this->assertSame(['critical' => 3, 'high' => 2, 'medium' => 0, 'low' => 5], IssueRules::countsBySeverity([100 => 3, 75 => 1, 80 => 1, 25 => 4, 0 => 1]));
        $this->assertSame(['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0], IssueRules::countsBySeverity([]));
    }

    public function testQueryDefaultsAndPaging(): void
    {
        $this->assertSame(
            ['statuses' => ['new'], 'status' => 'open', 'severity' => null, 'severity_name' => null, 'page' => 1, 'per_page' => 20, 'offset' => 0],
            IssueRules::query([])
        );
        $q = IssueRules::query(['status' => 'ignored', 'severity' => 'high', 'page' => 3, 'per_page' => 50]);
        $this->assertSame(['ignoreP', 'ignoreC'], $q['statuses']);
        $this->assertSame([75, 99], $q['severity']);
        $this->assertSame(100, $q['offset']);
    }

    /** @dataProvider badQueries */
    public function testBadQueries(array $args, string $needle): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($needle);
        IssueRules::query($args);
    }

    public static function badQueries(): array
    {
        return [
            [['status' => 'new'], '"status" must be'],
            [['severity' => 'urgent'], '"severity" must be one of: critical, high, medium, low'],
            [['page' => 0], '"page" must be'],
            [['page' => '2'], '"page" must be'],
            [['per_page' => 51], 'from 1 to 50'],
            [['per_page' => 0], 'from 1 to 50'],
            [['repair' => true], 'Unknown argument "repair"'],
            [['id' => 4], 'Unknown argument "id"'],
        ];
    }

    public function testFileIssueHasARelativePathAndNoContents(): void
    {
        $issue = IssueRules::shape([
            'id' => '7',
            'time' => '1700000000',
            'lastUpdated' => '1700003600',
            'status' => 'new',
            'type' => 'file',
            'severity' => '100',
            'shortMsg' => 'File appears to be malicious or unsafe: /var/www/html/wp-content/uploads/2024/x.php',
            'longMsg' => 'This file appears to be installed or modified by a hacker <?php eval($_POST["x"]); ?>',
            'data' => ['file' => 'wp-content/uploads/2024/x.php', 'realFile' => '/var/www/html/wp-content/uploads/2024/x.php', 'canDelete' => true, 'canFix' => false, 'badURL' => 'http://evil.example/x', 'user_email' => 'someone@example.com'],
        ], '/var/www/html', self::date());
        $this->assertSame([
            'id' => 7,
            'type' => 'file',
            'what' => 'A file looks malicious or was changed',
            'severity' => 'critical',
            'status' => 'open',
            'description' => 'File appears to be malicious or unsafe: wp-content/uploads/2024/x.php',
            'path' => 'wp-content/uploads/2024/x.php',
            'first_seen' => 't1700000000',
            'last_seen' => 't1700003600',
            'recommended_action' => IssueRules::TYPES['file'][1],
            'wordfence_offers' => ['repair' => false, 'delete_file' => true],
        ], $issue);
        $json = (string) json_encode($issue);
        $this->assertStringNotContainsString('eval', $json);
        $this->assertStringNotContainsString('someone@', $json);
        $this->assertStringNotContainsString('evil.example', $json);
        $this->assertStringNotContainsString('/var/www', $json);
    }

    public function testPathFallsBackToTheRealFileAndHidesFoldersOutsideWordPress(): void
    {
        $inside = IssueRules::shape(['type' => 'knownfile', 'data' => ['realFile' => '/var/www/html/wp-includes/version.php']], '/var/www/html', self::date());
        $this->assertSame('wp-includes/version.php', $inside['path']);
        $outside = IssueRules::shape(['type' => 'file', 'shortMsg' => 'File appears to be malicious: /home/acct/old/shell.php', 'data' => ['file' => '../old/shell.php', 'realFile' => '/home/acct/old/shell.php']], '/var/www/html', self::date());
        $this->assertSame('outside the WordPress folder: shell.php', $outside['path']);
        $none = IssueRules::shape(['type' => 'wfUpgrade', 'shortMsg' => 'Your WordPress version is out of date', 'data' => 'not an array'], '/var/www/html', self::date());
        $this->assertNull($none['path']);
        $this->assertNull($none['first_seen']);
        $this->assertSame(['repair' => false, 'delete_file' => false], $none['wordfence_offers']);
    }

    /** @dataProvider personal */
    public function testUserNamesNeverLeave(string $type, string $shortMsg, array $data): void
    {
        $issue = IssueRules::shape(['id' => 1, 'type' => $type, 'severity' => 75, 'status' => 'new', 'shortMsg' => $shortMsg, 'data' => $data], '/var/www/html', self::date());
        $json = (string) json_encode($issue);
        foreach (['jan.jansen', 'Jan Jansen', 'jan@example.com', 'hacker_x', 'spammer99'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, $type);
        }
        $this->assertStringContainsString('wp-admin > Wordfence > Scan', $issue['description']);
        $this->assertNull($issue['path']);
    }

    public static function personal(): array
    {
        return [
            ['easyPassword', 'User "jan.jansen" with "administrator" access has an easy password.', ['ID' => 4, 'user_login' => 'jan.jansen', 'user_email' => 'jan@example.com', 'first_name' => 'Jan Jansen']],
            ['suspiciousAdminUsers', 'An admin user with the username hacker_x was created outside of WordPress.', ['userID' => 9]],
            ['suspiciousAdminUsers', 'An admin user with a suspicious username hacker_x was found.', []],
            ['commentBadURL', 'Comment contains a suspected malware URL.', ['author' => 'spammer99', 'commentID' => 3]],
        ];
    }

    public function testOtherTextIsRedactedAndUnknownTypesStillWork(): void
    {
        $issue = IssueRules::shape([
            'id' => 2,
            'type' => 'brandNewType',
            'severity' => 50,
            'status' => 'ignoreP',
            'shortMsg' => 'Request from 198.51.100.7 by admin@example.com with key 0123456789abcdef0123456789abcdef <b>bold</b>',
            'data' => [],
        ], '/var/www/html', self::date());
        $this->assertSame('Request from [ip] by a***@e***.com with key [key] bold', $issue['description']);
        $this->assertSame('Scan issue', $issue['what']);
        $this->assertSame('ignored', $issue['status']);
        $this->assertSame('medium', $issue['severity']);
        $this->assertSame(IssueRules::DEFAULT_ACTION, $issue['recommended_action']);
        $empty = IssueRules::shape(['type' => 'diskSpace', 'shortMsg' => ''], '', self::date());
        $this->assertSame('The server is low on disk space', $empty['description']);
    }

    public function testEveryTypeOfThePluginHasALabelAndAnAction(): void
    {
        // wfIssues::validIssueTypes() of 9.1.1, with the two names the 20-character column cuts off.
        $plugin = ['checkHowGetIPs', 'checkSpamIP', 'commentBadURL', 'configReadable', 'coreUnknown', 'database', 'diskSpace', 'wafStatus', 'easyPassword', 'file', 'geoipSupport', 'knownfile', 'optionBadURL', 'postBadTitle', 'postBadURL', 'publiclyAccessible', 'spamvertizeCheck', 'suspiciousAdminUsers', 'timelimit', 'wfPluginAbandoned', 'wfPluginRemoved', 'wfPluginUpgrade', 'wfPluginVulnerable', 'wfThemeUpgrade', 'wfUpgradeError', 'wfUpgrade', 'wpscan_directoryList', 'wpscan_fullPathDiscl', 'skippedPaths', 'wfAssistantPresent', 'wfLoginSecPresent', 'checkGSB'];
        foreach ($plugin as $type) {
            $this->assertArrayHasKey($type, IssueRules::TYPES, $type);
            $this->assertLessThanOrEqual(20, strlen($type));
        }
        foreach (IssueRules::TYPES as $type => $def) {
            $this->assertCount(2, $def, $type);
            $this->assertGreaterThan(20, strlen($def[1]), $type);
        }
    }
}
