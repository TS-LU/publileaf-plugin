#!/usr/bin/env bash
# The transfer to WordPress.org, against a throwaway SVN repository on this machine.
set -Eeuo pipefail
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
work=$(mktemp -d)
trap 'rm -rf -- "${work:?}"' EXIT

svnadmin create "$work/repo"
export WORDPRESS_ORG_SVN_URL="file://$work/repo"
export WORDPRESS_ORG_USERNAME=test
svn mkdir -q -m 'Empty plugin' "$WORDPRESS_ORG_SVN_URL"/{trunk,tags,assets}

# make_zip VERSION [STABLE_TAG]: a small package in $work/src, zipped to $work/VERSION.zip.
package="$work/src/publileaf"
mkdir -p "$package/src" "$work/assets"
make_zip() {
    printf '<?php\n/**\n * Plugin Name: PubliLeaf\n * Version: %s\n */\n' "$1" >"$package/publileaf.php"
    printf '=== PubliLeaf ===\nStable tag: %s\n' "${2:-$1}" >"$package/readme.txt"
    # -FS: an existing ZIP is brought in line with the folder.
    (cd "$work/src" && zip -qr -FS "$work/$1.zip" publileaf)
}
deploy() { WORDPRESS_ORG_PASSWORD=secret-for-test "$repo_dir/bin/wordpress-org.sh" "$@" >"$work/log" 2>&1; }
revision() { svn info --show-item revision "$WORDPRESS_ORG_SVN_URL"; }
check() {
    if ! "${@:2}"; then
        echo "FAIL $1" >&2
        cat "$work/log" >&2
        exit 1
    fi
    echo "PASS $1"
}
# refused MESSAGE COMMAND...: the transfer fails with that message and commits nothing.
refused() {
    local before
    before=$(revision)
    if "${@:2}"; then return 1; fi
    grep -qF "$1" "$work/log" && [[ $(revision) == "$before" ]]
}
without_password() { "$repo_dir/bin/wordpress-org.sh" "$@" >"$work/log" 2>&1; }
exports=0
published() {
    exports=$((exports + 1))
    svn export -q "$WORDPRESS_ORG_SVN_URL/$1" "$work/export-$exports" && diff -r "$2" "$work/export-$exports"
}
absent() { ! svn info "$WORDPRESS_ORG_SVN_URL/$1" >/dev/null 2>&1; }
no_password_in_log() { ! grep -q secret-for-test "$work/log"; }

echo old >"$package/src/removed.php"
echo lib >"$package/src/ignored-by-default.so"
echo at >"$package/src/name@2x.css"
echo png >"$work/assets/icon.png"
echo svg >"$work/assets/icon.svg"
make_zip 1.0.0

before=$(revision)
check 'a dry run needs no password' without_password --dry-run "$work/1.0.0.zip" "$work/assets"
check 'and commits nothing' test "$(revision)" = "$before"
check 'without a password nothing is transferred' refused 'must be set' without_password "$work/1.0.0.zip" "$work/assets"

check 'the first version is transferred' deploy "$work/1.0.0.zip" "$work/assets"
check 'the password is not in the output' no_password_in_log
check 'it is one single commit' test "$(revision)" = "$((before + 1))"
check 'trunk holds the package' published trunk "$package"
check 'the tag holds the package' published tags/1.0.0 "$package"
check 'assets holds the graphics' published assets "$work/assets"
check 'pictures are shown, not downloaded' test \
    "$(svn propget svn:mime-type "$WORDPRESS_ORG_SVN_URL/assets/icon.png") $(svn propget svn:mime-type "$WORDPRESS_ORG_SVN_URL/assets/icon.svg")" = 'image/png image/svg+xml'

before=$(revision)
check 'the same version again is accepted' deploy "$work/1.0.0.zip" "$work/assets"
check 'and commits nothing' test "$(revision)" = "$before"
cp -R "$package" "$work/first"
echo changed >"$package/src/removed.php"
make_zip 1.0.0
check 'other files under a published version are refused' refused 'Raise the version number' deploy "$work/1.0.0.zip" "$work/assets"

find "$package/src" "$work/assets" \( -name removed.php -o -name 'name@2x.css' -o -name icon.svg \) -delete
echo new >"$package/src/added.php"
make_zip 1.10.0
check 'an update is transferred' deploy "$work/1.10.0.zip" "$work/assets"
check 'removed files leave trunk' published trunk "$package"
check 'and are not in the new tag' published tags/1.10.0 "$package"
check 'and leave assets' absent assets/icon.svg
check 'the earlier tag is unchanged' published tags/1.0.0 "$work/first"

make_zip 1.9.0
check 'an older version is refused' refused 'is older than 1.10.0' deploy "$work/1.9.0.zip" "$work/assets"
make_zip 1.11.0 1.10.0
check 'a wrong Stable tag is refused' refused 'Stable tag' deploy "$work/1.11.0.zip" "$work/assets"
make_zip 1.11.0-beta.1
check 'a pre-release is refused' refused 'not a final version' deploy "$work/1.11.0-beta.1.zip" "$work/assets"
make_zip 1.12.0
sed -i 's/^ \* Version/ * Update URI: https:\/\/example.org\n&/' "$package/publileaf.php"
(cd "$work/src" && zip -qr -FS "$work/1.12.0.zip" publileaf)
check 'a build with an Update URI is refused' refused 'Update URI' deploy "$work/1.12.0.zip" "$work/assets"
make_zip 1.13.0
WORDPRESS_ORG_SVN_URL="file://$work/none"
if deploy "$work/1.13.0.zip" "$work/assets"; then exit 1; fi
check 'before the approval there is a clear message' grep -qF 'only after WordPress.org has approved' "$work/log"
