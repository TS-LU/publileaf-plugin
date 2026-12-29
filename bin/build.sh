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
# Only files of the project: notes, editor copies and downloads in the checkout stay out.
# An unpacked release has no list of them and holds nothing else.
if [[ -e "$repo_dir/.git" ]]; then
    stray=$(git -C "$repo_dir" ls-files --others --exclude-standard -- src languages)
    if [[ -n "$stray" ]]; then
        printf 'Not packed, because git does not know them yet:\n%s\n' "$stray" >&2
    fi
fi
copy_tree() {
    if [[ -e "$repo_dir/.git" ]]; then
        (cd "$repo_dir" && git ls-files -z -- "$1" | tar -c --null -T - ) | tar -x -C "$2"
    else
        cp -R "$repo_dir/$1" "$2/"
    fi
}
copy_tree src "$stage/publileaf"
# The directory supplies updates and language packs; these headers describe the normal ZIP.
if [[ ${PUBLILEAF_DIRECTORY_BUILD:-} == 1 ]]; then
    sed -i -e '/^ \* Update URI: /d' -e '/^ \* Domain Path: /d' "$stage/publileaf/publileaf.php"
fi
if [[ ${PUBLILEAF_DIRECTORY_BUILD:-} != 1 ]]; then
    mkdir "$stage/publileaf/languages"
    # From copies: WP-CLI 2 takes the script texts out of the files it reads and writes MO files without
    # them, and WP-CLI 3 has no switch against that. The MO files are written from the originals after it.
    mkdir "$stage/tracked"
    copy_tree languages "$stage/tracked"
    cp -R "$stage/tracked/languages" "$stage/po"
    cp -R "$stage/tracked/languages/." "$stage/publileaf/languages/"
    wp i18n make-json "$stage/po" "$stage/publileaf/languages" --domain=publileaf >/dev/null
    for catalog in "$stage"/tracked/languages/publileaf-*.po; do
        name=$(basename "$catalog" .po)
        msgfmt --check -o "$stage/publileaf/languages/$name.mo" "$catalog"
    done
fi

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
