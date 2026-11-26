<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\SupportedPlugins;
use Divi5Mcp\Tools\Providers;
use PHPUnit\Framework\TestCase;

final class WithPlugins
{
    public static function supportedPlugins(): array
    {
        return [
            ['name' => 'Zeta Forms', 'slug' => 'Zeta-Forms', 'tested' => '2.1', 'summary' => 'Reads | writes forms.', 'verified' => false],
            ['name' => 'alpha SEO', 'slug' => 'alpha-seo', 'tested' => '9.0', 'summary' => 'Sets <titles>.'],
            ['name' => 'Alpha again', 'slug' => 'alpha-seo', 'summary' => 'A second row for the same slug.'],
            ['name' => '', 'slug' => 'nameless', 'summary' => 'x'],
            ['name' => 'Bad slug', 'slug' => '../etc', 'summary' => 'x'],
            ['name' => 'No summary', 'slug' => 'no-summary'],
            'not a row',
        ];
    }
}

final class Throwing
{
    public static function supportedPlugins(): array
    {
        throw new \RuntimeException('broken provider');
    }
}

final class Without
{
}

final class SupportedPluginsTest extends TestCase
{
    private function rows(): array
    {
        return Providers::collectSupportedPlugins([Throwing::class, Without::class, WithPlugins::class]);
    }

    public function testCollectsValidRowsSortedByName(): void
    {
        $rows = $this->rows();
        $this->assertSame(['alpha SEO', 'Zeta Forms'], array_column($rows, 'name'));
        $this->assertSame(['alpha-seo', 'zeta-forms'], array_column($rows, 'slug'), 'slugs are lower case; the first row of a slug wins');
        $this->assertSame([true, false], array_column($rows, 'verified'), 'verified defaults to true');
    }

    public function testHtmlEscapesAndMarksActivePlugins(): void
    {
        $html = SupportedPlugins::html($this->rows(), ['zeta-forms']);
        $this->assertStringContainsString('Sets &lt;titles&gt;.', $html);
        $this->assertStringContainsString('<td>not active</td>', $html);
        $this->assertStringContainsString('<td>active</td>', $html);
        $this->assertStringContainsString('2.1 (' . SupportedPlugins::UNVERIFIED_NOTE . ')', $html);
        $this->assertStringNotContainsString('On this site', SupportedPlugins::html($this->rows()));
        $this->assertSame('<p>No plugin integrations are loaded.</p>', SupportedPlugins::html([]));
    }

    public function testTextAndMarkdown(): void
    {
        $this->assertSame(
            "* alpha SEO (9.0): Sets <titles>.\n* Zeta Forms (2.1 (" . SupportedPlugins::UNVERIFIED_NOTE . ')): Reads | writes forms.',
            SupportedPlugins::text($this->rows())
        );
        $markdown = SupportedPlugins::markdown($this->rows());
        $this->assertStringContainsString('| alpha SEO | 9.0 | Sets <titles>. |', $markdown);
        $this->assertStringContainsString('Reads \\| writes forms.', $markdown, 'a pipe must not break the table');
    }

    public function testActiveSlugs(): void
    {
        $this->assertSame(['wordpress-seo', 'akismet'], SupportedPlugins::activeSlugs(['wordpress-seo/wp-seo.php', 'hello.php', 'Akismet/akismet.php', 'wordpress-seo/other.php', 5]));
        $this->assertSame([], SupportedPlugins::activeSlugs(false));
    }

    public function testEveryRealProviderRowIsWellFormed(): void
    {
        foreach (Providers::collectSupportedPlugins(Providers::all()) as $row) {
            $this->assertNotSame('', $row['tested'], $row['name'] . ' must say which version it was tested with');
            $this->assertLessThanOrEqual(220, strlen($row['summary']), $row['name'] . ': keep the summary to one or two sentences');
        }
        $this->addToAssertionCount(1);
    }
}
