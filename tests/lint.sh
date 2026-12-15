#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."

fail=0
while IFS= read -r -d '' file; do
  if ! php -l "$file" >/dev/null; then
    echo "PHP lint failed: $file"
    fail=1
  fi
done < <(find app api tests -name '*.php' -print0)

for file in bin/admin bin/inbox bin/metrics bin/sitemap; do
  if ! php -l "$file" >/dev/null; then
    echo "PHP lint failed: $file"
    fail=1
  fi
done

for file in tools/aifriendly-healthcheck tools/render-badges.sh tests/*.sh; do
  [ -f "$file" ] || continue
  if ! bash -n "$file"; then
    echo "shell syntax failed: $file"
    fail=1
  fi
done

if command -v node >/dev/null 2>&1; then
  for file in assets/js/*.js; do
    if ! node --check "$file" >/dev/null; then
      echo "JS syntax failed: $file"
      fail=1
    fi
  done
fi

if [ "$fail" -ne 0 ]; then
  exit 1
fi
echo "OK: PHP, shell and JS syntax."
