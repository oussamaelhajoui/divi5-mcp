<?php
namespace Divi5Mcp\Tests\Media;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Media\SvgSupportRules;
use PHPUnit\Framework\TestCase;

final class SvgSupportRulesTest extends TestCase
{
    const ROLES = ['administrator', 'editor', 'author', 'contributor', 'subscriber'];

    /** The option as SVG Support 2.6.4 stores it on a fresh install. */
    const FRESH = ['sanitize_svg_front_end' => 'on', 'restrict' => ['administrator'], 'sanitize_on_upload_roles' => []];

    public function testReadsTheOptionAsThePluginDoes(): void
    {
        $values = SvgSupportRules::fromOption(self::FRESH);
        $this->assertSame(['administrator'], $values['upload_roles']);
        $this->assertSame([], $values['unsanitized_upload_roles']);
        $this->assertTrue($values['sanitize_front_end']);
        $this->assertFalse($values['minify']);
        $this->assertFalse($values['advanced_mode']);
        $this->assertSame('', $values['css_target_class']);
        $this->assertSame(SvgSupportRules::keys(), array_keys($values));

        // What its settings screen saves when everything is unchecked and no role is picked.
        $empty = SvgSupportRules::fromOption(['css_target' => '', 'sanitize_svg_front_end' => false, 'sanitize_on_upload_roles' => ['none'], 'restrict' => ['none']]);
        $this->assertSame([], $empty['upload_roles']);
        $this->assertSame([], $empty['unsanitized_upload_roles']);
        $this->assertFalse($empty['sanitize_front_end']);

        $full = SvgSupportRules::fromOption(['restrict' => ['editor', 'administrator'], 'sanitize_on_upload_roles' => ['administrator'], 'sanitize_svg_front_end' => 'on', 'minify_svg' => 'on', 'advanced_mode' => 'on', 'css_target' => 'inline-me', 'skip_nested_svg' => '1', 'force_inline_svg' => 'on', 'del_plugin_data' => 'on']);
        $this->assertSame(['administrator', 'editor'], $full['upload_roles']);
        $this->assertSame(['administrator'], $full['unsanitized_upload_roles']);
        $this->assertTrue($full['minify'] && $full['advanced_mode'] && $full['skip_nested_svg'] && $full['force_inline_svg'] && $full['delete_data_on_uninstall']);
        $this->assertSame('inline-me', $full['css_target_class']);

        foreach ([null, false, 'broken', []] as $bad) {
            $this->assertSame([], SvgSupportRules::fromOption($bad)['upload_roles']);
        }
    }

    public function testFormPostAndSanitizeRoundTrip(): void
    {
        $values = SvgSupportRules::fromOption(self::FRESH);
        $post = SvgSupportRules::formPost($values);
        $this->assertSame(['restrict' => ['administrator'], 'sanitize_svg_front_end' => 'on', 'css_target' => ''], $post);
        $stored = SvgSupportRules::sanitizeLikePlugin($post);
        $this->assertSame(['none'], $stored['sanitize_on_upload_roles'], 'an empty role picker is stored as ["none"]');
        $this->assertSame($values, SvgSupportRules::fromOption($stored));

        $changed = array_merge($values, ['upload_roles' => [], 'sanitize_front_end' => false, 'minify' => true, 'skip_nested_svg' => true, 'css_target_class' => 'my-svg', 'advanced_mode' => true]);
        $stored = SvgSupportRules::sanitizeLikePlugin(SvgSupportRules::formPost($changed));
        $this->assertSame(['none'], $stored['restrict']);
        $this->assertFalse($stored['sanitize_svg_front_end']);
        $this->assertSame('on', $stored['minify_svg']);
        $this->assertSame('1', $stored['skip_nested_svg']);
        $this->assertSame('on', $stored['advanced_mode']);
        $this->assertArrayNotHasKey('force_inline_svg', $stored);
        $this->assertSame($changed, SvgSupportRules::fromOption($stored));
    }

    public function testValidate(): void
    {
        $this->assertSame(
            ['upload_roles' => ['administrator', 'editor'], 'minify' => true, 'advanced_mode' => false, 'css_target_class' => 'style-svg', 'unsanitized_upload_roles' => []],
            SvgSupportRules::validate(['upload_roles' => ['editor', 'administrator', 'editor'], 'minify' => true, 'advanced_mode' => 'false', 'css_target_class' => 'style-svg', 'unsanitized_upload_roles' => []], self::ROLES)
        );
        $this->assertSame(['css_target_class' => ''], SvgSupportRules::validate((object) ['css_target_class' => ''], self::ROLES));
    }

    public function invalid(): array
    {
        return [
            'nothing' => [[]],
            'not an object' => ['minify'],
            'unknown key' => [['sanitize_svg' => false]],
            'plugin key instead of tool key' => [['restrict' => ['administrator']]],
            'bool as number' => [['minify' => 1]],
            'bool as yes' => [['sanitize_front_end' => 'yes']],
            'roles as string' => [['upload_roles' => 'administrator']],
            'roles as map' => [['upload_roles' => ['a' => 'administrator']]],
            'unknown role' => [['upload_roles' => ['superuser']]],
            'none marker' => [['unsanitized_upload_roles' => ['none']]],
            'role not a string' => [['upload_roles' => [1]]],
            'class with dot' => [['css_target_class' => '.style-svg']],
            'class with space' => [['css_target_class' => 'a b']],
            'class with markup' => [['css_target_class' => '"><script>']],
            'class too long' => [['css_target_class' => str_repeat('a', 65)]],
            'class not a string' => [['css_target_class' => true]],
        ];
    }

    /** @dataProvider invalid */
    public function testValidateRefuses($changes): void
    {
        $this->expectException(ToolException::class);
        SvgSupportRules::validate($changes, self::ROLES);
    }

    public function testWeakeningIsOnlyTheUnsafeDirection(): void
    {
        $safe = SvgSupportRules::fromOption(self::FRESH);
        $this->assertSame([], SvgSupportRules::weakening($safe, ['minify' => true, 'advanced_mode' => true, 'force_inline_svg' => true]));
        $this->assertSame([], SvgSupportRules::weakening($safe, ['upload_roles' => ['administrator'], 'unsanitized_upload_roles' => [], 'sanitize_front_end' => true]));
        $this->assertSame([], SvgSupportRules::weakening($safe, ['upload_roles' => []]), 'nobody may upload is safe');

        $this->assertSame(['unsanitized_upload_roles'], array_keys(SvgSupportRules::weakening($safe, ['unsanitized_upload_roles' => ['administrator']])), 'also for administrators: sanitising off is the risk');
        $this->assertSame(['upload_roles'], array_keys(SvgSupportRules::weakening($safe, ['upload_roles' => ['administrator', 'editor']])));
        $this->assertSame(['sanitize_front_end'], array_keys(SvgSupportRules::weakening($safe, ['sanitize_front_end' => false])));
        $all = SvgSupportRules::weakening($safe, ['unsanitized_upload_roles' => ['editor'], 'upload_roles' => ['author'], 'sanitize_front_end' => false, 'minify' => true]);
        $this->assertSame(['unsanitized_upload_roles', 'upload_roles', 'sanitize_front_end'], array_keys($all));
        $this->assertStringContainsString('editor', $all['unsanitized_upload_roles']);

        // Making a weak state safer, or keeping it as weak as it is, needs no confirmation.
        $weak = array_merge($safe, ['upload_roles' => ['administrator', 'editor'], 'unsanitized_upload_roles' => ['editor'], 'sanitize_front_end' => false]);
        $this->assertSame([], SvgSupportRules::weakening($weak, ['upload_roles' => ['administrator'], 'unsanitized_upload_roles' => [], 'sanitize_front_end' => true]));
        $this->assertSame([], SvgSupportRules::weakening($weak, ['upload_roles' => ['editor'], 'unsanitized_upload_roles' => ['editor'], 'sanitize_front_end' => false]));
        $this->assertSame(['upload_roles'], array_keys(SvgSupportRules::weakening($weak, ['upload_roles' => ['administrator', 'editor', 'author']])));
    }

    public function testWeakNowAndDescribe(): void
    {
        $safe = SvgSupportRules::fromOption(self::FRESH);
        $this->assertSame([], SvgSupportRules::weakNow($safe));
        $weak = array_merge($safe, ['upload_roles' => ['administrator', 'author'], 'unsanitized_upload_roles' => ['author'], 'sanitize_front_end' => false, 'advanced_mode' => true, 'force_inline_svg' => true]);
        $this->assertCount(4, SvgSupportRules::weakNow($weak));
        // Front-end sanitising only matters when SVGs are rendered inline.
        $this->assertSame([], SvgSupportRules::weakNow(array_merge($safe, ['sanitize_front_end' => false])));

        $described = SvgSupportRules::describe($safe);
        $this->assertSame(SvgSupportRules::keys(), array_keys($described));
        $this->assertSame(['administrator'], $described['upload_roles']['recommended']);
        $this->assertSame([], $described['unsanitized_upload_roles']['recommended']);
        $this->assertTrue($described['sanitize_front_end']['weakening_needs_confirmation']);
        $this->assertFalse($described['minify']['weakening_needs_confirmation']);
    }

    public function testDiffAndHash(): void
    {
        $safe = SvgSupportRules::fromOption(self::FRESH);
        $this->assertSame(['minify' => ['from' => false, 'to' => true]], SvgSupportRules::diff($safe, ['minify' => true, 'upload_roles' => ['administrator']]));
        $this->assertSame(SvgSupportRules::hash($safe), SvgSupportRules::hash(array_reverse($safe, true)));
        $this->assertNotSame(SvgSupportRules::hash($safe), SvgSupportRules::hash(array_merge($safe, ['minify' => true])));
    }
}
