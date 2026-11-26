<?php
namespace Divi5Mcp\Tests\Tools;

use Divi5Mcp\Tools\AbstractToolProvider;
use Divi5Mcp\Tools\GuideTools;
use Divi5Mcp\Tools\Providers;
use Divi5Mcp\Tools\ToolProvider;
use Divi5Mcp\Wp\Settings;
use PHPUnit\Framework\TestCase;

final class FakeProviderA extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['pages' => true, 'plugins' => false, 'shared' => true];
    }

    public static function guideSections(): array
    {
        return [['id' => 'a', 'title' => 'A', 'order' => 500, 'text' => "a\n"]];
    }
}

final class FakeProviderB extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['shared' => false, 'extra' => true];
    }

    public static function guideSections(): array
    {
        return [['id' => 'b', 'title' => 'B', 'order' => 100, 'text' => "b\n"], ['broken' => true]];
    }
}

final class FakeProviderBroken extends AbstractToolProvider
{
    public static function groups(): array
    {
        throw new \RuntimeException('no');
    }

    public static function guideSections(): array
    {
        throw new \RuntimeException('no');
    }
}

final class ProvidersTest extends TestCase
{
    public function testDiscoveryFindsEveryToolsClassInTheRealDirectory(): void
    {
        $all = Providers::all();
        $files = glob(dirname(__DIR__, 2) . '/divi5-mcp/src/Tools/*Tools.php');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $class = 'Divi5Mcp\\Tools\\' . basename($file, '.php');
            $this->assertContains($class, $all, $class . ' is not discovered');
            $this->assertTrue(is_subclass_of($class, ToolProvider::class), $class . ' does not implement ToolProvider');
        }
        $this->assertCount(count($files), $all);
    }

    public function testDiscoveryIsAlphabeticalAndCached(): void
    {
        $all = Providers::all();
        $sorted = $all;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $all);
        $this->assertSame($all, Providers::all());
    }

    public function testEveryProviderAnswersTheInterface(): void
    {
        foreach (Providers::all() as $class) {
            foreach ($class::groups() as $group => $default) {
                $this->assertNotSame('', (string) $group, $class);
                $this->assertIsBool($default, $class);
            }
            $this->assertIsBool($class::available(), $class);
        }
    }

    public function testGroupDefaultsMergeAndDisagreementIsOff(): void
    {
        $merged = Providers::mergedGroups([FakeProviderA::class, FakeProviderB::class, FakeProviderBroken::class]);
        $this->assertSame(['pages' => true, 'plugins' => false, 'shared' => false, 'extra' => true], $merged);
        $reversed = Providers::mergedGroups([FakeProviderB::class, FakeProviderA::class]);
        $this->assertFalse($reversed['shared']);
    }

    public function testStoredOptionOverlaysDefaults(): void
    {
        $defaults = ['pages' => true, 'plugins' => false];
        $this->assertSame(['pages' => false, 'plugins' => true, 'other' => true], Settings::resolve($defaults, ['pages' => false, 'plugins' => true, 'other' => true]));
        $this->assertSame($defaults, Settings::resolve($defaults, []));
    }

    public function testGuideSectionsAreCollectedAndBrokenProvidersSkipped(): void
    {
        $sections = Providers::collectGuideSections([FakeProviderA::class, FakeProviderBroken::class, FakeProviderB::class]);
        $this->assertSame(['a', 'b'], array_column($sections, 'id'));
    }

    public function testRealSectionsSplitIntoCoreAndUniqueTopics(): void
    {
        [$core, $topics] = \Divi5Mcp\Design\GuideTopics::split(Providers::collectGuideSections(Providers::all()));
        $coreIds = array_column($core, 'id');
        foreach (['call_size', 'section_gap_and_class', 'images'] as $id) {
            $this->assertContains($id, $coreIds, $id . ' belongs to the core guide');
        }
        $ids = array_keys(\Divi5Mcp\Design\GuideTopics::index($topics));
        $this->assertSame(count($topics), count($ids), 'topic ids are unique');
        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $id);
        }
    }

    public function testGuideAssemblyOrdersByOrderThenGivenPosition(): void
    {
        $sections = [
            ['id' => 'x', 'title' => 'X', 'order' => 300, 'text' => "x\n"],
            ['id' => 'a', 'title' => 'A', 'order' => 100, 'text' => "a\n"],
            ['id' => 'c1', 'title' => '', 'order' => 300, 'text' => "continued\n"],
            ['id' => 'b', 'title' => 'B', 'order' => 200, 'text' => "b\n"],
        ];
        $this->assertSame("## A\na\n## B\nb\n## X\nx\ncontinued\n", GuideTools::assemble($sections));
    }

    public function testRealGuideSectionsAreWellFormed(): void
    {
        $sections = Providers::collectGuideSections(Providers::all());
        foreach ($sections as $section) {
            $this->assertNotSame('', $section['id']);
            $this->assertNotSame('', $section['text']);
        }
    }
}
