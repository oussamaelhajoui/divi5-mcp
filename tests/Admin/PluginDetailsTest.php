<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\PluginDetails;
use PHPUnit\Framework\TestCase;

final class PluginDetailsTest extends TestCase
{
    private const README = "# Divi 5 MCP\n\n## Changelog\n\n### 0.2.0\nSecond <b>version</b>.\nTwo lines.\n\n### 0.1.0\nFirst version.\n";

    public function testEntriesAreReadFromTheReadme(): void
    {
        $this->assertSame(['0.2.0' => "Second <b>version</b>.\nTwo lines.", '0.1.0' => 'First version.'], PluginDetails::entries(self::README));
        $this->assertSame([], PluginDetails::entries('no changelog here'));
    }

    public function testChangelogListsEveryVersionEscaped(): void
    {
        $html = PluginDetails::changelog(self::README, ['version' => '0.2.0', 'changelog' => 'ignored, the readme has it']);
        $this->assertSame('<h4>0.2.0</h4><p>Second &lt;b&gt;version&lt;/b&gt;.<br />' . "\n" . 'Two lines.</p><h4>0.1.0</h4><p>First version.</p>', $html);
    }

    public function testANewerReleaseComesFirst(): void
    {
        $html = PluginDetails::changelog(self::README, ['version' => '0.3.0', 'changelog' => 'Brand new.']);
        $this->assertStringStartsWith('<h4>0.3.0</h4><p>Brand new.</p><h4>0.2.0</h4>', $html);
        $this->assertStringContainsString('No notes for this release.', PluginDetails::changelog('', ['version' => '0.3.0', 'changelog' => '']));
        $this->assertSame('<p>No notes.</p>', PluginDetails::changelog('', null));
    }

    public function testSupportedPluginsUseOnlyTagsWordPressKeeps(): void
    {
        $html = PluginDetails::supportedPlugins([
            ['name' => 'Yoast <SEO>', 'slug' => 'wordpress-seo', 'tested' => '28.9', 'summary' => 'Per-page SEO & more.', 'verified' => true],
            ['name' => 'Gravity Forms', 'slug' => 'gravityforms', 'tested' => '3.2', 'summary' => 'Forms.', 'verified' => false],
        ]);
        $this->assertStringContainsString('<h4>Yoast &lt;SEO&gt;</h4><p><em>Tested with 28.9</em></p><p>Per-page SEO &amp; more.</p>', $html);
        $this->assertStringContainsString('<em>Tested with 3.2, not yet run against the plugin itself</em>', $html);
        $this->assertSame('', strip_tags($html, '<p><h4><em>') === $html ? '' : 'other tags found');
        $this->assertStringNotContainsString('<table', $html);
    }

    public function testDescriptionInstallationAndScreenshots(): void
    {
        $this->assertStringContainsString('<h3>What it can do</h3><ul><li>', PluginDetails::description());
        $install = PluginDetails::installation('https://site.test/wp-json/divi5-mcp/v1/mcp?a=1&b=2');
        $this->assertStringContainsString('<code>https://site.test/wp-json/divi5-mcp/v1/mcp?a=1&amp;b=2</code>', $install);
        $shots = PluginDetails::screenshots([['url' => 'https://site.test/a.jpg', 'caption' => 'Connect "an app"']]);
        $this->assertSame('<ol><li><a href="https://site.test/a.jpg"><img src="https://site.test/a.jpg" alt="Connect &quot;an app&quot;"></a><p>Connect &quot;an app&quot;</p></li></ol>', $shots);
    }

    public function testTheRealReadmeHasEveryVersion(): void
    {
        $entries = PluginDetails::entries((string) file_get_contents(__DIR__ . '/../../divi5-mcp/readme.md'));
        $this->assertGreaterThanOrEqual(24, count($entries));
        $this->assertArrayHasKey('0.1.0', $entries);
    }
}
