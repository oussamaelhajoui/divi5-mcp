<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\Effects;
use Divi5Mcp\Tools\VariableTools;
use PHPUnit\Framework\TestCase;

final class EffectsTest extends TestCase
{
    /** Paths as real pages name them: element.(decoration|advanced).group (findings 05; e.g. module.decoration.spacing). */
    const PATH = '/^(module|image)\.(decoration|advanced)\.(animation|scroll|sticky|transform|boxShadow|border|dividers)$/';

    public function testEveryRecipeIsValidJsonWithAPathFollowingTheNaming(): void
    {
        $this->assertGreaterThanOrEqual(8, count(Effects::names()));
        foreach (Effects::names() as $name) {
            $recipe = Effects::get($name);
            $this->assertNotNull($recipe);
            $this->assertMatchesRegularExpression(self::PATH, $recipe['path'], $name);
            $json = json_encode($recipe['example']);
            $this->assertIsString($json, $name);
            $decoded = json_decode((string) $json, true);
            $this->assertIsArray($decoded, $name);
            // the example sits exactly at the path, inside a breakpoint (desktop) and a state (value or hover)
            $cur = $decoded;
            foreach (explode('.', $recipe['path']) as $key) {
                $this->assertArrayHasKey($key, $cur, $name);
                $cur = $cur[$key];
            }
            if ($recipe['path'] === 'module.advanced.dividers') {
                $cur = reset($cur);
            }
            $this->assertArrayHasKey('desktop', $cur, $name);
            $this->assertTrue(isset($cur['desktop']['value']) || isset($cur['desktop']['hover']), $name);
            $this->assertSame(Effects::STATUS, $recipe['status']);
            $this->assertIsString(json_encode($recipe['allowed']));
        }
        $this->assertNull(Effects::get('nope'));
        $this->assertSame('image.decoration.boxShadow', Effects::get('image_shadow')['path']);
    }

    public function testGuideSectionIsCompact(): void
    {
        $this->assertLessThanOrEqual(1500, strlen(VariableTools::GUIDE_TEXT));
        $this->assertStringContainsString('get_effect_recipe', VariableTools::GUIDE_TEXT);
    }
}
