#!/usr/bin/env bash
# Builds dist/coolpay-<version>.zip, installable from the PrestaShop back office (Modules > Module Manager >
# Upload a module) or by unzipping into modules/. The zip bundles the CoolPay PHP library in vendor/.
#
# Usage: bin/build-zip.sh
# Env:   PHP (default php), COMPOSER_BIN (composer or a path to composer.phar; default composer),
#        COOLPAY_PHP_DIR (the coolpay-php checkout; default ../coolpay-php)
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
PHP=${PHP:-php}
COMPOSER_BIN=${COMPOSER_BIN:-composer}
SDK_DIR=$(cd "${COOLPAY_PHP_DIR:-$ROOT/../coolpay-php}" && pwd)
VERSION=$(sed -n "s/.*\$this->version = '\([^']*\)'.*/\1/p" "$ROOT/coolpay.php")
SDK_VERSION=$(sed -n "s/.*public const VERSION = '\([^']*\)'.*/\1/p" "$SDK_DIR/src/Client.php")
SDK_COMMIT=$(git -C "$SDK_DIR" rev-parse --short HEAD)
BUILD=$ROOT/build
STAGE=$BUILD/coolpay
OUT=$ROOT/dist/coolpay-$VERSION.zip

composer() {
  if [[ $COMPOSER_BIN == *.phar ]]; then "$PHP" "$COMPOSER_BIN" "$@"; else "$COMPOSER_BIN" "$@"; fi
}

rm -rf "$BUILD"
mkdir -p "$STAGE" "$BUILD/sdk" "$ROOT/dist"

# The library as released: its committed files without tests and dev configuration (export-ignore).
git -C "$SDK_DIR" archive --format=tar HEAD | tar -x -C "$BUILD/sdk"

# The module files (only what the shop needs; tests, e2e, and tooling stay out).
cd "$ROOT"
cp -R coolpay.php config.xml logo.png index.php LICENSE README.md CHANGELOG.md composer.json \
  controllers src translations upgrade views "$STAGE/"

# Production dependencies only, the library copied (not symlinked) from the export above.
cd "$STAGE"
"$PHP" -r '
  $file = $argv[1];
  $json = json_decode(file_get_contents($file), true);
  $json["repositories"] = [["type" => "path", "url" => $argv[2], "options" => ["symlink" => false, "versions" => ["coolpay-id/coolpay-php" => $argv[3]]]]];
  file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$STAGE/composer.json" "$BUILD/sdk" "$SDK_VERSION"
composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --quiet
cp "$ROOT/composer.json" "$STAGE/composer.json"
rm -f "$STAGE/composer.lock"

# The library files init.php requires must be there (a partial export would fail at runtime).
test -f "$STAGE/vendor/coolpay-id/coolpay-php/src/Internal/SecretStore.php"

# PrestaShop expects an index.php guard in every folder.
find "$STAGE" -type d | while read -r dir; do
  [ -f "$dir/index.php" ] || cp "$ROOT/index.php" "$dir/index.php"
done

rm -f "$OUT"
"$PHP" "$ROOT/bin/make-zip.php" "$BUILD" coolpay "$OUT"
rm -rf "$BUILD"
echo "built $OUT ($(du -h "$OUT" | cut -f1)), module $VERSION, coolpay-php $SDK_VERSION at $SDK_COMMIT"
