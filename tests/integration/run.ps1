<#
.SYNOPSIS
  Scripted integration test of divi5-mcp against a throw-away WordPress (Docker) with a fake Divi.

.PARAMETER Keep
  Leave the stack running afterwards (WordPress on http://localhost:8089) for debugging. Remove it later with:
  docker compose -p divi5mcp-it --profile cli down --volumes

.PARAMETER Filter
  Only run scenarios whose name contains this text (for example: -Filter edit.). The debug-log check always runs.

.PARAMETER WithoutAioseo
  Skip phase 2 (the real All in One SEO plugin, installed from wordpress.org; needs internet; adds about 10-15 s).

.PARAMETER WithoutTranslatePress
  Skip phase 3 (the real TranslatePress free plugin, installed from wordpress.org; needs internet).

.PARAMETER PluginDir
  Test another checkout of the plugin folder (default: ..\..\divi5-mcp).

.NOTES
  Exit code 0 = all scenarios passed, 1 = a scenario failed, 2 = the stack could not be started.
#>
[CmdletBinding()]
param(
    [switch]$Keep,
    [string]$Filter = '',
    [string]$PluginDir = '',
    [switch]$WithoutAioseo,
    [switch]$WithoutTranslatePress
)

$ErrorActionPreference = 'Continue'
Set-Location -LiteralPath $PSScriptRoot
$project = if ($env:IT_PROJECT) { $env:IT_PROJECT } else { 'divi5mcp-it' }
$timer = [System.Diagnostics.Stopwatch]::StartNew()
$exitCode = 2
$aioseo = if ($WithoutAioseo) { '0' } else { '1' }
$trp = if ($WithoutTranslatePress) { '0' } else { '1' }
# IT_SITEGROUND=0 skips the SiteGround phase; IT_PHASES names the phases/*.sh to run (space separated; "none" skips them).
$siteground = if ($env:IT_SITEGROUND) { $env:IT_SITEGROUND } else { '1' }
$phases = if ($env:IT_PHASES) { $env:IT_PHASES } else { '' }

if ($PluginDir -ne '') {
    $env:DIVI5_PLUGIN_DIR = (Resolve-Path -LiteralPath $PluginDir).Path -replace '\\', '/'
    Write-Host "[it] plugin folder: $($env:DIVI5_PLUGIN_DIR)"
}

# Plain function without a param block: $args is passed through untouched (a "-v" must not be read as -Verbose).
function Invoke-Compose {
    & docker compose -p $project @args
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Write-Host '[it] docker was not found on PATH.'
    exit 2
}

try {
    # A stack left behind by -Keep or a crash would carry old data: always start clean.
    Invoke-Compose --profile cli down --volumes --remove-orphans *> $null

    Write-Host '[it] starting the stack (database + WordPress)'
    Invoke-Compose up -d --wait
    if ($LASTEXITCODE -ne 0) {
        Write-Host '[it] the stack did not start.'
        $exitCode = 2
    }
    else {
        # Install, fixtures and the scenarios all run inside one wordpress:cli container (see in-container.sh).
        if ($Filter -ne '') {
            Invoke-Compose --profile cli run --rm -T -e "IT_AIOSEO=$aioseo" -e "IT_TRP=$trp" -e "IT_SITEGROUND=$siteground" -e "IT_PHASES=$phases" cli sh /it/in-container.sh $Filter
        }
        else {
            Invoke-Compose --profile cli run --rm -T -e "IT_AIOSEO=$aioseo" -e "IT_TRP=$trp" -e "IT_SITEGROUND=$siteground" -e "IT_PHASES=$phases" cli sh /it/in-container.sh
        }
        $code = $LASTEXITCODE
        if ($code -eq 0) { $exitCode = 0 } elseif ($code -eq 1) { $exitCode = 1 } else { $exitCode = 2 }
    }
}
finally {
    if ($Keep) {
        Write-Host "[it] -Keep: the stack is still running on http://localhost:8089. Remove it with: docker compose -p $project --profile cli down --volumes"
    }
    else {
        Invoke-Compose --profile cli down --volumes --remove-orphans *> $null
    }
    $timer.Stop()
    $result = switch ($exitCode) { 0 { 'PASSED' } 1 { 'FAILED' } default { 'ERROR (infrastructure)' } }
    Write-Host ("[it] {0} - total wall-clock {1:N1}s" -f $result, $timer.Elapsed.TotalSeconds)
}
exit $exitCode
