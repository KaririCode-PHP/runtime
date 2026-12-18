#!/usr/bin/env bash
# Use the current dependency graph in a disposable checkout with kcode initialized.
set -euo pipefail
ref=9d8c999056edb1126f009b98162e3b34373a064a
# Keep the package's published constraints and the conformance fixture intact.
manifest=$(mktemp ./http-integration-XXXXXXXX.json)
lock=${manifest%.json}.lock
trap 'rm -f "$manifest" "$lock"' EXIT
cp composer.json "$manifest"
cp composer.lock "$lock"
COMPOSER="$manifest" composer require --dev "kariricode/http:dev-main#$ref" \
    --with-all-dependencies --no-plugins --no-scripts --no-interaction --no-progress --prefer-dist
php -r '
    require "vendor/autoload.php";
    $actual = Composer\InstalledVersions::getReference("kariricode/http");
    if ($actual !== $argv[1]) {
        throw new RuntimeException("Unexpected HTTP revision: " . $actual);
    }
    echo "Testing kariricode/http ", $actual, PHP_EOL;
' "$ref"
composer test
