<?php
namespace Divi5Mcp\Tests\OAuth;

use Divi5Mcp\OAuth\Pkce;
use PHPUnit\Framework\TestCase;

final class PkceTest extends TestCase
{
    /** The example of RFC 7636 appendix B. */
    const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    public function testRfcExample(): void
    {
        $this->assertSame(self::CHALLENGE, Pkce::challengeFor(self::VERIFIER));
        $this->assertTrue(Pkce::verify(self::VERIFIER, self::CHALLENGE));
    }

    public function testWrongVerifierFails(): void
    {
        $this->assertFalse(Pkce::verify(str_repeat('a', 43), self::CHALLENGE));
        $this->assertFalse(Pkce::verify(self::VERIFIER . 'x', self::CHALLENGE));
    }

    public function testPlainMethodIsNotAccepted(): void
    {
        // With "plain" the challenge would equal the verifier; that must never verify.
        $this->assertFalse(Pkce::verify(self::VERIFIER, self::VERIFIER));
    }

    /** @dataProvider badVerifiers */
    public function testMalformedVerifier(string $verifier): void
    {
        $this->assertFalse(Pkce::validVerifier($verifier));
        $this->assertFalse(Pkce::verify($verifier, Pkce::challengeFor($verifier)));
    }

    public function badVerifiers(): array
    {
        return [
            'empty' => [''],
            'too short' => [str_repeat('a', 42)],
            'too long' => [str_repeat('a', 129)],
            'space' => [str_repeat('a', 42) . ' '],
            'plus' => [str_repeat('a', 42) . '+'],
            'newline at the end' => [str_repeat('a', 43) . "\n"],
            'unicode' => [str_repeat('a', 42) . "\xC3\xA9"],
        ];
    }

    public function testVerifierBounds(): void
    {
        $this->assertTrue(Pkce::validVerifier(str_repeat('a', 43)));
        $this->assertTrue(Pkce::validVerifier(str_repeat('-._~', 32)));
    }

    /** @dataProvider badChallenges */
    public function testMalformedChallenge(string $challenge): void
    {
        $this->assertFalse(Pkce::validChallenge($challenge));
        $this->assertFalse(Pkce::verify(self::VERIFIER, $challenge));
    }

    public function badChallenges(): array
    {
        return [
            'empty' => [''],
            'padded' => [self::CHALLENGE . '='],
            'standard base64' => [str_replace('-', '+', self::CHALLENGE)],
            'short' => [substr(self::CHALLENGE, 0, 42)],
            'long' => [self::CHALLENGE . 'A'],
            'newline' => [self::CHALLENGE . "\n"],
        ];
    }
}
