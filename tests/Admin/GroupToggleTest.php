<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\GroupToggle;
use PHPUnit\Framework\TestCase;

final class GroupToggleTest extends TestCase
{
    public function testDangerousGroupNeedsUnderstandingToSwitchOn(): void
    {
        $current = ['site' => true, 'pages' => true, 'plugins' => false, 'users' => false, 'settings' => true];
        $result = GroupToggle::resolve($current, ['site' => '1', 'plugins' => '1', 'users' => '1', 'settings' => '1'], ['users' => '1']);

        $this->assertSame(['site' => true, 'pages' => false, 'plugins' => false, 'users' => true, 'settings' => true], $result['groups']);
        $this->assertSame(['plugins'], $result['refused']);
    }

    public function testSwitchingOffNeedsNothingAndUnknownGroupsAreIgnored(): void
    {
        $result = GroupToggle::resolve(['plugins' => true, 'site' => true], ['evil' => '1'], []);
        $this->assertSame(['plugins' => false, 'site' => false], $result['groups']);
        $this->assertSame([], $result['refused']);
    }
}
