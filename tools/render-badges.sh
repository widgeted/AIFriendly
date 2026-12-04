#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
root="$PWD"
kit="$root/assets/kit/aifriendly-badge-kit.zip"

command -v rsvg-convert >/dev/null || {
  echo "rsvg-convert is required (librsvg2-bin)." >&2
  exit 1
}

# Badge PNGs are rasterised from the SVGs at 3x the artboard. Never draw or
# export them separately: the SVG is the only source of geometry.
for svg in "$root"/assets/badges/*.svg; do
  rsvg-convert -z 3 -o "${svg%.svg}.png" "$svg"
done

# App icons come from the favicon tile, not from a screenshot.
rsvg-convert -w 32  -h 32  -o "$root/favicon-32.png"      "$root/favicon.svg"
rsvg-convert -w 180 -h 180 -o "$root/apple-touch-icon.png" "$root/favicon.svg"
rsvg-convert -w 192 -h 192 -o "$root/icon-192.png"       "$root/favicon.svg"
rsvg-convert -w 512 -h 512 -o "$root/icon-512.png"       "$root/favicon.svg"

# Refresh the kit's PNG copies in place, preserving every other entry.
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
unzip -q "$kit" -d "$tmp"
cp "$root"/assets/badges/*.png "$tmp/AI-FRIENDLY-KIT/badges/"
cp "$root/favicon-32.png" "$root/icon-192.png" "$root/icon-512.png" \
   "$tmp/AI-FRIENDLY-KIT/brand/"
(cd "$tmp" && zip -qr -X "$kit" AI-FRIENDLY-KIT)

echo "Rendered badge PNGs, app icons and refreshed the kit."
