<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Design\ModuleChooser;
use Divi5Mcp\Design\ModuleStarter;
use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\DeliveryCheck;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Layout\ModuleClone;
use Divi5Mcp\Layout\ModuleDefinition;
use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\ModuleRelations;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\TextExtractor;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Layout\Values;
use Divi5Mcp\Perf\LayoutHints;
use Divi5Mcp\Seo\PageFacts;
use Divi5Mcp\Translate\PageStrings;
use PHPUnit\Framework\TestCase;

/**
 * Divi modules of another plugin (an invented "acme" set) are treated like divi/* modules; an ordinary block of
 * another plugin (other/box) is not.
 */
final class ThirdPartyModulesTest extends TestCase
{
    private const PAGE = '<!-- wp:divi/placeholder -->'
        . '<!-- wp:divi/section {"builderVersion":"5.18.2"} -->'
        . '<!-- wp:divi/row {"acmeGlow":{"innerContent":{"desktop":{"value":"soft"}}},"zeta":1,"builderVersion":"5.18.2"} -->'
        . '<!-- wp:divi/column {"builderVersion":"5.18.2"} -->'
        . '<!-- wp:acme/gallery {"title":{"innerContent":{"desktop":{"value":"Our work"}}},"unknownKey":{"b":2,"a":1}} -->'
        . '<!-- wp:acme/gallery-item {"title":{"innerContent":{"desktop":{"value":"First picture"}}}} /-->'
        . '<!-- wp:acme/gallery-note {"body":{"innerContent":{"desktop":{"value":"A note between pictures"}}}} /-->'
        . '<!-- /wp:acme/gallery -->'
        . '<!-- wp:other/box {"text":"plain block"} --><div class="box">Box text</div><!-- /wp:other/box -->'
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->'
        . '<!-- /wp:divi/placeholder -->';

    protected function setUp(): void
    {
        ModuleNames::reset();
        ModuleNames::register(['acme/gallery', 'acme/gallery-item', 'acme/gallery-note', 'acme/old-item', 'acme/banner']);
    }

    protected function tearDown(): void
    {
        ModuleNames::reset();
        Validator::useModuleNotes(null);
    }

    private function catalog(): ArrayCatalog
    {
        return new ArrayCatalog([
            'divi/section' => [], 'divi/row' => ['module'], 'divi/column' => [], 'divi/text' => ['content', 'module'],
            'acme/gallery' => ['module', 'title'], 'acme/gallery-item' => ['module', 'title'], 'acme/gallery-note' => ['module', 'body'],
            'acme/old-item' => ['module'], 'acme/banner' => ['module', 'title'],
        ], [], ['acme/gallery' => ['acme/gallery-item', 'acme/gallery-note', 'acme/old-item']]);
    }

    private function block(string $name, array $children = [], ?array $attrs = null): Node
    {
        return Node::block($name, $attrs === null ? null : Values::toObject($attrs), $children);
    }

    /** @param Node[] $modules */
    private function page(array $modules): array
    {
        return [$this->block('divi/section', [$this->block('divi/row', [$this->block('divi/column', $modules)])])];
    }

    public function testOnlyDiviNamesAreModulesWithoutAResolver(): void
    {
        ModuleNames::reset();
        $this->assertTrue(ModuleNames::isModule('divi/text'));
        $this->assertFalse(ModuleNames::isModule('acme/gallery'));
        $this->assertFalse(ModuleNames::isModule(''));
        $this->assertFalse(ModuleNames::isModule(null));
        $this->assertFalse(ModuleNames::isThirdParty('divi/text'));
    }

    public function testTheResolverIsAskedOncePerNameAndUnknownAnswersAreNotRemembered(): void
    {
        ModuleNames::reset();
        $calls = [];
        $ready = false;
        ModuleNames::useResolver(static function (string $name) use (&$calls, &$ready): ?bool {
            $calls[] = $name;
            return $ready ? $name === 'acme/gallery' : null;
        });
        $this->assertFalse(ModuleNames::isModule('acme/gallery'), 'not known yet');
        $ready = true;
        $this->assertTrue(ModuleNames::isModule('acme/gallery'));
        $this->assertTrue(ModuleNames::isThirdParty('acme/gallery'));
        $this->assertTrue(ModuleNames::isModule('acme/gallery'));
        $this->assertFalse(ModuleNames::isModule('other/box'));
        $this->assertFalse(ModuleNames::isModule('other/box'));
        $this->assertSame(['acme/gallery', 'acme/gallery', 'other/box'], $calls);
        ModuleNames::isModule('divi/text');
        $this->assertCount(3, $calls, 'divi/ names never reach the resolver');
    }

    public function testAThrowingResolverCountsAsNotAModule(): void
    {
        ModuleNames::reset();
        ModuleNames::useResolver(static function (): bool {
            throw new \RuntimeException('boom');
        });
        $this->assertFalse(ModuleNames::isModule('acme/gallery'));
    }

    public function testNamespaceOf(): void
    {
        $this->assertSame('acme', ModuleNames::namespaceOf('acme/gallery'));
        $this->assertSame('', ModuleNames::namespaceOf('gallery'));
    }

    public function testDiviMarksItsModulesAndAnOrdinaryBlockHasNoMark(): void
    {
        $this->assertTrue(ModuleDefinition::isDiviModule('divi/anything', []));
        $this->assertTrue(ModuleDefinition::isDiviModule('acme/gallery', [], '/plugins/acme/modules/gallery'), 'Divi keeps its metadata folder');
        $this->assertTrue(ModuleDefinition::isDiviModule('acme/gallery', ['moduleIcon' => 'divi/module', 'titles' => 'Galleries']), 'register_module defaults');
        $this->assertTrue(ModuleDefinition::isDiviModule('acme/gallery', ['moduleClassName' => 'acme_gallery', 'd4Shortcode' => '']));
        $this->assertFalse(ModuleDefinition::isDiviModule('other/box', ['title' => 'Box', 'category' => 'widgets', 'attributes' => ['text' => ['type' => 'string']]]));
        $this->assertFalse(ModuleDefinition::isDiviModule('other/box', ['title' => 'Box'], ''));
        $this->assertFalse(ModuleDefinition::isDiviModule('other/box', ['moduleIcon' => 'x']), 'one loose property is not enough');
    }

    public function testFactsOfADefinition(): void
    {
        $facts = ModuleDefinition::facts([
            'title' => 'Gallery', 'category' => 'module', 'childModuleName' => 'acme/gallery-item',
            'childrenName' => ['acme/gallery-item', 'acme/gallery-note', 'acme/gallery-item', ''],
            'attributes' => ['module' => [], 'title' => []],
            'customCssFields' => ['frame' => ['label' => 'Frame', 'subName' => 'frame'], 'caption' => []],
        ]);
        $this->assertSame('Gallery', $facts['title']);
        $this->assertFalse($facts['is_child']);
        $this->assertSame(['acme/gallery-item', 'acme/gallery-note'], $facts['children']);
        $this->assertSame('acme/gallery-item', $facts['preferred_child']);
        $this->assertSame(['module', 'title'], $facts['attribute_keys']);
        $this->assertSame([['field' => 'frame', 'label' => 'Frame'], ['field' => 'caption', 'label' => '']], $facts['custom_css_fields']);

        $child = ModuleDefinition::facts(['category' => 'child-module', 'parentsName' => ['acme/gallery']]);
        $this->assertTrue($child['is_child']);
        $this->assertSame(['acme/gallery'], $child['parents']);
        $this->assertNull($child['preferred_child']);

        $only = ModuleDefinition::facts(['childModuleName' => 'acme/gallery-item']);
        $this->assertSame(['acme/gallery-item'], $only['children'], 'childModuleName alone names the child');
        $this->assertSame([], ModuleDefinition::facts([])['children']);
    }

    public function testRelationsWithSeveralChildTypesAndAChildSharedByParents(): void
    {
        $relations = ModuleRelations::compute([
            'acme/gallery' => ['category' => 'module', 'children' => ['acme/gallery-item', 'acme/gallery-note', 'acme/shared-item']],
            'acme/wall' => ['category' => 'module', 'children' => ['acme/wall-item', 'acme/shared-item']],
            'acme/gallery-item' => ['category' => 'child-module'],
            'acme/gallery-note' => ['category' => 'child-module'],
            'acme/wall-item' => ['category' => 'child-module'],
            'acme/shared-item' => ['category' => 'child-module'],
        ]);
        $this->assertSame(['acme/gallery-item', 'acme/gallery-note', 'acme/shared-item'], $relations['items']['acme/gallery']);
        $this->assertSame(['acme/gallery', 'acme/wall'], $relations['containers']['acme/shared-item']);
        $this->assertSame(['acme/gallery'], $relations['containers']['acme/gallery-note']);
    }

    public function testAttributesOfAThirdPartyModuleCanBeChangedAndUnknownOnesSurviveByteForByte(): void
    {
        $layout = Layout::fromContent(self::PAGE);
        $this->assertSame(self::PAGE, $layout->toContent(), 'round trip');
        $layout->updateAttrs('0.0.0.0', ['title' => ['innerContent' => ['desktop' => ['value' => 'New title']]]]);
        $layout->updateAttrs('0.0.0.0.1', ['body' => ['innerContent' => ['desktop' => ['value' => 'Changed note']]]]);
        $layout->updateAttrs('0.0', ['module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => 'Row']]]]]);
        $content = $layout->toContent();
        $this->assertStringContainsString('"title":{"innerContent":{"desktop":{"value":"New title"}}},"unknownKey":{"b":2,"a":1}}', $content);
        $this->assertStringContainsString('<!-- wp:divi/row {"acmeGlow":{"innerContent":{"desktop":{"value":"soft"}}},"zeta":1,"builderVersion":"5.18.2","module":', $content);
        $this->assertStringContainsString('Changed note', $content);
        $this->assertStringContainsString('<!-- wp:other/box {"text":"plain block"} --><div class="box">Box text</div><!-- /wp:other/box -->', $content);
    }

    public function testAnOrdinaryBlockOfAnotherPluginStaysOffLimits(): void
    {
        $layout = Layout::fromContent(self::PAGE);
        try {
            $layout->updateAttrs('0.0.0.1', ['text' => 'changed']);
            $this->fail('expected a refusal');
        } catch (LayoutException $e) {
            $this->assertStringContainsString('"other/box"', $e->getMessage());
        }
        $this->expectException(LayoutException::class);
        $layout->insert('0.0.0.1', 0, $this->block('divi/text'));
    }

    public function testChildrenOfAThirdPartyParentCanBeInsertedMovedAndDeleted(): void
    {
        $layout = Layout::fromContent(self::PAGE);
        $layout->insert('0.0.0.0', 2, $this->block('acme/gallery-item', [], ['title' => ['innerContent' => ['desktop' => ['value' => 'Second picture']]]]));
        $layout->move('0.0.0.0.2', '0.0.0.0', 0);
        $this->assertSame('acme/gallery-item', $layout->find('0.0.0.0.0')->name);
        $this->assertStringContainsString('Second picture', json_encode($layout->find('0.0.0.0.0')->attrs));
        $layout->delete('0.0.0.0.2');
        $this->assertCount(2, $layout->find('0.0.0.0')->children);
        $this->assertStringContainsString('"unknownKey":{"b":2,"a":1}', $layout->toContent());
    }

    public function testCopyKeepsUnknownAttributesAndGivesNewInteractionTargets(): void
    {
        $layout = Layout::fromContent('<!-- wp:acme/banner {"module":{"decoration":{"interactionTarget":"old-target"}},"acmeGlow":"soft"} /-->');
        $n = 0;
        $copies = ModuleClone::copy($layout->topNodes(), static function () use (&$n): string {
            return 'new-' . (++$n);
        });
        $this->assertSame(['old-target' => 'new-1'], $copies['targets']);
        $json = (string) json_encode($copies['nodes'][0]->attrs);
        $this->assertStringContainsString('"acmeGlow":"soft"', $json);
        $this->assertStringContainsString('new-1', $json, 'a third-party module gets a new interaction target like a divi module');
        $this->assertStringNotContainsString('old-target', $json);
    }

    public function testStructureRulesFromTheDefinitionApply(): void
    {
        $good = $this->page([$this->block('acme/gallery', [$this->block('acme/gallery-item'), $this->block('acme/gallery-note')])]);
        $this->assertSame([], Validator::validate($good, $this->catalog())->errors);

        $wrongChild = $this->page([$this->block('acme/gallery', [$this->block('divi/text')])]);
        $errors = Validator::validate($wrongChild, $this->catalog())->errors;
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('divi/text cannot be placed inside acme/gallery', $errors[0]);
        $this->assertStringContainsString('acme/gallery-item or acme/gallery-note', $errors[0]);
    }

    public function testAnItemOutsideItsParentIsAnError(): void
    {
        $catalog = new ArrayCatalog(
            ['divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'acme/gallery' => [], 'acme/gallery-item' => []],
            [],
            ['acme/gallery' => ['acme/gallery-item']]
        );
        $errors = Validator::validate($this->page([$this->block('acme/gallery-item')]), $catalog)->errors;
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('acme/gallery-item is an item module', $errors[0]);
    }

    public function testAMisspeltNameInAModuleNamespaceIsAnErrorButAnOrdinaryBlockIsNot(): void
    {
        $errors = Validator::validate($this->page([$this->block('acme/galery')]), $this->catalog())->errors;
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('unknown module "acme/galery"', $errors[0]);
        $this->assertStringContainsString('acme/gallery', $errors[0]);

        $result = Validator::validate($this->page([$this->block('other/box')]), $this->catalog());
        $this->assertSame([], $result->errors, 'a block of a namespace without Divi modules is not an unknown module');
    }

    public function testUnknownAttributesAreAWarningNeverAnError(): void
    {
        $roots = [$this->block('divi/section', [$this->block('divi/row', [$this->block('divi/column', [
            $this->block('acme/banner', [], ['title' => ['x' => 1], 'acmeExtra' => ['y' => 2]]),
        ])], ['module' => [], 'acmeGlow' => 'soft'])])];
        $result = Validator::validate($roots, $this->catalog());
        $this->assertSame([], $result->errors);
        $this->assertCount(2, $result->warnings);
        $this->assertStringContainsString('unknown attribute key acmeGlow', $result->warnings[0]);
        $this->assertStringContainsString('unknown attribute key acmeExtra', $result->warnings[1]);
    }

    public function testAnAttributeAPluginDeclaredOnNativeBlocksIsKnown(): void
    {
        $catalog = new ArrayCatalog(['divi/section' => [], 'divi/row' => ['module', 'acmeGlow'], 'divi/column' => []]);
        $roots = [$this->block('divi/section', [$this->block('divi/row', [$this->block('divi/column')], ['acmeGlow' => 'soft'])])];
        $result = Validator::validate($roots, $catalog);
        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
    }

    public function testTheSiteCanWarnAboutAModuleKeptForStoredLayouts(): void
    {
        Validator::useModuleNotes(static function (string $name): ?string {
            return $name === 'acme/old-item' ? 'kept for stored layouts only.' : null;
        });
        $roots = $this->page([$this->block('acme/gallery', [$this->block('acme/old-item'), $this->block('acme/gallery-item')])]);
        $result = Validator::validate($roots, $this->catalog());
        $this->assertSame([], $result->errors);
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('0.0.0.0.0 (acme/old-item): kept for stored layouts only.', $result->warnings[0]);

        Validator::useModuleNotes(static function (): string {
            throw new \RuntimeException('boom');
        });
        $this->assertSame([], Validator::validate($roots, $this->catalog())->warnings, 'a failing note callback is ignored');
    }

    public function testTextOfThirdPartyModulesIsExtractedFromInnerContent(): void
    {
        $layout = Layout::fromContent(self::PAGE);
        $texts = TextExtractor::texts($layout->roots());
        // The value of the plugin's attribute on the row follows the innerContent convention, so it counts as text too.
        $this->assertSame(['soft', 'Our work', 'First picture', 'A note between pictures', 'Box text'], $texts);

        $after = Layout::fromContent(self::PAGE);
        $after->delete('0.0.0.0.1');
        $this->assertSame(['A note between pictures'], TextExtractor::dropped($layout->roots(), $after->roots()));
    }

    public function testTranslatableStringsAndCountsIncludeThirdPartyModules(): void
    {
        $layout = Layout::fromContent(self::PAGE);
        $segments = PageStrings::segments($layout->roots());
        $this->assertContains('Our work', $segments);
        $this->assertContains('Box text', $segments);

        $hints = LayoutHints::analyze($layout->roots());
        $facts = PageFacts::fromLayout($layout);
        $this->assertSame(1, $facts->moduleCounts['acme/gallery'] ?? 0);
        $this->assertArrayNotHasKey('other/box', $facts->moduleCounts);
        $this->assertIsArray($hints);
    }

    public function testDeliveryCheckLooksInsideThirdPartyModules(): void
    {
        $roots = $this->page([$this->block('acme/banner', [], ['title' => ['innerContent' => ['desktop' => ['value' => 'Lorem ipsum dolor sit amet']]]])]);
        $rules = array_column(DeliveryCheck::check($roots), 'module');
        $this->assertContains('acme/banner', $rules, 'placeholder text inside a third-party module is found');

        ModuleNames::reset();
        $this->assertNotContains('acme/banner', array_column(DeliveryCheck::check($roots), 'module'), 'not a Divi module without the registry');
    }

    public function testTheStarterTakesTheNamedChildAndNeverALegacyOne(): void
    {
        $settings = ['childrenName' => ['acme/old-item', 'acme/gallery-item', 'acme/gallery-note']];
        $this->assertSame('acme/old-item', ModuleStarter::childModule('acme/gallery', $settings)['name'], 'first child, as before');
        $picked = ModuleStarter::childModule('acme/gallery', $settings, null, ['acme/old-item']);
        $this->assertSame('acme/gallery-item', $picked['name']);
        $this->assertSame(['acme/old-item', 'acme/gallery-note'], $picked['others']);
        $this->assertSame('acme/gallery-note', ModuleStarter::childModule('acme/gallery', $settings, 'acme/gallery-note', ['acme/old-item'])['name']);
        $this->assertSame('acme/gallery-note', ModuleStarter::childModule('acme/gallery', $settings + ['childModuleName' => 'acme/gallery-note'])['name'], 'the definition names its child');
        $this->assertSame('acme/gallery-item', ModuleStarter::childModule('acme/gallery', ['childModuleName' => 'acme/gallery-item'])['name']);
        $this->assertSame('acme/old-item', ModuleStarter::childModule('acme/gallery', ['childrenName' => ['acme/old-item']], null, ['acme/old-item'])['name'], 'the only child is used even when it is legacy');
        $this->assertSame('divi/accordion-item', ModuleStarter::childModule('divi/accordion', ['childrenName' => ['divi/accordion-item']])['name']);
    }

    public function testTheStarterBuildsAParentWithItsNamedChild(): void
    {
        $text = ['type' => 'object', 'settings' => ['innerContent' => ['groupType' => 'group-item', 'item' => ['attrName' => 'title.innerContent', 'label' => 'Title', 'component' => ['name' => 'divi/text', 'type' => 'field']]]]];
        $out = ModuleStarter::build('acme/gallery', [
            'settings' => ['title' => 'Gallery', 'childrenName' => ['acme/old-item', 'acme/gallery-item']],
            'attributes' => ['module' => ['type' => 'object'], 'title' => $text],
            'default_attrs' => [],
        ], ['items' => 2, 'avoid_children' => ['acme/old-item'], 'child_meta' => ['settings' => [], 'attributes' => ['title' => $text], 'default_attrs' => []]]);
        $this->assertSame('acme/gallery-item', $out['children_module']);
        $this->assertCount(2, $out['node']['children']);
        $this->assertSame('acme/gallery-item', $out['node']['children'][0]['module']);
        $this->assertStringContainsString('Not for new content: acme/old-item.', implode(' ', $out['notes']));
        $this->assertNotEmpty($out['content_fields']);
    }

    public function testTheChooserTableForThirdPartyModules(): void
    {
        $text = ModuleChooser::thirdPartyText([
            ['name' => 'acme/gallery', 'purpose' => 'A wall of pictures | with captions'],
            ['name' => 'acme/gallery-item', 'purpose' => 'One picture', 'is_child' => true],
            ['name' => 'acme/old-item', 'purpose' => 'Old', 'legacy' => true],
            ['name' => 'acme/banner'],
        ]);
        $this->assertStringContainsString('| A wall of pictures / with captions | acme/gallery |', $text);
        $this->assertStringNotContainsString('gallery-item', $text);
        $this->assertStringNotContainsString('old-item', $text);
        $this->assertStringNotContainsString('banner', $text);
        $this->assertSame('', ModuleChooser::thirdPartyText([['name' => 'acme/banner']]));
    }
}
