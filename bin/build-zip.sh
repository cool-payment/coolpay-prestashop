#!/usr/bin/env bash
# Builds dist/coolpay-<version>.zip, installable from the PrestaShop back office (Modules > Module Manager >
# Upload a module) or by unzipping into modules/. The zip bundles the CoolPay PHP library in vendor/.
#
# Usage: bin/build-zip.sh
# Env:   PHP (default php), COMPOSER_BIN (composer or a path to composer.phar; default composer),
#        COOLPAY_PHP_DIR (the coolpay-php checkout; default ../coolpay-php)
#
# The coolpay-php commit to bundle is pinned in coolpay-php.commit. The library files are taken from exactly that
# commit with git archive, never from the working tree, so a rebuild can never ship different library code by
# accident; the checkout may be at a later commit, but it must contain the pinned one, or the build stops. To move to
# a new library release, update coolpay-php.commit in its own commit (and run the tests against it).
#
# A release is built from a commit: the build stops when the working tree has uncommitted or untracked changes, checks
# that Composer's installed.php names that commit, and fails when any file in the zip names the build root, the
# library checkout, /home/, or /tmp/ (Composer is pointed at the library with a relative path, so none is recorded).
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
if [[ -n $(git -C "$ROOT" status --porcelain) ]]; then
  echo "The working tree has uncommitted or untracked changes; a release is built from a commit only:" >&2
  git -C "$ROOT" status --short >&2
  exit 1
fi
HEAD_COMMIT=$(git -C "$ROOT" rev-parse HEAD)
PHP=${PHP:-php}
COMPOSER_BIN=${COMPOSER_BIN:-composer}
SDK_DIR=$(cd "${COOLPAY_PHP_DIR:-$ROOT/../coolpay-php}" && pwd)
VERSION=$(sed -n "s/.*\$this->version = '\([^']*\)'.*/\1/p" "$ROOT/coolpay.php")
SDK_PIN=$(tr -d ' \t\r\n' < "$ROOT/coolpay-php.commit")
if [[ ! $SDK_PIN =~ ^[0-9a-f]{40}$ ]]; then
  echo "coolpay-php.commit must hold a full 40-character commit id" >&2
  exit 1
fi
if ! git -C "$SDK_DIR" cat-file -e "$SDK_PIN^{commit}" 2>/dev/null; then
  echo "$SDK_DIR does not contain the pinned coolpay-php commit $SDK_PIN (coolpay-php.commit). Fetch it first." >&2
  exit 1
fi
SDK_VERSION=$(git -C "$SDK_DIR" show "$SDK_PIN:src/Client.php" | sed -n "s/.*public const VERSION = '\([^']*\)'.*/\1/p")
BUILD=$ROOT/build
STAGE=$BUILD/coolpay
OUT=$ROOT/dist/coolpay-$VERSION.zip

composer() {
  if [[ $COMPOSER_BIN == *.phar ]]; then "$PHP" "$COMPOSER_BIN" "$@"; else "$COMPOSER_BIN" "$@"; fi
}

# The shipped vendor/ must hold the pinned library package exactly as committed (every file, no file added, removed,
# or changed) and Composer's own autoload files, nothing else.
check_vendor() {
  local vendor=$1 bundled=$1/cool-payment/coolpay-php
  if ! diff -r "$BUILD/sdk" "$bundled" > /dev/null; then
    echo "The bundled coolpay-php package differs from commit $SDK_PIN:" >&2
    diff -rq "$BUILD/sdk" "$bundled" >&2 || true
    exit 1
  fi
  local entries expected
  entries=$(cd "$vendor" && find . -mindepth 1 -not -path './cool-payment/coolpay-php/*' | LC_ALL=C sort)
  expected=$(printf '%s\n' ./autoload.php ./composer ./cool-payment ./cool-payment/coolpay-php \
    ./composer/ClassLoader.php ./composer/InstalledVersions.php ./composer/LICENSE ./composer/autoload_classmap.php \
    ./composer/autoload_namespaces.php ./composer/autoload_psr4.php ./composer/autoload_real.php \
    ./composer/autoload_static.php ./composer/installed.json ./composer/installed.php ./composer/platform_check.php \
    | LC_ALL=C sort)
  if [[ $entries != "$expected" ]]; then
    echo "vendor/ holds other entries than the pinned library and Composer's autoloader:" >&2
    diff <(echo "$expected") <(echo "$entries") >&2 || true
    exit 1
  fi
}

rm -rf "$BUILD"
mkdir -p "$STAGE" "$BUILD/sdk" "$ROOT/dist"

# The library as released: its committed files without tests and dev configuration (export-ignore).
git -C "$SDK_DIR" archive --format=tar "$SDK_PIN" | tar -x -C "$BUILD/sdk"

# The module files (only what the shop needs; tests, e2e, and tooling stay out).
cd "$ROOT"
cp -R coolpay.php config.xml logo.png index.php LICENSE README.md CHANGELOG.md composer.json \
  controllers src translations upgrade views "$STAGE/"

# Production dependencies only, the library copied (not symlinked) from the export above.
cd "$STAGE"
"$PHP" -r '
  $file = $argv[1];
  $json = json_decode(file_get_contents($file), true);
  $json["repositories"] = [["type" => "path", "url" => $argv[2], "options" => ["symlink" => false, "versions" => ["cool-payment/coolpay-php" => $argv[3]]]]];
  file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$STAGE/composer.json" ../sdk "$SDK_VERSION"
composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --quiet
cp "$ROOT/composer.json" "$STAGE/composer.json"
rm -f "$STAGE/composer.lock"

# The library files init.php requires must be there (a partial export would fail at runtime).
BUNDLED="$STAGE/vendor/cool-payment/coolpay-php"
test -f "$BUNDLED/src/Internal/SecretStore.php"
check_vendor "$STAGE/vendor"

# PrestaShop expects an index.php guard in every folder.
find "$STAGE" -type d | while read -r dir; do
  [ -f "$dir/index.php" ] || cp "$ROOT/index.php" "$dir/index.php"
done

rm -f "$OUT"
"$PHP" "$ROOT/bin/make-zip.php" "$BUILD" coolpay "$OUT"
# The release must not name the build machine, and must name the commit it was built from.
UNPACK=$BUILD/unpacked
mkdir -p "$UNPACK"
"$PHP" -r '$zip = new ZipArchive(); if ($zip->open($argv[1]) !== true || !$zip->extractTo($argv[2])) { exit(1); }' "$OUT" "$UNPACK"
if hits=$(grep -rlF -e "$ROOT" -e "$(cd "$ROOT" && pwd -P)" -e "$SDK_DIR" -e /home/ -e /tmp/ "$UNPACK"); then
  echo "These files of the zip name a local path (build root, library checkout, /home/, or /tmp/):" >&2
  echo "$hits" | sed "s#^$UNPACK/##" >&2
  rm -f "$OUT"
  exit 1
fi
BUILT_FROM=$("$PHP" -r '$installed = require $argv[1]; echo $installed["root"]["reference"] ?? "";' "$UNPACK/coolpay/vendor/composer/installed.php")
if [[ $BUILT_FROM != "$HEAD_COMMIT" ]]; then
  echo "vendor/composer/installed.php names commit '$BUILT_FROM', not HEAD $HEAD_COMMIT." >&2
  rm -f "$OUT"
  exit 1
fi
rm -rf "$BUILD"
echo "built $OUT ($(du -h "$OUT" | cut -f1)), module $VERSION, coolpay-php $SDK_VERSION, pinned commit $SDK_PIN, from commit $HEAD_COMMIT"
