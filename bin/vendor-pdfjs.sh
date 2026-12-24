#!/usr/bin/env bash
# Refresh the bundled copy of PDF.js from the pinned npm release.
set -euo pipefail

version=6.5.438
sha256=7461aefcd27c4ef0dd76f9ca5760f09466eb6b3f934432670c12132e7b3d6faa
# PDF.js ships Liberation 1.07, which is GPLv2 only. Liberation 2 is under the OFL.
fonts=2.1.5
fonts_url=https://github.com/liberationfonts/liberation-fonts/files/7261482/liberation-fonts-ttf-$fonts.tar.gz
fonts_sha256=7191c669bf38899f73a2094ed00f7b800553364f90e2637010a69c0e268f25d0
# The builds contain core-js (MIT) without its license text.
corejs=3.51.0
corejs_sha256=b87653fff2d44426ab5cd4723cee3b1364dc8d35a0acdf098c54689543123bf8
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
target="$repo_dir/src/Pdf/vendor/pdfjs"
work=$(mktemp -d)
trap 'rm -r -- "$work"' EXIT

curl -fsSL --retry 3 "https://registry.npmjs.org/pdfjs-dist/-/pdfjs-dist-$version.tgz" -o "$work/pdfjs.tgz"
printf '%s  %s\n' "$sha256" "$work/pdfjs.tgz" | sha256sum --check --quiet
tar -xzf "$work/pdfjs.tgz" -C "$work"
source="$work/package"

rm -rf -- "$target"
mkdir -p "$target/wasm"
# Served as .js because not every web server knows the .mjs media type.
cp "$source/legacy/build/pdf.min.mjs" "$target/pdf.min.js"
cp "$source/legacy/build/pdf.worker.min.mjs" "$target/pdf.worker.min.js"
cp -R "$source/cmaps" "$source/standard_fonts" "$target/"
cp "$source/LICENSE" "$target/"
# Only the plain JavaScript image decoders: WebAssembly stays off.
cp "$source"/wasm/{jbig2,openjpeg}_nowasm_fallback.js "$target/wasm/"
cp "$source"/wasm/LICENSE_{JBIG2,OPENJPEG,PDFJS_JBIG2,PDFJS_OPENJPEG} "$target/wasm/"

curl -fsSL --retry 3 "$fonts_url" -o "$work/fonts.tar.gz"
printf '%s  %s\n' "$fonts_sha256" "$work/fonts.tar.gz" | sha256sum --check --quiet
tar -xzf "$work/fonts.tar.gz" -C "$work"
for style in Regular Bold Italic BoldItalic; do
    cp "$work/liberation-fonts-ttf-$fonts/LiberationSans-$style.ttf" "$target/standard_fonts/"
done
cp "$work/liberation-fonts-ttf-$fonts/LICENSE" "$target/standard_fonts/LICENSE_LIBERATION"

grep -q "version:\"$corejs\"" "$target/pdf.min.js"
curl -fsSL --retry 3 "https://raw.githubusercontent.com/zloirock/core-js/v$corejs/LICENSE" -o "$target/LICENSE_CORE_JS"
printf '%s  %s\n' "$corejs_sha256" "$target/LICENSE_CORE_JS" | sha256sum --check --quiet

# CI compares the bundled files with this list, so that a changed or added one is noticed.
(cd "$target" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum) > "$repo_dir/bin/pdfjs.sha256"
