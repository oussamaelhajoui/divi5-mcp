<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\ToolsDoc;
use PHPUnit\Framework\TestCase;

/** TOOLS.md must list exactly the tools the providers register. */
final class ToolsDocsTest extends TestCase
{
    public function testToolsMdIsUpToDate(): void
    {
        $file = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../TOOLS.md'));
        $this->assertSame(ToolsDoc::markdown(ToolsDoc::collect()), $file, 'TOOLS.md is out of date: run scripts/tools-list.php (see its first lines) and commit the result');
    }

    public function testSummaryIsTheFirstSentence(): void
    {
        $this->assertSame('Lists pages.', ToolsDoc::summary("Lists pages.  Returns ids\nand titles."));
        $this->assertSame('No full stop here', ToolsDoc::summary('No full stop here'));
        $long = ToolsDoc::summary(str_repeat('word ', 80) . '.');
        $this->assertSame(220, mb_strlen($long));
        $this->assertStringEndsWith('...', $long);
    }

    public function testMarkdownGroupsAndSortsTools(): void
    {
        $md = ToolsDoc::markdown([
            ['name' => 'zeta', 'group' => 'pages', 'risk' => 'write', 'summary' => 'Does a | b.'],
            ['name' => 'alpha', 'group' => 'pages', 'risk' => 'read', 'summary' => 'Reads.'],
            ['name' => 'install_plugin', 'group' => 'plugins', 'risk' => 'dangerous', 'summary' => 'Installs.'],
        ]);
        $this->assertStringContainsString('3 tools in 2 groups', $md);
        $this->assertStringContainsString("| `alpha` | read | Reads. |\n| `zeta` | write | Does a \\| b. |\n", $md);
        $this->assertStringContainsString('Group `plugins`, dangerous.', $md);
        $this->assertLessThan(strpos($md, '## Plugins and themes'), strpos($md, '## Pages and modules'));
    }
}
