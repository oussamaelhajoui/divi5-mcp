<?php
namespace Divi5Mcp\Tests\Guard;

use Divi5Mcp\Guard\LogCap;
use PHPUnit\Framework\TestCase;

final class LogCapTest extends TestCase
{
    public function testDecisions(): void
    {
        $this->assertSame('log', LogCap::decide('write', 4999, 5000, false));
        $this->assertSame('limit_row', LogCap::decide('write', 5000, 5000, false));
        $this->assertSame('skip', LogCap::decide('read', 7000, 5000, true));
        $this->assertSame('log', LogCap::decide('dangerous', 9999, 5000, true), 'dangerous calls are always logged');
    }
}
