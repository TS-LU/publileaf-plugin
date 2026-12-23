#!/usr/bin/env bash
# Package the runtime files into an installable ZIP.
# With PUBLILEAF_DIRECTORY_BUILD=1 the ZIP is the one for the WordPress.org plugin directory.
set -euo pipefail

repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
version=$(sed -n 's/^ \* Version: //p' "$repo_dir/publileaf.php")
output_dir=${1:-"$repo_dir/dist"}
mkdir -p "$output_dir"
output_dir=$(cd "$output_dir" && pwd)
stage=$(mktemp -d)
trap 'rm -r -- "$stage"' EXIT

mkdir "$stage/publileaf"
cp "$repo_dir/publileaf.php" "$repo_dir/LICENSE" "$repo_dir/LICENSE-GPL-3.0.txt" "$repo_dir/NOTICE.txt" "$repo_dir/readme.txt" "$stage/publileaf/"
cp -R "$repo_dir/src" "$stage/publileaf/"
# The directory delivers its own updates and does not allow an Update URI.
if [[ ${PUBLILEAF_DIRECTORY_BUILD:-} == 1 ]]; then
    sed -i '/^ \* Update URI: /d' "$stage/publileaf/publileaf.php"
fi
mkdir "$stage/publileaf/languages"
# From copies: WP-CLI 2 takes the script texts out of the files it reads and writes MO files without
# them, and WP-CLI 3 has no switch against that. The MO files are written from the originals after it.
cp -R "$repo_dir/languages" "$stage/po"
wp i18n make-json "$stage/po" "$stage/publileaf/languages" --domain=publileaf >/dev/null
for catalog in "$repo_dir"/languages/publileaf-*.po; do
    name=$(basename "$catalog" .po)
    msgfmt --check -o "$stage/publileaf/languages/$name.mo" "$catalog"
done

# The same sources give the same bytes: fixed time, order and permissions.
# SOURCE_DATE_EPOCH overrides the time of the last commit.
epoch=${SOURCE_DATE_EPOCH:-$(git -C "$repo_dir" log -1 --format=%ct 2>/dev/null || echo 315532800)}
find "$stage/publileaf" -type d -exec chmod 755 {} +
find "$stage/publileaf" -type f -exec chmod 644 {} +
find "$stage/publileaf" -exec touch -d "@$epoch" {} +
archive="publileaf-$version.zip"
(cd "$stage" && find publileaf | LC_ALL=C sort | TZ=UTC zip -qX "$archive" -@)
mv "$stage/$archive" "$output_dir/$archive"
printf '%s\n' "$output_dir/$archive"
