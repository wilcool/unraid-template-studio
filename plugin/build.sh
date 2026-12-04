#!/usr/bin/env bash
#
# Build the template-studio plugin tarball for distribution.
# The archive preserves the install layout:
#   template-studio/            -> /usr/local/emhttp/plugins/template-studio/
#
# The output MUST be real xz, not gzip: Unraid extracts .txz packages with
# `tar -xJf`. A gzip stream behind a .txz name fails to extract.
#
# Usage: plugin/build.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC_PARENT="$ROOT/plugin/source/usr/local/emhttp/plugins"
OUT="$ROOT/plugin/archive"
PKG="$OUT/template-studio.txz"

mkdir -p "$OUT"
rm -f "$PKG"

make_xz() {
  if command -v xz >/dev/null 2>&1; then
    tar -C "$SRC_PARENT" -cJf "$PKG" template-studio
  elif command -v python3 >/dev/null 2>&1; then
    # Python's tarfile writes real xz without needing the xz binary.
    python3 - "$SRC_PARENT" "$PKG" <<'PY'
import sys, tarfile
src, out = sys.argv[1], sys.argv[2]
with tarfile.open(out, "w:xz") as t:
    t.add(src + "/template-studio", arcname="template-studio")
PY
  else
    echo "ERROR: neither xz nor python3 is available; cannot produce a .txz" >&2
    exit 1
  fi
}

make_xz

# Verify the container format instead of trusting the extension.
magic="$(od -An -tx1 -N6 "$PKG" | tr -d ' \n')"
if [ "$magic" != "fd377a585a00" ]; then
  echo "ERROR: $PKG is not xz-compressed (magic: $magic)" >&2
  exit 1
fi

echo "archive: $PKG"
echo "sha256:  $(sha256sum "$PKG" | cut -d' ' -f1)"
