<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\RestController;
use PHPUnit\Framework\TestCase;

final class RestRouteTest extends TestCase
{
    /** @dataProvider routes */
    public function testRequestedRoute(string $uri, string $param, string $expected): void
    {
        $this->assertSame($expected, RestController::requestedRoute($uri, $param, 'wp-json'));
    }

    public function routes(): array
    {
        return [
            'pretty' => ['/wp-json/divi5-mcp/v1/upload', '', '/divi5-mcp/v1/upload'],
            'trailing slash and query' => ['/wp-json/divi5-mcp/v1/upload/?_wpnonce=x', '', '/divi5-mcp/v1/upload'],
            'subdirectory install' => ['/blog/wp-json/divi5-mcp/v1/upload', '', '/divi5-mcp/v1/upload'],
            'plain permalinks' => ['/index.php?rest_route=/divi5-mcp/v1/upload', '/divi5-mcp/v1/upload', '/divi5-mcp/v1/upload'],
            'other route that mentions upload in its query' => ['/wp-json/divi5-mcp/v1/mcp?x=divi5-mcp/v1/upload', '', '/divi5-mcp/v1/mcp'],
            'longer route' => ['/wp-json/divi5-mcp/v1/upload-extra', '', '/divi5-mcp/v1/upload-extra'],
            'a page that mentions it' => ['/blog/divi5-mcp/v1/upload', '', ''],
            'no route' => ['/', '', ''],
        ];
    }
}
