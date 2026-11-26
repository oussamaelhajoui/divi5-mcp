<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Layout\Node;
use PHPUnit\Framework\TestCase;

final class LayoutTest extends TestCase
{
    private const TEXT = '<!-- wp:divi/text {"module":{"meta":{"adminLabel":{"desktop":{"value":"Intro"}}}},"content":{"innerContent":{"desktop":{"value":"<p>Hallo<\/p>"}}}} /-->';
    private const BUTTON = '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Café","linkUrl":"https:\/\/x.test"}}}}} /-->';
    private const COLUMN1 = "<!-- wp:divi/column {\"x\":{}} -->\n<!-- wp:divi/image {\"image\":{\"innerContent\":{\"desktop\":{\"value\":{\"src\":\"a.jpg\"}}}}} /-->\n<!-- /wp:divi/column -->";
    private const SECTION1 = "<!-- wp:divi/section {\"module\":{\"decoration\":{\"sizing\":{\"desktop\":{\"value\":{\"width\":\"90%\"}}}}}} -->\n<!-- wp:divi/row /-->\n<!-- /wp:divi/section -->";

    private function fixture(): string
    {
        return "<!-- wp:divi/placeholder -->\n"
            . "<!-- wp:divi/section {\"module\":{\"decoration\":{\"background\":{\"desktop\":{\"value\":{\"color\":\"#fff\"}}}}}} -->\n"
            . "<!-- wp:divi/row -->\n"
            . "<!-- wp:divi/column {\"module\":{\"advanced\":{\"type\":{\"desktop\":{\"value\":\"1_2\"}}}}} -->\n"
            . self::TEXT . "\n"
            . self::BUTTON . "\n"
            . "<!-- /wp:divi/column -->\n"
            . self::COLUMN1 . "\n"
            . "<!-- /wp:divi/row -->\n"
            . "<!-- /wp:divi/section -->\n"
            . self::SECTION1 . "\n"
            . "<!-- /wp:divi/placeholder -->";
    }

    private function unwrapped(): string
    {
        return "<!-- wp:divi/section -->\n<!-- wp:divi/row /-->\n<!-- /wp:divi/section -->\n<hr>\n" . self::SECTION1;
    }

    private function layout(): Layout
    {
        return Layout::fromContent($this->fixture());
    }

    public function testWrappedLayout(): void
    {
        $layout = $this->layout();

        $this->assertTrue($layout->isWrapped());
        $this->assertCount(2, $layout->roots());
        $this->assertSame('divi/image', $layout->find('0.0.1.0')->name);
        $this->assertSame('divi/text', $layout->find('0.0.0.0')->name);
    }

    public function testUnwrappedLayout(): void
    {
        $layout = Layout::fromContent($this->unwrapped());

        $this->assertFalse($layout->isWrapped());
        $this->assertCount(2, $layout->roots());
        $this->assertSame($this->unwrapped(), $layout->toContent());
    }

    public function testUnmodifiedRoundTripIsByteIdentical(): void
    {
        $this->assertSame($this->fixture(), $this->layout()->toContent());
    }

    public function testUpdateAttrsMergesAndLeavesOthersLiteral(): void
    {
        $layout = $this->layout();
        $layout->updateAttrs('0.0.0.0', ['content' => ['innerContent' => ['desktop' => ['value' => 'Nieuw']]]]);
        $out = $layout->toContent();

        $this->assertStringContainsString('"value":"Nieuw"', $out);
        $this->assertStringContainsString('"adminLabel":{"desktop":{"value":"Intro"}}', $out);
        $this->assertStringNotContainsString('Hallo', $out);
        $this->assertStringContainsString(self::BUTTON, $out);
        $this->assertStringContainsString(self::COLUMN1, $out);
        $this->assertStringContainsString(self::SECTION1, $out);
    }

    public function testUpdateKeepsOpenersOfDirtyAncestorsVerbatim(): void
    {
        $layout = $this->layout();
        $layout->updateAttrs('0.0.0.0', ['a' => 1]);
        $out = $layout->toContent();

        $this->assertStringContainsString('<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"1_2"}}}}} -->', $out);
        $this->assertStringContainsString('{"module":{"decoration":{"background":{"desktop":{"value":{"color":"#fff"}}}}}}', $out);
        $this->assertTrue($layout->find('0')->dirty);
        $this->assertFalse($layout->find('1')->dirty);
    }

    public function testUpdateAttrsReplace(): void
    {
        $layout = $this->layout();
        $layout->updateAttrs('0.0.0.0', ['only' => 'this'], true);

        $this->assertStringContainsString('<!-- wp:divi/text {"only":"this"} /-->', $layout->toContent());
        $this->assertSame('{"only":"this"}', json_encode($layout->find('0.0.0.0')->attrs));
    }

    public function testUpdateAttrsOnNodeWithoutAttrs(): void
    {
        $layout = $this->layout();
        $layout->updateAttrs('0.0', ['a' => ['b' => []]]);

        $this->assertStringContainsString('<!-- wp:divi/row {"a":{"b":{}}} -->', $layout->toContent());
    }

    public function testInsertReturnsPathAndShiftsSiblings(): void
    {
        $layout = $this->layout();
        $path = $layout->insert('0.0.0', 1, Node::block('divi/text', (object) ['n' => 1]));

        $this->assertSame('0.0.0.1', $path);
        $this->assertSame('divi/text', $layout->find('0.0.0.1')->name);
        $this->assertSame('divi/button', $layout->find('0.0.0.2')->name);
        $this->assertStringContainsString(self::TEXT . '<!-- wp:divi/text {"n":1} /-->' . self::BUTTON, $layout->toContent());
    }

    public function testInsertAtRootAppends(): void
    {
        $layout = $this->layout();
        $path = $layout->insert(null, -1, Node::block('divi/section', null));

        $this->assertSame('2', $path);
        $this->assertCount(3, $layout->roots());
        $this->assertStringContainsString('<!-- wp:divi/section /--><!-- /wp:divi/placeholder -->', $layout->toContent());
    }

    public function testInsertIntoVoidParentMakesItNonVoid(): void
    {
        $layout = $this->layout();
        $path = $layout->insert('1.0', 0, Node::block('divi/column', null));

        $this->assertSame('1.0.0', $path);
        $this->assertFalse($layout->find('1.0')->void);
        $this->assertStringContainsString('<!-- wp:divi/row --><!-- wp:divi/column /--><!-- /wp:divi/row -->', $layout->toContent());
    }

    public function testInsertOutOfRange(): void
    {
        try {
            $this->layout()->insert('0.0.0', 5, Node::block('divi/text', null));
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertStringContainsString('0 – 2', $e->getMessage());
        }
    }

    public function testInsertIntoCoreBlockIsRejected(): void
    {
        $layout = Layout::fromContent("<!-- wp:divi/section --><!-- wp:divi/row /--><!-- wp:group --><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --><!-- /wp:group --><!-- /wp:divi/section -->");

        $this->expectException(LayoutException::class);
        $this->expectExceptionMessage('Structure can only be edited inside Divi blocks; "core/group" at path "0.1" is not one.');
        $layout->insert('0.1', 0, Node::block('divi/text', null));
    }

    public function testInsertIntoUnwrappedRootKeepsHtml(): void
    {
        $layout = Layout::fromContent($this->unwrapped());
        $path = $layout->insert(null, 1, Node::block('divi/section', null));

        $this->assertSame('1', $path);
        $this->assertSame(
            "<!-- wp:divi/section -->\n<!-- wp:divi/row /-->\n<!-- /wp:divi/section -->\n<hr>\n<!-- wp:divi/section /-->" . self::SECTION1,
            $layout->toContent()
        );
    }

    public function testMove(): void
    {
        $layout = $this->layout();
        $path = $layout->move('0.0.0.1', '0.0.1', 0);

        $this->assertSame('0.0.1.0', $path);
        $this->assertSame('divi/button', $layout->find('0.0.1.0')->name);
        $this->assertCount(1, $layout->find('0.0.0')->children);
        $this->assertCount(2, $layout->find('0.0.1')->children);
        $this->assertStringContainsString(self::BUTTON, $layout->toContent());
    }

    public function testMoveWithinSameParentUsesFinalPosition(): void
    {
        $layout = $this->layout();
        $path = $layout->move('0.0.0.0', '0.0.0', 1);

        $this->assertSame('0.0.0.1', $path);
        $this->assertSame('divi/button', $layout->find('0.0.0.0')->name);
        $this->assertSame('divi/text', $layout->find('0.0.0.1')->name);
    }

    public function testMoveIntoOwnSubtreeIsRejectedAndLeavesTreeUntouched(): void
    {
        $layout = $this->layout();
        try {
            $layout->move('0', '0.0', 0);
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertSame($this->fixture(), $layout->toContent());
        }
    }

    public function testMoveToRoot(): void
    {
        $layout = $this->layout();
        $path = $layout->move('0.0', null, -1);

        $this->assertSame('2', $path);
        $this->assertCount(3, $layout->roots());
    }

    public function testDelete(): void
    {
        $layout = $this->layout();
        $layout->delete('0.0.1.0');

        $this->assertCount(0, $layout->find('0.0.1')->children);
        // Whitespace around the removed child is kept (only the child itself goes).
        $this->assertStringContainsString("<!-- wp:divi/column {\"x\":{}} -->\n\n<!-- /wp:divi/column -->", $layout->toContent());
        $this->assertStringContainsString(self::TEXT, $layout->toContent());
    }

    public function testDeleteRootInUnwrappedLayout(): void
    {
        $layout = Layout::fromContent($this->unwrapped());
        $layout->delete('0');

        $this->assertSame("\n<hr>\n" . self::SECTION1, $layout->toContent());
    }

    public function testHashes(): void
    {
        $layout = $this->layout();
        $before = $layout->hashOf('0.0.0.0');
        $sibling = $layout->hashOf('0.0.0.1');
        $contentBefore = $layout->contentHash();
        $layout->updateAttrs('0.0.0.0', ['a' => 1]);

        $this->assertNotSame($before, $layout->hashOf('0.0.0.0'));
        $this->assertSame($sibling, $layout->hashOf('0.0.0.1'));
        $this->assertNotSame($contentBefore, $layout->contentHash());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{10}$/', $layout->contentHash());
        $this->assertSame(substr(sha1(self::BUTTON), 0, 10), $sibling);
    }

    public function testReplaceRoots(): void
    {
        $layout = $this->layout();
        $layout->replaceRoots([Node::block('divi/section', null)], true);
        $this->assertStringStartsWith('<!-- wp:divi/placeholder -->', $layout->toContent());
        $this->assertTrue($layout->isWrapped());
        $this->assertCount(1, $layout->roots());

        $layout->replaceRoots([Node::block('divi/section', null), Node::block('divi/section', null)], false);
        $this->assertSame("<!-- wp:divi/section /-->\n\n<!-- wp:divi/section /-->", $layout->toContent());
        $this->assertFalse($layout->isWrapped());
        $this->assertCount(2, $layout->roots());
    }

    public function testOutline(): void
    {
        $layout = $this->layout();

        $shallow = $layout->outline(false, 1);
        $this->assertCount(2, $shallow);
        $this->assertSame('0', $shallow[0]['path']);
        $this->assertSame('divi/section', $shallow[0]['module']);
        $this->assertSame(1, $shallow[0]['children_count']);
        $this->assertArrayNotHasKey('attrs', $shallow[0]);
        $this->assertArrayNotHasKey('children', $shallow[0]);
        $this->assertSame($layout->hashOf('0'), $shallow[0]['hash']);

        $sub = $layout->outline(true, 99, '0.0');
        $this->assertCount(1, $sub);
        $this->assertSame('0.0', $sub[0]['path']);
        $this->assertSame('0.0.1.0', $sub[0]['children'][1]['children'][0]['path']);
        $this->assertArrayHasKey('attrs', $sub[0]['children'][0]);
        $this->assertArrayNotHasKey('children', $sub[0]['children'][0]['children'][0]);
    }

    public function testInvalidPaths(): void
    {
        $layout = $this->layout();
        try {
            $layout->find('0.9');
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertSame('No node at path "0.9": node "0" (divi/section) has 1 child (valid: 0.0).', $e->getMessage());
        }
        try {
            $layout->find('0.0');
            $layout->find('7');
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertStringContainsString('0 – 1', $e->getMessage());
        }
        $this->expectException(LayoutException::class);
        $layout->find('a.b');
    }

    public function testErrorMessageFromTheBrief(): void
    {
        $layout = Layout::fromContent('<!-- wp:divi/section --><!-- wp:divi/row /--><!-- wp:divi/row /--><!-- /wp:divi/section -->');
        $this->expectExceptionMessage('No node at path "0.5": node "0" (divi/section) has 2 children (valid: 0.0 – 0.1).');
        $layout->find('0.5');
    }

    private const PARA_A = '<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph -->';
    private const PARA_B = '<!-- wp:paragraph --><p>b</p><!-- /wp:paragraph -->';

    private function groupContent(): string
    {
        return '<!-- wp:divi/section --><!-- wp:group --><div class="g">' . self::PARA_A . "\n" . self::PARA_B
            . '</div><!-- /wp:group --><!-- wp:divi/column /--><!-- /wp:divi/section -->';
    }

    public function testDeleteInsideCoreGroupKeepsWrapperHtml(): void
    {
        $layout = Layout::fromContent($this->groupContent());
        $layout->delete('0.0.0');

        $this->assertSame(
            '<!-- wp:divi/section --><!-- wp:group --><div class="g">' . "\n" . self::PARA_B
            . '</div><!-- /wp:group --><!-- wp:divi/column /--><!-- /wp:divi/section -->',
            $layout->toContent()
        );
        $this->assertCount(1, $layout->find('0.0')->children);
    }

    public function testMoveOutOfCoreGroupKeepsWrapperHtml(): void
    {
        $layout = Layout::fromContent($this->groupContent());
        $path = $layout->move('0.0.0', '0.1', 0);

        $this->assertSame('0.1.0', $path);
        $this->assertSame(
            '<!-- wp:divi/section --><!-- wp:group --><div class="g">' . "\n" . self::PARA_B
            . '</div><!-- /wp:group --><!-- wp:divi/column -->' . self::PARA_A . '<!-- /wp:divi/column --><!-- /wp:divi/section -->',
            $layout->toContent()
        );
    }

    public function testFailedMoveLeavesTreeUntouched(): void
    {
        $layout = Layout::fromContent($this->groupContent());
        try {
            $layout->move('0.0.0', '0.0', 0);
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertSame($this->groupContent(), $layout->toContent());
            $this->assertCount(2, $layout->find('0.0')->children);
        }
    }

    private function unparsedContent(): string
    {
        return '<!-- wp:divi/section --><!-- wp:divi/row {"a":} /--><!-- /wp:divi/section -->';
    }

    public function testMergeOnUnparsableAttrsIsRefused(): void
    {
        $layout = Layout::fromContent($this->unparsedContent());
        try {
            $layout->updateAttrs('0.0', ['b' => 1]);
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertStringContainsString('"0.0"', $e->getMessage());
            $this->assertStringContainsString('not valid JSON', $e->getMessage());
            $this->assertSame($this->unparsedContent(), $layout->toContent());
        }
    }

    public function testReplaceOnUnparsableAttrsIsAllowed(): void
    {
        $layout = Layout::fromContent($this->unparsedContent());
        $layout->updateAttrs('0.0', ['b' => 1], true);

        $this->assertSame('<!-- wp:divi/section --><!-- wp:divi/row {"b":1} /--><!-- /wp:divi/section -->', $layout->toContent());
    }

    public function testInsertIntoVoidBlockWithUnparsableAttrsIsRefused(): void
    {
        $layout = Layout::fromContent($this->unparsedContent());
        try {
            $layout->insert('0.0', 0, Node::block('divi/column', null));
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertStringContainsString('not valid JSON', $e->getMessage());
            $this->assertSame($this->unparsedContent(), $layout->toContent());
        }
    }

    public function testDeleteAndStructureChangesStillWorkAroundUnparsableAttrs(): void
    {
        $layout = Layout::fromContent('<!-- wp:divi/row {"a":} --><!-- wp:divi/column /--><!-- wp:divi/column /--><!-- /wp:divi/row -->');
        $layout->delete('0.0');

        $this->assertSame('<!-- wp:divi/row {"a":} --><!-- wp:divi/column /--><!-- /wp:divi/row -->', $layout->toContent());
    }

    public function testIncompleteParseBlocksEveryMutation(): void
    {
        $content = '<!-- wp:divi/section {"a":"' . str_repeat('x', 200) . '"} --><!-- wp:divi/row /--><!-- /wp:divi/section -->';
        $old = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');
        try {
            $layout = Layout::fromContent($content);
        } finally {
            ini_set('pcre.backtrack_limit', $old);
        }

        $this->assertFalse($layout->isComplete());
        $this->assertSame($content, $layout->toContent());
        $mutations = [
            function () use ($layout) { $layout->updateAttrs('0', ['a' => 1]); },
            function () use ($layout) { $layout->insert(null, 0, Node::block('divi/section', null)); },
            function () use ($layout) { $layout->move('0', null, 0); },
            function () use ($layout) { $layout->delete('0'); },
            function () use ($layout) { $layout->replaceRoots([], true); },
        ];
        foreach ($mutations as $mutation) {
            try {
                $mutation();
                $this->fail('Expected LayoutException');
            } catch (LayoutException $e) {
                $this->assertStringContainsString('could not be parsed completely (PCRE error', $e->getMessage());
            }
        }
    }

    public function testNormalLayoutIsComplete(): void
    {
        $this->assertTrue($this->layout()->isComplete());
        $this->assertNull($this->layout()->incompleteReason());
    }

    /** @return array<string, array{0: string}> */
    public function malformedProvider(): array
    {
        return [
            'unclosed opener' => ["<!-- wp:divi/section -->\n<!-- wp:divi/row /-->\n"],
            'stray closer' => ["<!-- wp:divi/section /-->\n<!-- /wp:divi/row -->\n"],
            'mismatched closer' => ["<!-- wp:divi/section -->\n<!-- wp:divi/row -->\n<!-- /wp:divi/section -->\n<!-- /wp:divi/row -->"],
        ];
    }

    /** @dataProvider malformedProvider */
    public function testMalformedStructureIsIncompleteButLossless(string $content): void
    {
        $layout = Layout::fromContent($content);

        $this->assertFalse($layout->isComplete());
        $this->assertMatchesRegularExpression('/^unclosed or mismatched block near byte \d+$/', (string) $layout->incompleteReason());
        $this->assertSame($content, $layout->toContent());
        $mutations = [
            function () use ($layout) { $layout->updateAttrs('0', ['a' => 1]); },
            function () use ($layout) { $layout->insert(null, 0, Node::block('divi/section', null)); },
            function () use ($layout) { $layout->move('0', null, 0); },
            function () use ($layout) { $layout->delete('0'); },
            function () use ($layout) { $layout->replaceRoots([], true); },
        ];
        foreach ($mutations as $mutation) {
            try {
                $mutation();
                $this->fail('Expected LayoutException');
            } catch (LayoutException $e) {
                $this->assertStringContainsString('could not be parsed completely (unclosed or mismatched block near byte', $e->getMessage());
            }
        }
        $this->assertSame($content, $layout->toContent());
    }

    public function testIncompleteReasonNamesTheOffset(): void
    {
        $layout = Layout::fromContent("<p>x</p><!-- wp:divi/section -->");

        $this->assertSame('unclosed or mismatched block near byte 8', $layout->incompleteReason());
    }

    public function testUpdateAttrsOnNonDiviBlockIsRejected(): void
    {
        $layout = Layout::fromContent("<!-- wp:paragraph {\"align\":\"left\"} -->\n<p>Hi</p>\n<!-- /wp:paragraph -->");

        try {
            $layout->updateAttrs('0', ['align' => 'right']);
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertSame('Attributes can only be changed on Divi blocks; "core/paragraph" at path "0" is not one.', $e->getMessage());
        }
    }

    public function testContentHashEqualsSha1PrefixOfContent(): void
    {
        foreach ([$this->fixture(), $this->unwrapped(), '', "plain <b>html</b>\n"] as $content) {
            $this->assertSame(substr(sha1($content), 0, 10), Layout::fromContent($content)->contentHash());
        }
    }

    public function testTopNodesIncludeFreeHtml(): void
    {
        $layout = Layout::fromContent($this->unwrapped());

        $this->assertGreaterThan(count($layout->roots()), count($layout->topNodes()));
    }

    /** @dataProvider badPaths */
    public function testNonCanonicalPathsAreRejected(string $path): void
    {
        $this->expectException(LayoutException::class);
        $this->expectExceptionMessage('Invalid path');
        $this->layout()->find($path);
    }

    public function badPaths(): array
    {
        return [['0.01'], ['00'], [' 0'], ["0\n"], ['0 '], ['0.'], ['']];
    }

    public function testWrapperStateIsRecomputedAfterOperation(): void
    {
        $layout = Layout::fromContent('<!-- wp:divi/placeholder --><!-- wp:divi/section /--><!-- /wp:divi/placeholder --><!-- wp:divi/section /-->');
        $this->assertFalse($layout->isWrapped());
        $layout->delete('1');

        $this->assertTrue($layout->isWrapped());
        $this->assertCount(1, $layout->roots());
    }

    public function testOutlineAttrsAreCopies(): void
    {
        $layout = $this->layout();
        $before = json_encode($layout->find('0')->attrs);
        $outline = $layout->outline(true);
        $outline[0]['attrs']->module->decoration = 'changed';
        $outline[0]['attrs']->extra = 1;

        $this->assertSame($before, json_encode($layout->find('0')->attrs));
    }

    public function testEmptyListsAndObjectsSurviveParseOutlineReplaceSerialize(): void
    {
        $content = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"a":[],"b":{},"c":[1],"style":[]} /--><!-- /wp:divi/placeholder -->';
        $layout = Layout::fromContent($content);
        $copy = $layout->outline(true)[0]['attrs'];
        $this->assertSame('{"a":[],"b":{},"c":[1],"style":[]}', json_encode($copy));

        $layout->updateAttrs('0', $copy, true);

        $this->assertSame($content, $layout->toContent());
    }

    public function testMergePatchWithEmptyListWritesEmptyList(): void
    {
        $layout = Layout::fromContent('<!-- wp:divi/placeholder --><!-- wp:divi/section {"k":1} /--><!-- /wp:divi/placeholder -->');
        $layout->updateAttrs('0', json_decode('{"x":[]}'));

        $this->assertStringContainsString('{"k":1,"x":[]}', $layout->toContent());
    }

    public function testTextValueEndingInBackslashIsRefused(): void
    {
        $layout = $this->layout();
        $layout->updateAttrs('0', json_decode('{"note":"ends with a backslash\\\\"}'));

        try {
            $layout->toContent();
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertSame('Attributes of divi/section cannot be stored safely (a text value ends with a backslash or is not valid JSON).', $e->getMessage());
        }
    }

    public function testNormalTextWithQuotesAndBackslashesInsideIsStillStored(): void
    {
        $layout = $this->layout();
        $layout->updateAttrs('0', json_decode('{"note":"a \\"quote\\" and a back\\\\slash inside"}'));

        $this->assertStringContainsString('back\\\\slash',$layout->toContent());
    }

    public function testInsertIntoDiviParentWithHtmlBetweenChildrenIsRefused(): void
    {
        $content = "<!-- wp:divi/section -->
<!-- wp:divi/row /-->
<div>real html</div>
<!-- wp:divi/row /-->
<!-- /wp:divi/section -->";
        $layout = Layout::fromContent($content);

        try {
            $layout->insert('0', 0, Node::block('divi/row', null));
            $this->fail('Expected LayoutException');
        } catch (LayoutException $e) {
            $this->assertStringContainsString('contains HTML between its child modules', $e->getMessage());
        }
        $this->assertSame($content, $layout->toContent());

        // Deleting keeps the HTML around the remaining children, so it stays allowed.
        $layout->delete('0.1');
        $this->assertStringContainsString('<div>real html</div>', $layout->toContent());
    }
}
