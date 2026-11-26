<?php
/**
 * Test framework and helpers for the integration runner. Not namespaced and not named *Test.php, so
 * PHPUnit's unit suite (phpunit.xml: <directory>tests</directory>) never picks it up.
 *
 * Everything is prefixed it_/It so it cannot collide with WordPress (the runner loads wp-load.php in-process
 * for direct database reads and fixtures; all plugin behaviour is exercised over HTTP).
 */

const IT_BASE = 'http://wordpress';            // the stack's web server, as seen from the cli container
const IT_HOST = 'localhost:8089';              // the site URL WordPress was installed with
const IT_MCP = '/wp-json/divi5-mcp/v1/mcp';

final class ItFail extends Exception
{
}

/** One HTTP response. */
final class ItResp
{
    public $status = 0;
    public $headers = [];
    public $raw = '';
    /** @var mixed json_decode(raw, true) */
    public $json;
    /** @var mixed json_decode(raw) (objects stay objects, so [] and {} stay apart) */
    public $obj;
}

/** The outcome of tools/call. */
final class ItOut
{
    public $isError = false;
    public $text = '';
    /** @var mixed text decoded as JSON (assoc), null when it is not JSON */
    public $data;
    /** @var mixed text decoded as JSON, objects kept as objects */
    public $obj;
    /** @var array|null JSON-RPC level error ({code, message}) */
    public $rpcError;
    public $resp;
}

final class It
{
    public static $scenarios = [];
    public static $creds = [];
    public static $current = '';
    public static $assertions = 0;
}

// ------------------------------------------------------------------ assertions

function it_fail(string $message): void
{
    throw new ItFail($message);
}

function it_show($value): string
{
    if (is_string($value)) {
        return strlen($value) > 300 ? json_encode(substr($value, 0, 300) . '...') : json_encode($value);
    }
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return strlen((string) $json) > 400 ? substr((string) $json, 0, 400) . '...' : (string) $json;
}

function ok($condition, string $message = 'condition is false'): void
{
    It::$assertions++;
    if (!$condition) {
        it_fail($message);
    }
}

function eq($expected, $actual, string $message = ''): void
{
    It::$assertions++;
    if ($expected !== $actual) {
        it_fail(($message !== '' ? $message . ': ' : '') . 'expected ' . it_show($expected) . ', got ' . it_show($actual));
    }
}

function has(string $haystack, string $needle, string $message = ''): void
{
    It::$assertions++;
    if (stripos($haystack, $needle) === false) {
        it_fail(($message !== '' ? $message . ': ' : '') . 'expected to find ' . it_show($needle) . ' in ' . it_show($haystack));
    }
}

function lacks(string $haystack, string $needle, string $message = ''): void
{
    It::$assertions++;
    if (stripos($haystack, $needle) !== false) {
        it_fail(($message !== '' ? $message . ': ' : '') . 'did not expect ' . it_show($needle) . ' in ' . it_show($haystack));
    }
}

function in_list($needle, array $list, string $message = ''): void
{
    It::$assertions++;
    if (!in_array($needle, $list, true)) {
        it_fail(($message !== '' ? $message . ': ' : '') . it_show($needle) . ' is not in ' . it_show($list));
    }
}

function not_in_list($needle, array $list, string $message = ''): void
{
    It::$assertions++;
    if (in_array($needle, $list, true)) {
        it_fail(($message !== '' ? $message . ': ' : '') . it_show($needle) . ' should not be in ' . it_show($list));
    }
}

// ------------------------------------------------------------------ scenarios

/**
 * @param array{known_failure?: string} $options known_failure = reason; a failing scenario then does not fail the run
 */
function scenario(string $name, callable $body, array $options = []): void
{
    if (strpos($name, 'aioseo.') === 0 && !isset($options['phase'])) {
        $options['phase'] = 'aioseo'; // needs the real All in One SEO plugin: runs in phase 2
    }
    It::$scenarios[] = ['name' => $name, 'body' => $body, 'options' => $options];
}

// ------------------------------------------------------------------ HTTP / JSON-RPC

function it_json(array $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function it_auth(?string $user): array
{
    if ($user === null) {
        return [];
    }
    $pass = isset(It::$creds[$user]) ? It::$creds[$user]['pass'] : 'wrong';
    return ['Authorization: Basic ' . base64_encode($user . ':' . $pass)];
}

function it_http(string $method, string $path, ?string $body = null, array $headers = []): ItResp
{
    $headers = array_merge(['Host: ' . IT_HOST], $headers);
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body === null ? '' : $body,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 120,
    ]]);
    $raw = @file_get_contents(IT_BASE . $path, false, $context);
    $resp = new ItResp();
    $resp->raw = $raw === false ? '' : $raw;
    $lines = isset($http_response_header) ? $http_response_header : [];
    foreach ($lines as $i => $line) {
        if ($i === 0 || strpos($line, 'HTTP/') === 0) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                $resp->status = (int) $m[1]; // last status line wins (redirects are not followed anyway)
            }
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos !== false) {
            $resp->headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }
    }
    $resp->json = json_decode($resp->raw, true);
    $resp->obj = json_decode($resp->raw);
    return $resp;
}

/** POST a raw body to the MCP endpoint. */
function it_post(?string $user, string $body, array $extraHeaders = []): ItResp
{
    return it_http('POST', IT_MCP, $body, array_merge(['Content-Type: application/json'], it_auth($user), $extraHeaders));
}

/** A JSON-RPC request. Pass $id = null for a notification. */
function rpc(?string $user, string $method, $params = null, $id = 1): ItResp
{
    $message = ['jsonrpc' => '2.0', 'method' => $method];
    if ($id !== null) {
        $message['id'] = $id;
    }
    if ($params !== null) {
        $message['params'] = $params;
    }
    return it_post($user, json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** Decode a JSON string with objects kept as objects; use it to send exact {} and [] in arguments. */
function J(string $json)
{
    $value = json_decode($json);
    if ($value === null && json_last_error() !== JSON_ERROR_NONE) {
        it_fail('J(): invalid JSON in test code: ' . json_last_error_msg());
    }
    return $value;
}

/** tools/call. $args may be an array or an object (from J()); empty means {}. */
function call(string $user, string $tool, $args = null): ItOut
{
    if ($args === null || $args === []) {
        $args = new stdClass();
    }
    $resp = rpc($user, 'tools/call', ['name' => $tool, 'arguments' => $args]);
    $out = new ItOut();
    $out->resp = $resp;
    if (!is_array($resp->json)) {
        it_fail('tools/call ' . $tool . ' returned a non-JSON answer (HTTP ' . $resp->status . '): ' . it_show($resp->raw));
    }
    if (isset($resp->json['error'])) {
        $out->rpcError = $resp->json['error'];
        $out->isError = true;
        $out->text = (string) $resp->json['error']['message'];
        return $out;
    }
    $result = isset($resp->json['result']) ? $resp->json['result'] : [];
    $out->isError = !empty($result['isError']);
    $out->text = isset($result['content'][0]['text']) ? (string) $result['content'][0]['text'] : '';
    $out->data = json_decode($out->text, true);
    $out->obj = json_decode($out->text);
    return $out;
}

/** Calls a tool and asserts success; returns the decoded JSON of the answer (assoc) and the ItOut as second value. */
function ok_call(string $user, string $tool, $args = null): ItOut
{
    $out = call($user, $tool, $args);
    if ($out->isError) {
        it_fail($tool . ' failed for ' . $user . ': ' . it_show($out->text));
    }
    return $out;
}

/** Calls a tool and asserts it is refused with a message containing $needle (case-insensitive). */
function err_call(string $user, string $tool, $args, string $needle = ''): ItOut
{
    $out = call($user, $tool, $args);
    if (!$out->isError) {
        it_fail($tool . ' should have been refused for ' . $user . ' but returned: ' . it_show($out->text));
    }
    if ($needle !== '') {
        has($out->text, $needle, $tool . ' refusal message');
    }
    return $out;
}

function tool_names(string $user): array
{
    $resp = rpc($user, 'tools/list');
    $names = [];
    foreach ((array) ($resp->json['result']['tools'] ?? []) as $tool) {
        $names[] = $tool['name'];
    }
    return $names;
}

// ------------------------------------------------------------------ database / wp-cli (setup and verification)

function it_wpdb(): wpdb
{
    global $wpdb;
    return $wpdb;
}

function content_of(int $id): string
{
    $db = it_wpdb();
    return (string) $db->get_var($db->prepare("SELECT post_content FROM {$db->posts} WHERE ID = %d", $id));
}

function md5_of(int $id): string
{
    return md5(content_of($id));
}

function field_of(int $id, string $column): ?string
{
    $db = it_wpdb();
    $value = $db->get_var($db->prepare("SELECT {$column} FROM {$db->posts} WHERE ID = %d", $id));
    return $value === null ? null : (string) $value;
}

function meta_of(int $id, string $key): ?string
{
    $db = it_wpdb();
    $value = $db->get_var($db->prepare("SELECT meta_value FROM {$db->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1", $id, $key));
    return $value === null ? null : (string) $value;
}

/** @return string[] meta keys of a post */
function meta_keys(int $id): array
{
    $db = it_wpdb();
    return array_map('strval', (array) $db->get_col($db->prepare("SELECT meta_key FROM {$db->postmeta} WHERE post_id = %d", $id)));
}

function post_count(string $type = 'page'): int
{
    $db = it_wpdb();
    return (int) $db->get_var($db->prepare("SELECT COUNT(*) FROM {$db->posts} WHERE post_type = %s AND post_status <> 'auto-draft'", $type));
}

function revision_ids(int $id): array
{
    $db = it_wpdb();
    return array_map('intval', (array) $db->get_col($db->prepare("SELECT ID FROM {$db->posts} WHERE post_parent = %d AND post_type = 'revision' ORDER BY ID", $id)));
}

/** The plugin keeps a catalog and learned conventions in transients; scenarios start without them. */
function flush_plugin_caches(): void
{
    $db = it_wpdb();
    $db->query("DELETE FROM {$db->options} WHERE option_name LIKE '\\_transient\\_divi5\\_mcp\\_%' OR option_name LIKE '\\_transient\\_timeout\\_divi5\\_mcp\\_%'");
}

/**
 * Creates a post with exactly the given content bytes (written with SQL, so no filter touches them).
 *
 * @param array{content?: string, title?: string, type?: string, status?: string, author?: int, meta?: array<string,string>, name?: string} $o
 */
function make_post(array $o = []): int
{
    $db = it_wpdb();
    $id = wp_insert_post([
        'post_type' => $o['type'] ?? 'page',
        'post_title' => $o['title'] ?? 'IT page',
        'post_status' => $o['status'] ?? 'draft',
        'post_author' => $o['author'] ?? (int) It::$creds['admin']['id'],
        'post_name' => $o['name'] ?? '',
        'post_content' => '',
    ], true);
    if (is_wp_error($id)) {
        it_fail('make_post: ' . $id->get_error_message());
    }
    $content = $o['content'] ?? '';
    if ($content !== '') {
        $db->update($db->posts, ['post_content' => $content], ['ID' => $id]);
    }
    foreach (($o['meta'] ?? []) as $key => $value) {
        update_post_meta($id, $key, $value);
    }
    clean_post_cache($id);
    return (int) $id;
}

/** The meta of the real page (exploration/post_2591.json), minus the empty values. */
function builder_meta(): array
{
    return [
        '_et_pb_ab_current_shortcode' => '[et_pb_split_track id="2591" /]',
        '_et_pb_enable_shortcode_tracking' => 'off',
        '_et_pb_page_gutter_width_is_default' => '1',
        '_et_pb_page_layout' => 'et_right_sidebar',
        '_et_pb_post_hide_nav' => 'default',
        '_et_pb_post_settings_title' => 'Binnenkort',
        '_et_pb_show_page_creation' => 'off',
        '_et_pb_side_nav' => 'off',
        '_et_pb_use_builder' => 'on',
        '_et_pb_use_divi_5' => 'on',
    ];
}

// Divi writes < and > inside block-comment JSON as backslash-u003c / backslash-u003e.
define('IT_LT', chr(92) . 'u003c');
define('IT_GT', chr(92) . 'u003e');

const IT_FIXTURE_MD5 = '34fcbf88bc6c738519e352abf988f100';

function fixture_html(): string
{
    $html = (string) file_get_contents(__DIR__ . '/fixtures/binnenkort.html');
    if (md5($html) !== IT_FIXTURE_MD5) {
        it_fail('fixtures/binnenkort.html is not byte-identical to the source (md5 ' . md5($html) . ')');
    }
    return $html;
}

/** A copy of the real stored page (published, Divi 5 flags, learned-convention meta). */
function builder_page(array $o = []): int
{
    return make_post($o + ['content' => fixture_html(), 'title' => 'Binnenkort', 'status' => 'publish', 'meta' => builder_meta()]);
}

/** Wrapped section > row > column > one text module per given HTML string. */
function divi_content(array $texts = ['<p>Hallo</p>']): string
{
    $v = '"builderVersion":"5.18.2"';
    $col = '';
    foreach ($texts as $html) {
        $col .= '<!-- wp:divi/text {' . $v . ',"content":{"innerContent":{"desktop":{"value":' . str_replace(['<', '>'], [IT_LT, IT_GT], json_encode($html, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '}}}} /-->';
    }
    return '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $v . '} --><!-- wp:divi/row {' . $v . '} --><!-- wp:divi/column {' . $v . '} -->'
        . $col . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
}

/** Layout array (for create_page / replace_page): section > row > column > one text module per HTML string. */
function layout_of(array $texts = ['<p>Hallo</p>']): array
{
    $children = [];
    foreach ($texts as $html) {
        $children[] = ['module' => 'divi/text', 'attrs' => ['content' => ['innerContent' => ['desktop' => ['value' => $html]]]]];
    }
    return [['module' => 'divi/section', 'children' => [['module' => 'divi/row', 'children' => [['module' => 'divi/column', 'children' => $children]]]]]];
}

/** wp-cli, for setup and verification that is easier to say in wp-cli than in PHP. Returns trimmed output. */
function wp_cli(string $arguments): string
{
    $output = shell_exec('wp --path=/var/www/html ' . $arguments . ' 2>&1');
    return trim((string) $output);
}

/** @return array<string, array> path => node, from an assoc get_page outline */
function outline_map(array $outline, array &$map = []): array
{
    foreach ($outline as $node) {
        $map[$node['path']] = $node;
        if (!empty($node['children'])) {
            outline_map($node['children'], $map);
        }
    }
    return $map;
}

/** Finds a node by path in an object-decoded outline (keeps [] and {} in attrs). */
function outline_node_obj(array $outline, string $path)
{
    foreach ($outline as $node) {
        if ($node->path === $path) {
            return $node;
        }
        if (!empty($node->children)) {
            $found = outline_node_obj($node->children, $path);
            if ($found !== null) {
                return $found;
            }
        }
    }
    return null;
}

/** How Divi / the plugin write a text into block-comment JSON: unescaped slashes and unicode, < and > as < / >. */
function json_escape_like_divi(string $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return str_replace(['<', '>'], [IT_LT, IT_GT], substr($json, 1, -1));
}

function get_page_data(string $user, int $id, array $extra = []): array
{
    return ok_call($user, 'get_page', ['post_id' => $id] + $extra)->data;
}

function content_hash_of(int $id): string
{
    return substr(sha1(content_of($id)), 0, 10);
}

/**
 * After a write: the restore revision must hold the exact bytes from before it, and the new revision
 * (when reported) the exact bytes from after it.
 */
function assert_restore_point(int $id, string $before, array $report): void
{
    ok(isset($report['restore_revision_id']) && $report['restore_revision_id'] > 0, 'response has no restore_revision_id: ' . it_show($report));
    $db = it_wpdb();
    $stored = (string) $db->get_var($db->prepare("SELECT post_content FROM {$db->posts} WHERE ID = %d AND post_parent = %d AND post_type = 'revision'", (int) $report['restore_revision_id'], $id));
    eq(md5($before), md5($stored), 'restore_revision_id content (pre-edit bytes)');
    if (!empty($report['revision_id'])) {
        $after = (string) $db->get_var($db->prepare("SELECT post_content FROM {$db->posts} WHERE ID = %d", (int) $report['revision_id']));
        eq(md5(content_of($id)), md5($after), 'revision_id content (post-edit bytes)');
    }
}
