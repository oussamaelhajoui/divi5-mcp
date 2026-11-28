<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\Breakpoints;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Layout\Values;
use PHPUnit\Framework\TestCase;

final class BreakpointsTest extends TestCase
{
    protected function tearDown(): void
    {
        Validator::useBreakpoints(null);
    }

    private function byName(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[$item['name']] = $item;
        }
        return $out;
    }

    public function testSevenBreakpointsSmallestFirst(): void
    {
        $this->assertSame(['phone', 'phoneWide', 'tablet', 'tabletWide', 'desktop', 'widescreen', 'ultraWide'], Breakpoints::names());
        $this->assertTrue(Breakpoints::isKnown('ultraWide'));
        $this->assertFalse(Breakpoints::isKnown('mobile'));
    }

    /** @dataProvider nothingStored */
    public function testDefaultsWhenNothingIsStored($stored): void
    {
        $items = $this->byName(Breakpoints::resolve($stored));
        $this->assertSame(['phone', 'tablet', 'desktop'], Breakpoints::enabledNames($stored));
        $this->assertSame(767, $items['phone']['width']);
        $this->assertSame(860, $items['phoneWide']['width']);
        $this->assertSame(980, $items['tablet']['width']);
        $this->assertSame(1024, $items['tabletWide']['width']);
        $this->assertNull($items['desktop']['width']);
        $this->assertTrue($items['desktop']['base']);
        $this->assertSame(1280, $items['widescreen']['width']);
        $this->assertSame(1440, $items['ultraWide']['width']);
        $this->assertSame('max', $items['tabletWide']['edge']);
        $this->assertSame('min', $items['widescreen']['edge']);
        $this->assertFalse($items['phone']['custom_width']);
    }

    public function nothingStored(): array
    {
        return [[[]], [false], [null], ['x'], [['items' => 'broken']]];
    }

    public function testStoredItemsEnableAndResize(): void
    {
        $stored = ['items' => [
            'phone' => ['enable' => true, 'maxWidth' => ['value' => '600px']],
            'phoneWide' => ['enable' => true],
            'tablet' => ['enable' => false],
            'widescreen' => ['enable' => true, 'minWidth' => ['value' => '1600px']],
            'desktop' => ['enable' => false],
            'bogus' => ['enable' => true],
        ]];
        $items = $this->byName(Breakpoints::resolve($stored));
        $this->assertSame(['phone', 'phoneWide', 'desktop', 'widescreen'], Breakpoints::enabledNames($stored));
        $this->assertSame(600, $items['phone']['width']);
        $this->assertTrue($items['phone']['custom_width']);
        $this->assertSame(767, $items['phone']['default_width']);
        $this->assertSame(860, $items['phoneWide']['width'], 'a stored item without a width keeps the default');
        $this->assertFalse($items['phoneWide']['custom_width']);
        $this->assertSame(1600, $items['widescreen']['width']);
        $this->assertTrue($items['desktop']['enabled'], 'the base breakpoint cannot be switched off');
        $this->assertArrayNotHasKey('bogus', $items);
    }

    public function testRangesFollowTheEnabledSet(): void
    {
        $this->assertSame(
            ['phone' => '0-767px', 'tablet' => '768-980px', 'desktop' => '981px and up'],
            Breakpoints::ranges(Breakpoints::resolve([]))
        );
        $all = ['items' => []];
        foreach (Breakpoints::names() as $name) {
            $all['items'][$name] = ['enable' => true];
        }
        $this->assertSame(
            ['phone' => '0-767px', 'phoneWide' => '768-860px', 'tablet' => '861-980px', 'tabletWide' => '981-1024px', 'desktop' => '1025-1279px', 'widescreen' => '1280-1439px', 'ultraWide' => '1440px and up'],
            Breakpoints::ranges(Breakpoints::resolve($all))
        );
        $this->assertSame('phone (up to 767px), tablet (up to 980px), desktop', Breakpoints::describe(Breakpoints::resolve([])));
    }

    public function testUsedInFindsBreakpointKeysWithAState(): void
    {
        $attrs = Values::toObject([
            'module' => ['decoration' => ['spacing' => [
                'desktop' => ['value' => ['padding' => ['top' => '80px']]],
                'tabletWide' => ['value' => ['padding' => ['top' => '60px']]],
                'phone' => ['hover' => ['padding' => ['top' => '20px']]],
            ]]],
            'title' => ['decoration' => ['font' => ['font' => ['ultraWide' => ['value' => ['size' => '80px']]]]]],
            // Not breakpoints: a text field called phone, and an object without a state key.
            'contact' => ['phone' => '0612345678', 'tablet' => ['label' => 'x']],
        ]);
        $this->assertSame(['phone', 'tabletWide', 'desktop', 'ultraWide'], Breakpoints::usedIn($attrs));
        $this->assertSame([], Breakpoints::usedIn(null));
        $this->assertSame([], Breakpoints::usedIn('phone'));
    }

    private function tree(array $textAttrs): array
    {
        $text = Node::block('divi/text', Values::toObject($textAttrs));
        return [Node::block('divi/section', null, [Node::block('divi/row', null, [Node::block('divi/column', null, [$text])])])];
    }

    private function catalog(): ArrayCatalog
    {
        return new ArrayCatalog(['divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'divi/text' => ['content', 'module']]);
    }

    public function testValidatorAcceptsEveryBreakpointAndWarnsAboutDisabledOnes(): void
    {
        $spacing = [];
        foreach (Breakpoints::names() as $name) {
            $spacing[$name] = ['value' => ['padding' => ['top' => '10px']]];
        }
        $tree = $this->tree(['module' => ['decoration' => ['spacing' => $spacing]]]);

        // Not told which are enabled: accepted, nothing said.
        $result = Validator::validate($tree, $this->catalog());
        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);

        // Told: still no error, one warning that names the disabled ones and the enabled set.
        Validator::useBreakpoints(['phone', 'tablet', 'desktop']);
        $result = Validator::validate($tree, $this->catalog());
        $this->assertSame([], $result->errors);
        $this->assertCount(1, $result->warnings);
        $this->assertStringStartsWith('0.0.0.0 (divi/text): has values for the breakpoints phoneWide, tabletWide, widescreen, ultraWide', $result->warnings[0]);
        $this->assertStringContainsString('Enabled here: phone, tablet, desktop', $result->warnings[0]);

        // Every breakpoint enabled: no warning.
        Validator::useBreakpoints(Breakpoints::names());
        $this->assertSame([], Validator::validate($tree, $this->catalog())->warnings);
    }

    public function testValidatorSaysNothingAboutTheClassicThree(): void
    {
        Validator::useBreakpoints(static function (): array {
            return ['phone', 'tablet', 'desktop'];
        });
        $tree = $this->tree(['module' => ['decoration' => ['spacing' => [
            'desktop' => ['value' => ['padding' => ['top' => '80px']]],
            'tablet' => ['value' => ['padding' => ['top' => '60px']]],
            'phone' => ['value' => ['padding' => ['top' => '40px']]],
        ]]]]);
        $result = Validator::validate($tree, $this->catalog());
        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
    }

    public function testValidatorWarnsAboutASingleDisabledBreakpointAndSurvivesAFailingSource(): void
    {
        Validator::useBreakpoints(static function (): array {
            return ['phone', 'desktop'];
        });
        $tree = $this->tree(['module' => ['decoration' => ['spacing' => ['tablet' => ['value' => ['padding' => ['top' => '60px']]]]]]]);
        $warnings = Validator::validate($tree, $this->catalog())->warnings;
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('the breakpoint tablet, which is not enabled', $warnings[0]);

        Validator::useBreakpoints(static function (): array {
            throw new \RuntimeException('no option');
        });
        $this->assertSame([], Validator::validate($tree, $this->catalog())->warnings);
    }
}
