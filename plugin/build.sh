#!/usr/bin/env bash
#
# Build the template-studio plugin tarball for manual installation
# (Phase 0 local testing — not for Community Apps distribution yet).
#
# Usage: plugin/build.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC="$ROOT/plugin/source/usr/local/emhttp/plugins/template-studio"
OUT="$ROOT/plugin/archive"
PKG="template-studio"

mkdir -p "$OUT"
rm -rf "$OUT/$PKG"

# Tarball layout: archive is extracted into /usr/local/emhttp/plugins/
# so the top directory inside the archive is the plugin folder name.
mkdir -p "$OUT/$PKG"
cp "$SRC"/*.page "$SRC"/*.php "$OUT/$PKG/"
cp "$ROOT/README.md" "$OUT/$PKG/" 2>/dev/null || true

tar -C "$OUT" -czf "$OUT/template-studio.txz" "$PKG"
rm -rf "$OUT/$PKG"

echo "archive: $OUT/template-studio.txz"
echo "sha256:  $(sha256sum "$OUT/template-studio.txz" | cut -d' ' -f1)"
