# End-to-end test of the updater: a throw-away WordPress with the built zip installed and a local update server that
# offers newer versions. Runs entirely in Docker and never writes to the source tree (the plugin is installed from
# the zip, not mounted). Needs build/divi5-mcp.zip: run .\scripts\build.ps1 first.
# Exit code 0 when every check passed. -Keep leaves the containers and the .wp-test folder for debugging.
param([switch]$Keep)
$ErrorActionPreference = 'Continue'
$root = Split-Path $PSScriptRoot -Parent
$t = Join-Path $root '.wp-test'
$utf8 = New-Object Text.UTF8Encoding $false
if (-not (Test-Path "$root\build\divi5-mcp.zip")) { Write-Host 'build/divi5-mcp.zip is missing: run scripts\build.ps1 first.'; exit 2 }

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

# Test only: point the plugin at the local update server, and let WordPress download from that internal address.
[IO.File]::WriteAllText("$t\mu\update-test.php", @'
<?php
define('DIVI5_MCP_UPDATE_URL', 'http://updates.test/divi5-mcp.json');
add_filter('http_request_host_is_external', function ($external, $host) { return $host === 'updates.test' ? true : $external; }, 10, 2);
'@, $utf8)

# Small PHP helpers for wp-cli (files, because quotes do not survive PowerShell's argument passing).
[IO.File]::WriteAllText("$t\zips\refresh.php", "<?php`nwp_update_plugins();`n", $utf8)
[IO.File]::WriteAllText("$t\zips\details.php", @'
<?php
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
$info = plugins_api('plugin_information', ['slug' => 'divi5-mcp']);
echo is_wp_error($info) ? 'error' : $info->version . '|' . wp_strip_all_tags($info->sections['changelog'])
    . '|supported:' . (strpos((string) ($info->sections['supported_plugins'] ?? ''), 'TranslatePress') !== false ? 'yes' : 'no');
'@, $utf8)
[IO.File]::WriteAllText("$t\zips\auto-update.php", @'
<?php
// What wp-cron does twice a day, limited to plugins. Runs inside the web container: after updating an active plugin
// WordPress requests the site itself and puts the old version back when that request fails.
$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
add_filter('automatic_updater_disabled', '__return_false');
add_filter('auto_update_core', '__return_false');
add_filter('auto_update_theme', '__return_false');
add_filter('auto_update_translation', '__return_false');
$updater = new WP_Automatic_Updater();
$updates = get_site_transient('update_plugins');
$item = $updates->response['divi5-mcp/divi5-mcp.php'] ?? null;
echo 'offered: ' . ($item ? $item->new_version : 'nothing') . '; enabled for: ' . implode(',', (array) get_site_option('auto_update_plugins', []));
echo '; disabled: ' . var_export($updater->is_disabled(), true) . '; should update: ' . var_export($item ? $updater->should_update('plugin', $item, WP_PLUGIN_DIR) : null, true) . "
";
$updater->run();
'@, $utf8)

[IO.File]::WriteAllText("$t\zips\screen.php", @'
<?php
// The update block of the settings page and the link in the Plugins list, as an administrator sees them.
wp_set_current_user(1);
ob_start();
Divi5Mcp\Wp\Updater::render();
$block = (string) ob_get_clean();
$links = apply_filters('plugin_action_links_' . Divi5Mcp\Wp\Updater::basename(), []);
echo wp_strip_all_tags($block) . '|button:' . (strpos($block, 'action=upgrade-plugin') !== false ? 'yes' : 'no') . '|row:' . wp_strip_all_tags(implode(' ', $links));
'@, $utf8)

[IO.File]::WriteAllText("$t\zips\stale.php", @'
<?php
// WordPress's own list of updates is up to 12 hours old; the plugin's release cache (1 hour) has just expired.
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen('plugins');
delete_transient('divi5_mcp_release');
$file = Divi5Mcp\Wp\Updater::basename();
$stored = get_site_option('_site_transient_update_plugins');
$seen = get_site_transient('update_plugins');
echo 'stored:' . ($stored->response[$file]->new_version ?? 'none') . '|seen:' . ($seen->response[$file]->new_version ?? 'none');
'@, $utf8)
[IO.File]::WriteAllText("$t\zips\outage.php", @'
<?php
// A forced check while the release location answers nonsense.
$info = Divi5Mcp\Wp\Updater::remote(true);
echo 'known:' . ($info['version'] ?? 'none');
'@, $utf8)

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

    Publish-Version (Get-Next 3)
    [IO.File]::WriteAllText("$t\updates\divi5-mcp.json", '{"version":"99.0.0","download_url":"http://updates.test/divi5-mcp.zip"}', $utf8)
    Clear-Cache
    $list = Invoke-Wp plugin list --name=divi5-mcp '--fields=name,version,update' --format=csv
    Assert-That ($list -match "divi5-mcp,$([regex]::Escape($v2)),none") 'a release file without a checksum is ignored' $list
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
