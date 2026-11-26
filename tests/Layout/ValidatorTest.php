<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Layout\Values;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    private function catalog(array $pairs = []): ArrayCatalog
    {
        return new ArrayCatalog([
            'divi/section' => [],
            'divi/row' => [],
            'divi/column' => [],
            'divi/text' => ['content', 'module'],
            'divi/image' => ['image', 'module'],
        ], $pairs);
    }

    private function block(string $name, array $children = [], ?array $attrs = null): Node
    {
        return Node::block($name, $attrs === null ? null : Values::toObject($attrs), $children);
    }

    private function section(array $children): Node
    {
        return $this->block('divi/section', $children);
    }

    private function validTree(): array
    {
        return [$this->section([$this->block('divi/row', [$this->block('divi/column', [$this->block('divi/text')])])])];
    }

    /** @param string[] $messages */
    private function assertOneMessage(array $messages, string $path, string ...$needles): void
    {
        $this->assertCount(1, $messages, implode("\n", $messages));
        $this->assertStringStartsWith($path . ' ', $messages[0]);
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $messages[0]);
        }
    }

    public function testTopLevelClassNameWarnsWithTheRightPath(): void
    {
        $tree = [$this->section([$this->block('divi/row', [$this->block('divi/column', [$this->block('divi/text', [], ['className' => 'blob', 'content' => []])])])])];
        $result = Validator::validate($tree, $this->catalog());

        $this->assertSame([], $result->errors);
        $this->assertOneMessage($result->warnings, '0.0.0.0', 'className', 'module.decoration.attributes');
    }

    public function testValidTree(): void
    {
        $result = Validator::validate($this->validTree(), $this->catalog());

        $this->assertTrue($result->ok());
        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
    }

    public function testS1RootMustBeSection(): void
    {
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column')])]), $this->block('divi/row', [$this->block('divi/column')])], $this->catalog());

        $this->assertFalse($result->ok());
        $this->assertOneMessage($result->errors, '1', 'divi/row', 'divi/section');
    }

    public function testS2SectionChildMustBeRow(): void
    {
        $result = Validator::validate([$this->section([$this->block('divi/text')])], $this->catalog());

        $this->assertOneMessage($result->errors, '0.0', 'divi/text', 'divi/section', 'divi/row');
    }

    public function testS3RowChildMustBeColumn(): void
    {
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/text')])])], $this->catalog());

        $this->assertOneMessage($result->errors, '0.0.0', 'divi/text', 'divi/row', 'divi/column');
    }

    public function testS4ColumnCannotHoldSectionOrColumn(): void
    {
        $inSection = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$this->section([])])])])], $this->catalog());
        $inColumn = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$this->block('divi/column')])])])], $this->catalog());

        $this->assertOneMessage($inSection->errors, '0.0.0.0', 'divi/section', 'divi/column');
        $this->assertOneMessage($inColumn->errors, '0.0.0.0', 'divi/column');
    }

    public function testS5ParentRestrictionsWhenParentRuleDoesNotApply(): void
    {
        $text = $this->block('divi/text', [$this->block('divi/row', [$this->block('divi/column')])]);
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$text])])])], $this->catalog());

        $this->assertOneMessage($result->errors, '0.0.0.0.0', 'divi/row', 'divi/section', 'divi/column');
    }

    public function testM1UnknownModuleSuggestsClosestNames(): void
    {
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$this->block('divi/txt')])])])], $this->catalog());

        $this->assertFalse($result->ok());
        $this->assertOneMessage($result->errors, '0.0.0.0', 'divi/txt', 'divi/text');
    }

    public function testM1SuggestsAtMostThreeNames(): void
    {
        $catalog = new ArrayCatalog(['divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'divi/a1' => [], 'divi/a2' => [], 'divi/a3' => [], 'divi/a4' => []]);
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$this->block('divi/a')])])])], $catalog);

        $this->assertSame(3, preg_match_all('/divi\/a[0-9]/', $result->errors[0]));
    }

    public function testM2EmptyCatalogGivesSingleWarning(): void
    {
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$this->block('divi/txt', [], ['foo' => 1])])])])], new ArrayCatalog([]));

        $this->assertTrue($result->ok());
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('not checked', $result->warnings[0]);
    }

    public function testA1UnknownAttributeKey(): void
    {
        $text = $this->block('divi/text', [], ['foo' => 1, 'content' => [], 'module' => []]);
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$text])])])], $this->catalog());

        $this->assertTrue($result->ok());
        $this->assertOneMessage($result->warnings, '0.0.0.0', 'divi/text', 'foo', 'content');
    }

    public function testA1NeverReportsBuilderVersionOrLockedAsUnknown(): void
    {
        $text = $this->block('divi/text', [], ['content' => [], 'builderVersion' => '5.0.0', 'locked' => ['desktop' => ['value' => 'off']]]);
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$text])])])], $this->catalog());

        $this->assertSame([], $result->warnings);

        $withFoo = $this->block('divi/text', [], ['foo' => 1, 'builderVersion' => '5.0.0', 'locked' => []]);
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$withFoo])])])], $this->catalog());
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('unknown attribute key foo ', $result->warnings[0]);
        $this->assertStringNotContainsString('unknown attribute key foo,', $result->warnings[0]);
    }

    public function testA1SkippedWhenCatalogHasNoKeysForModule(): void
    {
        $row = $this->block('divi/row', [$this->block('divi/column')], ['anything' => 1]);
        $result = Validator::validate([$this->section([$row])], $this->catalog());

        $this->assertSame([], $result->warnings);
    }

    public function testE1EmptyContainersWarn(): void
    {
        $emptySection = Validator::validate([$this->section([])], $this->catalog());
        $emptyRow = Validator::validate([$this->section([$this->block('divi/row')])], $this->catalog());

        $this->assertTrue($emptySection->ok());
        $this->assertOneMessage($emptySection->warnings, '0', 'divi/section', 'row');
        $this->assertTrue($emptyRow->ok());
        $this->assertOneMessage($emptyRow->warnings, '0.0', 'divi/row', 'column');
    }

    public function testObservedPairDoesNotExcuseStructureErrors(): void
    {
        $tree = [$this->section([$this->block('divi/text')])];

        $this->assertFalse(Validator::validate($tree, $this->catalog())->ok());
        $this->assertFalse(Validator::validate($tree, $this->catalog([['divi/section', 'divi/text']]))->ok());
        $this->assertFalse(Validator::validate($tree, $this->catalog([['divi/section', 'divi/image']]))->ok());
    }

    public function testObservedRootPairDoesNotExcuseStructureErrors(): void
    {
        $tree = [$this->block('divi/text')];

        $this->assertFalse(Validator::validate($tree, $this->catalog([[null, 'divi/text']]))->ok());
    }

    public function testPreexistingErrorsBecomeWarnings(): void
    {
        $before = [$this->section([$this->block('divi/text')])];
        $after = [$this->section([$this->block('divi/row', [$this->block('divi/column')]), $this->block('divi/text')])];

        $result = Validator::validate($after, $this->catalog(), $before);

        $this->assertTrue($result->ok());
        $this->assertCount(1, $result->warnings);
        $this->assertStringStartsWith('0.1 ', $result->warnings[0]);
        $this->assertStringEndsWith('(already present before this edit)', $result->warnings[0]);
    }

    public function testNewViolationStaysAnErrorEvenWithPreexistingOne(): void
    {
        $before = [$this->section([$this->block('divi/text')])];
        $after = [$this->section([$this->block('divi/text'), $this->block('divi/row', [$this->block('divi/image')])])];

        $result = Validator::validate($after, $this->catalog(), $before);

        $this->assertFalse($result->ok());
        $this->assertOneMessage($result->errors, '0.1.0', 'divi/image', 'divi/column');
        $this->assertCount(1, $result->warnings);
        $this->assertStringEndsWith('(already present before this edit)', $result->warnings[0]);
    }

    private function badSection(): Node
    {
        return $this->section([$this->block('divi/text')]);
    }

    private function unknownModuleSection(): Node
    {
        return $this->section([$this->block('divi/row', [$this->block('divi/column', [$this->block('divi/txt')])])]);
    }

    public function testPreexistingErrorExcusesOnlyOneIdenticalNewError(): void
    {
        $result = Validator::validate([$this->badSection(), $this->badSection(), $this->badSection()], $this->catalog(), [$this->badSection()]);

        $this->assertFalse($result->ok());
        $this->assertCount(2, $result->errors);
        $this->assertCount(1, $result->warnings);
        $this->assertStringStartsWith('0.0 ', $result->warnings[0]);
        $this->assertStringEndsWith('(already present before this edit)', $result->warnings[0]);
    }

    public function testPreexistingUnknownModuleExcusesOnlyOneRepeat(): void
    {
        $tree = [$this->unknownModuleSection(), $this->unknownModuleSection(), $this->unknownModuleSection()];
        $result = Validator::validate($tree, $this->catalog(), [$this->unknownModuleSection()]);

        $this->assertFalse($result->ok());
        $this->assertCount(2, $result->errors);
        $this->assertCount(1, $result->warnings);
    }

    public function testPreexistingErrorStillExcusedAfterItsNodeMoved(): void
    {
        $filler = $this->section([$this->block('divi/row', [$this->block('divi/column')])]);
        $result = Validator::validate([$filler, $this->badSection()], $this->catalog(), [$this->badSection()]);

        $this->assertTrue($result->ok());
        $this->assertCount(1, $result->warnings);
        $this->assertStringStartsWith('1.0 ', $result->warnings[0]);
    }

    public function testFewerNewErrorsThanOldAreAllExcused(): void
    {
        $result = Validator::validate([$this->badSection()], $this->catalog(), [$this->badSection(), $this->badSection()]);

        $this->assertTrue($result->ok());
        $this->assertCount(1, $result->warnings);
    }

    private function wideCatalog(): ArrayCatalog
    {
        return new ArrayCatalog([
            'divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'divi/row-inner' => [], 'divi/column-inner' => [],
            'divi/text' => [], 'divi/fullwidth-header' => [],
        ]);
    }

    private function columnWith(array $children): Node
    {
        return $this->block('divi/column', $children);
    }

    private function inSection(Node $row): array
    {
        return [$this->section([$row])];
    }

    public function testNestedRowInsideColumnIsValid(): void
    {
        $inner = $this->block('divi/row', [$this->block('divi/column', [$this->block('divi/text')])]);
        $tree = $this->inSection($this->block('divi/row', [$this->columnWith([$inner])]));

        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
    }

    public function testFullwidthModuleInRegularSectionIsError(): void
    {
        $result = Validator::validate([$this->section([$this->block('divi/fullwidth-header')])], $this->wideCatalog());

        $this->assertOneMessage($result->errors, '0.0', '(divi/fullwidth-header)', 'fullwidth modules only work inside a fullwidth section', 'divi/row > divi/column');
    }

    public function testFullwidthModuleIsValidWhenTheSectionMentionsFullwidth(): void
    {
        $section = $this->block('divi/section', [$this->block('divi/fullwidth-header')], ['module' => ['advanced' => ['type' => ['desktop' => ['value' => 'fullwidth']]]]]);
        $result = Validator::validate([$section], $this->wideCatalog());

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
    }

    public function testPreexistingFullwidthInRegularSectionIsOnlyAWarning(): void
    {
        $tree = [$this->section([$this->block('divi/fullwidth-header')])];
        $result = Validator::validate($tree, $this->wideCatalog(), [$this->section([$this->block('divi/fullwidth-header')])]);

        $this->assertSame([], $result->errors);
        $this->assertCount(1, $result->warnings);
    }

    private function textOn(?array $sectionBg, string $scheme, ?array $columnBg = null): array
    {
        $text = $this->block('divi/text', [], ['module' => ['advanced' => ['text' => ['text' => ['desktop' => ['value' => ['color' => $scheme]]]]]]]);
        $bg = static function (?array $value): ?array {
            return $value === null ? null : ['module' => ['decoration' => ['background' => ['desktop' => ['value' => $value]]]]];
        };
        $column = $this->block('divi/column', [$text], $bg($columnBg));
        return [$this->block('divi/section', [$this->block('divi/row', [$column])], $bg($sectionBg))];
    }

    public function testDarkSchemeOnLightBackgroundWarns(): void
    {
        $result = Validator::validate($this->textOn(['color' => '#f4f6f8'], 'dark'), $this->catalog());

        $this->assertTrue($result->ok());
        $this->assertOneMessage($result->warnings, '0.0.0.0', 'text colour scheme "dark" means LIGHT text', '#f4f6f8', 'invisible');
    }

    public function testDarkSchemeWithoutAnyBackgroundWarnsBecausePageIsWhite(): void
    {
        $result = Validator::validate($this->textOn(null, 'dark'), $this->catalog());

        $this->assertOneMessage($result->warnings, '0.0.0.0', '"dark"', 'white');
    }

    public function testLightSchemeOnDarkBackgroundWarnsAndNearestBackgroundWins(): void
    {
        $result = Validator::validate($this->textOn(['color' => '#14213d'], 'light'), $this->catalog());
        $this->assertOneMessage($result->warnings, '0.0.0.0', 'text colour scheme "light" means DARK text', '#14213d');

        // A light column on a dark section: "light" is right for the text.
        $this->assertSame([], Validator::validate($this->textOn(['color' => '#14213d'], 'light', ['color' => '#ffffff']), $this->catalog())->warnings);
    }

    public function testCorrectSchemesAndUnjudgeableBackgroundsDoNotWarn(): void
    {
        $this->assertSame([], Validator::validate($this->textOn(['color' => '#14213d'], 'dark'), $this->catalog())->warnings);
        $this->assertSame([], Validator::validate($this->textOn(['color' => '#ffffff'], 'light'), $this->catalog())->warnings);
        $photo = ['color' => '#ffffff', 'image' => ['url' => 'https://site.test/a.webp']];
        $this->assertSame([], Validator::validate($this->textOn($photo, 'dark'), $this->catalog())->warnings);
        $this->assertSame([], Validator::validate($this->textOn(['color' => 'rgba(0,0,0,0.5)'], 'light'), $this->catalog())->warnings);
        $this->assertSame([], Validator::validate($this->textOn(['color' => '#888888'], 'dark'), $this->catalog())->warnings);
    }

    public function testFullwidthModuleInsideColumnIsError(): void
    {
        $tree = $this->inSection($this->block('divi/row', [$this->columnWith([$this->block('divi/fullwidth-header')])]));
        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertOneMessage($result->errors, '0.0.0.0', 'divi/fullwidth-header', 'divi/section');
    }

    public function testFullwidthModuleInsideRowIsError(): void
    {
        $tree = $this->inSection($this->block('divi/row', [$this->block('divi/fullwidth-header')]));
        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertOneMessage($result->errors, '0.0.0', 'divi/fullwidth-header', 'divi/column');
    }

    public function testInnerRowHappyPath(): void
    {
        $inner = $this->block('divi/row-inner', [$this->block('divi/column-inner', [$this->block('divi/text')])]);
        $tree = $this->inSection($this->block('divi/row', [$this->columnWith([$inner])]));

        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
    }

    public function testRowInnerMustContainColumnInner(): void
    {
        $inner = $this->block('divi/row-inner', [$this->block('divi/column')]);
        $tree = $this->inSection($this->block('divi/row', [$this->columnWith([$inner])]));

        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertOneMessage($result->errors, '0.0.0.0.0', 'divi/column', 'divi/row-inner', 'divi/column-inner');
    }

    public function testRowMustNotContainColumnInner(): void
    {
        $tree = $this->inSection($this->block('divi/row', [$this->block('divi/column-inner')]));

        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertOneMessage($result->errors, '0.0.0', 'divi/column-inner', 'divi/row', 'divi/column');
    }

    public function testColumnInnerOnlyInRowInner(): void
    {
        $inner = $this->block('divi/column-inner', [$this->block('divi/text')]);
        $tree = $this->inSection($this->block('divi/row', [$this->columnWith([$inner])]));

        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertOneMessage($result->errors, '0.0.0.0', 'divi/column-inner', 'divi/row-inner');
    }

    public function testRowInnerOnlyInColumnKinds(): void
    {
        $tree = [$this->section([$this->block('divi/row-inner', [$this->block('divi/column-inner')])])];

        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertOneMessage($result->errors, '0.0', 'divi/row-inner', 'divi/section', 'divi/row');
    }

    public function testColumnInnerCannotHoldColumns(): void
    {
        $inner = $this->block('divi/row-inner', [$this->block('divi/column-inner', [$this->block('divi/column-inner')])]);
        $tree = $this->inSection($this->block('divi/row', [$this->columnWith([$inner])]));

        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertOneMessage($result->errors, '0.0.0.0.0.0', 'divi/column-inner');
    }

    public function testE1RowInnerWithoutColumnInner(): void
    {
        $tree = $this->inSection($this->block('divi/row', [$this->columnWith([$this->block('divi/row-inner')])]));

        $result = Validator::validate($tree, $this->wideCatalog());

        $this->assertTrue($result->ok());
        $this->assertOneMessage($result->warnings, '0.0.0.0', 'divi/row-inner', 'divi/column-inner');
    }

    public function testNonDiviBlockUnknownToCatalogIsAccepted(): void
    {
        $paragraph = $this->block('core/paragraph');
        $result = Validator::validate([$this->section([$this->block('divi/row', [$this->block('divi/column', [$paragraph])])])], $this->catalog());

        $this->assertTrue($result->ok());
        $this->assertSame([], $result->warnings);
    }

    public function testNonDiviBlockStillFallsUnderStructureRules(): void
    {
        $result = Validator::validate([$this->section([$this->block('core/paragraph')])], $this->catalog());

        $this->assertOneMessage($result->errors, '0.0', 'core/paragraph', 'divi/row');
    }

    public function testHtmlNodesAreIgnored(): void
    {
        $section = $this->section([$this->block('divi/row', [$this->block('divi/column')])]);
        $section->children[] = Node::html("\n");
        $section->inner[] = "\n";

        $this->assertSame([], Validator::validate([$section], $this->catalog())->errors);
        $this->assertSame([], Validator::validate([Node::html('<hr>'), $section], $this->catalog())->warnings);
    }

    public function testPhotoWithoutBaseColourWarnsThatBrightnessIsUnknown(): void
    {
        foreach (['dark', 'light'] as $scheme) {
            $result = Validator::validate($this->textOn(['image' => ['url' => 'https://site.test/a.webp']], $scheme), $this->catalog());
            $this->assertTrue($result->ok());
            $this->assertOneMessage($result->warnings, '0.0.0.0', 'background brightness unknown', 'make sure an overlay guarantees contrast');
        }
        // With a base colour the old rules apply.
        $dark = ['color' => '#14213d', 'image' => ['url' => 'https://site.test/a.webp']];
        $this->assertSame([], Validator::validate($this->textOn($dark, 'dark'), $this->catalog())->warnings);
        // A column background of its own takes over.
        $this->assertSame([], Validator::validate($this->textOn(['image' => ['url' => 'https://site.test/a.webp']], 'light', ['color' => '#ffffff']), $this->catalog())->warnings);
    }

    public function testFullwidthExemptionLooksAtTheAttributeValueOnly(): void
    {
        $child = [$this->block('divi/fullwidth-header')];
        $catalog = $this->wideCatalog();
        // The word in a key, a label or a URL does not count.
        foreach ([
            ['module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => 'Fullwidth hero']]]]],
            ['module' => ['advanced' => ['fullwidth' => ['desktop' => ['value' => 'on']]]]],
            ['module' => ['decoration' => ['background' => ['desktop' => ['value' => ['image' => ['url' => 'https://x.test/fullwidth.webp']]]]]]],
        ] as $attrs) {
            $result = Validator::validate([$this->block('divi/section', $child, $attrs)], $catalog);
            $this->assertNotSame([], $result->errors, json_encode($attrs));
        }
        // Exactly the value "fullwidth" at module.advanced.type.desktop.value is the section type (Divi compares it strictly).
        $ok = Validator::validate([$this->block('divi/section', $child, ['module' => ['advanced' => ['type' => ['desktop' => ['value' => 'fullwidth']]]]])], $catalog);
        $this->assertSame([], $ok->errors);
        foreach ([
            ['module' => ['advanced' => ['type' => ['desktop' => ['value' => 'Fullwidth']]]]],
            ['module' => ['advanced' => ['type' => ['tablet' => ['value' => 'fullwidth']]]]],
            ['module' => ['advanced' => ['type' => ['desktop' => ['value' => 'specialty']]]]],
            ['module' => ['advanced' => ['other' => ['desktop' => ['value' => 'fullwidth']]]]],
        ] as $attrs) {
            $this->assertNotSame([], Validator::validate([$this->block('divi/section', $child, $attrs)], $catalog)->errors, json_encode($attrs));
        }
    }

    public function testFullwidthSectionHoldsNoRows(): void
    {
        $type = ['module' => ['advanced' => ['type' => ['desktop' => ['value' => 'fullwidth']]]]];
        $row = $this->block('divi/row', [$this->block('divi/column', [$this->block('divi/text')])]);
        $result = Validator::validate([$this->block('divi/section', [$row], $type)], $this->wideCatalog());
        $this->assertSame([], $result->errors, 'a warning, not an error');
        $this->assertOneMessage($result->warnings, '0.0', '(divi/row)', 'fullwidth section', 'divi/fullwidth-* modules only');
        // a regular section with rows stays valid
        $this->assertSame([], Validator::validate([$this->block('divi/section', [$row])], $this->wideCatalog())->errors);
        // fullwidth modules stay refused outside a section
        $inColumn = $this->block('divi/section', [$this->block('divi/row', [$this->block('divi/column', [$this->block('divi/fullwidth-header')])])], $type);
        $this->assertNotSame([], Validator::validate([$inColumn], $this->wideCatalog())->errors);
    }

    public function testImagePlaceholderIsAnError(): void
    {
        $image = $this->block('divi/image', [], ['image' => ['innerContent' => ['desktop' => ['value' => ['src' => 'REPLACE_WITH_IMPORTED_MEDIA_URL']]]]]);
        $tree = [$this->section([$this->block('divi/row', [$this->block('divi/column', [$image])])])];
        $result = Validator::validate($tree, $this->catalog());
        $this->assertOneMessage($result->errors, '0.0.0.0', '(divi/image)', 'REPLACE_WITH_IMPORTED_MEDIA_URL', 'image.innerContent.desktop.value.src', 'import_media');

        // The same placeholder already on the page before the edit is only a warning.
        $again = Validator::validate($tree, $this->catalog(), $tree);
        $this->assertSame([], $again->errors);
        $this->assertCount(1, $again->warnings);
    }

    /** @dataProvider exampleUrls */
    public function testExampleDotComUrlsAreErrors(string $url, bool $error): void
    {
        $image = $this->block('divi/image', [], ['image' => ['innerContent' => ['desktop' => ['value' => ['src' => $url]]]]]);
        $tree = [$this->section([$this->block('divi/row', [$this->block('divi/column', [$image])])])];
        $result = Validator::validate($tree, $this->catalog());
        $this->assertSame($error, count($result->errors) === 1, $url);
        if ($error) {
            $this->assertStringContainsString('example.com', $result->errors[0]);
        }
    }

    public function exampleUrls(): array
    {
        return [
            ['https://example.com/a.webp', true],
            ['http://www.example.com/a.webp', true],
            ['//cdn.example.com/a.webp', true],
            ['https://example.community/a.webp', false],
            ['https://notexample.com/a.webp', false],
            ['https://example.com.au/a.webp', false],
            ['https://site.test/wp-content/uploads/a.webp', false],
        ];
    }

    /** @dataProvider replaceTexts */
    public function testReplaceInstructionsAreErrorsAndOrdinaryTextIsNot(string $html, bool $error): void
    {
        $text = $this->block('divi/text', [], ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]]);
        $tree = [$this->section([$this->block('divi/row', [$this->block('divi/column', [$text])])])];
        $result = Validator::validate($tree, $this->catalog());
        $this->assertSame($error, count($result->errors) === 1, $html);
        if ($error) {
            $this->assertStringContainsString('REPLACE:', $result->errors[0]);
        }
    }

    public function replaceTexts(): array
    {
        return [
            ['REPLACE: the page title', true],
            ['<h1>REPLACE: the page title</h1>', true],
            ['<p>Real intro.</p><p>  REPLACE: second sentence</p>', true],
            ['<p>Visit example.com for a demo of the product.</p>', false],
            ['<p>We replace: old tiles with new ones.</p>', false],
            ['<p>Do not REPLACE: this is mid-text.</p>', false],
        ];
    }

    /** @dataProvider exampleInText */
    public function testExampleDotComOnlyCountsAsAUrlHost(string $html, bool $error): void
    {
        $text = $this->block('divi/text', [], ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]]);
        $tree = [$this->section([$this->block('divi/row', [$this->block('divi/column', [$text])])])];
        $this->assertSame($error, count(Validator::validate($tree, $this->catalog())->errors) === 1, $html);
    }

    public function exampleInText(): array
    {
        return [
            ['<p>For instance example.com is a reserved domain.</p>', false],
            ['<p>Mail us at info@example.com</p>', false],
            ['<a href="https://example.com/x">link</a>', true],
            ["<img src='//cdn.example.com/a.webp'>", true],
            ['<div style="background:url(https://example.com/a.jpg)">x</div>', true],
            ['<a href="https://example.community/x">link</a>', false],
        ];
    }

    public function testPlaceholderInsideTextHtmlIsFoundToo(): void
    {
        $text = $this->block('divi/text', [], ['content' => ['innerContent' => ['desktop' => ['value' => '<a href="https://example.com/x">link</a>']]]]);
        $tree = [$this->section([$this->block('divi/row', [$this->block('divi/column', [$text])])])];
        $this->assertCount(1, Validator::validate($tree, $this->catalog())->errors);
    }

    private function containerCatalog(): ArrayCatalog
    {
        return new ArrayCatalog([
            'divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'divi/text' => [], 'divi/accordion' => [], 'divi/accordion-item' => [], 'divi/tabs' => [], 'divi/tab' => [],
        ], [], ['divi/accordion' => ['divi/accordion-item'], 'divi/tabs' => ['divi/tab']]);
    }

    private function inColumn(array $modules): array
    {
        return [$this->section([$this->block('divi/row', [$this->block('divi/column', $modules)])])];
    }

    public function testContainerWithItemsIsValid(): void
    {
        $tree = $this->inColumn([$this->block('divi/accordion', [$this->block('divi/accordion-item'), $this->block('divi/accordion-item')]), $this->block('divi/text')]);

        $result = Validator::validate($tree, $this->containerCatalog());

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
    }

    public function testItemWithoutItsContainerNamesTheContainer(): void
    {
        $result = Validator::validate($this->inColumn([$this->block('divi/accordion-item')]), $this->containerCatalog());

        $this->assertOneMessage($result->errors, '0.0.0.0', 'divi/accordion-item', 'item module', 'divi/accordion', 'not inside divi/column', 'get_module_starter divi/accordion');
    }

    public function testItemInTheWrongContainerIsRefused(): void
    {
        $result = Validator::validate($this->inColumn([$this->block('divi/tabs', [$this->block('divi/accordion-item')])]), $this->containerCatalog());

        $this->assertOneMessage($result->errors, '0.0.0.0.0', 'divi/accordion-item', 'divi/accordion', 'not inside divi/tabs');
    }

    public function testContainerHoldingAnythingButItsItemsIsRefused(): void
    {
        $result = Validator::validate($this->inColumn([$this->block('divi/accordion', [$this->block('divi/accordion-item'), $this->block('divi/text')])]), $this->containerCatalog());

        $this->assertOneMessage($result->errors, '0.0.0.0.1', 'divi/text', 'cannot be placed inside divi/accordion', 'may only contain divi/accordion-item');
    }

    public function testAnEmptyContainerIsNotAnError(): void
    {
        $result = Validator::validate($this->inColumn([$this->block('divi/accordion')]), $this->containerCatalog());

        $this->assertSame([], $result->errors);
    }

    public function testContainerRulesNeedTheCatalogToKnowThePairs(): void
    {
        // an ordinary catalog without container information: nothing changes
        $result = Validator::validate($this->inColumn([$this->block('divi/text', [$this->block('divi/text')])]), $this->catalog());

        $this->assertSame([], $result->errors);
    }

    public function testPreExistingContainerErrorsOnlyWarn(): void
    {
        $before = $this->inColumn([$this->block('divi/accordion-item')]);
        $after = $this->inColumn([$this->block('divi/accordion-item'), $this->block('divi/text')]);

        $result = Validator::validate($after, $this->containerCatalog(), $before);

        $this->assertSame([], $result->errors);
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('already present before this edit', $result->warnings[0]);

        $worse = Validator::validate($this->inColumn([$this->block('divi/accordion-item'), $this->block('divi/accordion-item')]), $this->containerCatalog(), $before);
        $this->assertCount(1, $worse->errors, 'a second stray item is a new error');
    }
}
