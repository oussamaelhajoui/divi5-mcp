# Runs the unit tests. Needs Docker; installs the test dependencies on first use.
$root = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent
if (-not (Test-Path "$root\vendor\bin\phpunit")) {
    docker run --rm -v "${root}:/app" -w /app composer:2 composer install --no-interaction --no-progress
    if ($LASTEXITCODE -ne 0) { exit 1 }
}
docker run --rm -v "${root}:/app" -w /app composer:2 vendor/bin/phpunit
exit $LASTEXITCODE
