#!/usr/bin/env bash
# Builds the whole McSchedulEase system for Vercel:
#   1. the crew app (Expo, web version)          -> public/
#   2. the static files of the PHP system         -> public/Softeng2-main/Softeng2-main/src/...
# The PHP pages themselves run through api/index.php (see vercel.json).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/public"

rm -rf "$OUT"

echo "==> Building the crew app (web)"
cd "$ROOT/McSchedulEaseCrew"
npx expo export --platform web --output-dir "$OUT"

echo "==> Copying PHP system assets (css, images, scripts)"
cd "$ROOT"
mkdir -p "$OUT/Softeng2-main"
find Softeng2-main/src -type f \
  ! -name '*.php' ! -name '*.sql' ! -name '*.backup*' ! -iname '*.txt' \
  -exec cp --parents {} "$OUT/Softeng2-main/" \;

echo "==> Done"
