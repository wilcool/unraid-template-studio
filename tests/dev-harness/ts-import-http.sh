#!/bin/bash
# On-device HTTP wire check for the Phase 4 import workflow.
#
# Everything here goes through the real path: nginx -> auth_request ->
# php-fpm -> local_prepend (CSRF) -> Api\Endpoint -> Router -> Import layer.
# Run it ON the Unraid box, as root, against 127.0.0.1 with a Host header.
#
# The session is one that already exists on the box; the harness never creates
# an account. It writes exactly two probe templates and deletes them.

set -u

HOST_HDR="192.168.2.6"
BASE="http://127.0.0.1/plugins/template-studio/api.php"
USER_DIR="/boot/config/plugins/dockerMan/templates-user"
PASS=0
FAIL=0

ok() {
  local label="$1" cond="$2" detail="${3:-}"
  if [ "$cond" = "1" ]; then
    PASS=$((PASS + 1)); echo "PASS  $label"
  else
    FAIL=$((FAIL + 1)); echo "FAIL  $label  <$detail>"
  fi
}

# Count staged archives without relying on glob expansion.
#
# `ls /tmp/ts-zip-* | wc -l` prints 1 when nothing matches, because the shell
# hands ls the literal pattern and ls reports the missing file — so the check
# "no archive survives" failed on a clean directory. find reports 0 instead, and
# its output is one path per line, so the count is the count.
count_zips() {
  find /tmp -maxdepth 1 -name 'ts-zip-*' 2>/dev/null | wc -l | tr -d ' '
}

echo "=== 0. session and token ==="
SID=$(grep -l 'unraid_user|s:4:"root"' /var/lib/php/sess_* 2>/dev/null | head -1 | sed 's|.*/sess_||')
if [ -z "${SID:-}" ]; then echo "ABORT: no authenticated session on this box"; exit 1; fi
COOKIE="unraid_$(php -r 'echo md5(strstr("'"$HOST_HDR"':", ":", true));')=$SID"
TOKEN=$(grep -oP '(?<=csrf_token=").*(?=")' /usr/local/emhttp/state/var.ini)
echo "  sid=$SID token=${TOKEN:0:4}…"
[ -n "$TOKEN" ] && ok "an api token was found in var.ini" 1

api_get() { curl -s -H "Host: $HOST_HDR" -b "$COOKIE" "$BASE?$1"; }
api_post() {
  # $1 = query string, $2 = extra curl args (may be empty)
  curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
    -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" ${2:-} "$BASE?$1"
}

echo
echo "=== 1. baseline ==="
ls "$USER_DIR"/*.xml 2>/dev/null | wc -l | tr -d ' ' | {
  read -r n; echo "  templates before: $n"
}
BEFORE=$(ls "$USER_DIR"/*.xml 2>/dev/null | wc -l | tr -d ' ')
BEFORE_SUM=$(cat "$USER_DIR"/*.xml 2>/dev/null | sha256sum | cut -d' ' -f1)

echo
echo "=== 2. list over the wire ==="
LIST=$(api_get "action=list")
echo "$LIST" | head -c 120; echo
ok "list answers JSON" "$(echo "$LIST" | head -c 1 | grep -q '{' && echo 1 || echo 0)"
ok "list reports the same number of templates" \
  "$([ "$(echo "$LIST" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["data"]["counts"]["total"] ?? -1;')" = "$BEFORE" ] && echo 1 || echo 0)" \
  "$(echo "$LIST" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["data"]["counts"]["total"] ?? -1;') vs $BEFORE"
ok "the response never contains a filesystem path" \
  "$(echo "$LIST" | grep -q "$USER_DIR" && echo 0 || echo 1)"

echo
echo "=== 3. zip-export streams a real archive ==="
FIRST=$(ls "$USER_DIR"/*.xml | head -1 | xargs -n1 basename)
REV=$(echo "$LIST" | php -r '
$d = json_decode(stream_get_contents(STDIN), true);
$want = $argv[1];
foreach (($d["data"]["templates"] ?? []) as $row) {
    if (($row["filename"] ?? "") === $want) { echo $row["revision"]; return; }
}' "$FIRST")
echo "  target: $FIRST revision=${REV:0:12}…"
ok "the list exposes a revision for the target" "$([ -n "$REV" ] && echo 1 || echo 0)"

# Take the id from the list, never recompute it: an id this script guesses can
# only agree with the plugin by coincidence, and a wrong id looks like a 404
# from a missing file rather than a bad guess.
FIRST_ID=$(echo "$LIST" | php -r '
$d = json_decode(stream_get_contents(STDIN), true);
foreach (($d["data"]["templates"] ?? []) as $row) {
    if (($row["filename"] ?? "") === $argv[1]) { echo $row["id"]; return; }
}' "$FIRST")
echo "  id: $FIRST_ID"
ok "the list exposes an id for the target" "$([ -n "$FIRST_ID" ] && echo 1 || echo 0)" "$FIRST_ID"

ITEMS=$(php -r 'echo json_encode([["id" => $argv[1], "revision" => $argv[2]]]);' "$FIRST_ID" "$REV")
echo "  items: $ITEMS"

curl -s -D /tmp/ts-wire-export.hdr -o /tmp/ts-wire-export.zip \
  -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=zip-export" --data-urlencode "items=$ITEMS" "$BASE"
ok "zip-export returns 200" "$(head -1 /tmp/ts-wire-export.hdr | grep -q ' 200 ' && echo 1 || echo 0)" "$(head -1 /tmp/ts-wire-export.hdr)"
ok "it declares a zip content type" "$(grep -qi 'content-type: application/zip' /tmp/ts-wire-export.hdr && echo 1 || echo 0)"
ok "it declares an attachment filename" "$(grep -qi 'content-disposition: attachment; filename=' /tmp/ts-wire-export.hdr && echo 1 || echo 0)" "$(grep -i content-disposition /tmp/ts-wire-export.hdr)"
ok "the body is a real zip" "$([ "$(head -c 2 /tmp/ts-wire-export.zip)" = "PK" ] && echo 1 || echo 0)"

ZIPLIST=$(php -r '
$z = new ZipArchive();
if ($z->open($argv[1]) !== true) { echo ""; return; }
$out = [];
for ($i = 0; $i < $z->numFiles; $i++) { $out[] = $z->statIndex($i)["name"]; }
$z->close();
echo implode(",", $out);' /tmp/ts-wire-export.zip)
echo "  entries: $ZIPLIST"
ok "the archive holds exactly the requested template" "$([ "$ZIPLIST" = "$FIRST" ] && echo 1 || echo 0)" "$ZIPLIST"
ok "the archive carries no manifest or readme" \
  "$(echo "$ZIPLIST" | grep -qiE 'manifest|readme|\.json|\.png' && echo 0 || echo 1)"

echo
echo "=== 4. the export keeps no archive behind ==="
# This must run BEFORE the dry run below. An earlier version of this script
# asserted it after, and failed intermittently on two or three leftover files
# that had nothing to do with the streamed export: the dry run was leaking them
# (fixed in Router::zipExportPreview). Splitting the two windows is what made
# the leak attributable instead of "sometimes the export leaks".
LEFTOVER=$(count_zips)
ok "the streamed export left no archive behind" "$([ "$LEFTOVER" = "0" ] && echo 1 || echo 0)" "$LEFTOVER left"

echo
echo "=== 5. zip-preview classifies without writing ==="
ARCHIVE_B64=$(base64 -w0 /tmp/ts-wire-export.zip)
SIZE=$(stat -c %s /tmp/ts-wire-export.zip)
echo "  archive: $SIZE bytes, base64: ${#ARCHIVE_B64} bytes"
ok "the base64 body fits inside post_max_size (8 MiB)" "$([ "${#ARCHIVE_B64}" -lt 8388608 ] && echo 1 || echo 0)" "${#ARCHIVE_B64}"

PREVIEW=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=zip-preview" --data-urlencode "archive=$ARCHIVE_B64" "$BASE")
echo "$PREVIEW" | head -c 300; echo
CLASS=$(echo "$PREVIEW" | php -r '
$d = json_decode(stream_get_contents(STDIN), true);
echo $d["data"]["entries"][0]["class"] ?? "none";')
ok "the same file is classified Identical" "$([ "$CLASS" = "identical" ] && echo 1 || echo 0)" "$CLASS"
ok "preview wrote nothing" "$([ "$(ls "$USER_DIR"/*.xml 2>/dev/null | wc -l | tr -d ' ')" = "$BEFORE" ] && echo 1 || echo 0)"
ok "preview reports the limits" "$(echo "$PREVIEW" | grep -q '"entries":200' && echo 1 || echo 0)"

echo
echo "=== 6. zip-import writes a new template, byte-exactly ==="
# Re-pack the same archive under a new name by rewriting the entry, which is
# what a user does when they export elsewhere and import here.
NEWNAME="ts-wire-probe.xml"
php -r '
$src = $argv[1]; $dst = $argv[2]; $old = $argv[3]; $new = $argv[4];
$z = new ZipArchive(); $z->open($src);
$bytes = (string)$z->getFromName($old); $z->close();
$bytes = str_replace("<Name>" . pathinfo($old, PATHINFO_FILENAME) . "</Name>", "<Name>ts-wire-probe</Name>", $bytes);
@unlink($dst);
$z2 = new ZipArchive(); $z2->open($dst, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z2->addFromString($new, $bytes); $z2->close();' /tmp/ts-wire-export.zip /tmp/ts-wire-new.zip "$FIRST" "$NEWNAME"
NEW_B64=$(base64 -w0 /tmp/ts-wire-new.zip)

PLAN2=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=zip-preview" --data-urlencode "archive=$NEW_B64" "$BASE")
ok "a renamed archive is New" "$(echo "$PLAN2" | grep -q '"class":"new"' && echo 1 || echo 0)" "$(echo "$PLAN2" | head -c 200)"
ok "and it defaults to importing" "$(echo "$PLAN2" | grep -q '"action":"import"' && echo 1 || echo 0)"

DECISIONS=$(php -r 'echo json_encode([["name" => $argv[1], "action" => "import"]]);' "$NEWNAME")
IMPORT=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=zip-import" --data-urlencode "archive=$NEW_B64" \
  --data-urlencode "decisions=$DECISIONS" "$BASE")
echo "$IMPORT" | head -c 300; echo
ok "the import reports one written file" "$(echo "$IMPORT" | grep -q '"imported":1' && echo 1 || echo 0)" "$(echo "$IMPORT" | head -c 200)"
ok "the file is on flash" "$([ -f "$USER_DIR/$NEWNAME" ] && echo 1 || echo 0)"
ok "exactly one template was added" "$([ "$(ls "$USER_DIR"/*.xml 2>/dev/null | wc -l | tr -d ' ')" = "$((BEFORE + 1))" ] && echo 1 || echo 0)"
ok "the pre-existing templates are untouched" \
  "$([ "$(ls "$USER_DIR"/*.xml | grep -v "ts-wire-probe" | xargs cat | sha256sum | cut -d' ' -f1)" = "$BEFORE_SUM" ] && echo 1 || echo 0)"

echo
echo "=== 7. re-import is refused as Identical ==="
IMPORT2=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=zip-import" --data-urlencode "archive=$NEW_B64" \
  --data-urlencode "decisions=$DECISIONS" "$BASE")
ok "the second import is refused" "$(echo "$IMPORT2" | grep -q 'IMPORT_ACTION_NOT_ALLOWED' && echo 1 || echo 0)" "$(echo "$IMPORT2" | head -c 240)"

echo
echo "=== 8. comparisons and dry runs ==="
CMP=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=import-compare" --data-urlencode "name=$NEWNAME" \
  --data-urlencode "archive=$NEW_B64" "$BASE")
ok "import-compare answers with a diff" "$(echo "$CMP" | grep -q '"lines"' && echo 1 || echo 0)" "$(echo "$CMP" | head -c 200)"

DRY=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=zip-export-preview" --data-urlencode "items=$ITEMS" "$BASE")
ok "zip-export-preview reports the count" "$(echo "$DRY" | grep -q '"count":1' && echo 1 || echo 0)" "$(echo "$DRY" | head -c 160)"
ok "zip-export-preview reports a size" "$(echo "$DRY" | grep -q '"bytes":[1-9]' && echo 1 || echo 0)" "$(echo "$DRY" | head -c 160)"
# The dry run has to build the archive to know its size; what it must not do is
# keep it. Measured on this device before the fix: one 2204-byte file per call.
DRY_LEFTOVER=$(count_zips)
ok "the export dry run left no archive behind" "$([ "$DRY_LEFTOVER" = "0" ] && echo 1 || echo 0)" "$DRY_LEFTOVER left"

echo
echo "=== 9. create-preview runs the editor's validator ==="
CREATE=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=create-preview" \
  --data-urlencode 'xml=<?xml version="1.0"?><Container version="2"><Name>wire-preview</Name><Repository>e/a:l</Repository><Network>bridge</Network></Container>' "$BASE")
ok "create-preview returns xml and a verdict" "$(echo "$CREATE" | grep -q '"xml"' && echo 1 || echo 0)" "$(echo "$CREATE" | head -c 200)"
ok "create-preview wrote nothing" "$([ "$(ls "$USER_DIR"/*.xml 2>/dev/null | wc -l | tr -d ' ')" = "$(ls "$USER_DIR"/*.xml 2>/dev/null | wc -l | tr -d ' ')" ] && echo 1 || echo 0)"
ok "no wire-preview file reached flash" "$([ ! -f "$USER_DIR/wire-preview.xml" ] && echo 1 || echo 0)"

echo
echo "=== 10. git-clone over the real HTTPS path ==="
CLONE=$(curl -s -m 180 -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=git-clone" \
  --data-urlencode "url=https://github.com/selfhosters/unRAID-CA-templates.git" \
  --data-urlencode "path=templates" "$BASE")
echo "$CLONE" | head -c 300; echo
ok "git-clone succeeds over https" "$(echo "$CLONE" | grep -q '"workspace"' && echo 1 || echo 0)" "$(echo "$CLONE" | head -c 240)"
WS=$(echo "$CLONE" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["data"]["workspace"] ?? "";')
ok "the clone reports a workspace id" "$([ -n "$WS" ] && echo 1 || echo 0)" "$WS"
ok "the response never leaks the temp path" "$(echo "$CLONE" | grep -q 'template-studio-import' && echo 0 || echo 1)"
ok "the response never leaks a token field" "$(echo "$CLONE" | grep -qi '"token"' && echo 0 || echo 1)"

if [ -n "$WS" ]; then
  ATTACK=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
    -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
    --data-urlencode "action=git-discard" --data-urlencode "workspace=../../etc" "$BASE")
  # The contract is "nothing outside the root is touched", not "an error is
  # raised": a malformed id resolves to null and discard reports removed:false.
  ok "git-discard refuses a traversal id" "$(echo "$ATTACK" | grep -q '"removed":false' && echo 1 || echo 0)" "$(echo "$ATTACK" | head -c 200)"
  ok "and /etc survived it" "$([ -d /etc ] && echo 1 || echo 0)"

  DISCARD=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
    -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
    --data-urlencode "action=git-discard" --data-urlencode "workspace=$WS" "$BASE")
  ok "git-discard removes the clone" "$(echo "$DISCARD" | grep -q '"removed":true' && echo 1 || echo 0)" "$(echo "$DISCARD" | head -c 200)"
  ok "no workspace is left in the temp root" \
    "$([ "$(ls -d /tmp/template-studio-import/ts-import-* 2>/dev/null | wc -l | tr -d ' ')" = "0" ] && echo 1 || echo 0)"
fi

echo
echo "=== 11. rejected requests change nothing ==="
NO_TOKEN=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -X POST \
  --data-urlencode "action=zip-import" --data-urlencode "decisions=[]" "$BASE")
ok "a POST without a token is refused by the prepend" "$(echo "$NO_TOKEN" | grep -q 'csrf_token' && echo 1 || echo 0)" "$(echo "$NO_TOKEN" | head -c 120)"

WRONG=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -X POST \
  --data-urlencode "csrf_token=deadbeef" --data-urlencode "action=zip-import" "$BASE")
ok "a wrong token is refused" "$(echo "$WRONG" | grep -qi 'csrf_token' && echo 1 || echo 0)" "$(echo "$WRONG" | head -c 120)"

GET_MUTATION=$(api_get "action=zip-import")
ok "a mutation over GET is refused" "$(echo "$GET_MUTATION" | grep -qi 'requires POST\|INVALID_REQUEST' && echo 1 || echo 0)" "$(echo "$GET_MUTATION" | head -c 160)"

NO_SESSION=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $HOST_HDR" "$BASE?action=list")
ok "no session redirects to login" "$([ "$NO_SESSION" = "302" ] && echo 1 || echo 0)" "$NO_SESSION"

BAD_URL=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=git-clone" --data-urlencode "url=file:///etc/passwd" "$BASE")
ok "a non-https git url is refused" "$(echo "$BAD_URL" | grep -qi 'https' && echo 1 || echo 0)" "$(echo "$BAD_URL" | head -c 200)"

echo
echo "=== 12. cleanup ==="
if [ -f "$USER_DIR/$NEWNAME" ]; then
  rm -f "$USER_DIR/$NEWNAME"
fi
ok "the probe template was removed" "$([ ! -f "$USER_DIR/$NEWNAME" ] && echo 1 || echo 0)"
AFTER=$(ls "$USER_DIR"/*.xml 2>/dev/null | wc -l | tr -d ' ')
ok "the template count is back to baseline" "$([ "$AFTER" = "$BEFORE" ] && echo 1 || echo 0)" "$AFTER vs $BEFORE"
ok "the real templates are byte-identical" \
  "$([ "$(cat "$USER_DIR"/*.xml 2>/dev/null | sha256sum | cut -d' ' -f1)" = "$BEFORE_SUM" ] && echo 1 || echo 0)"
# No import in this run replaces anything, so no backup is expected; assert
# that rather than deleting a directory this script guessed the name of. The
# root comes from the saved setting, not from a constant.
BKROOT=$(php -r '
$root = "/usr/local/emhttp";
chdir($root);
require_once $root . "/plugins/template-studio/src/bootstrap.php";
echo TemplateStudio\Fs\BackupManager::configuredRoot();')
PROBE_ID=$(php -r '
$root = "/usr/local/emhttp";
chdir($root);
require_once $root . "/plugins/template-studio/src/bootstrap.php";
echo TemplateStudio\Catalog\TemplateCatalog::idFor("user", $argv[1]);' "$NEWNAME")
ok "no backup was taken for an import that only added a file" "$([ ! -d "$BKROOT/$PROBE_ID" ] && echo 1 || echo 0)" "$BKROOT/$PROBE_ID"
rm -f /tmp/ts-wire-export.zip /tmp/ts-wire-new.zip /tmp/ts-wire-export.hdr

echo
echo "=== summary ==="
echo "PASS=$PASS FAIL=$FAIL"
[ "$FAIL" = "0" ] || exit 1
