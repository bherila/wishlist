#!/usr/bin/env bash
# Regenerates the PNG icons in public/icons from the two SVG sources with ImageMagick.
# The PNGs are committed, so this only needs to run when the SVGs change.
set -euo pipefail
cd "$(dirname "$0")/../../public/icons"
for size in 192 512; do
  magick -background none -density 384 icon.svg -resize "${size}x${size}" "icon-${size}.png"
  magick -background none -density 384 icon-maskable.svg -resize "${size}x${size}" "icon-maskable-${size}.png"
done
# iOS ignores manifest icons and does not round or pad: a full-bleed square is correct.
magick -background none -density 384 icon-maskable.svg -resize 180x180 apple-touch-icon.png
