<?php
namespace Divi5Mcp\OAuth;

/**
 * Where a bearer token counts: only on a request that WordPress will route to the MCP endpoint. Pure.
 *
 * WordPress takes the REST route from a posted rest_route field first, then from the rest_route query parameter, then
 * from the path. A token must not log anyone in when any of the three points somewhere else, so every one that is
 * present has to name the MCP route.
 */
final class BearerScope
{
    /**
     * @param mixed $postParam $_POST['rest_route'] or null when absent
     * @param mixed $getParam $_GET['rest_route'] or null when absent
     * @param string $pathRoute the route in the URL path ('' when the path is not a REST path)
     * @param string $mcpRoute e.g. /divi5-mcp/v1/mcp
     */
    public static function allowed($postParam, $getParam, string $pathRoute, string $mcpRoute): bool
    {
        $seen = 0;
        foreach ([$postParam, $getParam] as $param) {
            if ($param === null) {
                continue;
            }
            if (!is_string($param) || self::normal($param) !== $mcpRoute) {
                return false;
            }
            $seen++;
        }
        if ($pathRoute !== '') {
            if (self::normal($pathRoute) !== $mcpRoute) {
                return false;
            }
            $seen++;
        }
        return $seen > 0;
    }

    /** The route WordPress ended up with is the MCP route. */
    public static function sameRoute($route, string $mcpRoute): bool
    {
        return is_string($route) && self::normal($route) === $mcpRoute;
    }

    private static function normal(string $route): string
    {
        return '/' . trim($route, '/');
    }
}
