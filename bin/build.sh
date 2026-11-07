#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
src="$(pwd)"
out="${1:-$src/../mcp-ai-agent-build}"
rm -rf "$out/mcp-ai-agent"
mkdir -p "$out/mcp-ai-agent"
git -C "$src" archive HEAD | tar -x -C "$out/mcp-ai-agent"
while IFS= read -r p; do
  [ -n "$p" ] && rm -rf "$out/mcp-ai-agent/$p"
done < "$src/.distignore"
composer install --no-dev --optimize-autoloader --no-interaction --quiet --working-dir="$out/mcp-ai-agent"
( cd "$out" && rm -f mcp-ai-agent.zip && zip -qr mcp-ai-agent.zip mcp-ai-agent )
echo "$out/mcp-ai-agent.zip"
