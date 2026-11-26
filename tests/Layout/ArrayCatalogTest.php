<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\Catalog;
use PHPUnit\Framework\TestCase;

final class ArrayCatalogTest extends TestCase
{
    public function testEmptyCatalog(): void
    {
        $catalog = new ArrayCatalog([]);

        $this->assertInstanceOf(Catalog::class, $catalog);
        $this->assertTrue($catalog->isEmpty());
        $this->assertFalse($catalog->knows('divi/text'));
        $this->assertSame([], $catalog->names());
        $this->assertSame([], $catalog->attrKeys('divi/text'));
        $this->assertFalse($catalog->pairObserved(null, 'divi/section'));
    }

    public function testModules(): void
    {
        $catalog = new ArrayCatalog(['divi/text' => ['content', 'module'], 'divi/image' => []]);

        $this->assertFalse($catalog->isEmpty());
        $this->assertTrue($catalog->knows('divi/text'));
        $this->assertTrue($catalog->knows('divi/image'));
        $this->assertFalse($catalog->knows('divi/txt'));
        $this->assertSame(['divi/image', 'divi/text'], $catalog->names());
        $this->assertSame(['content', 'module'], $catalog->attrKeys('divi/text'));
        $this->assertSame([], $catalog->attrKeys('divi/image'));
        $this->assertSame([], $catalog->attrKeys('divi/unknown'));
    }

    public function testObservedPairs(): void
    {
        $catalog = new ArrayCatalog(['divi/section' => []], [[null, 'divi/section'], ['divi/section', 'divi/text']]);

        $this->assertTrue($catalog->pairObserved(null, 'divi/section'));
        $this->assertTrue($catalog->pairObserved('divi/section', 'divi/text'));
        $this->assertFalse($catalog->pairObserved(null, 'divi/text'));
        $this->assertFalse($catalog->pairObserved('divi/text', 'divi/section'));
    }

    public function testContainersAndItems(): void
    {
        $catalog = new ArrayCatalog([], [], ['divi/accordion' => ['divi/accordion-item'], 'divi/tabs' => ['divi/tab']]);

        $this->assertSame(['divi/accordion-item'], $catalog->itemsOf('divi/accordion'));
        $this->assertSame(['divi/accordion'], $catalog->containersOf('divi/accordion-item'));
        $this->assertSame([], $catalog->itemsOf('divi/text'));
        $this->assertSame([], $catalog->containersOf('divi/text'));
        $this->assertSame([], (new ArrayCatalog([]))->containersOf('divi/accordion-item'), 'no container information by default');
    }
}
