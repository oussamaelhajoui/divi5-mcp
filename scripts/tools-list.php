<?php
// Prints TOOLS.md: every tool the plugin registers, per tool group, with its risk level and what it does.
// Usage (from the repository root): docker run --rm -v "${PWD}:/app" -w /app composer:2 php scripts/tools-list.php > TOOLS.md
// tests/Admin/ToolsDocsTest.php fails when TOOLS.md no longer matches.
require __DIR__ . '/../vendor/autoload.php';

echo \Divi5Mcp\Admin\ToolsDoc::markdown(\Divi5Mcp\Admin\ToolsDoc::collect());
