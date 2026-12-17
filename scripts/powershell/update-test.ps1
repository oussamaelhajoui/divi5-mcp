# End-to-end test of the updater: a throw-away WordPress with the built zip installed and a local update server that
# offers newer versions. Runs entirely in Docker and never writes to the source tree (the plugin is installed from
# the zip, not mounted). Needs build/divi5-mcp.zip: run .\scripts\powershell\build.ps1 first.
# Exit code 0 when every check passed. -Keep leaves the containers and the .wp-test folder for debugging.
param([switch]$Keep)
$ErrorActionPreference = 'Continue'
$root = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent
$t = Join-Path $root '.wp-test'
$utf8 = New-Object Text.UTF8Encoding $false
if (-not (Test-Path "$root\build\divi5-mcp.zip")) { Write-Host 'build/divi5-mcp.zip is missing: run scripts\powershell\build.ps1 first.'; exit 2 }

Remove-Item -Recurse -Force $t -ErrorAction SilentlyContinue
New-Item -ItemType Directory -Force "$t\zips", "$t\updates", "$t\next", "$t\mu" | Out-Null
Copy-Item "$root\build\divi5-mcp.zip" "$t\zips\installed.zip"

$main = Get-Content "$root\divi5-mcp\divi5-mcp.php" -Raw
$cur = [regex]::Match($main, '\* Version:\s*([0-9]+)\.([0-9]+)\.([0-9]+)')
$installed = "$($cur.Groups[1].Value).$($cur.Groups[2].Value).$($cur.Groups[3].Value)"
function Get-Next([int]$step) { "$($cur.Groups[1].Value).$($cur.Groups[2].Value).$([int]$cur.Groups[3].Value + $step)" }

# Builds a copy of the plugin with another version number and publishes it on the update server.
function Publish-Version([string]$version, [string]$hash = '') {
    Remove-Item -Recurse -Force "$t\next\divi5-mcp" -ErrorAction SilentlyContinue
    Copy-Item -Recurse "$root\divi5-mcp" "$t\next\divi5-mcp"
    $p = "$t\next\divi5-mcp\divi5-mcp.php"
    $c = (Get-Content $p -Raw) -replace '\* Version:\s*[0-9.]+', "* Version: $version" -replace "define\('DIVI5_MCP_VERSION', '[0-9.]+'\)", "define('DIVI5_MCP_VERSION', '$version')"
    [IO.File]::WriteAllText($p, $c, $utf8)
    Remove-Item "$t\updates\divi5-mcp.zip" -ErrorAction SilentlyContinue
    tar.exe -a -c -f "$t\updates\divi5-mcp.zip" -C "$t\next" divi5-mcp
    if (-not $hash) { $hash = (Get-FileHash "$t\updates\divi5-mcp.zip" -Algorithm SHA256).Hash.ToLower() }
    $j = [ordered]@{ version = $version; download_url = 'http://updates.test/divi5-mcp.zip'; sha256 = $hash; changelog = "Test update $version" } | ConvertTo-Json
    [IO.File]::WriteAllText("$t\updates\divi5-mcp.json", $j, $utf8)
}

# Test only: an mu-plugin points the plugin at the local update server and lets WordPress download from that internal
# address; the other files are small PHP helpers for wp-cli. They live in scripts/update-test and are shared with
# scripts/sh/update-test.sh.
Copy-Item "$root\scripts\update-test\mu-update-test.php" "$t\mu\update-test.php"
foreach ($helper in 'refresh.php', 'details.php', 'auto-update.php', 'screen.php', 'stale.php', 'outage.php', 'mcp-update.php') {
    Copy-Item "$root\scripts\update-test\$helper" "$t\zips\$helper"
}

$net = 'divi5mcp-update-test'
$names = 'divi5mcp-ut-db', 'divi5mcp-ut-wp', 'divi5mcp-ut-up'
function Remove-Stack {
    docker rm -f $names *> $null
    docker network rm $net *> $null
}
Remove-Stack
docker network create $net | Out-Null
docker run -d --name divi5mcp-ut-db --network $net -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp mariadb:11 | Out-Null
docker run -d --name divi5mcp-ut-up --network $net --network-alias updates.test -v "$t\updates:/srv" php:8.3-cli php -S 0.0.0.0:80 -t /srv | Out-Null
docker run -d --name divi5mcp-ut-wp --network $net -e WORDPRESS_DB_HOST=divi5mcp-ut-db -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp -v "$t\zips:/zips" -v "$t\mu:/var/www/html/wp-content/mu-plugins" wordpress:latest | Out-Null

function Invoke-Wp {
    $out = docker run --rm --network $net --volumes-from divi5mcp-ut-wp -e WORDPRESS_DB_HOST=divi5mcp-ut-db -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp --user 33:33 wordpress:cli wp @args 2>&1
    return ($out | ForEach-Object { "$_" }) -join "`n"
}

$script:failed = 0
function Assert-That([bool]$ok, [string]$what, [string]$detail = '') {
    if ($ok) { Write-Host "PASS  $what" } else { $script:failed++; Write-Host "FAIL  $what"; if ($detail) { Write-Host "      $detail" } }
}
function Get-Version { (Invoke-Wp plugin get divi5-mcp --field=version).Trim().Split("`n")[-1].Trim() }
function Clear-Cache {
    Invoke-Wp transient delete divi5_mcp_release | Out-Null
    Invoke-Wp transient delete update_plugins --network | Out-Null
    Invoke-Wp eval-file /zips/refresh.php | Out-Null
}

try {
    # Wait until WordPress has unpacked itself and the database answers.
    $ready = $false
    foreach ($i in 1..40) {
        Start-Sleep -Seconds 3
        $o = Invoke-Wp core install --url=http://localhost --title=Test --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email
        if ($o -match 'installed successfully|already installed') { $ready = $true; break }
    }
    if (-not $ready) { Write-Host 'WordPress did not start.'; exit 2 }
    Invoke-Wp plugin install /zips/installed.zip --activate | Out-Null
    Assert-That ((Get-Version) -eq $installed) "the built zip installs as $installed" (Get-Version)

    $v1 = Get-Next 1
    Publish-Version $v1
    Clear-Cache
    $list = Invoke-Wp plugin list --name=divi5-mcp '--fields=name,version,update,update_version' --format=csv
    Assert-That ($list -match "divi5-mcp,$([regex]::Escape($installed)),available,$([regex]::Escape($v1))") "WordPress offers the update to $v1" $list

    $info = Invoke-Wp eval-file /zips/details.php
    Assert-That ($info -match "(?s)^$([regex]::Escape($v1))\|.*Test update $([regex]::Escape($v1)).*\|supported:yes") 'the details window shows the version, the changelog and the supported plugins' $info

    $screen = Invoke-Wp eval-file /zips/screen.php
    Assert-That (($screen -match "Installed version: $([regex]::Escape($installed))") -and ($screen -match "Latest version: $([regex]::Escape($v1))") -and ($screen -match 'button:yes') -and ($screen -match 'row:Check for updates')) 'the settings page shows both versions, an update button and the check link' $screen

    $later = Get-Next 5
    $good = Get-Content "$t\updates\divi5-mcp.json" -Raw
    [IO.File]::WriteAllText("$t\updates\divi5-mcp.json", ($good -replace [regex]::Escape("`"$v1`""), "`"$later`""), $utf8)
    $stale = Invoke-Wp eval-file /zips/stale.php
    Assert-That ($stale -match "stored:$([regex]::Escape($v1))\|seen:$([regex]::Escape($later))") "a release newer than WordPress's stored list shows up in wp-admin without a new check" $stale
    [IO.File]::WriteAllText("$t\updates\divi5-mcp.json", 'the release location is down', $utf8)
    $outage = Invoke-Wp eval-file /zips/outage.php
    Assert-That ($outage -match "known:$([regex]::Escape($later))") 'a failed check keeps the release that was already known' $outage

    Publish-Version $v1 ('0' * 64)
    Clear-Cache
    $o = Invoke-Wp plugin update divi5-mcp
    Assert-That (((Get-Version) -eq $installed) -and ($o -match 'checksum')) 'a download with a wrong checksum is refused' $o

    Publish-Version $v1
    Clear-Cache
    $o = Invoke-Wp plugin update divi5-mcp
    Assert-That ((Get-Version) -eq $v1) "one-click update installs $v1" $o
    $active = Invoke-Wp plugin is-active divi5-mcp; $activeOk = $LASTEXITCODE -eq 0
    Assert-That $activeOk 'the plugin is still active after the update' $active
    $list = Invoke-Wp plugin list --name=divi5-mcp '--fields=name,version,update' --format=csv
    Assert-That ($list -match "divi5-mcp,$([regex]::Escape($v1)),none") 'no update is offered when the site is current' $list

    $screen = Invoke-Wp eval-file /zips/screen.php
    Assert-That (($screen -match 'This is the latest version') -and ($screen -match 'button:no')) 'the settings page says the site is current after the update' $screen

    $v2 = Get-Next 2
    Publish-Version $v2
    Invoke-Wp plugin auto-updates enable divi5-mcp | Out-Null
    Clear-Cache
    Invoke-Wp option delete auto_updater.lock | Out-Null
    $o = (docker exec -u 33 divi5mcp-ut-wp php /zips/auto-update.php 2>&1 | ForEach-Object { "$_" }) -join "`n"
    Assert-That ((Get-Version) -eq $v2) "WordPress's automatic updater installs $v2 once auto-updates are enabled" $o

    # The tool update_self without a zip: the AI installs the newest release itself.
    # (The helper above runs the updater outside wp-cron, where WordPress leaves an updated plugin switched off.)
    Invoke-Wp plugin activate divi5-mcp | Out-Null
    $v3 = Get-Next 3
    Publish-Version $v3 ('0' * 64)
    Clear-Cache
    $o = (docker exec -u 33 divi5mcp-ut-wp php /zips/mcp-update.php 2>&1 | ForEach-Object { "$_" }) -join "`n"
    Assert-That (((Get-Version) -eq $v2) -and ($o -match 'refused:') -and ($o -match 'checksum')) 'update_self refuses a release whose download has a wrong checksum' $o
    Publish-Version $v3
    Clear-Cache
    $o = (docker exec -u 33 divi5mcp-ut-wp php /zips/mcp-update.php 2>&1 | ForEach-Object { "$_" }) -join "`n"
    $expected = "preview:$v3|source:release|bound:release|updated:true|version:$v3"
    Assert-That (((Get-Version) -eq $v3) -and $o.Contains($expected)) "update_self without a zip installs the newest release $v3" $o
    $active = Invoke-Wp plugin is-active divi5-mcp; $activeOk = $LASTEXITCODE -eq 0
    Assert-That $activeOk 'the plugin is still active after update_self' $active
    $o = (docker exec -u 33 divi5mcp-ut-wp php /zips/mcp-update.php 2>&1 | ForEach-Object { "$_" }) -join "`n"
    Assert-That (((Get-Version) -eq $v3) -and ($o -match 'refused:Nothing to do')) 'update_self says so when the site already runs the newest release' $o

    Publish-Version (Get-Next 4)
    [IO.File]::WriteAllText("$t\updates\divi5-mcp.json", '{"version":"99.0.0","download_url":"http://updates.test/divi5-mcp.zip"}', $utf8)
    Clear-Cache
    $list = Invoke-Wp plugin list --name=divi5-mcp '--fields=name,version,update' --format=csv
    Assert-That ($list -match "divi5-mcp,$([regex]::Escape($v3)),none") 'a release file without a checksum is ignored' $list
}
finally {
    if ($Keep) { Write-Host "Stack kept (containers $($names -join ', ')); files in $t." }
    else {
        Remove-Stack
        Remove-Item -Recurse -Force $t -ErrorAction SilentlyContinue
    }
}

if ($script:failed -gt 0) { Write-Host "$($script:failed) check(s) failed."; exit 1 }
Write-Host 'All update checks passed.'
exit 0
