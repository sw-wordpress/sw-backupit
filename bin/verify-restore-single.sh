#!/usr/bin/env bash
# Smoke test of a built backupit-restore.php: valid PHP, intact payload, and a first call that answers with the sign-in
# page and creates its token file and private working directory. Usage: bin/verify-restore-single.sh <file>
set -euo pipefail
FILE="${1:?usage: verify-restore-single.sh <backupit-restore.php>}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir "$TMP/site"
cp "$FILE" "$TMP/site/backupit-restore.php"
php -l "$TMP/site/backupit-restore.php" >/dev/null
OUT="$(cd "$TMP/site" && php backupit-restore.php)"
grep -q 'backupit-restore-token.php' <<<"$OUT" || { echo "No sign-in page: $OUT" | head -c 600 >&2; exit 1; }
[ -f "$TMP/site/backupit-restore-token.php" ] || { echo "No token file" >&2; exit 1; }
ls -d "$TMP"/.backupit-restore-* >/dev/null 2>&1 || { echo "No working directory above the site" >&2; exit 1; }
echo "OK: $FILE"
