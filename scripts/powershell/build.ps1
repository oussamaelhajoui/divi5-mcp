# Builds build/divi5-mcp.zip and the release file build/divi5-mcp.json that installed sites read to find updates.
# Usage:  .\scripts\powershell\build.ps1 -BaseUrl https://github.com/OWNER/REPO/releases/latest/download
#   BaseUrl is the folder where the zip and the json are published; the json points at the zip there.
# Lint and unit tests run first, so a broken zip is never built. -SkipChecks leaves them out.
param([string]$BaseUrl = '', [switch]$SkipChecks)
$ErrorActionPreference = 'Stop'
$root = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent

if (-not $SkipChecks) {
    & "$PSScriptRoot\lint.ps1"
    if ($LASTEXITCODE -ne 0) { throw 'Lint failed' }
    & "$PSScriptRoot\test.ps1"
    if ($LASTEXITCODE -ne 0) { throw 'Unit tests failed' }
}

$main = Get-Content "$root\divi5-mcp\divi5-mcp.php" -Raw
$version = [regex]::Match($main, '\* Version:\s*([0-9.]+)').Groups[1].Value
$constant = [regex]::Match($main, "define\('DIVI5_MCP_VERSION', '([0-9.]+)'\)").Groups[1].Value
if (-not $version) { throw 'Version not found in divi5-mcp.php' }
if ($version -ne $constant) { throw "The plugin header says $version but DIVI5_MCP_VERSION says $constant" }

$readme = Get-Content "$root\divi5-mcp\readme.md" -Raw
if ($readme -notmatch "(?m)^- Stable tag:\s*$([regex]::Escape($version))\s*$") { throw "readme.md: Stable tag is not $version" }
$m = [regex]::Match($readme, "(?ms)^### $([regex]::Escape($version))\s*\r?\n(.*?)(?=^### |\z)")
if (-not $m.Success) { throw "readme.md has no changelog entry for $version" }
$changelog = $m.Groups[1].Value.Trim()

New-Item -ItemType Directory -Force "$root\build" | Out-Null
$zip = "$root\build\divi5-mcp.zip"
if (Test-Path $zip) { Remove-Item $zip }
# bsdtar writes a real zip with forward slashes (Compress-Archive writes backslashes, which breaks on Linux hosting).
tar.exe -a -c -f $zip -C $root divi5-mcp
if ($LASTEXITCODE -ne 0) { throw 'Creating the zip failed' }

$sha = (Get-FileHash $zip -Algorithm SHA256).Hash.ToLower()
$base = if ($BaseUrl) { $BaseUrl.TrimEnd('/') } else { 'https://example.invalid' }
$json = [ordered]@{ version = $version; download_url = "$base/divi5-mcp.zip"; sha256 = $sha; changelog = $changelog } | ConvertTo-Json
[IO.File]::WriteAllText("$root\build\divi5-mcp.json", $json, (New-Object Text.UTF8Encoding $false))

Write-Host "Built version $version"
Write-Host "  $zip"
Write-Host "  $root\build\divi5-mcp.json"
if (-not $BaseUrl) { Write-Host 'Note: without -BaseUrl the release file points at a placeholder and cannot be published.' }
