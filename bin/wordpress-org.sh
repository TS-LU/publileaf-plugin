#!/usr/bin/env bash
# Transfer one built version to the SVN repository of the WordPress.org plugin directory.
# A commit there is a release, so everything is checked first and it is made as one single commit.
#
#   bin/wordpress-org.sh [--dry-run] DIRECTORY_ZIP ASSETS_DIR
#
# DIRECTORY_ZIP comes from PUBLILEAF_DIRECTORY_BUILD=1 bin/build.sh.
# WORDPRESS_ORG_USERNAME and WORDPRESS_ORG_PASSWORD (the SVN password) are not needed for --dry-run.
set -Eeuo pipefail

fail() {
    printf 'ERROR: %s\n' "$1" >&2
    exit 1
}

dry_run=false
if [[ ${1:-} == --dry-run ]]; then
    dry_run=true
    shift
fi
[[ $# -eq 2 ]] || fail 'usage: bin/wordpress-org.sh [--dry-run] DIRECTORY_ZIP ASSETS_DIR'
[[ -f $1 ]] || fail "no such ZIP: $1"
[[ -d $2 ]] || fail "no such folder: $2"
zip=$(realpath "$1")
assets=$(realpath "$2")
url=${WORDPRESS_ORG_SVN_URL:-https://plugins.svn.wordpress.org/publileaf}
username=${WORDPRESS_ORG_USERNAME:-}
password=${WORDPRESS_ORG_PASSWORD:-}
unset WORDPRESS_ORG_PASSWORD
if [[ $dry_run == false && ( -z $username || -z $password ) ]]; then
    fail 'WORDPRESS_ORG_USERNAME and WORDPRESS_ORG_PASSWORD must be set.'
fi

work=$(mktemp -d)
trap 'rm -rf -- "${work:?}"' EXIT
svn_read() { svn --non-interactive --no-auth-cache "$@"; }

unzip -q "$zip" -d "$work/zip"
package="$work/zip/publileaf"
[[ -f $package/publileaf.php && -f $package/readme.txt ]] || fail 'the ZIP is not a PubliLeaf package with readme.txt.'
version=$(sed -n 's/^ \* Version: //p' "$package/publileaf.php")
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "\"$version\" is not a final version number."
stable=$(sed -n 's/^Stable tag: //p' "$package/readme.txt")
[[ $stable == "$version" ]] || fail "readme.txt names Stable tag \"$stable\", the plugin is version $version."
if grep -q '^ \* Update URI:' "$package/publileaf.php"; then
    fail 'this ZIP has an Update URI. Build it with PUBLILEAF_DIRECTORY_BUILD=1.'
fi

svn_read info "$url" >/dev/null || fail "$url cannot be read. It exists only after WordPress.org has approved the plugin."
svn_read checkout -q --depth immediates "$url" "$work/svn"
cd "$work/svn"
[[ -d trunk && -d tags && -d assets ]] || fail 'trunk, tags or assets is missing in the SVN repository.'
svn_read update -q --set-depth infinity trunk assets
svn_read update -q --set-depth immediates tags

if [[ -d tags/$version ]]; then
    svn_read export -q "$url/tags/$version" "$work/published"
    diff -r "$package" "$work/published" >&2 || fail "version $version is already there with other files. Raise the version number."
    echo "Version $version is already on WordPress.org with the same files. Nothing to do."
    exit 0
fi
newest=$(find tags -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort -V | tail -n 1)
if [[ -n $newest && $(printf '%s\n%s\n' "$newest" "$version" | sort -V | tail -n 1) != "$version" ]]; then
    fail "version $version is older than $newest on WordPress.org."
fi

rsync -rc --delete --exclude=.svn "$package/" trunk/
rsync -rc --delete --exclude=.svn "$assets/" assets/
# --no-ignore: SVN otherwise leaves out file types such as *.a or *.so without a word.
svn add -q --force --no-ignore --no-auto-props trunk assets
svn status trunk assets | sed -n 's/^!.\{7\}//p' | while IFS= read -r path; do
    svn rm -q --force "$path@"
done
# Without these types the directory offers the pictures as downloads instead of showing them.
find assets -name '*.png' -exec svn propset -q svn:mime-type image/png {} +
find assets -name '*.svg' -exec svn propset -q svn:mime-type image/svg+xml {} +
svn cp -q trunk "tags/$version"

echo "Changes for version $version:"
svn status
if [[ $dry_run == true ]]; then
    echo 'Dry run: nothing was transferred.'
    exit 0
fi

printf '%s' "$password" | svn commit --non-interactive --no-auth-cache --username "$username" \
    --password-from-stdin -m "Release $version"
svn_read export -q "$url/tags/$version" "$work/published"
diff -r "$package" "$work/published" >&2 || fail "the files of version $version on WordPress.org differ from the build."
echo "Version $version was transferred to WordPress.org."
