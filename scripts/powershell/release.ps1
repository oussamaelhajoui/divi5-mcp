# Publishes the current version: builds the zip and the release file, pushes the branch and a tag, and creates a
# GitHub release with both files attached. Installed sites then see the update under Plugins.
# Needs: gh (signed in) and push access to the repository. Before running: raise the version in divi5-mcp.php
# (header and DIVI5_MCP_VERSION) and in readme.md (Stable tag and a changelog entry), and commit your work.
param([string]$Repo = 'oussamaelhajoui/divi5-mcp')
$ErrorActionPreference = 'Stop'
$root = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent
Set-Location $root

if (git status --porcelain) { throw 'There are uncommitted changes: commit them first.' }

& "$PSScriptRoot\build.ps1" -BaseUrl "https://github.com/$Repo/releases/latest/download"

$json = Get-Content "$root\build\divi5-mcp.json" -Raw | ConvertFrom-Json
$version = $json.version
$tag = "v$version"

# git writes progress to stderr; only the exit code counts.
$ErrorActionPreference = 'Continue'
function Invoke-Git {
    & git @args
    if ($LASTEXITCODE -ne 0) { throw "git $($args -join ' ') failed (exit $LASTEXITCODE)" }
}

if (git tag --list $tag) { throw "Tag $tag already exists: raise the version first." }
Invoke-Git push -u origin HEAD
Invoke-Git tag $tag
Invoke-Git push origin $tag

# Notes through a file: quotes in the text break the arguments in Windows PowerShell 5.1.
$notes = "$root\build\release-notes.txt"
[IO.File]::WriteAllText($notes, [string]$json.changelog, (New-Object Text.UTF8Encoding $false))
gh release create $tag "$root\build\divi5-mcp.zip" "$root\build\divi5-mcp.json" --repo $Repo --title "Divi 5 MCP $version" --notes-file $notes --latest
if ($LASTEXITCODE -ne 0) { throw 'gh release create failed' }
Write-Host "Release $tag is online: https://github.com/$Repo/releases/tag/$tag"
