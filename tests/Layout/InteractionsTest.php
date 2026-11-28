<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\Interactions;
use Divi5Mcp\Layout\Layout;
use PHPUnit\Framework\TestCase;

final class InteractionsTest extends TestCase
{
    /** A page whose button toggles the target "tgt1abc" and whose text hides "other99" on load. */
    private function page(): Layout
    {
        $button = '{"module":{"decoration":{"interactionTrigger":"trg1","interactions":{"desktop":{"value":{"interactions":['
            . '{"id":"i1","enableInteraction":"on","trigger":"click","effect":"toggleVisibility","target":{"moduleId":"","targetClass":"et-interaction-target-tgt1abc","label":"Menu"},"triggerClass":"et-interaction-trigger-trg1","timeDelay":"300ms"}'
            . ']}}}}}}';
        $text = '{"module":{"decoration":{"interactions":{"desktop":{"value":{"interactions":['
            . '{"id":"i2","trigger":"load","effect":"removeVisibility","target":{"targetClass":"et-interaction-target-other99"},"triggerClass":"et-interaction-trigger-abc123"}'
            . ']}}}}}}';
        return Layout::fromContent(
            "<!-- wp:divi/placeholder -->\n<!-- wp:divi/section -->\n<!-- wp:divi/row -->\n<!-- wp:divi/column -->\n"
            . '<!-- wp:divi/button ' . $button . " /-->\n"
            . '<!-- wp:divi/text ' . $text . " /-->\n"
            . '<!-- wp:divi/canvas-portal {"canvas":{"advanced":{"canvasId":{"desktop":{"value":"canvas-uuid-1"}}}}} /-->' . "\n"
            . "<!-- /wp:divi/column -->\n<!-- /wp:divi/row -->\n<!-- /wp:divi/section -->\n<!-- /wp:divi/placeholder -->"
        );
    }

    private function canvas(): Layout
    {
        return Layout::fromContent(
            "<!-- wp:divi/placeholder -->\n"
            . '<!-- wp:divi/section {"module":{"decoration":{"interactionTarget":"tgt1abc"}}} -->' . "\n"
            . "<!-- wp:divi/row /-->\n<!-- /wp:divi/section -->\n<!-- wp:divi/section /-->\n<!-- /wp:divi/placeholder -->"
        );
    }

    public function testIdsAreTenLowerCaseCharactersDivisPatternsAccept(): void
    {
        $id = Interactions::newId();
        $this->assertMatchesRegularExpression('/^[a-z0-9]{10}$/', $id);
        $this->assertTrue(Interactions::isId($id));
        $this->assertSame('aaaaaaaaaa', Interactions::newId(static function (int $min, int $max): int {
            return 0;
        }));
        $this->assertFalse(Interactions::isId(''));
        $this->assertFalse(Interactions::isId('a b'));
        $this->assertFalse(Interactions::isId('a"b'));
    }

    public function testReadsTargetsTriggersAndStoredInteractions(): void
    {
        $page = $this->page();
        $canvas = $this->canvas();
        $this->assertSame(['0' => 'tgt1abc'], Interactions::targets($canvas->roots()));
        $this->assertSame('tgt1abc', Interactions::targetId($canvas->find('0')));
        $this->assertSame('', Interactions::targetId($canvas->find('1')));
        $this->assertSame('trg1', Interactions::triggerId($page->find('0.0.0.0')));
        $this->assertSame('', Interactions::triggerId($page->find('0.0.0.1')));
        $this->assertSame('abc123', Interactions::effectiveTriggerId($page->find('0.0.0.1')), 'falls back to the trigger class of the first interaction');
        $this->assertSame('', Interactions::effectiveTriggerId($page->find('0.0.0.2')));
        $this->assertCount(1, Interactions::listOf($page->find('0.0.0.0')));
        $this->assertSame([], Interactions::listOf($page->find('0.0.0.2')));
        $this->assertSame('tgt1abc', Interactions::targetIdOfClass('foo et-interaction-target-tgt1abc'));
        $this->assertSame('', Interactions::targetIdOfClass('et-interaction-trigger-x'));
    }

    public function testFindsWhatOpensACanvasAndItsPortals(): void
    {
        $page = $this->page();
        $openers = Interactions::openers($page->roots(), ['tgt1abc']);
        $this->assertSame([[
            'path' => '0.0.0.0',
            'module' => 'divi/button',
            'interaction_id' => 'i1',
            'trigger' => 'click',
            'effect' => 'toggleVisibility',
            'target_id' => 'tgt1abc',
            'time_delay' => '300ms',
        ]], $openers);
        $this->assertSame([], Interactions::openers($page->roots(), ['nothing']));
        $this->assertSame(['0.0.0.2'], Interactions::portals($page->roots(), 'canvas-uuid-1'));
        $this->assertSame([], Interactions::portals($page->roots(), 'canvas-uuid-2'));
    }

    public function testAnEntryHasTheStoredShape(): void
    {
        $entry = Interactions::entry('i9', 'click', 'toggleVisibility', 'trg9', 'tgt9', 'Popup', '1s');
        $this->assertSame([
            'id' => 'i9',
            'enableInteraction' => 'on',
            'trigger' => 'click',
            'effect' => 'toggleVisibility',
            'target' => ['moduleId' => '', 'targetClass' => 'et-interaction-target-tgt9', 'label' => 'Popup'],
            'triggerClass' => 'et-interaction-trigger-trg9',
            'timeDelay' => '1s',
        ], $entry);
        $this->assertArrayNotHasKey('timeDelay', Interactions::entry('i9', 'load', 'removeVisibility', 'trg9', 'tgt9', 'Popup'));
    }

    public function testAddingKeepsTheExistingInteractionsAndSetsTheTrigger(): void
    {
        $page = $this->page();
        $node = $page->find('0.0.0.0');
        $entry = Interactions::entry('i3', 'mouseEnter', 'addVisibility', 'trg1', 'tgt2', 'Panel');
        $page->updateAttrs('0.0.0.0', Interactions::addPatch($node, [$entry], 'trg1'));
        $list = Interactions::listOf($page->find('0.0.0.0'));
        $this->assertSame(['i1', 'i3'], array_column($list, 'id'));
        $this->assertSame('trg1', Interactions::triggerId($page->find('0.0.0.0')));
        $this->assertStringContainsString('"targetClass":"et-interaction-target-tgt2"', $page->toContent());

        // a module without interactions gets the attribute Divi reads: desktop.value.interactions
        $page->updateAttrs('0.0.0.2', Interactions::addPatch($page->find('0.0.0.2'), [$entry], 'newtrig'));
        $this->assertStringContainsString('"interactionTrigger":"newtrig","interactions":{"desktop":{"value":{"interactions":[{"id":"i3"', $page->toContent());
        $this->assertCount(2, Interactions::openers($page->roots(), ['tgt2']));
    }

    public function testRemovingTheLastInteractionRemovesTheAttributeAndTheTrigger(): void
    {
        $page = $this->page();
        $this->assertNull(Interactions::removePatch($page->find('0.0.0.0'), ['nope']));

        $page->updateAttrs('0.0.0.0', Interactions::addPatch($page->find('0.0.0.0'), [Interactions::entry('i3', 'click', 'addVisibility', 'trg1', 'tgt2', 'x')], 'trg1'));
        $page->updateAttrs('0.0.0.0', Interactions::removePatch($page->find('0.0.0.0'), ['i1']));
        $this->assertSame(['i3'], array_column(Interactions::listOf($page->find('0.0.0.0')), 'id'));
        $this->assertSame('trg1', Interactions::triggerId($page->find('0.0.0.0')));

        $page->updateAttrs('0.0.0.0', Interactions::removePatch($page->find('0.0.0.0'), ['i3']));
        $this->assertSame([], Interactions::listOf($page->find('0.0.0.0')));
        $this->assertSame('', Interactions::triggerId($page->find('0.0.0.0')));
        $this->assertStringNotContainsString('interactionTrigger":"trg1"', $page->toContent());
    }

    public function testTheTargetPatchIsWhatDiviSearchesFor(): void
    {
        $canvas = $this->canvas();
        $canvas->updateAttrs('1', Interactions::targetPatch('newtarget1'));
        // OffCanvasHooks::canvas_block_content_contains_target looks for exactly this in the stored content
        $this->assertSame(1, preg_match('/"interactionTarget"\s*:\s*"newtarget1"/', $canvas->toContent()));
        $this->assertSame(['0' => 'tgt1abc', '1' => 'newtarget1'], Interactions::targets($canvas->roots()));
    }
}
