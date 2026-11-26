<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\PluginSearchRules;
use PHPUnit\Framework\TestCase;

final class PluginSearchRulesTest extends TestCase
{
    private function now(): int
    {
        return (int) strtotime('2026-11-22 12:00:00 UTC');
    }

    public function testHealthyPluginHasNoCaution(): void
    {
        $p = ['last_updated' => '2026-10-01 3:45pm GMT', 'tested' => '7.1.2', 'active_installs' => 500000, 'requires' => '6.5', 'requires_php' => '7.4'];
        $this->assertSame([], PluginSearchRules::cautions($p, '7.1.5', '8.2.10', $this->now()));
    }

    public function testEveryCaution(): void
    {
        $p = ['last_updated' => '2024-05-01 3:45pm GMT', 'tested' => '6.4.3', 'active_installs' => 900, 'requires' => '7.2', 'requires_php' => '8.3'];
        $c = PluginSearchRules::cautions($p, '7.1.5', '8.2.10', $this->now());
        $this->assertCount(5, $c);
        $this->assertStringStartsWith('not updated for 3', $c[0]);
        $this->assertSame('tested up to WordPress 6.4.3, this site runs 7.1.5', $c[1]);
        $this->assertSame('fewer than 1,000 active installs', $c[2]);
        $this->assertSame('requires WordPress 7.2, this site runs 7.1.5', $c[3]);
        $this->assertSame('requires PHP 8.3, this site runs 8.2.10', $c[4]);
    }

    public function testTestedComparesMajorVersionOnly(): void
    {
        $base = ['last_updated' => '2026-11-01', 'active_installs' => 5000];
        $this->assertSame([], PluginSearchRules::cautions($base + ['tested' => '7.1'], '7.1.5', '8.2', $this->now()));
        $this->assertCount(1, PluginSearchRules::cautions($base + ['tested' => '7.0.9'], '7.1.5', '8.2', $this->now()));
        $this->assertSame([], PluginSearchRules::cautions($base + ['tested' => ''], '7.1.5', '8.2', $this->now()), 'unknown is not a caution');
        $this->assertSame('7.1', PluginSearchRules::majorVersion('7.1.5'));
        $this->assertSame('7.0', PluginSearchRules::majorVersion('7'));
        $this->assertSame('', PluginSearchRules::majorVersion('trunk'));
    }

    public function testExactly1000InstallsAndTwelveMonthsAreFine(): void
    {
        $p = ['last_updated' => '2025-11-25 1:00am GMT', 'active_installs' => 1000];
        $this->assertSame([], PluginSearchRules::cautions($p, '7.1.5', '8.2', $this->now()));
    }

    public function testStars(): void
    {
        $this->assertSame(4.5, PluginSearchRules::stars(90));
        $this->assertSame(0.0, PluginSearchRules::stars(-3));
        $this->assertSame(5.0, PluginSearchRules::stars('100'));
    }

    public function testPlainText(): void
    {
        $html = "<h3>Title</h3><p>One &amp; two</p><script>alert(1)</script><ul><li>A</li><li>B</li></ul>";
        $this->assertSame("Title\nOne & two\nA\nB", PluginSearchRules::plainText($html, 500));
        $long = PluginSearchRules::plainText('<p>' . str_repeat('word ', 100) . '</p>', 50);
        $this->assertLessThanOrEqual(54, strlen($long));
        $this->assertStringEndsWith(' ...', $long);
    }
}
