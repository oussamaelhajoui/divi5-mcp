<?php
namespace Divi5Mcp\Tests\Site;

use Divi5Mcp\Site\ChildThemeRules;
use PHPUnit\Framework\TestCase;

final class ChildThemeRulesTest extends TestCase
{
    public function testFileList(): void
    {
        $this->assertSame('functions.php', ChildThemeRules::file('functions.php'));
        foreach (['../functions.php', 'header.php', 'style.css ', null, 'FUNCTIONS.PHP'] as $bad) {
            try {
                ChildThemeRules::file($bad);
                $this->fail('accepted');
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testApply(): void
    {
        $cur = "<?php\n// a\n";
        $this->assertSame("<?php\n// a\nadd_action('x', 'y');\n", ChildThemeRules::apply($cur, ['append' => "add_action('x', 'y');"]));
        $this->assertSame("<?php\n// a\nb();\n", ChildThemeRules::apply("<?php\n// a", ['append' => "b();\r\n"]));
        $this->assertSame("<?php\n// b\n", ChildThemeRules::apply($cur, ['replace' => ['search' => '// a', 'replace' => '// b']]));
        $this->assertSame("x\n", ChildThemeRules::apply($cur, ['content' => "x\r\n"]));
        foreach ([[], ['content' => 'a', 'append' => 'b'], ['replace' => ['search' => 'zz', 'replace' => '']], ['replace' => ['search' => '', 'replace' => 'a']], ['append' => '  ']] as $bad) {
            try {
                ChildThemeRules::apply("<?php\n// a\n// a\n", $bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            ChildThemeRules::apply("<?php\n// a\n// a\n", ['replace' => ['search' => '// a', 'replace' => 'x']]);
            $this->fail('ambiguous search accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('2 times', $e->getMessage());
        }
    }

    public function testPhpProblem(): void
    {
        $this->assertNull(ChildThemeRules::phpProblem("<?php\nadd_action('wp_head', function () { echo '<meta name=\"x\">'; });\n"));
        $this->assertStringContainsString('line 3', (string) ChildThemeRules::phpProblem("<?php\n\$a = 1;\nfunction ( {\n"));
        $this->assertStringContainsString('start with', (string) ChildThemeRules::phpProblem("\n<?php\n"));
        $this->assertStringContainsString('byte-order', (string) ChildThemeRules::phpProblem("\xEF\xBB\xBF<?php\n"));
        $this->assertStringContainsString('outside PHP', (string) ChildThemeRules::phpProblem("<?php\nfoo();\n?>\n\n"));
        // Parses fine even though it would fail at run time: the syntax check cannot know.
        $this->assertNull(ChildThemeRules::phpProblem("<?php\nthis_function_does_not_exist_anywhere();\n"));
    }

    public function testCssProblem(): void
    {
        $ok = "/*\n Theme Name: Divi Child\n Template: Divi\n*/\n.a{color:red}\n";
        $this->assertNull(ChildThemeRules::cssProblem($ok, 'Divi'));
        $this->assertSame('Divi', ChildThemeRules::header($ok)['template']);
        $this->assertStringContainsString('Template: Divi', (string) ChildThemeRules::cssProblem("/*\n Theme Name: X\n*/\n", 'Divi'));
        $this->assertStringContainsString('Template: Divi', (string) ChildThemeRules::cssProblem("/*\n Theme Name: X\n Template: Extra\n*/\n", 'Divi'));
        $this->assertStringContainsString('header comment', (string) ChildThemeRules::cssProblem(".a{}\n" . $ok, 'Divi'));
        $this->assertStringContainsString('Theme Name', (string) ChildThemeRules::cssProblem("/*\n Template: Divi\n*/\n", 'Divi'));
        $this->assertNotNull(ChildThemeRules::cssProblem($ok . '<?php', 'Divi'));
    }

    public function testDiffAndMarkers(): void
    {
        $old = "<?php\n// 1\n// 2\n// 3\n// 4\n// 5\n";
        $new = "<?php\n// 1\n// 2\n// 3\n// 4\n// 5\nfoo();\n";
        $d = ChildThemeRules::diff($old, $new, 'functions.php');
        $this->assertStringContainsString("--- a/functions.php\n+++ b/functions.php\n@@ -4,3 +4,4 @@\n // 3\n // 4\n // 5\n+foo();\n", $d);
        $d = ChildThemeRules::diff("a\nb\nc\n", "a\nX\nc\n", 'style.css');
        $this->assertStringContainsString("@@ -1,3 +1,3 @@\n a\n-b\n+X\n c\n", $d);
        $this->assertSame('', ChildThemeRules::diff('same', 'same', 'x'));
        $this->assertStringContainsString("@@ -0,0 +1,1 @@\n+<?php", ChildThemeRules::diff('', "<?php\n", 'functions.php'));
        $this->assertTrue(ChildThemeRules::hasFatalMarker('<p>There has been a critical error on this website.</p>'));
        $this->assertTrue(ChildThemeRules::hasFatalMarker('<b>Fatal error</b>: Uncaught Error: Call to undefined function'));
        $this->assertFalse(ChildThemeRules::hasFatalMarker('<html><body>Welcome</body></html>'));
    }
}
