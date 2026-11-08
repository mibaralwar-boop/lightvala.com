#!/usr/bin/env bash
# Build the release ZIPs reproducibly from a git tag (default: v0.2.1-rc1).
#   tools/build_release.sh [tag] [outdir]
# - lightvala_lighthouse_deploy_<tag>.zip : contents of public_html/ (extract INTO public_html on Hostinger)
# - lighthouse_source_<tag>.zip           : full source tree at the tag (backend, tests, mobile, docs)
# Refuses to package secrets or runtime state.
set -euo pipefail
TAG="${1:-v0.2.1-rc1}"; OUT="${2:-dist}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
mkdir -p "$OUT"; OUT="$(cd "$OUT" && pwd)"
WORK="$(mktemp -d)"; trap 'rm -rf "$WORK"' EXIT
git -C "$ROOT" archive --format=tar --prefix=src/ "$TAG" | tar -x -C "$WORK"
cd "$WORK/src"
BAD=$(find . \( -name 'config*.php' -path '*app/config/*' -o -name 'installed.lock.php' -o -name 'setup_token.php' -o -name '*.jks' -o -name '*.keystore' \
  -o -name 'key.properties' -o -name '*.enc' -o -name '.env' -o -name '*.ndjson.gz' \) -print)
if [ -n "$BAD" ]; then echo "REFUSED, secrets/runtime files present:"; echo "$BAD"; exit 1; fi
if find public_html/app/storage -type f ! -name '.htaccess' ! -name 'index.html' | grep -q .; then echo "REFUSED: runtime files in storage"; exit 1; fi
# release identity read by the app (Admin → Settings → System) and by the release runner
COMMIT="$(git -C "$ROOT" rev-parse "$TAG^{commit}")"; CDATE="$(git -C "$ROOT" show -s --format=%cI "$COMMIT")"
REQ="$(grep -o "SCHEMA_REQUIRED = '[0-9a-z_]*'" public_html/app/src/App.php | sed "s/.*= '//; s/'//")"
printf '{"version":"%s","commit":"%s","built_at":"%s","schema_required":"%s"}\n' "$TAG" "$COMMIT" "$CDATE" "$REQ" > public_html/app/release.json
DEPLOY="lightvala_lighthouse_deploy_${TAG}.zip"; SRC="lighthouse_source_${TAG}.zip"
rm -f "$OUT/$DEPLOY" "$OUT/$SRC"
# cache-safe assets: index.html (no-cache) points at /app.js?v=<sha12> and /app.css?v=<sha12> of THIS release
JSV=$(sha256sum public_html/app.js | cut -c1-12); CSSV=$(sha256sum public_html/app.css | cut -c1-12)
sed -i "s#src=\"/app.js\"#src=\"/app.js?v=$JSV\"#; s#href=\"/app.css\"#href=\"/app.css?v=$CSSV\"#" public_html/index.html
grep -q "app.js?v=$JSV" public_html/index.html && grep -q "app.css?v=$CSSV" public_html/index.html || { echo "REFUSED: asset versioning failed"; exit 1; }
(cd public_html && find . -exec touch -h -d '2026-11-07 00:00:00Z' {} + && zip -q -X -r "$OUT/$DEPLOY" . -x '*.DS_Store')
(cd "$WORK" && mv src "lighthouse_${TAG}" && find "lighthouse_${TAG}" -exec touch -h -d '2026-11-07 00:00:00Z' {} + && zip -q -X -r "$OUT/$SRC" "lighthouse_${TAG}")
(cd "$OUT" && sha256sum "$DEPLOY" "$SRC" > SHA256SUMS.txt && cat SHA256SUMS.txt)
unzip -l "$OUT/$DEPLOY" | tail -1
