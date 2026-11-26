<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\Notifier;
use Divi5Mcp\Wp\SelfUpdate;
use PHPUnit\Framework\TestCase;

/** The pure verdict on the health answer of freshly swapped code, and the notification text. */
final class SelfUpdateHealthTest extends TestCase
{
    public function testHealthAnswerMustComeFromTheNewCodeWithBothSelfUpdateTools(): void
    {
        $good = ['version' => '9.9.9', 'tools' => 120, 'has_update_self' => true, 'has_rollback_self' => true];
        $this->assertNull(SelfUpdate::healthProblem($good, 200, '9.9.9'));
        $this->assertStringContainsString('HTTP 401', (string) SelfUpdate::healthProblem(null, 401, '9.9.9'), 'an anonymous 401 is not healthy');
        $this->assertStringContainsString('HTTP 500', (string) SelfUpdate::healthProblem(null, 500, '9.9.9'));
        $this->assertStringContainsString('version 0.9.0 instead of 9.9.9', (string) SelfUpdate::healthProblem(['version' => '0.9.0'] + $good, 200, '9.9.9'));
        $this->assertStringContainsString('rollback_self', (string) SelfUpdate::healthProblem(['has_rollback_self' => false] + $good, 200, '9.9.9'));
        $this->assertStringContainsString('update_self', (string) SelfUpdate::healthProblem(['has_update_self' => false] + $good, 200, '9.9.9'));
    }

    public function testAdminNotificationText(): void
    {
        $text = Notifier::adminText('password changed', 'jan', 'ai-account', 0);
        $this->assertSame('Divi 5 MCP: password changed on user jan by ai-account at 1970-01-01 00:00 UTC', $text['subject']);
        $this->assertStringContainsString('audit log', $text['body']);
    }
}
