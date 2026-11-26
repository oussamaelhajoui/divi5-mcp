<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\PasswordRules;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class PasswordRulesTest extends TestCase
{
    private function refused(string $password, string $needle, string $login = 'jan', string $email = 'jan@example.test'): void
    {
        try {
            PasswordRules::check($password, $login, $email);
            $this->fail('expected a refusal for a test password');
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
            $this->assertStringNotContainsString($password, $e->getMessage(), 'the password never appears in the message');
        }
    }

    public function testRulesForGivenPasswords(): void
    {
        $this->refused('Kort-7x!', 'at least 12');
        $this->refused('jan@example.test', 'login name or e-mail', 'jan', 'jan@example.test');
        $this->refused('verylonglogin1', 'login name or e-mail', 'verylonglogin1', 'x@example.test');
        foreach (['Password123!!', 'qwertyuiop12', 'Welkom2024!!!', '123456789012', 'aaaaaaaaaaaaa', 'abababababab', 'iloveyou!!2024'] as $weak) {
            $this->refused($weak, 'common pattern');
        }
        $this->assertSame('Groene-Tafel-82-Lamp', PasswordRules::check('Groene-Tafel-82-Lamp', 'jan', 'jan@example.test'));
        $this->assertSame('correct horse battery', PasswordRules::check('correct horse battery', 'jan', 'jan@example.test'));
    }

    public function testNonStringAndControlCharacters(): void
    {
        foreach ([123456789012, null, ''] as $bad) {
            try {
                PasswordRules::check($bad, 'jan', 'jan@example.test');
                $this->fail('expected a refusal');
            } catch (ToolException $e) {
                $this->assertStringContainsString('"password" must be text', $e->getMessage());
            }
        }
        $this->expectException(ToolException::class);
        PasswordRules::check("goed-wachtwoord\nx", 'jan', 'jan@example.test');
    }

    public function testMaskText(): void
    {
        $this->assertStringContainsString('hidden', PasswordRules::masked());
    }
}
