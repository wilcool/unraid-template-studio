#!/bin/bash
# Which action leaves a staged zip behind?
#
# This exists because one assertion in ts-import-http.sh ("no staged zip survives
# the request") failed intermittently: three 2204-byte archives were sitting in
# /tmp that no run had cleaned up. An assertion that fails sometimes is either
# a leak or a measurement window, and the two need different fixes — so the
# action is isolated here instead of guessed at.

set -u
HOST_HDR="192.168.2.6"
BASE="http://127.0.0.1/plugins/template-studio/api.php"
SID=$(grep -l 'unraid_user|s:4:"root"' /var/lib/php/sess_* 2>/dev/null | head -1 | sed 's|.*/sess_||')
COOKIE="unraid_$(php -r 'echo md5(strstr("'"$HOST_HDR"':", ":", true));')=$SID"
TOKEN=$(grep -oP '(?<=csrf_token=").*(?=")' /usr/local/emhttp/state/var.ini)

rm -f /tmp/ts-zip-*
echo "staged zips at start: $(ls /tmp/ts-zip-* 2>/dev/null | wc -l | tr -d ' ')"

LIST=$(curl -s -H "Host: $HOST_HDR" -b "$COOKIE" "$BASE?action=list")
NAME=$(ls /boot/config/plugins/dockerMan/templates-user/*.xml | head -1 | xargs -n1 basename)
ID=$(echo "$LIST" | php -r '
$d = json_decode(stream_get_contents(STDIN), true);
foreach (($d["data"]["templates"] ?? []) as $row) {
    if (($row["filename"] ?? "") === $argv[1]) { echo $row["id"]; return; }
}' "$NAME")
REV=$(echo "$LIST" | php -r '
$d = json_decode(stream_get_contents(STDIN), true);
foreach (($d["data"]["templates"] ?? []) as $row) {
    if (($row["filename"] ?? "") === $argv[1]) { echo $row["revision"]; return; }
}' "$NAME")
ITEMS=$(php -r 'echo json_encode([["id" => $argv[1], "revision" => $argv[2]]]);' "$ID" "$REV")

post() {
  curl -s -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
    -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
    --data-urlencode "action=$1" --data-urlencode "items=$ITEMS" "$BASE"
}

echo
echo "--- zip-export-preview ---"
post zip-export-preview | head -c 100; echo
sleep 1
echo "staged zips after preview: $(ls /tmp/ts-zip-* 2>/dev/null | wc -l | tr -d ' ')"
ls -la /tmp/ts-zip-* 2>/dev/null

echo
echo "--- zip-export (streamed) ---"
curl -s -o /tmp/ts-probe-out.zip -H "Host: $HOST_HDR" -b "$COOKIE" -H "X-TS-CSRF: $TOKEN" \
  -X POST --data-urlencode "csrf_token=$TOKEN" --data-urlencode "ts_csrf_token=$TOKEN" \
  --data-urlencode "action=zip-export" --data-urlencode "items=$ITEMS" "$BASE"
sleep 1
echo "downloaded: $(stat -c %s /tmp/ts-probe-out.zip) bytes"
echo "staged zips after export: $(ls /tmp/ts-zip-* 2>/dev/null | wc -l | tr -d ' ')"
ls -la /tmp/ts-zip-* 2>/dev/null

rm -f /tmp/ts-probe-out.zip
