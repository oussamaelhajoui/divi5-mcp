<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\Validator;
use PHPUnit\Framework\TestCase;

/** The validator over the stored markup of two real pages of the live site (copied byte-exact from its database). */
final class RealPagesTest extends TestCase
{
    private function validate(string $file)
    {
        $content = file_get_contents(__DIR__ . '/../fixtures/' . $file);
        $this->assertIsString($content);
        $names = ['divi/section', 'divi/row', 'divi/column', 'divi/text', 'divi/divider', 'divi/signup', 'divi/fullwidth-header', 'divi/button'];
        $catalog = new ArrayCatalog(array_fill_keys($names, []));
        return Validator::validate(Layout::fromContent($content)->roots(), $catalog);
    }

    /** @return string[] */
    private function scheme(array $messages): array
    {
        return array_values(array_filter($messages, static function (string $m): bool {
            return strpos($m, 'text colour scheme') !== false;
        }));
    }

    public function testTheGoodPageHasNoContrastWarnings(): void
    {
        $result = $this->validate('post_2591.content.txt');

        $this->assertSame([], $result->errors);
        $this->assertSame([], $this->scheme($result->warnings));
    }

    public function testTheUglyPageIsCaughtOnAllThreeFailures(): void
    {
        $result = $this->validate('post_2630.content.txt');

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('fullwidth modules only work inside a fullwidth section', $result->errors[0]);

        $schemes = $this->scheme($result->warnings);
        $this->assertCount(2, $schemes, implode("\n", $schemes));
        $joined = implode("\n", $schemes);
        // "dark" on a page with no background: white text on white.
        $this->assertStringContainsString('"dark" means LIGHT text', $joined);
        $this->assertStringContainsString('white', $joined);
        // "light" on the dark photo of the hero.
        $this->assertStringContainsString('"light" means DARK text', $joined);
        $this->assertStringContainsString('#14213d', $joined);
    }
}
