<?php
namespace Divi5Mcp\Tests\Admin;

use PHPUnit\Framework\TestCase;

/** CHANGELOG.md (for GitHub) and the changelog in readme.md (shipped inside the plugin) must hold the same notes for every version. */
final class ChangelogDocsTest extends TestCase
{
    /** @return array<string, string> version => notes */
    private function readmeTxt(): array
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../divi5-mcp/readme.md'));
        $log = substr($text, (int) strpos($text, '## Changelog'));
        preg_match_all('/^### ([0-9.]+)\n(.*?)(?=\n### [0-9.]+\n|\z)/ms', $log, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $entry) {
            $out[$entry[1]] = trim($entry[2]);
        }
        return $out;
    }

    /** @return array<string, string> version => notes */
    private function changelogMd(): array
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../CHANGELOG.md'));
        preg_match_all('/^## ([0-9.]+) - \d{4}-\d{2}-\d{2}\n(.*?)(?=\n## |\z)/ms', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $entry) {
            $out[$entry[1]] = trim($entry[2]);
        }
        return $out;
    }

    public function testBothFilesHoldTheSameVersionsAndNotes(): void
    {
        $txt = $this->readmeTxt();
        $md = $this->changelogMd();
        $this->assertNotEmpty($txt);
        $this->assertSame(array_keys($txt), array_keys($md), 'CHANGELOG.md and readme.md list the same versions in the same order');
        foreach ($txt as $version => $notes) {
            $this->assertSame($notes, $md[$version], 'the notes of ' . $version . ' differ between CHANGELOG.md and readme.md');
        }
    }

    public function testTheCurrentVersionHasAnEntry(): void
    {
        $main = (string) file_get_contents(__DIR__ . '/../../divi5-mcp/divi5-mcp.php');
        $this->assertSame(1, preg_match("/define\\('DIVI5_MCP_VERSION', '([0-9.]+)'\\)/", $main, $m));
        $this->assertArrayHasKey($m[1], $this->changelogMd(), 'add ' . $m[1] . ' to CHANGELOG.md and readme.md');
        $this->assertSame($m[1], array_key_first($this->changelogMd()), 'the newest entry is the current version');
    }
}
