#!/usr/bin/env bash
#
# Generate a self-contained template-studio.plg.
# Embeds every file under plugin/source/ as an INLINE block, so the .plg can
# be copied to /boot and installed from Plugins -> Install Plugin without
# hosting a tarball. Production builds use URL + SHA256 download blocks.
#
# The release version lives in plugin/VERSION and the minimum Unraid version
# in MIN_VERSION below; plugins/template-studio.xml (the Community
# Applications wrapper) must declare the same values, which
# tests/suites/community_apps.php enforces.
#
# Version format is the build time in Asia/Shanghai, YYYY.MM.DD.HHMMSS
# (2026.12.06.142629). The time part is not decoration: Unraid only offers an
# update when the version changes, so two builds on one day must not share a
# value. Releases and local builds use the same form.
#
# The <CHANGES> block is no longer written by hand: it is the CHANGELOG.md
# section for the current version, so the update dialog Unraid shows can never
# drift from the release notes. Only that one section is read - [Unreleased]
# and history stay out of the .plg.
#
# Usage: plugin/make-plg.sh
#        VERSION=2026.12.08.031500 plugin/make-plg.sh   # one-off override
#        MIN_VERSION=7.2.0 plugin/make-plg.sh           # only with device evidence
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC="$ROOT/plugin/source/usr/local/emhttp/plugins/template-studio"
OUT="$ROOT/plugin/template-studio.plg"
CHANGELOG="$ROOT/CHANGELOG.md"
DEST="/usr/local/emhttp/plugins/template-studio"

# INLINE content is wrapped in CDATA; reject files containing the terminator.
check_cdata() {
  if grep -q ']]>' "$1"; then
    echo "ERROR: $1 contains ']]>' which breaks CDATA embedding" >&2
    exit 1
  fi
}

emit_file() {
  # $1 = remote path, $2 = local source file
  local remote="$1" local_file="$2"
  check_cdata "$local_file"
  echo "<FILE Name=\"$remote\">"
  echo "<INLINE>"
  echo "<![CDATA["
  cat "$local_file"
  echo ""
  echo "]]>"
  echo "</INLINE>"
  echo "</FILE>"
}

# Print the body of one "## [version]" CHANGELOG section and nothing else.
# The target already carries its closing bracket, so [2026.12.05] can never
# match [2026.12.050]; trailing prose after the bracket ("— Phase 1 service
# layer") is allowed, and [Unreleased] is simply not the heading we look for.
raw_changes() {
  awk -v target="[$1]" '
    { sub(/\r$/, "") }
    inside && substr($0, 1, 4) == "## [" { exit }
    !inside && substr($0, 1, 4) == "## [" && index($0, target) == 4 {
      inside = 1
      next
    }
    inside { print }
  ' "$CHANGELOG"
}

section_exists() {
  awk -v target="[$1]" '
    { sub(/\r$/, "") }
    substr($0, 1, 4) == "## [" && index($0, target) == 4 {
      found = 1
      exit
    }
    END { exit(found ? 0 : 1) }
  ' "$CHANGELOG"
}

# Drop leading and trailing blank lines without touching indentation.
trim_blank_lines() {
  awk '
    { lines[NR] = $0 }
    NF && first == 0 { first = NR }
    NF { last = NR }
    END { for (i = first; i <= last; i++) print lines[i] }
  '
}

# <CHANGES> is rendered as plain text by Unraid's plugin manager, so markdown
# heading markers and **emphasis** are dropped, and XML metacharacters are
# escaped: a CHANGELOG that mentions <FILE Name="..."> must not break the .plg.
render_changes() {
  raw_changes "$1" |
    trim_blank_lines |
    sed -e 's/^###[[:space:]]*//' -e 's/[*][*]//g' -e 's/[[:space:]]*$//' |
    sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g'
}

listed_versions() {
  grep -oE '^## \[[^]]*\]' "$CHANGELOG" |
    sed -e 's/^## \[//' -e 's/\]$//' |
    paste -sd ',' -
}

validate_plg() {
  local file="$1"

  if command -v xmllint >/dev/null 2>&1; then
    xmllint --noout --noent "$file"
    return
  fi

  local python_bin=""
  for candidate in python3 python; do
    if command -v "$candidate" >/dev/null 2>&1; then
      python_bin="$candidate"
      break
    fi
  done

  if [ -n "$python_bin" ]; then
    "$python_bin" - "$file" <<'PY'
import sys
import xml.dom.minidom

xml.dom.minidom.parse(sys.argv[1])
PY
    return
  fi

  echo "WARNING: neither xmllint nor python is available; the generated .plg was NOT validated as XML" >&2
}

# Release version: plugin/VERSION is the single source of truth so a rebuild
# does not invent a new version. A one-off local build is still available by
# exporting VERSION explicitly.
VERSION_FILE="$ROOT/plugin/VERSION"
if [ -f "$VERSION_FILE" ]; then
  DEFAULT_VERSION="$(tr -d '[:space:]' < "$VERSION_FILE")"
else
  DEFAULT_VERSION="$(date +%Y.%m.%d.%H%M%S)"
fi
VERSION="${VERSION:-$DEFAULT_VERSION}"

# A version that differs from plugin/VERSION is a one-off local build: it may
# borrow [Unreleased] for its <CHANGES> instead of demanding its own section.
VERSION_IS_OVERRIDE=0
if [ "$VERSION" != "$DEFAULT_VERSION" ]; then
  VERSION_IS_OVERRIDE=1
fi

# Minimum Unraid version. Declared in the .plg min attribute and mirrored by
# <MinVer> in plugins/template-studio.xml. Bump it only together with a device
# test record for the older release.
MIN_VERSION="${MIN_VERSION:-7.4.1}"

if ! printf '%s' "$VERSION" | grep -Eq '^[0-9]{4}\.[0-9]{2}\.[0-9]{2}(\.[0-9]{1,6})?$'; then
  echo "ERROR: version '$VERSION' must look like YYYY.MM.DD.HHMMSS" >&2
  exit 1
fi

if printf '%s' "$VERSION" | grep -Eq '^[0-9]{4}\.[0-9]{2}\.[0-9]{2}$'; then
  echo "WARNING: version '$VERSION' carries no build time." >&2
  echo "         Releases use YYYY.MM.DD.HHMMSS so same-day builds differ." >&2
fi

if [ ! -f "$CHANGELOG" ]; then
  echo "ERROR: CHANGELOG.md not found at $CHANGELOG" >&2
  echo "       The .plg <CHANGES> block is generated from it, so it is required." >&2
  exit 1
fi

# <CHANGES> is the CHANGELOG section of exactly this version. A release build
# (VERSION untouched) must find it: date_release.py writes it before calling
# this script, and a missing one means the release notes were never archived.
# A one-off local build may instead borrow [Unreleased], which is what makes
# `VERSION=$(date +%Y.%m.%d.%H%M%S) plugin/make-plg.sh` usable without writing
# a changelog entry for a throwaway build. Publishing is protected separately:
# `date_release.py verify` rejects a .plg whose section is not exact.
CHANGES_VERSION="$VERSION"

if ! section_exists "$CHANGES_VERSION"; then
  if [ "$VERSION_IS_OVERRIDE" = "1" ] && section_exists "Unreleased"; then
    CHANGES_VERSION="Unreleased"
    echo "note: local build $VERSION has no CHANGELOG section; using [Unreleased]" >&2
  else
    echo "ERROR: CHANGELOG.md has no '## [$VERSION]' section" >&2
    echo "       Available sections: $(listed_versions)" >&2
    echo "       Add the section, or build with VERSION=<a version that has one>." >&2
    exit 1
  fi
fi

CHANGES_BODY="$(render_changes "$CHANGES_VERSION")"

if [ -z "$CHANGES_BODY" ]; then
  echo "ERROR: CHANGELOG.md section '## [$CHANGES_VERSION]' is empty" >&2
  echo "       A .plg must not ship an empty <CHANGES> block." >&2
  exit 1
fi

# Write to a sibling temp file and rename, so a failed run never leaves a
# half-written .plg where `plugin install` could pick it up (AGENTS.md #10).
TMP_OUT="$(mktemp "$OUT.XXXXXX")"
cleanup() { rm -f "$TMP_OUT"; }
trap cleanup EXIT

{
cat <<EOF
<?xml version="1.0" standalone="yes"?>
<!DOCTYPE PLUGIN [
<!ENTITY name       "template-studio">
<!ENTITY author     "Fengyu.Wang">
<!ENTITY version    "$VERSION">
<!ENTITY launch     "Tools/TemplateStudio">
]>

<PLUGIN name="&name;" author="&author;" version="&version;"
        min="$MIN_VERSION"
        launch="&launch;"
        icon="template-studio.png"
        support="https://github.com/wilcool/unraid-template-studio/issues"
        project="https://github.com/wilcool/unraid-template-studio"
        pluginURL="https://raw.githubusercontent.com/wilcool/unraid-template-studio/main/plugin/template-studio.plg">

<CHANGES>
### $VERSION
$CHANGES_BODY
</CHANGES>

<!--
  Self-contained local install.
  - No modification of Unraid core files.
  - No Docker Socket access, no container lifecycle operations.
  - Uninstall removes plugin code only; user templates and backups under
    /boot/config/plugins/template-studio/ are NOT deleted.
-->
EOF

cat <<'EOF'
<FILE Run="/bin/bash">
<INLINE>
<![CDATA[
rm -rf /usr/local/emhttp/plugins/template-studio
mkdir -p /usr/local/emhttp/plugins/template-studio/{src/{Api,Catalog,Domain,Error,Fs,Service,Ui},assets/{css,js},images}
echo "template-studio: prepared webGui plugin directory"
]]>
</INLINE>
</FILE>

<!--
  Uninstall. Without a Method="remove" element, `plugin remove` would delete
  the .plg and leave the code in /usr/local/emhttp/plugins/template-studio
  behind (verified on 7.4.1). Only the plugin code is removed: user templates
  live under dockerMan, and our own backups/logs under
  /boot/config/plugins/template-studio are deliberately kept.
-->
<FILE Run="/bin/bash" Method="remove">
<INLINE>
<![CDATA[
rm -rf /usr/local/emhttp/plugins/template-studio
echo "template-studio: plugin code removed; backups and logs under /boot/config/plugins/template-studio were kept"
]]>
</INLINE>
</FILE>
EOF

# Emit every text file in the source tree, preserving relative paths.
# PNGs cannot go through CDATA: XML 1.0 forbids the control bytes a PNG header
# contains, so the whole .plg failed to parse and `plugin install` left the
# previous version in place. The icon is shipped as base64 in a Run block
# below instead.
while IFS= read -r rel; do
  rel="${rel#./}"
  case "$rel" in
    *.png) continue ;;
  esac
  emit_file "$DEST/$rel" "$SRC/$rel"
done < <(cd "$SRC" && find . -type f | sort)

# The plugin icon. Unraid's plugin manager looks for
# plugins/<name>/images/<icon> when the .plg names icon="template-studio.png";
# without the file the row falls back to the generic puzzle piece.
ICON="$SRC/images/template-studio.png"
if [ -f "$ICON" ]; then
cat <<EOF
<FILE Run="/bin/bash">
<INLINE>
<![CDATA[
mkdir -p $DEST/images
echo '$(base64 -w0 "$ICON")' | base64 -d > $DEST/images/template-studio.png
chmod 644 $DEST/images/template-studio.png
echo "template-studio: plugin icon installed"
]]>
</INLINE>
</FILE>
EOF
fi

echo "</PLUGIN>"
} > "$TMP_OUT"

if ! validate_plg "$TMP_OUT"; then
  echo "ERROR: generated .plg is not well-formed XML; $OUT was left untouched" >&2
  exit 1
fi

chmod 644 "$TMP_OUT"
mv -f "$TMP_OUT" "$OUT"
trap - EXIT

echo "generated: $OUT ($(grep -c '<FILE Name=' "$OUT") files embedded, CHANGES from CHANGELOG [$CHANGES_VERSION])"
