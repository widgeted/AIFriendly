#!/bin/bash
set -euo pipefail

BASE_URL="${BASE_URL:-https://aifriendly.fyi}"
MAX="${MAX_TIME:-15}"

fail=0
check() {
  local label="$1" expected="$2" url="$3"
  local code
  code=$(curl -sS -o /dev/null --max-time "$MAX" -w '%{http_code}' "$url" || echo 000)
  if [ "$code" != "$expected" ]; then
    echo "FAIL: $label expected $expected, got $code ($url)"
    fail=1
  fi
}

for path in / /standard/ /badges/ /scan/ /resources/ /about/ /verify/ /gallery/ /license/ /privacy/ /terms/ /zh/ /zh/standard/ /zh/scan/; do
  check "public $path" 200 "$BASE_URL$path"
done

for path in /app/admin.php /.data/admin/config.json /bin/inbox /tools/render-badges.sh; do
  code=$(curl -sS -o /dev/null --max-time "$MAX" -w '%{http_code}' "$BASE_URL$path" || echo 000)
  case "$code" in
    403|404) ;;
    *) echo "FAIL: blocked path $path returned $code"; fail=1 ;;
  esac
done

check "scan API missing url" 400 "$BASE_URL/api/scan.php"
check "contact API GET" 405 "$BASE_URL/api/contact.php"
check "sitemap" 200 "$BASE_URL/sitemap.xml"
check "robots" 200 "$BASE_URL/robots.txt"
check "llms" 200 "$BASE_URL/llms.txt"
check "manifest" 200 "$BASE_URL/site.webmanifest"
check "security.txt" 200 "$BASE_URL/.well-known/security.txt"

headers=$(curl -sS -D - -o /dev/null --max-time "$MAX" "$BASE_URL/")
for header in 'content-security-policy:' 'strict-transport-security:' 'x-content-type-options:' 'x-frame-options:'; do
  if ! printf '%s' "$headers" | grep -qi "^$header"; then
    echo "FAIL: missing header $header"
    fail=1
  fi
done

if [ "$fail" -ne 0 ]; then
  exit 1
fi
echo "OK: deployed-site smoke checks."
