#!/usr/bin/env bash
# Script-level check for build.sh: the zip exists, ships the client library, and carries no dev files.
set -euo pipefail

PKG_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$(mktemp -d)"
trap 'rm -rf "$OUT"' EXIT

ZIP="$("$PKG_DIR/build.sh" "$OUT")"
LISTING="$(unzip -Z1 "$ZIP")"

fail() { echo "build-check: $1" >&2; exit 1; }

[ -f "$ZIP" ] || fail "zip was not produced"
grep -q '^maven-mails/maven-mails.php$' <<<"$LISTING" || fail "main plugin file missing"
grep -q '^maven-mails/vendor/media-maven/mails/' <<<"$LISTING" || fail "vendor/media-maven/mails missing"
grep -q '^maven-mails/vendor/yahnis-elsts/plugin-update-checker/' <<<"$LISTING" || fail "plugin-update-checker missing"
if grep -qiE '(^|/)(tests|\.git)/|phpunit' <<<"$LISTING"; then fail "dev files in zip"; fi

echo "build-check: ok ($(basename "$ZIP"))"
