<?php
namespace Divi5Mcp\Tests\Translate;

use Divi5Mcp\Translate\PageInventory;
use PHPUnit\Framework\TestCase;

final class PageInventoryTest extends TestCase
{
    private static function row(int $id, string $translated = '', int $status = 0, int $blockType = 0): array
    {
        return ['id' => $id, 'translated' => $translated, 'status' => $status, 'block_type' => $blockType];
    }

    public function testKindsAndAttributeStrings(): void
    {
        $r = PageInventory::build(
            [['s' => 'Welkom', 't' => 'text', 'p' => true], ['s' => 'Een foto van de zaak', 't' => 'image_alt'], ['s' => 'Over ons', 't' => 'page_title'], ['s' => 'Omschrijving', 't' => 'meta_desc']],
            [],
            [],
            ['Welkom' => [self::row(1)], 'Een foto van de zaak' => [self::row(2, 'A photo', 1)], 'Over ons' => [self::row(3, 'About', 2)], 'Omschrijving' => [self::row(4)]],
            []
        );
        $this->assertSame(['text', 'alt', 'page_title', 'meta'], array_column($r['items'], 'kind'));
        $this->assertSame(['untranslated', 'machine', 'manual', 'untranslated'], array_column($r['items'], 'status'));
        $this->assertSame('r1', $r['items'][0]['key']);
        $this->assertTrue($r['items'][0]['in_post']);
        $this->assertSame([], $r['not_settable']);
    }

    public function testDuplicatesAreOneItemWithAllRows(): void
    {
        $r = PageInventory::build([['s' => 'Dubbel', 't' => 'text'], ['s' => 'Dubbel', 't' => 'text']], [], [], ['Dubbel' => [self::row(3), self::row(4, 'Double', 1)]], []);
        $this->assertCount(1, $r['items']);
        $this->assertSame([3, 4], $r['items'][0]['ids']);
        $this->assertSame('Double', $r['items'][0]['translated'], 'the row TranslatePress serves (first with a translation)');
        $this->assertSame('r4', $r['items'][0]['key']);
    }

    public function testInlineParagraphBecomesBlockCandidateAndHidesPieces(): void
    {
        $html = 'Wij leggen <strong>tegels</strong> in <a href="/x/">Eindhoven</a>.';
        $entries = [['s' => 'Kop', 't' => 'text'], ['s' => 'Wij leggen', 't' => 'text'], ['s' => 'tegels', 't' => 'text'], ['s' => 'in', 't' => 'text'], ['s' => 'Eindhoven', 't' => 'text'], ['s' => 'Eindhoven', 't' => 'text']];
        $rows = ['Kop' => [self::row(1)], 'Wij leggen' => [self::row(2)], 'tegels' => [self::row(3)], 'in' => [self::row(4)], 'Eindhoven' => [self::row(5)]];
        $r = PageInventory::build($entries, [['html' => $html, 'pieces' => ['Wij leggen', 'tegels', 'in', 'Eindhoven']]], [], $rows, []);
        $this->assertSame(['Kop', $html, 'Eindhoven'], array_column($r['items'], 'original'), 'the second "Eindhoven" stands alone, so it stays listed');
        $this->assertSame('block_new', $r['items'][1]['kind']);
        $this->assertSame(PageInventory::blockKey($html), $r['items'][1]['key']);
        $this->assertSame('absent', $r['items'][1]['sig']);
    }

    public function testManualPiecesWinOverANewBlockButAnActiveBlockIsListed(): void
    {
        $html = 'A <b>B</b>';
        $c = [['html' => $html, 'pieces' => ['A', 'B']]];
        $r = PageInventory::build([['s' => 'A', 't' => 'text'], ['s' => 'B', 't' => 'text']], $c, [], ['A' => [self::row(1, 'X', 2)], 'B' => [self::row(2)]], []);
        $this->assertSame(['A', 'B'], array_column($r['items'], 'original'));
        $r = PageInventory::build([['s' => $html, 't' => 'block']], [], [], [$html => [self::row(9, 'C <b>D</b>', 2, 1)]], []);
        $this->assertSame('block', $r['items'][0]['kind']);
    }

    public function testMissingRowsAndGettext(): void
    {
        $r = PageInventory::build([['s' => 'Nergens', 't' => 'text']], [], [7, 0, 7, 8], [], [7 => ['id' => 7, 'original' => 'Read more', 'translated' => '', 'status' => 0]]);
        $this->assertSame('gettext', $r['items'][0]['kind']);
        $this->assertSame('g7', $r['items'][0]['key']);
        $this->assertCount(1, $r['items']);
        $this->assertCount(2, $r['not_settable']);
        $this->assertSame('Nergens', $r['not_settable'][0]['original']);
        $this->assertStringContainsString('again', $r['not_settable'][1]['reason']);
    }

    public function testBlockCandidateHtml(): void
    {
        $this->assertTrue(PageInventory::blockCandidateHtml('Een <strong>vet</strong> woord', 3));
        $this->assertFalse(PageInventory::blockCandidateHtml('Een <strong>vet</strong> woord', 1), 'one piece is just a string');
        $this->assertFalse(PageInventory::blockCandidateHtml('Tekst <img src="x.jpg" alt="y"> meer', 2), 'images keep their own alt string');
        $this->assertFalse(PageInventory::blockCandidateHtml('Tekst <span data-no-translation>x</span>', 2));
        $this->assertFalse(PageInventory::blockCandidateHtml('Alleen tekst', 2));
    }

    public function testFilterAndPagingUnderBudget(): void
    {
        $items = [];
        for ($i = 0; $i < 30; $i++) {
            $items[] = ['key' => 'r' . $i, 'original' => str_repeat('x', 200), 'translated' => '', 'status' => $i % 2 ? 'manual' : 'untranslated', 'kind' => 'text', 'in_post' => false];
        }
        $items[] = ['key' => 'g1', 'original' => 'Read more', 'translated' => '', 'status' => 'untranslated', 'kind' => 'gettext', 'in_post' => false];
        $this->assertCount(15, PageInventory::filter($items, 'untranslated'), 'gettext is left out of untranslated');
        $this->assertCount(1, PageInventory::filter($items, 'gettext'));
        $p = PageInventory::page($items, 0, 100, 2500);
        $this->assertLessThan(2600, strlen((string) json_encode($p['page'])));
        $this->assertSame(count($p['page']), $p['next_offset']);
        $last = PageInventory::page($items, 29, 100, 25000);
        $this->assertNull($last['next_offset']);
        $this->assertArrayNotHasKey('sig', $last['page'][0]);
    }

    public function testDecidePerPair(): void
    {
        $rows = [self::row(1, 'Old', 1)];
        $sig = PageInventory::sig($rows);
        $this->assertSame('write', PageInventory::decide($sig, $sig, $rows, 'New'));
        $changed = [self::row(1, 'Someone else', 2)];
        $this->assertSame('conflict', PageInventory::decide($sig, PageInventory::sig($changed), $changed, 'New'));
        $this->assertSame('unchanged', PageInventory::decide($sig, PageInventory::sig($changed), $changed, 'Someone else'));
        $this->assertSame('write', PageInventory::decide('absent', 'absent', [], 'Nieuw blok'));
        $this->assertSame('absent', PageInventory::sig([]));
    }
    public function testAltAndMetaTextsOfARenderedPage(): void
    {
        $html = '<html><head><title>Werkwijze &amp; prijzen</title><meta name="description" content="Wij leggen tegels"><meta property=\'og:title\' content="Werkwijze"><meta content="Tegels in Brabant" property="og:description"><meta name="viewport" content="width=device-width"><meta name="robots" content="index"></head>'
            . '<body><svg><title>icoon</title></svg><img src="a.jpg" alt="Een tegelvloer"><IMG ALT=\'Een badkamer\' src="b.jpg"><img src="c.jpg" alt=""><img src="d.jpg" alt="Een tegelvloer"></body></html>';
        $this->assertSame([
            ['original' => 'Werkwijze & prijzen', 'kind' => 'page_title'],
            ['original' => 'Wij leggen tegels', 'kind' => 'meta'],
            ['original' => 'Werkwijze', 'kind' => 'meta'],
            ['original' => 'Tegels in Brabant', 'kind' => 'meta'],
            ['original' => 'Een tegelvloer', 'kind' => 'alt'],
            ['original' => 'Een badkamer', 'kind' => 'alt'],
        ], PageInventory::altAndMetaTexts($html));
        $this->assertSame([], PageInventory::altAndMetaTexts('<p>no attributes</p>'));
    }
}
