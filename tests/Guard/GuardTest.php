<?php
namespace Divi5Mcp\Tests\Guard;

use Divi5Mcp\Guard\Guard;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Tests\FakeAccess;
use PHPUnit\Framework\TestCase;

final class GuardTest extends TestCase
{
    private function tool(): Tool
    {
        return new Tool('inspect_post', 'desc', [], [], 'inspect', Tool::RISK_READ, 'manage_options', function (array $args) {
            return 'ok';
        });
    }

    public function testAllowsWhenGroupEnabledAndUserHasCapability(): void
    {
        $guard = new Guard(new FakeAccess(['inspect'], ['manage_options']));

        $this->assertTrue($guard->allows($this->tool()));
        $guard->check($this->tool());
    }

    public function testDeniesWhenGroupIsOffAndNamesTheGroup(): void
    {
        $guard = new Guard(new FakeAccess([], ['manage_options']));

        $this->assertFalse($guard->allows($this->tool()));
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('"inspect"');
        $guard->check($this->tool());
    }

    public function testDeniesWhenCapabilityIsMissingAndNamesTheCapability(): void
    {
        $guard = new Guard(new FakeAccess(['inspect'], ['read']));

        $this->assertFalse($guard->allows($this->tool()));
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('"manage_options"');
        $guard->check($this->tool());
    }
}
