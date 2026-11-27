<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\SupportedPlugins;
use Divi5Mcp\Tools\Providers;
use PHPUnit\Framework\TestCase;

/** The README and the plugin's readme.txt must list every plugin the providers declare, with the tested version. */
final class SupportedPluginsDocsTest extends TestCase
{
    public function testReadmeNamesEveryPluginAndVersion(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../../README.md');
        foreach (Providers::collectSupportedPlugins(Providers::all()) as $row) {
            $this->assertStringContainsString('| ' . $row['name'] . ' | ' . $row['tested'] . ' |', $readme, 'README.md: the row for ' . $row['name'] . ' is missing or names another version');
        }
    }

    public function testReadmeTxtHoldsTheGeneratedList(): void
    {
        $readme = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../divi5-mcp/readme.txt'));
        $list = SupportedPlugins::text(Providers::collectSupportedPlugins(Providers::all()));
        $this->assertStringContainsString($list, $readme, 'readme.txt: paste the output of scripts/supported-plugins.php text under "Supported plugins"');
    }
}
