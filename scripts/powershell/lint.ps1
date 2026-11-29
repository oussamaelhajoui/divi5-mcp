# Checks every PHP file of the plugin against PHP 7.4, the oldest version it supports. Needs Docker.
$root = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent
$out = docker run --rm -v "${root}:/app" -w /app php:7.4-cli find divi5-mcp -name '*.php' -exec php -l '{}' ';' 2>&1
$bad = $out | Where-Object { $_ -notmatch '^No syntax errors detected' }
if ($bad -or $LASTEXITCODE -ne 0) {
    $bad | ForEach-Object { Write-Host $_ }
    Write-Host 'Lint failed.'
    exit 1
}
Write-Host "Lint OK ($(@($out).Count) files)."
exit 0
