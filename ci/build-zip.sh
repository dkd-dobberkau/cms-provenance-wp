#!/usr/bin/env bash
# Build the installable plugin ZIP: the committed files (git archive, so
# .gitattributes keeps tests, CI, demo and DDEV out) plus vendor/ without dev
# packages. Writes dist/cms-provenance-<version>.zip and its .sha256.
#
# Usage: ci/build-zip.sh [<ref>]   (default HEAD; a tag like v1.2.3 must match
#                                   the Version header of cms-provenance.php)
# Needs git, composer and zip.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
REF="${1:-HEAD}"
cd "$ROOT"

VERSION="$(git show "$REF:cms-provenance.php" | sed -n 's/^ \* Version: *//p' | tr -d '[:space:]')"
[ -n "$VERSION" ] || { echo "No Version header in cms-provenance.php at $REF" >&2; exit 1; }
if [[ "$REF" == v* ]] && [ "${REF#v}" != "$VERSION" ]; then
    echo "Tag $REF does not match the plugin version $VERSION" >&2
    exit 1
fi

BUILD="$(mktemp -d)"
trap 'rm -rf "$BUILD"' EXIT
git archive --prefix=cms-provenance/ "$REF" | tar -x -C "$BUILD"
composer install --working-dir="$BUILD/cms-provenance" --no-dev --no-interaction --no-progress --optimize-autoloader --quiet

mkdir -p "$ROOT/dist"
ZIP="$ROOT/dist/cms-provenance-$VERSION.zip"
rm -f "$ZIP"
(cd "$BUILD" && zip -qrX "$ZIP" cms-provenance)
(cd "$ROOT/dist" && shasum -a 256 "$(basename "$ZIP")" > "$(basename "$ZIP").sha256" 2>/dev/null \
    || sha256sum "$(basename "$ZIP")" > "$(basename "$ZIP").sha256")

echo "$ZIP"
cat "$ZIP.sha256"
