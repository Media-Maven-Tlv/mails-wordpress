#!/usr/bin/env bash
# Builds the installable release zip: maven-mails-<version>.zip (top-level folder maven-mails/).
# Usage: build.sh [OUT_DIR]   (OUT_DIR defaults to ./dist, or set the OUT_DIR env var)
set -euo pipefail

PKG_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OUT_DIR="${1:-${OUT_DIR:-$PKG_DIR/dist}}"
SLUG="maven-mails"

VERSION="$(sed -n 's/^ \* Version:[[:space:]]*//p' "$PKG_DIR/maven-mails.php" | head -n1 | tr -d '[:space:]')"
if [ -z "$VERSION" ]; then
    echo "build.sh: could not read the Version header from maven-mails.php" >&2
    exit 1
fi

# Stage in a temp dir so the dev vendor/ (phpunit, symlinked client-php) is left alone.
STAGE_ROOT="$(mktemp -d)"
trap 'rm -rf "$STAGE_ROOT"' EXIT
STAGE="$STAGE_ROOT/$SLUG"
mkdir -p "$STAGE"

cp "$PKG_DIR/maven-mails.php" "$PKG_DIR/readme.txt" "$PKG_DIR/composer.json" "$STAGE/"
cp -R "$PKG_DIR/includes" "$STAGE/includes"

(
    cd "$STAGE"
    # The path repository is relative to the package; point it at the real location and
    # have composer copy it (no symlink) so the zip holds real files.
    php -r '
        $manifest = json_decode(file_get_contents("composer.json"), true, flags: JSON_THROW_ON_ERROR);
        $manifest["repositories"][0]["url"] = $argv[1];
        $manifest["repositories"][0]["options"]["symlink"] = false;
        file_put_contents("composer.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    ' "$(cd "$PKG_DIR/../client-php" && pwd)"
    COMPOSER_MIRROR_PATH_REPOS=1 composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet
)

# Nothing but runtime files ships: no tests, VCS metadata, or lock file.
find "$STAGE" \( -name tests -o -name Tests -o -name .git \) -type d -prune -exec rm -rf {} +
rm -f "$STAGE/composer.lock"
# A mirrored path repository is copied wholesale, including client-php's own dev vendor/ and test config.
rm -rf "$STAGE/vendor/media-maven/mails/vendor" "$STAGE/vendor/media-maven/mails/.phpunit.cache"
rm -f "$STAGE/vendor/media-maven/mails/phpunit.xml" "$STAGE/vendor/media-maven/mails/composer.lock"
if [ -n "$(find "$STAGE" \( -ipath '*phpunit*' -o -ipath '*/tests/*' \) -print -quit)" ]; then
    echo "build.sh: dev files leaked into the release package" >&2
    exit 1
fi

mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"
ZIP="$OUT_DIR/$SLUG-$VERSION.zip"
rm -f "$ZIP"
(cd "$STAGE_ROOT" && zip -qr "$ZIP" "$SLUG")

echo "$ZIP"
