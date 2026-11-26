<?php
namespace Divi5Mcp\Tests\Tools;

use Divi5Mcp\Tools\Cookbook;
use PHPUnit\Framework\TestCase;

final class CookbookTest extends TestCase
{
    public function testEverySnippetIsValidJson(): void
    {
        foreach (Cookbook::SNIPPETS as $key => $entry) {
            $json = $entry[1];
            if (strpos($json, '$variable(') === 0) {
                $json = substr($json, strlen('$variable('), -2);
            }
            $this->assertNotNull(json_decode($json), $key);
        }
    }

    public function testTextMentionsTheKeyPaths(): void
    {
        $text = Cookbook::text();
        foreach (['flexColumnStructure', 'module.advanced.type.desktop.value', 'flexType', 'get_module_schema -> fields', 'button.decoration.'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $this->assertLessThan(6000, strlen($text));
    }
}
