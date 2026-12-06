#!/usr/bin/env bash
# Builds an installable WordPress plugin ZIP: production Composer dependencies + compiled admin bundle.
# Usage: bin/build-zip.sh [output-dir]   (needs composer, Docker and node/npm on the BUILD machine only)
# The admin bundle is always rebuilt from the current sources so a release never ships stale UI assets;
# SWBI_SKIP_ADMIN_BUILD=1 reuses assets/admin, but only when it is newer than every file in apps/admin/src.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${1:-$ROOT/dist}"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
NAME=sw-backupit

if [ "${SWBI_SKIP_ADMIN_BUILD:-0}" = "1" ] && [ -f "$ROOT/assets/admin/app.js" ] \
  && [ -z "$(find "$ROOT/apps/admin/src" "$ROOT/apps/admin/package-lock.json" -newer "$ROOT/assets/admin/app.js" -print -quit)" ]; then
  echo ">> reusing admin bundle (SWBI_SKIP_ADMIN_BUILD=1, assets are up to date)"
else
  echo ">> building admin bundle"
  (cd "$ROOT/apps/admin" && npm ci && npm run build)
fi

echo ">> assembling plugin tree"
mkdir -p "$STAGE/$NAME"
# Untracked, not ignored files (local notes, audit reports, experiments) are never shipped.
UNTRACKED="$STAGE/untracked.txt"
if git -C "$ROOT" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  git -C "$ROOT" ls-files --others --exclude-standard | sed 's|^|/|' > "$UNTRACKED"
  # Untracked code would be left out while tracked files that use it are shipped: the plugin would end with
  # "Class not found". Refuse instead of building an incomplete package.
  MISSING_CODE="$(grep -E '^/(packages/[^/]+/(src|single)/|bin/|sw-backupit\.php$|uninstall\.php$)' "$UNTRACKED" | grep -E '\.(php|sh)$' || true)"
  if [ -n "$MISSING_CODE" ]; then
    echo "Untracked code files would be missing from the package. Add them with 'git add' (or remove them):" >&2
    echo "$MISSING_CODE" | sed 's|^/|  |' >&2
    exit 1
  fi
else
  : > "$UNTRACKED"
fi
rsync -a --exclude-from="$UNTRACKED" --exclude-from=- "$ROOT/" "$STAGE/$NAME/" <<'EXCLUDES'
.git
.gitignore
.editorconfig
.phpunit.cache
.phpstan.cache
/.phpstan.cache/
.phpcs*.cache
/vendor
/vendor-prefixed
/restore-app
/.github
/node_modules
/pages
/apps
/tests
/coverage
/.scannerwork
/sonar-project.properties
/dist
/build
/bin/test-db.sh
/FINDINGS.md
/docs/implementation-plan.md
phpunit.xml.dist
/phpstan.neon*
phpcs*.xml.dist
PLAN.md
CODE-STYLE.md
TODO.md
DONE.md
AGENTS.md
composer.lock
EXCLUDES

echo ">> installing production dependencies"
cp "$ROOT/composer.json" "$ROOT/composer.lock" "$STAGE/$NAME/"
(cd "$STAGE/$NAME" && composer validate --strict && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress --no-scripts)
# The AWS SDK ships ~500 services; only S3 and its credential providers are used (composer.json extra). Pruning
# keeps Mozart's rewrite at a few minutes instead of ~30 and the package small.
(cd "$STAGE/$NAME" && composer run-script prune-aws --no-interaction)
php "$ROOT/tests/bootstrap.php" "$STAGE/$NAME"

echo ">> isolating production dependencies with Mozart"
docker run --rm --user "$(id -u):$(id -g)" \
  -v "$STAGE/$NAME:/project" \
  coenjacobs/mozart:1.2.3 php -d memory_limit=1G /project/bin/mozart-compose.php compose
test -f "$STAGE/$NAME/vendor-prefixed/autoload.php"
php "$ROOT/bin/mozart-fixups.php" "$STAGE/$NAME"

echo ">> building the standalone restore distribution"
# Use the rewritten core/restore classes and PSR Log from the isolated staging tree.
bash "$STAGE/$NAME/bin/build-restore.sh" "$STAGE/$NAME/restore-app" >/dev/null
# The same application as one self-extracting file (backupit-restore.php), shipped next to the plugin ZIP, not inside
# it: inside the plugin directory it would be reachable over the web on every site.
mkdir -p "$OUT"
php "$STAGE/$NAME/bin/build-restore-single.php" "$STAGE/$NAME/restore-app" "$OUT/backupit-restore.php" >/dev/null

# Prove both applications work without Composer's original tree before packaging.
rm -rf "$STAGE/$NAME/vendor" "$STAGE/$NAME/bin"
rm -f "$STAGE/$NAME/composer.json" "$STAGE/$NAME/composer.lock"
php "$ROOT/tests/bootstrap.php" "$STAGE/$NAME"
php "$STAGE/$NAME/restore-app/bin/sw-backupit-restore" help >/dev/null

mkdir -p "$OUT"
VERSION="$(grep -m1 "Version:" "$ROOT/sw-backupit.php" | awk '{print $NF}')"
# zip -r would update an existing archive and keep files that no longer exist: always start from scratch.
rm -f "$OUT/$NAME-$VERSION.zip"
(cd "$STAGE" && zip -qr "$OUT/$NAME-$VERSION.zip" "$NAME")
echo ">> $OUT/$NAME-$VERSION.zip"
