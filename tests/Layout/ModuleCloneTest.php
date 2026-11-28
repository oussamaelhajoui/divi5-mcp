<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\BlockSerializer;
use Divi5Mcp\Layout\Interactions;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\ModuleClone;
use PHPUnit\Framework\TestCase;

final class ModuleCloneTest extends TestCase
{
    private function ids(): callable
    {
        $n = 0;
        return static function () use (&$n): string {
            $n++;
            return 'new' . $n;
        };
    }

    public function testAPlainModuleIsCopiedByteForByte(): void
    {
        $source = "<!-- wp:divi/row {\"x\":{\"y\":\"Caf\u{e9} <b>\"}} -->\n<!-- wp:divi/text {\"content\":{\"innerContent\":{\"desktop\":{\"value\":\"<p>Hi<\\/p>\"}}}} /-->\n<p>free html</p>\n<!-- wp:core/paragraph -->\n<p>Core</p>\n<!-- /wp:core/paragraph -->\n<!-- /wp:divi/row -->";
        $layout = Layout::fromContent("<!-- wp:divi/section -->\n" . $source . "\n<!-- /wp:divi/section -->");
        $node = $layout->find('0.0');

        $copied = ModuleClone::copy([$node], $this->ids());
        $this->assertCount(1, $copied['nodes']);
        $this->assertSame([], $copied['targets']);
        $this->assertNotSame($node, $copied['nodes'][0], 'a new node, not the original');
        $this->assertSame($source, BlockSerializer::serializeNode($copied['nodes'][0]));
    }

    public function testTargetsGetNewIdsAndInteractionsInsideTheCopyFollowThem(): void
    {
        $content = "<!-- wp:divi/section -->\n"
            . "<!-- wp:divi/row -->\n"
            . '<!-- wp:divi/button {"module":{"decoration":{"interactionTrigger":"trg1","interactions":{"desktop":{"value":{"interactions":['
            . '{"id":"i1","trigger":"click","effect":"toggleVisibility","target":{"targetClass":"et-interaction-target-inside1","label":"In"},"triggerClass":"et-interaction-trigger-trg1"},'
            . '{"id":"i2","trigger":"click","effect":"toggleVisibility","target":{"targetClass":"et-interaction-target-outside1","label":"Out"},"triggerClass":"et-interaction-trigger-trg1"}'
            . ']}}}}}} /-->' . "\n"
            . '<!-- wp:divi/text {"module":{"decoration":{"interactionTarget":"inside1"}},"content":{"keep":"me"}} /-->' . "\n"
            . "<!-- /wp:divi/row -->\n"
            . "<!-- /wp:divi/section -->";
        $layout = Layout::fromContent($content);

        $copied = ModuleClone::copy([$layout->find('0.0')], $this->ids());
        $this->assertSame(['inside1' => 'new1'], $copied['targets']);

        $copy = $copied['nodes'][0];
        $this->assertSame('new1', Interactions::targetId($copy->children[1]));
        $list = Interactions::listOf($copy->children[0]);
        $this->assertSame('et-interaction-target-new1', $list[0]['target']['targetClass'], 'the interaction inside the copy follows the copied target');
        $this->assertSame('et-interaction-target-outside1', $list[1]['target']['targetClass'], 'a target outside the copy is kept');
        $this->assertSame('et-interaction-trigger-trg1', $list[0]['triggerClass']);
        $this->assertSame('In', $list[0]['target']['label']);

        $raw = BlockSerializer::serializeNode($copy);
        $this->assertStringContainsString('"content":{"keep":"me"}', $raw);
        $this->assertStringNotContainsString('inside1', $raw);

        // the original is untouched
        $this->assertSame($content, $layout->toContent());
        $this->assertSame('inside1', Interactions::targetId($layout->find('0.0.1')));
    }

    public function testAnEnabledLoopGetsANewLoopId(): void
    {
        $on = '<!-- wp:divi/blurb {"module":{"advanced":{"loop":{"desktop":{"value":{"enable":"on","loopId":"loop1","other":"x"}}}}}} /-->';
        $off = '<!-- wp:divi/blurb {"module":{"advanced":{"loop":{"desktop":{"value":{"enable":"off","loopId":"loop2"}}}}}} /-->';
        $layout = Layout::fromContent($on . "\n" . $off);

        $copied = ModuleClone::copy($layout->roots(), $this->ids());
        $this->assertStringContainsString('"enable":"on","loopId":"new1","other":"x"', BlockSerializer::serializeNode($copied['nodes'][0]));
        $this->assertSame($off, BlockSerializer::serializeNode($copied['nodes'][1]), 'a loop that is off keeps its id');
    }

    public function testSeveralRootsShareOneTargetMapAndFreeHtmlIsSkipped(): void
    {
        $layout = Layout::fromContent(
            '<!-- wp:divi/section {"module":{"decoration":{"interactionTarget":"a1"}}} /-->' . "\n<hr>\n"
            . '<!-- wp:divi/section {"module":{"decoration":{"interactions":{"desktop":{"value":{"interactions":[{"id":"i","target":{"targetClass":"et-interaction-target-a1"}}]}}}}}} /-->'
        );
        $copied = ModuleClone::copy($layout->topNodes(), $this->ids());
        $this->assertCount(2, $copied['nodes']);
        $this->assertSame(['a1' => 'new1'], $copied['targets']);
        $this->assertSame('et-interaction-target-new1', Interactions::listOf($copied['nodes'][1])[0]['target']['targetClass']);
    }

    public function testACopiedPlaceholderIsNotTakenForAPageWrapper(): void
    {
        $layout = Layout::fromContent("<!-- wp:divi/section -->\n<!-- wp:divi/placeholder -->\n<!-- wp:divi/row /-->\n<!-- /wp:divi/placeholder -->\n<!-- /wp:divi/section -->");
        $copied = ModuleClone::copy([$layout->find('0.0')], $this->ids());
        $this->assertSame('divi/placeholder', $copied['nodes'][0]->name);
        $this->assertCount(1, $copied['nodes'][0]->children);
    }

    public function testUniqueFieldIdsCountUpLikeTheVisualBuilder(): void
    {
        $this->assertSame('Name_2', ModuleClone::uniqueFieldId('Name', ['Name', 'Email']));
        $this->assertSame('Name_4', ModuleClone::uniqueFieldId('Name', ['Name', 'Name_2', 'Name_3']));
    }
}
