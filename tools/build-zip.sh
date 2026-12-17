#!/usr/bin/env bash
# Build the distributable plugin zip: dist/bitstream-<version>.zip
# Copies the plugin minus everything in .distignore, adds the minified asset bundles
# (tools/build/assets.mjs, into the copy only), then zips it under a top-level "bitstream/" folder.
# Fails if the zip exceeds the WordPress.org plugin upload limit (10 MB).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SLUG="bitstream"
LIMIT_BYTES=$((10 * 1024 * 1024))

VERSION="$(sed -n 's/^ \* Version:[[:space:]]*//p' "$ROOT/bitstream.php" | head -n1 | tr -d '\r')"
[ -n "$VERSION" ] || { echo "Could not read Version from bitstream.php" >&2; exit 1; }
[ -f "$ROOT/includes/vendor-manifest.php" ] || { echo "includes/vendor-manifest.php missing — run: node tools/vendor/sync.mjs" >&2; exit 1; }
[ -d "$ROOT/node_modules/esbuild" ] || { echo "esbuild missing — run: npm install" >&2; exit 1; }

STAGE="$ROOT/dist/$SLUG"
ZIP="$ROOT/dist/$SLUG-$VERSION.zip"
rm -rf "$STAGE" "$ZIP"
mkdir -p "$STAGE"

rsync -a --delete --exclude-from="$ROOT/.distignore" "$ROOT/" "$STAGE/"
node "$ROOT/tools/build/assets.mjs" "$STAGE"
(cd "$ROOT/dist" && python3 -m zipfile -c "$(basename "$ZIP")" "$SLUG")

SIZE=$(stat -c %s "$ZIP" 2>/dev/null || stat -f %z "$ZIP")
FILES=$(find "$STAGE" -type f | wc -l | tr -d ' ')
printf 'Built %s — %s files, %.2f MB (limit 10 MB)\n' "${ZIP#$ROOT/}" "$FILES" "$(echo "$SIZE / 1048576" | bc -l)"
if [ "$SIZE" -gt "$LIMIT_BYTES" ]; then
  echo "✖ Zip exceeds the WordPress.org 10 MB upload limit." >&2
  exit 1
fi
