#!/usr/bin/env bash
# scripts/build-release.sh: builds release.tar.gz in a clean checkout (GitHub Actions; the Linux twin of
# build-release.ps1). Same contents: vendor/ (no dev packages), public/build/ and RELEASE_COMMIT.
#
#   bash scripts/build-release.sh [release.tar.gz]
#
# It REPLACES vendor/ with a production install: run it in a CI checkout, not in your development folder.
set -euo pipefail

OUT="${1:-release.tar.gz}"
cd "$(dirname "${BASH_SOURCE[0]}")/.."

fail() { echo "ERROR: $1" >&2; exit 1; }

for tool in git composer npm tar; do
    command -v "$tool" >/dev/null || fail "$tool is not installed"
done
[ -z "$(git status --porcelain --untracked-files=no)" ] || fail "tracked files are changed: build only a clean commit"

COMMIT="$(git rev-parse HEAD)"

composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
npm ci
npm run build

[ -f vendor/autoload.php ]        || fail "vendor/autoload.php was not created"
[ -f public/build/manifest.json ] || fail "public/build/manifest.json was not created"

# the commit this archive belongs to, without a newline (scripts/deploy.sh compares it with origin/main)
printf '%s' "$COMMIT" > RELEASE_COMMIT
tar -czf "$OUT" vendor public/build RELEASE_COMMIT
rm -f RELEASE_COMMIT

echo "Release of ${COMMIT:0:7}: $OUT ($(du -h "$OUT" | cut -f1))"
