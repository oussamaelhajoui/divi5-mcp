<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\HealthCheck;
use Divi5Mcp\Admin\Previews;
use PHPUnit\Framework\TestCase;

final class PluginPreviewsTest extends TestCase
{
    public function testInstallPreviewShowsDirectoryFacts(): void
    {
        $p = Previews::pluginInstall('hello-dolly', [
            'name' => 'Hello Dolly', 'version' => '1.7.2', 'author' => 'Matt', 'active_installs' => 100000,
            'last_updated' => '2024-01-01', 'tested' => '6.5', 'requires' => '4.6', 'requires_php' => '',
        ]);
        $this->assertSame('Install the plugin "Hello Dolly" 1.7.2 by Matt from the WordPress.org directory (slug "hello-dolly"). It is NOT activated.', $p['summary']);
        $this->assertSame(100000, $p['details']['active_installs']);
        $this->assertSame('6.5', $p['details']['tested_up_to']);
        $this->assertSame('https://wordpress.org/plugins/hello-dolly/', $p['details']['source']);
    }

    public function testActivatePreviewExplainsRecovery(): void
    {
        $p = Previews::pluginActivate('Foo', '1.0', 'foo/foo.php');
        $all = implode("\n", $p['warnings']);
        $this->assertStringContainsString('take the whole site down', $all);
        $this->assertStringContainsString('wp-content/plugins/foo', $all);
        $this->assertStringContainsString('deactivated again automatically', $all);
    }

    public function testDestructivePreviewsSayWhatCannotBeUndone(): void
    {
        $this->assertStringContainsString('no automatic rollback', Previews::pluginUpdate('Foo', '1.0', '2.0', 'foo/foo.php')['cannot_be_undone']);
        $this->assertStringContainsString('permanently delete', Previews::pluginDelete('Foo', '1.0', 'foo/foo.php')['cannot_be_undone']);
        $this->assertStringContainsString('shortcodes', implode(' ', Previews::pluginDeactivate('Foo', '1.0', 'foo/foo.php')['warnings']));
    }

    public function testHealthVerdict(): void
    {
        $ok = HealthCheck::verdict([['url' => 'h', 'status' => 301], ['url' => 'r', 'status' => 405], ['url' => 'l', 'status' => 200, 'expect' => 200]]);
        $this->assertTrue($ok['healthy']);
        $this->assertSame([], $ok['notes']);
        $bad = HealthCheck::verdict([['url' => 'h', 'status' => 500], ['url' => 'r', 'error' => 'timeout']]);
        $this->assertFalse($bad['healthy']);
        $this->assertSame(['h answered HTTP 500', 'r gave no answer (timeout)'], $bad['failed'], 'no answer counts as a failure');
        $moved = HealthCheck::verdict([['url' => 'l', 'status' => 404, 'expect' => 200]]);
        $this->assertTrue($moved['healthy']);
        $this->assertStringContainsString('instead of 200', $moved['notes'][0]);
        $this->assertFalse(HealthCheck::verdict([['url' => 'l', 'status' => 503, 'expect' => 200]])['healthy']);
    }
}
