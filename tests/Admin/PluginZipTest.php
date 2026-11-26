<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\PluginZip;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class PluginZipTest extends TestCase
{
    const NAME = 'Divi 5 MCP';

    /** @var string[] */
    private $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function main(string $version = '9.9.9', string $name = self::NAME): string
    {
        return "<?php\n/**\n * Plugin Name: " . $name . "\n * Version: " . $version . "\n */\n";
    }

    /** @param array<string, string> $entries name => content (a name ending in / is a folder) */
    private function zip(array $entries): string
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive is not available');
        }
        $path = tempnam(sys_get_temp_dir(), 'pz') . '.zip';
        $this->files[] = $path;
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            if (substr($name, -1) === '/') {
                $zip->addEmptyDir(rtrim($name, '/'));
            } else {
                $zip->addFromString($name, $content);
            }
        }
        $zip->close();
        return $path;
    }

    private function refused(callable $fn, string $needle): void
    {
        try {
            $fn();
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testAValidZip(): void
    {
        $path = $this->zip(['divi5-mcp/' => '', 'divi5-mcp/divi5-mcp.php' => $this->main(), 'divi5-mcp/src/A.php' => '<?php', 'divi5-mcp/readme.txt' => 'x']);
        $r = PluginZip::inspect($path, self::NAME, '0.9.0', false);
        $this->assertSame('9.9.9', $r['version']);
        $this->assertSame(3, $r['files']);
        $this->assertSame(['divi5-mcp.php', 'readme.txt', 'src/'], $r['top_level']);
        $this->assertSame(hash_file('sha256', $path), $r['sha256']);
    }

    public function testPathTraversalAndAbsolutePaths(): void
    {
        foreach (['divi5-mcp/../evil.php', '../divi5-mcp/x.php', '/etc/passwd', 'C:/x.php', 'divi5-mcp/./x.php', 'divi5-mcp//x.php', 'divi5-mcp\\..\\x.php'] as $bad) {
            $this->refused(function () use ($bad) {
                PluginZip::entryPath($bad);
            }, 'refused');
        }
        $this->assertSame('divi5-mcp/src/x.php', PluginZip::entryPath('divi5-mcp\\src\\x.php'));
    }

    public function testWrongTopFolderNameAndMissingMain(): void
    {
        $this->refused(function () {
            PluginZip::checkEntries([['name' => 'other/divi5-mcp.php', 'size' => 1, 'mode' => 0]]);
        }, 'single top-level folder');
        $this->refused(function () {
            PluginZip::checkEntries([['name' => 'divi5-mcp/x.php', 'size' => 1, 'mode' => 0]]);
        }, 'no divi5-mcp/divi5-mcp.php');
        $path = $this->zip(['divi5-mcp/divi5-mcp.php' => $this->main('9.9.9', 'Another Plugin')]);
        $this->refused(function () use ($path) {
            PluginZip::inspect($path, self::NAME, '0.9.0', false);
        }, 'not this plugin');
        $noVersion = $this->zip(['divi5-mcp/divi5-mcp.php' => "<?php\n/**\n * Plugin Name: Divi 5 MCP\n */\n"]);
        $this->refused(function () use ($noVersion) {
            PluginZip::inspect($noVersion, self::NAME, '0.9.0', false);
        }, 'valid Version');
    }

    public function testExtensionsSymlinksAndDuplicates(): void
    {
        $main = ['name' => 'divi5-mcp/divi5-mcp.php', 'size' => 10, 'mode' => 0100644];
        foreach (['divi5-mcp/run.sh', 'divi5-mcp/.htaccess', 'divi5-mcp/x.phar', 'divi5-mcp/LICENSE', 'divi5-mcp/a.php.exe'] as $bad) {
            $this->refused(function () use ($main, $bad) {
                PluginZip::checkEntries([$main, ['name' => $bad, 'size' => 1, 'mode' => 0]]);
            }, 'only these file types');
        }
        $this->refused(function () use ($main) {
            PluginZip::checkEntries([$main, ['name' => 'divi5-mcp/link.php', 'size' => 1, 'mode' => 0120777]]);
        }, 'symbolic link');
        $this->refused(function () use ($main) {
            PluginZip::checkEntries([$main, $main]);
        }, 'twice');
        $ok = PluginZip::checkEntries([$main, ['name' => 'divi5-mcp/img/a.WEBP', 'size' => 1, 'mode' => 0]]);
        $this->assertSame(2, $ok['files']);
    }

    public function testBombLimits(): void
    {
        $main = ['name' => 'divi5-mcp/divi5-mcp.php', 'size' => 10, 'mode' => 0];
        $this->refused(function () use ($main) {
            PluginZip::checkEntries([$main, ['name' => 'divi5-mcp/big.txt', 'size' => PluginZip::MAX_UNCOMPRESSED, 'mode' => 0]]);
        }, 'zip-bomb');
        $many = [$main];
        for ($i = 0; $i < PluginZip::MAX_FILES; $i++) {
            $many[] = ['name' => 'divi5-mcp/f' . $i . '.txt', 'size' => 1, 'mode' => 0];
        }
        $this->refused(function () use ($many) {
            PluginZip::checkEntries($many);
        }, 'at most 2000');
    }

    public function testDowngradeNeedsPermission(): void
    {
        $this->refused(function () {
            PluginZip::versionCheck('0.9.0', '0.8.0', false);
        }, 'allow_downgrade');
        PluginZip::versionCheck('0.9.0', '0.8.0', true);
        PluginZip::versionCheck('0.9.0', '0.9.0', false);
        PluginZip::versionCheck('0.9.0', '1.0.0-beta.1', false);
        $this->refused(function () {
            PluginZip::versionCheck('0.9.0', 'latest', false);
        }, 'valid Version');
        $this->assertSame(['name' => 'Divi 5 MCP', 'version' => '9.9.9'], PluginZip::header($this->main()));
    }
}
