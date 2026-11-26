<?php
namespace Divi5Mcp\Tests\Perf;

use Divi5Mcp\Layout\Node;
use Divi5Mcp\Translate\PageStrings;
use PHPUnit\Framework\TestCase;

final class PageStringsTest extends TestCase
{
    private function text(string $html): Node
    {
        return Node::block('divi/text', json_decode(json_encode(['content' => ['innerContent' => ['desktop' => ['value' => $html]]]])));
    }

    public function testSegmentsSplitBlocksAndKeepWhole(): void
    {
        $seg = PageStrings::segments([$this->text('<h2>Welkom &amp; hallo</h2><p>Eerste <b>alinea</b>.</p><p>https://x.test</p>')]);
        $this->assertSame(['Welkom & hallo', 'Eerste alinea.'], array_slice($seg, 0, 2));
        $this->assertNotContains('https://x.test', $seg, 'URLs are not prose');
        $this->assertContains('Welkom & hallo Eerste alinea. https://x.test', $seg, 'whole text of the value is a candidate (merged block)');
    }

    public function testPartitionIsExact(): void
    {
        $rows = [
            ['id' => 1, 'original' => 'Welkom', 'translated' => '', 'status' => 0, 'block_type' => 0],
            ['id' => 2, 'original' => 'welkom', 'translated' => 'x', 'status' => 2, 'block_type' => 0],
            ['id' => 3, 'original' => 'Dubbel', 'translated' => '', 'status' => 0, 'block_type' => 0],
            ['id' => 4, 'original' => 'Dubbel', 'translated' => '', 'status' => 0, 'block_type' => 0],
        ];
        $p = PageStrings::partition(['Welkom', 'Dubbel', 'Onbekend'], $rows);
        $this->assertSame([1], array_column($p['matched'], 'id'), 'case differences do not match');
        $this->assertSame(['Dubbel'], $p['ambiguous']);
        $this->assertSame(['Onbekend'], $p['unmatched']);
    }

    public function testLabelsAndHash(): void
    {
        $this->assertSame('untranslated', PageStrings::label(0, ''));
        $this->assertSame('machine', PageStrings::label(1, 'a'));
        $this->assertSame('manual', PageStrings::label(2, 'a'));
        $a = [['id' => 2, 'original' => 'b', 'translated' => '', 'status' => 0], ['id' => 1, 'original' => 'a', 'translated' => 'x', 'status' => 2]];
        $this->assertSame(PageStrings::hash($a), PageStrings::hash(array_reverse($a)), 'order independent');
        $b = $a;
        $b[0]['translated'] = 'y';
        $this->assertNotSame(PageStrings::hash($a), PageStrings::hash($b));
        $this->assertSame(16, strlen(PageStrings::hash($a)));
    }
}
