#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
src="$(pwd)"
out="${1:-$src/../site-switchboard-build}"
rm -rf "$out/site-switchboard"
mkdir -p "$out/site-switchboard"
git -C "$src" archive HEAD | tar -x -C "$out/site-switchboard"
while IFS= read -r p; do
  [ -n "$p" ] && rm -rf "$out/site-switchboard/$p"
done < "$src/.distignore"
composer install --no-dev --optimize-autoloader --no-interaction --quiet --working-dir="$out/site-switchboard"
( cd "$out" && rm -f site-switchboard.zip && zip -qr site-switchboard.zip site-switchboard )
echo "$out/site-switchboard.zip"
