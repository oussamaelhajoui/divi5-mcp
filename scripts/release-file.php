<?php
// Prints the release file (divi5-mcp.json) for scripts/sh/build.sh: checks that the version in the plugin header, the
// DIVI5_MCP_VERSION constant and the Stable tag of readme.md agree, and takes the notes of that version from readme.md.
// Usage: php scripts/release-file.php <base url> <sha256 of the zip>
$root = dirname(__DIR__);
$fail = static function (string $message): void {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$main = (string) file_get_contents($root . '/divi5-mcp/divi5-mcp.php');
if (!preg_match('/\* Version:\s*([0-9.]+)/', $main, $m)) {
    $fail('Version not found in divi5-mcp.php');
}
$version = $m[1];
if (!preg_match("/define\\('DIVI5_MCP_VERSION', '([0-9.]+)'\\)/", $main, $m) || $m[1] !== $version) {
    $fail('The plugin header says ' . $version . ' but DIVI5_MCP_VERSION says ' . ($m[1] ?? 'nothing'));
}

$readme = str_replace("\r\n", "\n", (string) file_get_contents($root . '/divi5-mcp/readme.md'));
if (!preg_match('/^- Stable tag:\s*' . preg_quote($version, '/') . '\s*$/m', $readme)) {
    $fail('readme.md: Stable tag is not ' . $version);
}
if (!preg_match('/^### ' . preg_quote($version, '/') . '\s*\n(.*?)(?=^### |\z)/ms', $readme, $m)) {
    $fail('readme.md has no changelog entry for ' . $version);
}

$base = rtrim((string) ($argv[1] ?? ''), '/');
$sha = strtolower((string) ($argv[2] ?? ''));
if (!preg_match('/^[0-9a-f]{64}$/', $sha)) {
    $fail('The second argument must be the SHA-256 of the zip.');
}
echo json_encode([
    'version' => $version,
    'download_url' => ($base !== '' ? $base : 'https://example.invalid') . '/divi5-mcp.zip',
    'sha256' => $sha,
    'changelog' => trim($m[1]),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
