<?php
namespace Divi5Mcp\Tests\Mcp;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class StrictFlagTest extends TestCase
{
    public function testAccepted(): void
    {
        $this->assertTrue(StrictFlag::parse(true, 'x'));
        $this->assertFalse(StrictFlag::parse(false, 'x'));
        $this->assertTrue(StrictFlag::parse('true', 'x'));
        $this->assertFalse(StrictFlag::parse('false', 'x'));
        $this->assertFalse(StrictFlag::arg([], 'dry_run'));
        $this->assertFalse(StrictFlag::arg(['dry_run' => null], 'dry_run'));
        $this->assertTrue(StrictFlag::arg(['dry_run' => 'true'], 'dry_run'));
    }

    public function testOnlyArgsNamesTheValidOnes(): void
    {
        StrictFlag::onlyArgs(['a' => 1], ['a', 'b']);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Unknown argument "c". Valid arguments: a, b.');
        StrictFlag::onlyArgs(['a' => 1, 'c' => 2], ['a', 'b']);
    }

    /** @dataProvider bad */
    public function testRefused($value): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('"confirm_x" must be true or false');
        StrictFlag::parse($value, 'confirm_x');
    }

    public function bad(): array
    {
        return [[1], [0], ['1'], ['yes'], ['TRUE'], [' true'], [''], [[true]], [1.0]];
    }
}
