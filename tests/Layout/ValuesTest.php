<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\LayoutException;
use Divi5Mcp\Layout\Values;
use PHPUnit\Framework\TestCase;

final class ValuesTest extends TestCase
{
    public function testToObject(): void
    {
        $o = Values::toObject(['a' => ['b' => []], 'l' => [1, 2], 'e' => []]);

        $this->assertInstanceOf(\stdClass::class, $o);
        $this->assertInstanceOf(\stdClass::class, $o->a);
        $this->assertInstanceOf(\stdClass::class, $o->a->b);
        $this->assertInstanceOf(\stdClass::class, $o->e);
        $this->assertSame([1, 2], $o->l);
        $this->assertSame('{"a":{"b":{}},"l":[1,2],"e":{}}', json_encode($o));
    }

    public function testToObjectKeepsScalarsAndListsOfObjects(): void
    {
        $this->assertSame(5, Values::toObject(5));
        $o = Values::toObject([['k' => 1], ['k' => []]]);
        $this->assertSame('[{"k":1},{"k":{}}]', json_encode($o));
    }

    public function testMergePatch(): void
    {
        $base = Values::toObject(['a' => 1, 'b' => ['c' => 1, 'd' => 2], 'l' => [1, 2, 3], 'gone' => 'x']);
        $before = json_encode($base);

        $out = Values::mergePatch($base, ['a' => 2, 'b' => ['c' => null, 'e' => 3], 'l' => [9], 'gone' => null, 'new' => ['x' => null, 'y' => 1]]);

        $this->assertSame('{"a":2,"b":{"d":2,"e":3},"l":[9],"new":{"y":1}}', json_encode($out));
        $this->assertSame($before, json_encode($base));
    }

    public function testMergePatchWithNullBase(): void
    {
        $this->assertSame('{"a":1}', json_encode(Values::mergePatch(null, ['a' => 1, 'b' => null])));
    }

    public function testFromJsonKeepsEmptyListsAndObjects(): void
    {
        $json = '{"a":[],"b":{},"c":[1],"d":{"e":[],"f":[{"g":{}}]}}';
        $tree = json_decode($json);
        $copy = Values::fromJson($tree);

        $this->assertSame($json, json_encode($copy));
        $this->assertNotSame($tree, $copy);
        $this->assertNotSame($tree->d, $copy->d);
    }

    public function testMergePatchWithObjectFormPatchKeepsEmptyListsAndLists(): void
    {
        $base = json_decode('{"keep":[1,2],"x":{"old":1}}');
        $out = Values::mergePatch($base, json_decode('{"x":[],"y":{},"l":[{"k":[]}],"keep":null}'));

        $this->assertSame('{"x":[],"y":{},"l":[{"k":[]}]}', json_encode($out));
        $this->assertSame('{"keep":[1,2],"x":{"old":1}}', json_encode($base));
    }

    public function testMergePatchRejectsNonObject(): void
    {
        $this->expectException(LayoutException::class);
        Values::mergePatch(null, [1, 2]);
    }
}
