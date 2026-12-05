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
# Usage: plugin/make-plg.sh
#        VERSION=2026.12.08 plugin/make-plg.sh      # one-off override
#        MIN_VERSION=7.2.0 plugin/make-plg.sh       # only with device evidence
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC="$ROOT/plugin/source/usr/local/emhttp/plugins/template-studio"
OUT="$ROOT/plugin/template-studio.plg"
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

# Release version: plugin/VERSION is the single source of truth so a rebuild
# does not invent a new version. A timestamped dev build is still available by
# exporting VERSION explicitly.
VERSION_FILE="$ROOT/plugin/VERSION"
if [ -f "$VERSION_FILE" ]; then
  DEFAULT_VERSION="$(tr -d '[:space:]' < "$VERSION_FILE")"
else
  DEFAULT_VERSION="$(date +%Y.%m.%d.%H%M%S)"
fi
VERSION="${VERSION:-$DEFAULT_VERSION}"

# Minimum Unraid version. Declared in the .plg min attribute and mirrored by
# <MinVer> in plugins/template-studio.xml. Bump it only together with a device
# test record for the older release.
MIN_VERSION="${MIN_VERSION:-7.4.1}"

if ! printf '%s' "$VERSION" | grep -Eq '^[0-9]{4}\.[0-9]{2}\.[0-9]{2}(\.[0-9]+)?$'; then
  echo "ERROR: version '$VERSION' must look like YYYY.MM.DD or YYYY.MM.DD.N" >&2
  exit 1
fi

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
- Template list with search, origin tags, status and pagination.
- Create, duplicate, edit and delete templates; deletion keeps a recoverable
  backup, and a Deleted templates panel restores or forgets it.
- Source XML editor with safe round-trip parsing: unknown nodes, attributes,
  comments and namespaces survive save.
- Field editor that sends change sets, with Preview before Apply and diff
  against another template.
- Automatic backup before every write, with per-version restore and delete,
  integrity checks, keep locks and count/age/mixed/keep-forever retention.
- Docker Compose import, batch delete, multi-level validation (syntax,
  semantics, compatibility) and configurable validation settings.
- JSON API with CSRF form-field validation, request size limits and logs that
  redact masked values.
- Community Applications metadata: plugins/template-studio.xml and
  ca_profile.xml.
- Uninstall removes plugin code only; user templates, backups and logs under
  /boot/config/plugins/template-studio are kept.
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
} > "$OUT"

echo "generated: $OUT ($(grep -c '<FILE Name=' "$OUT") files embedded)"
