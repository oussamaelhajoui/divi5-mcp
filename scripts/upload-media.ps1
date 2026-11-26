<#
.SYNOPSIS
  Uploads the files of a manifest to the WordPress media library through a one-time upload link (get_upload_link).

.DESCRIPTION
  Manifest: a UTF-8 CSV with the columns file,filename,alt[,title][,max_width]. Paths are relative to the manifest's folder
  or absolute. Every row is posted with curl.exe. One line per file is printed, upload-results.csv is written next to the
  manifest (file, attachment_id, url, status, error). The script stops when the token is rejected or no uploads remain.
  No credentials are read or stored: the token is a parameter.

  Security: neither the token nor any manifest value is ever put on a command line (Windows PowerShell 5.1 does not
  escape embedded double quotes when it starts a native program, so a value such as  x" https://other.test "  would add a
  second address that receives the token and the file). For every upload a temporary curl config file is written to
  $env:TEMP (random name, removed afterwards) and curl.exe is started as  curl.exe -sS -K <that file>.  Backslash and
  double quote in values are escaped for the config file; a value with a line break or a NUL character is refused.

.PARAMETER DryRun
  Prints the curl config of every row, with the token masked, and does not start curl or contact any server.

.EXAMPLE
  .\upload-media.ps1 -UploadUrl https://example.org/wp-json/divi5-mcp/v1/upload -Token <token> -Manifest C:\photos\manifest.csv

.EXAMPLE
  .\upload-media.ps1 -UploadUrl https://example.org/wp-json/divi5-mcp/v1/upload -Token <token> -Manifest C:\photos\manifest.csv -DryRun
#>
param(
    [Parameter(Mandatory = $true)][string]$UploadUrl,
    [Parameter(Mandatory = $true)][string]$Token,
    [Parameter(Mandatory = $true)][string]$Manifest,
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'

# Refuses values that could end a config line, and escapes backslash and double quote for use inside "..." in a curl config.
function ConvertTo-CurlConfigValue {
    param([AllowEmptyString()][string]$Value, [string]$Name)
    if ($Value -match "[\r\n\x00]") { throw "The value of '$Name' contains a line break or a NUL character." }
    return ($Value -replace '\\', '\\' -replace '"', '\"')
}

# A form field value that is a file reference: @"path" with backslash and double quote escaped for curl's own form parser.
function ConvertTo-CurlFormFile {
    param([string]$Path)
    if ($Path -match "[\r\n\x00]") { throw "The file path contains a line break or a NUL character." }
    return '@"' + ($Path -replace '\\', '\\' -replace '"', '\"') + '"'
}

# The text of the config file for one upload (the dry run passes a masked token).
function New-CurlConfigText {
    param([string]$Url, [string]$TokenValue, [string]$Path, [hashtable]$Fields)
    $lines = New-Object System.Collections.Generic.List[string]
    $lines.Add('url = "' + (ConvertTo-CurlConfigValue $Url 'url') + '"')
    $lines.Add('header = "X-Divi5-Upload-Token: ' + (ConvertTo-CurlConfigValue $TokenValue 'token') + '"')
    $lines.Add('write-out = "\n%{http_code}"')
    $lines.Add('form = "file=' + (ConvertTo-CurlConfigValue (ConvertTo-CurlFormFile $Path) 'file') + '"')
    foreach ($name in @('filename', 'alt', 'title', 'max_width')) {
        if ($Fields.ContainsKey($name) -and -not [string]::IsNullOrEmpty($Fields[$name])) {
            $lines.Add('form-string = "' + $name + '=' + (ConvertTo-CurlConfigValue $Fields[$name] $name) + '"')
        }
    }
    return (($lines -join "`n") + "`n")
}

if (-not (Test-Path -LiteralPath $Manifest)) { throw "Manifest not found: $Manifest" }
if ($UploadUrl -notmatch '^https?://[^\s"\\]+$') { throw 'UploadUrl must be an http or https address without spaces, quotes or backslashes.' }
if ($Token -notmatch '^[0-9A-Za-z._~-]+$') { throw 'The token has unexpected characters; paste it exactly as get_upload_link returned it.' }
if (-not $DryRun) {
    $curl = Get-Command curl.exe -ErrorAction SilentlyContinue
    if (-not $curl) { throw 'curl.exe was not found (it ships with Windows 10 and later).' }
}

$manifestFull = (Resolve-Path -LiteralPath $Manifest).Path
$folder = Split-Path -Parent $manifestFull
$rows = Import-Csv -LiteralPath $manifestFull -Encoding UTF8
$results = @()
$stop = $false
$utf8 = New-Object System.Text.UTF8Encoding($false)

foreach ($row in $rows) {
    if ($stop) { break }
    $file = [string]$row.file
    if ([string]::IsNullOrWhiteSpace($file)) { continue }
    $result = [ordered]@{ file = $file; attachment_id = ''; url = ''; status = ''; error = '' }
    try {
        $path = if ([System.IO.Path]::IsPathRooted($file)) { $file } else { Join-Path $folder $file }
    } catch {
        $result.status = 'skipped'; $result.error = 'invalid file path'
        Write-Host ("skip   {0}: invalid file path" -f $file)
        $results += [pscustomobject]$result
        continue
    }

    if (-not $DryRun -and -not (Test-Path -LiteralPath $path)) {
        $result.status = 'skipped'; $result.error = 'file not found'
        Write-Host ("skip   {0}: file not found" -f $file)
        $results += [pscustomobject]$result
        continue
    }

    $fields = @{ filename = [string]$row.filename; alt = [string]$row.alt }
    if ($row.PSObject.Properties.Name -contains 'title' -and $row.title) { $fields['title'] = [string]$row.title }
    if ($row.PSObject.Properties.Name -contains 'max_width' -and $row.max_width) {
        if (([string]$row.max_width) -notmatch '^\d{1,5}$') {
            $result.status = 'skipped'; $result.error = 'max_width must be a whole number'
            Write-Host ("skip   {0}: max_width must be a whole number" -f $file)
            $results += [pscustomobject]$result
            continue
        }
        $fields['max_width'] = [string]$row.max_width
    }

    try {
        $configText = New-CurlConfigText -Url $UploadUrl -TokenValue $Token -Path $path -Fields $fields
    } catch {
        $result.status = 'skipped'; $result.error = 'refused: ' + $_.Exception.Message
        Write-Host ("skip   {0}: {1}" -f $file, $_.Exception.Message)
        $results += [pscustomobject]$result
        continue
    }

    if ($DryRun) {
        Write-Host ("--- curl config for {0} (token masked; curl.exe -sS -K <this file>) ---" -f $file)
        $shown = New-CurlConfigText -Url $UploadUrl -TokenValue ('*' * 8) -Path $path -Fields $fields
        Write-Host $shown.TrimEnd()
        continue
    }

    $configFile = Join-Path $env:TEMP ('divi5-upload-' + [System.IO.Path]::GetRandomFileName() + '.cfg')
    $raw = ''
    try {
        [System.IO.File]::WriteAllText($configFile, $configText, $utf8)
        $raw = (& curl.exe -sS -K $configFile) -join "`n"
    } finally {
        Remove-Item -LiteralPath $configFile -Force -ErrorAction SilentlyContinue
    }

    $code = 0
    $body = $raw
    $newline = $raw.LastIndexOf("`n")
    if ($newline -ge 0) {
        [int]::TryParse($raw.Substring($newline + 1).Trim(), [ref]$code) | Out-Null
        $body = $raw.Substring(0, $newline)
    }
    $json = $null
    try { $json = $body | ConvertFrom-Json } catch { }

    if ($code -ge 200 -and $code -lt 300 -and $json -and $json.attachment_id) {
        $result.attachment_id = $json.attachment_id; $result.url = $json.url; $result.status = 'ok'
        Write-Host ("ok     {0}: attachment {1} {2} ({3} left)" -f $file, $json.attachment_id, $json.url, $json.remaining)
        if ($null -ne $json.remaining -and [int]$json.remaining -le 0) {
            Write-Host 'No uploads remain on this link; stopping.'
            $stop = $true
        }
    } else {
        $message = if ($json -and $json.error) { [string]$json.error } elseif ($json -and $json.message) { [string]$json.message } else { "HTTP $code" }
        $result.status = 'error'; $result.error = $message
        Write-Host ("error  {0}: {1}" -f $file, $message)
        if ($code -eq 401 -or $code -eq 403) {
            Write-Host 'The upload link was rejected (expired, used up or not allowed); stopping.'
            $stop = $true
        }
    }
    $results += [pscustomobject]$result
}

if ($DryRun) {
    Write-Host 'Dry run: nothing was uploaded and no results file was written.'
    return
}
$out = Join-Path $folder 'upload-results.csv'
$results | Export-Csv -LiteralPath $out -NoTypeInformation -Encoding UTF8
Write-Host ("Results written to {0}" -f $out)
