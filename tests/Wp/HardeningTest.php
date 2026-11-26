<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\Hardening;
use PHPUnit\Framework\TestCase;

/** The pure route rules of the hardening switches. */
final class HardeningTest extends TestCase
{
    public function testUsersRouteIsMatchedWithoutCase(): void
    {
        foreach (['/wp/v2/users', '/wp/v2/users/1', '/wp/v2/USERS', '/WP/v2/users/me', '/wp/V2/Users/'] as $route) {
            $this->assertTrue(Hardening::isUsersRoute($route), $route);
        }
        foreach (['/wp/v2/usersx', '/wp/v2/posts', '/divi5-mcp/v1/mcp', ''] as $route) {
            $this->assertFalse(Hardening::isUsersRoute($route), $route);
        }
    }

    public function testCommentsRouteIsMatchedWithoutCase(): void
    {
        foreach (['/wp/v2/comments', '/wp/v2/Comments/5', '/WP/V2/COMMENTS'] as $route) {
            $this->assertTrue(Hardening::isCommentsRoute($route), $route);
        }
        $this->assertFalse(Hardening::isCommentsRoute('/wp/v2/commentsx'));
    }
}
