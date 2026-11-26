<?php
namespace Divi5Mcp\Tests\Source;

use Divi5Mcp\Source\SourceGuard;
use Divi5Mcp\Source\SourceSearch;
use PHPUnit\Framework\TestCase;

final class SourceTest extends TestCase
{
    /** @dataProvider goodPaths */
    public function testRelativePathsAreCleaned(string $input, string $expected): void
    {
        $this->assertSame($expected, SourceGuard::relative($input));
    }

    public function goodPaths(): array
    {
        return [
            ['includes/builder/module.json', 'includes/builder/module.json'],
            ['./includes//builder/./Module.PHP', 'includes/builder/Module.PHP'],
            ['includes\\builder\\a.json', 'includes/builder/a.json'],
            ['  a.php  ', 'a.php'],
            ['dir/file.with.dots.json', 'dir/file.with.dots.json'],
        ];
    }

    /** @dataProvider badPaths */
    public function testPathsThatCouldEscapeOrAreTheWrongTypeAreRefused(string $input, string $needle): void
    {
        try {
            SourceGuard::relative($input);
            $this->fail('expected a refusal for ' . $input);
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function badPaths(): array
    {
        return [
            'empty' => ['', 'required'],
            'blank' => ['   ', 'required'],
            'dots only' => ['./', 'required'],
            'parent' => ['../wp-config.php', '".." is not allowed'],
            'parent deeper' => ['includes/../../wp-config.php', '".." is not allowed'],
            'parent backslash' => ['includes\\..\\..\\wp-config.php', '".." is not allowed'],
            'parent middle' => ['a/b/../c.php', '".." is not allowed'],
            'absolute unix' => ['/etc/passwd.php', 'Absolute paths'],
            'absolute root config' => ['/var/www/html/wp-config.php', 'Absolute paths'],
            'absolute backslash' => ['\\\\server\\share\\a.php', 'Absolute paths'],
            'drive letter' => ['C:\\wp\\wp-config.php', 'Absolute paths'],
            'drive relative' => ['C:wp-config.php', 'Absolute paths'],
            'stream wrapper' => ['php://filter/resource=wp-config.php', 'Stream wrappers'],
            'phar' => ['phar://x.phar/a.php', 'Stream wrappers'],
            'file url' => ['file:///etc/passwd.php', 'Stream wrappers'],
            'tilde' => ['~root/a.php', 'Stream wrappers'],
            'null byte' => ["a.php\0.txt", 'control characters'],
            'newline' => ["a\n.php", 'control characters'],
            'wrong extension' => ['readme.txt', 'Only .php and .json'],
            'config extension' => ['wp-config.php.bak', 'Only .php and .json'],
            'no extension' => ['LICENSE', 'Only .php and .json'],
            'env file' => ['.env', 'Only .php and .json'],
            'js file' => ['assets/app.js', 'Only .php and .json'],
            'vendor' => ['vendor/autoload.php', 'vendor'],
            'node_modules' => ['a/node_modules/x/y.json', 'node_modules'],
            'git' => ['.git/config.php', '.git'],
        ];
    }

    public function testInsideChecksTheWholePathSegmentNotJustThePrefix(): void
    {
        $this->assertTrue(SourceGuard::isInside('/var/www/html/wp-content/themes/Divi', '/var/www/html/wp-content/themes/Divi/includes/a.php'));
        $this->assertTrue(SourceGuard::isInside('/root/', '/root/a.php'));
        $this->assertFalse(SourceGuard::isInside('/root', '/root'), 'the root itself is not a file');
        $this->assertFalse(SourceGuard::isInside('/root', '/root-evil/a.php'));
        $this->assertFalse(SourceGuard::isInside('/root/Divi', '/root/DiviEvil/a.php'));
        $this->assertFalse(SourceGuard::isInside('/var/www/html/wp-content/themes/Divi', '/var/www/html/wp-config.php'));
        $this->assertFalse(SourceGuard::isInside('/root', '/rootx'));
        $this->assertFalse(SourceGuard::isInside('/root', ''));
        $this->assertFalse(SourceGuard::isInside('', '/a.php'));
        $this->assertTrue(SourceGuard::isInside('C:\\www\\Divi', 'C:\\www\\Divi\\includes\\a.php'));
    }

    /** @dataProvider globs */
    public function testGlobsMatchTheRelativePath(string $glob, string $path, bool $matches): void
    {
        $this->assertSame($matches, SourceGuard::globMatches($glob, $path), $glob . ' vs ' . $path);
    }

    public function globs(): array
    {
        return [
            ['', 'a/b.php', true],
            ['*module.json', 'includes/Section/module.json', true],
            ['*MODULE.JSON', 'includes/Section/module.json', true],
            ['*module.json', 'includes/Section/module.php', false],
            ['*GlobalData*', 'includes/GlobalData/GlobalData.php', true],
            ['module.json', 'a/b/module.json', true],
            ['module.json', 'a/b/xmodule.json', false],
            ['includes/*.php', 'includes/a.php', true],
            ['includes/*.php', 'other/a.php', false],
            ['a?.php', 'ab.php', true],
            ['a.php', 'aXphp', false],
            ['(x)+.php', '(x)+.php', true],
        ];
    }

    public function testSkippedDirectories(): void
    {
        foreach (['node_modules', 'vendor', '.git', 'VENDOR'] as $name) {
            $this->assertTrue(SourceGuard::skipDirectory($name), $name);
        }
        $this->assertFalse(SourceGuard::skipDirectory('includes'));
        $this->assertTrue(SourceGuard::allowedExtension('a/B.JSON'));
        $this->assertFalse(SourceGuard::allowedExtension('a.phtml'));
    }

    /** @dataProvider badRegexes */
    public function testCatastrophicOrUnsupportedRegexesAreRefused(string $pattern): void
    {
        $this->assertNotNull(SourceSearch::regexProblem($pattern), $pattern);
        $this->expectException(\InvalidArgumentException::class);
        SourceSearch::matcher($pattern, true);
    }

    public function badRegexes(): array
    {
        return [
            ['(a+)+$'],
            ['(a|aa)*'],
            ['(?:a)'],
            ['(?=a)b'],
            ['a**'],
            ['a+*'],
            ['a{2}{3}'],
            ['*a'],
            ['a{500}'],
            ['a{1,999}'],
            ['\\1'],
            [str_repeat('a', 201)],
            ["a\nb"],
            ['[a-'],
        ];
    }

    public function testSimpleRegexesWork(): void
    {
        $matcher = SourceSearch::matcher('anim\\w+|"scroll"', true);
        $this->assertSame(5, SourceSearch::find('  an animation here', 'x', $matcher));
        $this->assertNotNull(SourceSearch::find('x "SCROLL" y', 'x', $matcher));
        $this->assertNull(SourceSearch::find('nothing', 'x', $matcher));
        $this->assertNotNull(SourceSearch::find('a~b', '', SourceSearch::matcher('a~b', true)), 'the delimiter is escaped');
        $this->assertNotNull(SourceSearch::find('size: 12', '', SourceSearch::matcher('size:\\s*\\d{1,3}', true)));
        $this->assertNull(SourceSearch::matcher('literal', false));
        $this->expectException(\InvalidArgumentException::class);
        SourceSearch::matcher('', false);
    }

    public function testLiteralSearchIsCaseInsensitiveAndGivesContext(): void
    {
        $content = "<?php\nline two\nclass GlobalData {\n  // animation here\n  Animation again\n}\nlast";
        $hits = SourceSearch::inContent($content, 'animation', null, 1, 10);
        $this->assertCount(2, $hits);
        $this->assertSame(4, $hits[0]['line']);
        $this->assertSame('// animation here', $hits[0]['text']);
        $this->assertSame([['line' => 3, 'text' => 'class GlobalData {'], ['line' => 5, 'text' => 'Animation again']], $hits[0]['context']);
        $this->assertCount(1, SourceSearch::inContent($content, 'animation', null, 0, 1));
        $this->assertSame([], SourceSearch::inContent($content, 'animation', null, 0, 10)[0]['context']);
        $this->assertSame([], SourceSearch::inContent($content, 'absent', null, 1, 10));
        $this->assertCount(6, SourceSearch::inContent($content, 'animation', null, 99, 10)[0]['context'], 'the whole 7-line file minus the match line');
        $this->assertLessThanOrEqual(10, count(SourceSearch::inContent($content, 'animation', null, 99, 10)[0]['context']));
    }

    public function testRegexFailureIsReportedNotTreatedAsNoMatch(): void
    {
        $state = [];
        $hits = SourceSearch::inContent("one\ntwo", 'x', '~(~', 0, 10, null, $state);
        $this->assertSame([], $hits);
        $this->assertTrue($state['regex_failed']);
        $this->assertArrayHasKey('regex_error_code', $state);

        $ok = [];
        SourceSearch::inContent("one\ntwo", 'x', SourceSearch::matcher('tw\\w', true), 0, 10, null, $ok);
        $this->assertArrayNotHasKey('regex_failed', $ok);
    }

    public function testBacktrackLimitFailureIsReported(): void
    {
        $old = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0'); // the JIT does not use the backtrack limit
        ini_set('pcre.backtrack_limit', '10');
        try {
            $state = [];
            SourceSearch::inContent(str_repeat('a', 40) . 'b', 'x', '~^(a|aa)+$~i', 0, 10, null, $state);
            $this->assertTrue($state['regex_failed'] ?? false);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $old);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    public function testDeadlineStopsInsideTheLineLoop(): void
    {
        $content = implode("\n", array_fill(0, 50, 'animation'));
        $state = [];
        $hits = SourceSearch::inContent($content, 'animation', null, 0, 100, microtime(true) - 1, $state);
        $this->assertSame([], $hits);
        $this->assertTrue($state['timed_out']);
        $none = [];
        $this->assertCount(50, SourceSearch::inContent($content, 'animation', null, 0, 100, microtime(true) + 60, $none));
        $this->assertArrayNotHasKey('timed_out', $none);
    }

    public function testLongLinesAreClippedAroundTheMatch(): void
    {
        $line = str_repeat('x', 1000) . 'NEEDLE' . str_repeat('y', 1000);
        $hit = SourceSearch::inContent($line, 'needle', null, 0, 1)[0];
        $this->assertLessThanOrEqual(SourceSearch::TEXT_MAX + 6, strlen($hit['text']));
        $this->assertStringContainsString('NEEDLE', $hit['text']);
        $this->assertStringStartsWith('...', $hit['text']);
        $this->assertSame('short', SourceSearch::clip("  short  ", 0));
    }

    public function testJsonPointer(): void
    {
        $data = json_decode('{"attributes":{"module":{"settings":{"decoration":{"animation":{"a":1},"scroll":[]}}}},"a/b":{"c~d":5},"list":[10,20]}');
        $this->assertSame($data, SourceSearch::pointer($data, '')['value']);
        $hit = SourceSearch::pointer($data, '/attributes/module/settings/decoration/animation');
        $this->assertTrue($hit['found']);
        $this->assertSame(1, $hit['value']->a);
        $this->assertSame(5, SourceSearch::pointer($data, '/a~1b/c~0d')['value']);
        $this->assertSame(20, SourceSearch::pointer($data, '/list/1')['value']);
        $miss = SourceSearch::pointer($data, '/attributes/module/settings/decoration/sticky');
        $this->assertFalse($miss['found']);
        $this->assertSame(['animation', 'scroll'], $miss['valid_keys']);
        $this->assertSame(['settings'], SourceSearch::pointer($data, '/attributes/module/nothing/deeper')['valid_keys']);
        $this->expectException(\InvalidArgumentException::class);
        SourceSearch::pointer($data, 'attributes');
    }

    public function testJsonClip(): void
    {
        $small = SourceSearch::clipJson(['a' => 1]);
        $this->assertFalse($small['clipped']);
        $this->assertEquals(new \stdClass(), SourceSearch::clipJson([])['value']);
        $big = SourceSearch::clipJson(['blob' => str_repeat('z', 20000)]);
        $this->assertTrue($big['clipped']);
        $this->assertSame(12000, strlen($big['value']['truncated_json']));
        $this->assertGreaterThan(20000, $big['full_length']);
    }
}
