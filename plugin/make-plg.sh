#!/usr/bin/env bash
#
# Generate a self-contained template-studio.plg for LOCAL Phase 0 testing.
# Embeds the webGui page files as INLINE blocks so the .plg can be copied
# to /boot and installed from Plugins -> Install Plugin without hosting
# a tarball. The production PLG will use URL + SHA256 download blocks.
#
# Usage: plugin/make-plg.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC="$ROOT/plugin/source/usr/local/emhttp/plugins/template-studio"
OUT="$ROOT/plugin/template-studio.plg"

emit_file() {
  # $1 = remote path, $2 = local source file
  local remote="$1" local_file="$2"
  echo "<FILE Name=\"$remote\">"
  echo "<INLINE>"
  echo "<![CDATA["
  cat "$local_file"
  echo ""
  echo "]]>"
  echo "</INLINE>"
  echo "</FILE>"
}

VERSION="$(date +%Y.%m.%d)"

{
cat <<EOF
<?xml version="1.0" standalone="yes"?>
<!DOCTYPE PLUGIN [
<!ENTITY name       "template-studio">
<!ENTITY author     "unraid-template-studio contributors">
<!ENTITY version    "$VERSION">
<!ENTITY launch     "Tools/Template Studio">
]>

<PLUGIN name="&name;" author="&author;" version="&version;"
        min="7.0.0"
        launch="&launch;"
        support="https://github.com/example/unraid-template-studio/issues"
        project="https://github.com/example/unraid-template-studio">

<CHANGES>
### $VERSION
- Phase 0 spike: read-only environment diagnostics page.
- Verifies Unraid/PHP/DOM capabilities and templates-user directory status.
</CHANGES>

<!--
  Phase 0 spike, self-contained local install.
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
mkdir -p /usr/local/emhttp/plugins/template-studio
echo "template-studio: cleaned webGui plugin directory"
]]>
</INLINE>
</FILE>
EOF

emit_file "/usr/local/emhttp/plugins/template-studio/TemplateStudio.page" "$SRC/TemplateStudio.page"
emit_file "/usr/local/emhttp/plugins/template-studio/TemplateStudio.php"  "$SRC/TemplateStudio.php"

echo "</PLUGIN>"
} > "$OUT"

echo "generated: $OUT"
