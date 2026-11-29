#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
src="$(pwd)"
out="${1:-$src/../harbormaster-build}"
rm -rf "$out/harbormaster"
mkdir -p "$out/harbormaster"
git -C "$src" archive HEAD | tar -x -C "$out/harbormaster"
while IFS= read -r p; do
  [ -n "$p" ] && rm -rf "$out/harbormaster/$p"
done < "$src/.distignore"
composer install --no-dev --optimize-autoloader --no-interaction --quiet --working-dir="$out/harbormaster"
( cd "$out" && rm -f harbormaster.zip && zip -qr harbormaster.zip harbormaster )
echo "$out/harbormaster.zip"
