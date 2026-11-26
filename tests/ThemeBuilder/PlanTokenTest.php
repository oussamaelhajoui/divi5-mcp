<?php
namespace Divi5Mcp\Tests\ThemeBuilder;

use Divi5Mcp\ThemeBuilder\PlanToken;
use Divi5Mcp\ThemeBuilder\StateHash;
use PHPUnit\Framework\TestCase;

final class PlanTokenTest extends TestCase
{
    private function args(): array
    {
        return [
            'template_id' => 12,
            'use_on' => ['singular:post_type:page:id:5', 'homepage'],
            'header' => ['mode' => 'custom', 'layout' => [['module' => 'divi/section']]],
            'expected_state_hash' => 'abc123abc123',
        ];
    }

    public function testFormulaAndLength(): void
    {
        $args = $this->args();
        $expected = substr(sha1('abc123abc123' . json_encode(StateHash::canonical($args), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 12);
        $this->assertSame($expected, PlanToken::of('abc123abc123', $args));
        $this->assertSame(12, strlen(PlanToken::of('x', [])));
    }

    public function testIgnoresDryRunAndPlanTokenAndKeyOrder(): void
    {
        $args = $this->args();
        $token = PlanToken::of('h', $args);
        $real = array_reverse($args, true) + ['dry_run' => false, 'plan_token' => $token];
        $this->assertSame($token, PlanToken::of('h', $real + ['dry_run' => true]));
        $this->assertTrue(PlanToken::matches($token, 'h', $real));
    }

    public function testChangesWithArgumentsOrState(): void
    {
        $args = $this->args();
        $token = PlanToken::of('h', $args);
        $this->assertNotSame($token, PlanToken::of('h2', $args), 'another state');
        $other = $args;
        $other['header']['mode'] = 'none';
        $this->assertNotSame($token, PlanToken::of('h', $other), 'other arguments');
        $this->assertFalse(PlanToken::matches(null, 'h', $args));
        $this->assertFalse(PlanToken::matches('', 'h', $args));
        $this->assertFalse(PlanToken::matches(strtoupper($token) . 'x', 'h', $args));
    }

    /** @dataProvider flags */
    public function testStrictFlag($value, ?bool $expected): void
    {
        $this->assertSame($expected, PlanToken::flag($value));
    }

    public function flags(): array
    {
        return [
            'true' => [true, true],
            'false' => [false, false],
            'string true' => ['true', true],
            'string false' => ['false', false],
            'maybe' => ['maybe', null],
            'empty list' => [[], null],
            'float' => [1.5, null],
            'one' => [1, null],
            'string one' => ['1', null],
            'empty string' => ['', null],
            'null' => [null, null],
        ];
    }
}
