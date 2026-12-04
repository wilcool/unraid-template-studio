#!/usr/bin/env bash
#
# Generate a self-contained template-studio.plg for LOCAL testing.
# Embeds every file under plugin/source/ as an INLINE block, so the .plg can
# be copied to /boot and installed from Plugins -> Install Plugin without
# hosting a tarball. Production builds use URL + SHA256 download blocks.
#
# Usage: plugin/make-plg.sh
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

# Version includes the minute so repeated local rebuilds still look like a new
# release to Unraid's update check. Override with VERSION=... for real releases.
VERSION="${VERSION:-$(date +%Y.%m.%d.%H%M%S)}"

{
cat <<EOF
<?xml version="1.0" standalone="yes"?>
<!DOCTYPE PLUGIN [
<!ENTITY name       "template-studio">
<!ENTITY author     "Fengyu.Wang">
<!ENTITY version    "$VERSION">
<!ENTITY launch     "Tools/Template Studio">
]>

<PLUGIN name="&name;" author="&author;" version="&version;"
        min="7.0.0"
        launch="&launch;"
        support="https://github.com/wilcool/unraid-template-studio/issues"
        project="https://github.com/wilcool/unraid-template-studio">

<!--
  Plugins -> Check for Updates needs pluginURL pointing at the published PLG.
  Enable it only after this file is actually reachable at that URL, otherwise
  every update check fails:
  pluginURL="https://raw.githubusercontent.com/wilcool/unraid-template-studio/main/plugin/template-studio.plg"
-->

<CHANGES>
### $VERSION
- Phase 1: template list, source editor, create, duplicate, save with
  backup and revision checks, delete with recoverable backup, restore.
- JSON API with CSRF form-field validation and size limits.
- Diagnostics view retained for environment verification.
</CHANGES>

<!--
  Phase 1, self-contained local install.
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
mkdir -p /usr/local/emhttp/plugins/template-studio/{src/{Api,Catalog,Domain,Error,Fs,Service,Ui},assets/{css,js}}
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

# Emit every file in the source tree, preserving relative paths.
while IFS= read -r rel; do
  rel="${rel#./}"
  emit_file "$DEST/$rel" "$SRC/$rel"
done < <(cd "$SRC" && find . -type f | sort)

echo "</PLUGIN>"
} > "$OUT"

echo "generated: $OUT ($(grep -c '<FILE Name=' "$OUT") files embedded)"
