<?php
namespace Divi5Mcp\Tests\Site;

use Divi5Mcp\Site\MenuTree;
use PHPUnit\Framework\TestCase;

final class MenuTreeTest extends TestCase
{
    public function testUrls(): void
    {
        foreach (['https://a.test/x', 'http://a.test', '/over-ons', '#top', 'mailto:a@b.test', 'tel:+31612345678'] as $ok) {
            $this->assertNull(MenuTree::urlProblem($ok), $ok);
        }
        foreach (['javascript:alert(1)', 'data:text/html,x', '//evil.test', 'ftp://a.test', '', 'www.a.test', "/a\nb", 'https://a b'] as $bad) {
            $this->assertNotNull(MenuTree::urlProblem($bad), $bad);
        }
    }

    /** @dataProvider unsafeUrls */
    public function testUnsafeUrlsAreRefused(string $url): void
    {
        $this->assertNotNull(MenuTree::urlProblem($url), json_encode($url));
    }

    public function unsafeUrls(): array
    {
        return [
            'backslash host' => ['/\\evil.example'],
            'double backslash' => ['/\\\\evil.example'],
            'slash backslash path' => ['/a\\b'],
            'backslash in absolute url' => ['https://a.test\\@evil.example/'],
            'backslash after scheme' => ['https:\\\\evil.example'],
            'tab' => ["/a\tb"],
            'tab after slash' => ["/\t/evil.example"],
            'newline in host' => ["https://a.test\n.evil/"],
            'space' => ['/a b'],
            'space in mailto' => ['mailto:a@b.test c'],
            'nbsp' => ["/a\xC2\xA0b"],
            'zero width space' => ["/\xE2\x80\x8B/evil.example"],
            'del' => ["/a\x7fb"],
            'invalid utf8' => ["/a\xFFb"],
            'protocol relative' => ['//evil.example'],
            'slash only host-ish' => ['///evil.example'],
        ];
    }

    public function testRelativeUrlsStillWork(): void
    {
        foreach (['/', '/over-ons', '/a/b?x=1#y', '/caf%C3%A9', '/ü'] as $ok) {
            $this->assertNull(MenuTree::urlProblem($ok), $ok);
        }
    }

    public function testOptionalFieldsAreNullWhenNotPassed(): void
    {
        $t = MenuTree::fromSpec([['type' => 'page', 'object_id' => 5]]);
        foreach (['title', 'target', 'classes', 'description', 'attr_title', 'xfn'] as $key) {
            $this->assertArrayHasKey($key, $t[0]);
            $this->assertNull($t[0][$key], $key . ' not passed means "keep what is there"');
        }
        $t = MenuTree::fromSpec([['type' => 'page', 'object_id' => 5, 'title' => 'Over', 'target' => '', 'classes' => [], 'description' => 'D', 'attr_title' => 'A', 'xfn' => 'nofollow me']]);
        $this->assertSame('Over', $t[0]['title']);
        $this->assertSame('', $t[0]['target']);
        $this->assertSame([], $t[0]['classes']);
        $this->assertSame('D', $t[0]['description']);
        $this->assertSame('A', $t[0]['attr_title']);
        $this->assertSame('nofollow me', $t[0]['xfn']);
    }

    public function testXfnMustBeWords(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MenuTree::fromSpec([['type' => 'page', 'object_id' => 5, 'xfn' => 'a"b']]);
    }

    public function testSpecNormalises(): void
    {
        $t = MenuTree::fromSpec([
            ['type' => 'page', 'object_id' => 5, 'children' => [['type' => 'custom', 'url' => '/x', 'title' => 'X', 'classes' => 'a b', 'target' => '_blank']]],
            ['type' => 'category', 'object_id' => '3'],
        ]);
        $this->assertSame('post_type', $t[0]['db_type']);
        $this->assertSame('taxonomy', $t[1]['db_type']);
        $this->assertSame(3, $t[1]['object_id']);
        $this->assertSame(['a', 'b'], $t[0]['children'][0]['classes']);
        $this->assertSame('custom:/x', MenuTree::key($t[0]['children'][0]));
    }

    /** @dataProvider badSpecs */
    public function testSpecRefuses($spec): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MenuTree::fromSpec($spec);
    }

    public function badSpecs(): array
    {
        return [
            'not list' => [['a' => 1]],
            'bad type' => [[['type' => 'tag', 'object_id' => 1]]],
            'no object' => [[['type' => 'page']]],
            'custom without title' => [[['type' => 'custom', 'url' => '/x']]],
            'bad url' => [[['type' => 'custom', 'url' => 'javascript:x', 'title' => 'x']]],
            'bad target' => [[['type' => 'page', 'object_id' => 1, 'target' => '_top']]],
            'bad class' => [[['type' => 'page', 'object_id' => 1, 'classes' => ['a"b']]]],
            'too deep' => [self::deep(6)],
        ];
    }

    private static function deep(int $n): array
    {
        $node = ['type' => 'page', 'object_id' => 1];
        for ($i = 1; $i < $n; $i++) {
            $node = ['type' => 'page', 'object_id' => 1, 'children' => [$node]];
        }
        return [$node];
    }

    public function testPlanMatchesInPlace(): void
    {
        $existing = [
            ['id' => 10, 'key' => 'post_type:page:5'],
            ['id' => 11, 'key' => 'custom:/x'],
            ['id' => 12, 'key' => 'post_type:page:5'],
            ['id' => 13, 'key' => 'custom:/gone'],
        ];
        $wanted = MenuTree::fromSpec([
            ['type' => 'page', 'object_id' => 5, 'children' => [['type' => 'custom', 'url' => '/x', 'title' => 'X']]],
            ['type' => 'page', 'object_id' => 5],
            ['type' => 'page', 'object_id' => 9],
        ]);
        $plan = MenuTree::plan($existing, $wanted);
        $this->assertSame(['0' => 10, '0.0' => 11, '1' => 12], $plan['matches']);
        $this->assertSame([13], $plan['delete']);
        $this->assertSame(1, $plan['create']);
    }

    public function testBuildTree(): void
    {
        $tree = MenuTree::buildTree([
            ['id' => 3, 'parent' => 1, 'position' => 3],
            ['id' => 1, 'parent' => 0, 'position' => 1],
            ['id' => 2, 'parent' => 1, 'position' => 2],
            ['id' => 4, 'parent' => 99, 'position' => 4],
            ['id' => 5, 'parent' => 5, 'position' => 5],
        ]);
        $this->assertSame([1, 4, 5], array_column($tree, 'id'));
        $this->assertSame([2, 3], array_column($tree[0]['children'], 'id'));
    }
}
