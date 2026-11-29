<?php
define('DIVI5_MCP_UPDATE_URL', 'http://updates.test/divi5-mcp.json');
add_filter('http_request_host_is_external', function ($external, $host) { return $host === 'updates.test' ? true : $external; }, 10, 2);
