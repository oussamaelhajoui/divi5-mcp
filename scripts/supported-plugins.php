<?php
// Prints the list of supported third-party plugins as the providers declare it.
// Usage (from the repository root): docker run --rm -v "${PWD}:/app" -w /app composer:2 php scripts/supported-plugins.php [markdown|text]
// The README table and the readme.txt list are pasted from this output; tests/Admin/SupportedPluginsDocsTest.php
// fails when they drift.
require __DIR__ . '/../vendor/autoload.php';

use Divi5Mcp\Admin\SupportedPlugins;
use Divi5Mcp\Tools\Providers;

$rows = Providers::collectSupportedPlugins(Providers::all());
echo (($argv[1] ?? 'markdown') === 'text' ? SupportedPlugins::text($rows) : SupportedPlugins::markdown($rows)) . "\n";
