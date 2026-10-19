#!/bin/bash
# ساخت بسته‌ی ارسالی افزونه‌ی مشتری: dist/heymode-client-importer-<نسخه>.zip
# فقط پوشه‌ی heymode-client-importer؛ بدون tests، docs، فایل‌های git و پیکربندی توسعه، و بدون README فنی توسعه.
set -e
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
VER="$(grep -m1 'Version:' "$ROOT/heymode-client-importer/heymode-client-importer.php" | sed -E 's/.*Version: *//' | tr -d '[:space:]')"
OUT="$ROOT/dist/heymode-client-importer-$VER.zip"
STAGE="$(mktemp -d)"
mkdir -p "$ROOT/dist" "$STAGE/heymode-client-importer"
rsync -a --exclude 'README.md' --exclude '.DS_Store' --exclude '*.bak' --exclude '*.log' --exclude '.git*' "$ROOT/heymode-client-importer/" "$STAGE/heymode-client-importer/"
(cd "$STAGE" && zip -X -r -q "$OUT.tmp" heymode-client-importer)
mv -f "$OUT.tmp" "$OUT"
echo "$OUT"
