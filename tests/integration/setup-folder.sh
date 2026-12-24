#!/usr/bin/env bash
# Setup without a command line: PubliLeaf makes its private folder, and a person confirms it.
# Run only on a disposable loopback WordPress with PubliLeaf, the users of foundation.php and no
# PUBLILEAF_PRIVATE_DIR. Needs a free HTTP port and removes what it made.
set -Eeuo pipefail
trap 'echo "setup-folder.sh failed in line $LINENO" >&2' ERR

site=$(cd "${1:?Usage: setup-folder.sh DISPOSABLE_WORDPRESS}" && pwd -P)
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
origin=$(wp_site option get home)
port=${origin##*:}
[[ "$origin" == "http://127.0.0.1:$port" && "$port" =~ ^[0-9]+$ ]]
if curl -s -o /dev/null --max-time 1 "$origin/"; then
    echo 'The test HTTP port is already in use.' >&2
    exit 1
fi
work=$(mktemp -d)
server=
folder=
cleanup() {
    [[ -z "$server" ]] || { kill -- "-$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true; }
    wp_site config delete PUBLILEAF_PRIVATE_DIR >/dev/null 2>&1 || true
    wp_site eval 'foreach ( array( "publileaf_storage_folder", "publileaf_storage_exposed", "publileaf_storage_confirmed", "publileaf_storage_checked" ) as $name ) { delete_site_option( $name ); delete_option( $name ); }' || true
    [[ -z "$folder" || "$(basename "$folder")" != publileaf-private-* ]] || rm -rf -- "$folder"
    rm -rf -- "$work"
}
trap cleanup EXIT

PUBLILEAF_FOLDER_STEP=refusals PUBLILEAF_FOLDER_BASE="$work" wp_site eval-file "$repo_dir/tests/integration/setup-folder.php"
state() { PUBLILEAF_FOLDER_STEP=state wp_site eval-file "$repo_dir/tests/integration/setup-folder.php"; }
expect() { # wanted actual what
    [[ "$1" == "$2" ]] || { printf 'FAIL %s: expected %s, got %s\n' "$3" "$1" "$2" >&2; exit 1; }
    echo "PASS $3"
}

# Several workers, because the check asks the website for a file while a page is being made.
PHP_CLI_SERVER_WORKERS=4 setsid php -S "127.0.0.1:$port" -t "$site" >"$work/http.log" 2>&1 &
server=$!
curl -fsS --retry 10 --retry-connrefused --retry-delay 1 -o /dev/null "$origin/wp-login.php"
login() {
    curl -fsS -c "$2" -o /dev/null "$origin/wp-login.php"
    curl -fsS -b "$2" -c "$2" -o /dev/null --data-urlencode "log=$1" --data-urlencode 'pwd=only-a-disposable-test' \
        --data-urlencode 'testcookie=1' "$origin/wp-login.php"
}
login admin_test "$work/admin"
login reader_one "$work/reader"
page="$origin/wp-admin/admin.php?page=publileaf-hosting"
post="$origin/wp-admin/admin-post.php"
show() { curl -fsS -b "$work/admin" -o "$work/body" "$page$1"; }
send() { curl -sS -o "$work/answer" -w '%{http_code}' "$@" "$post"; }
nonce() { # action
    python3 - "$work/body" "$1" <<'PY'
import re, sys
html = open(sys.argv[1]).read()
form = re.search(r'<form[^>]*>(?:(?!</form>).)*value="%s".*?</form>' % sys.argv[2], html, re.S)
print(re.search(r'name="_wpnonce" value="([^"]+)"', form.group(0)).group(1) if form else '')
PY
}

show ''
create=$(nonce publileaf_create_folder)
[[ -n "$create" ]]
folder=$(wp_site eval 'echo PubliLeaf\Admin\setup_folder( "missing" );')
grep -Fq "$folder" "$work/body"
echo 'PASS Setup offers to make the folder and names it'
expect 403 "$(send -b "$work/admin" -d action=publileaf_create_folder)" 'the folder is not made without the form'
expect 403 "$(send -b "$work/reader" -d action=publileaf_create_folder -d "_wpnonce=$create")" 'an author cannot make it'
[[ ! -e "$folder" ]]
expect 303 "$(send -b "$work/admin" -d action=publileaf_create_folder -d "_wpnonce=$create")" 'whoever manages the website can'
expect 700 "$(stat -c %a "$folder")" 'only the account of the website may open the folder'
expect 'http_unverified stored closed' "$(state)" 'no book is accepted before somebody confirms'

show ''
confirm=$(nonce publileaf_confirm_folder)
[[ -n "$confirm" && -z "$(nonce publileaf_create_folder)" ]]
grep -q 'name="folder_checked" value="1" required' "$work/body"
grep -q 'data-publileaf-check="web" data-state="not_found"' "$work/body"
echo 'PASS Setup shows what its check found and asks for the confirmation'
send -b "$work/admin" -d action=publileaf_confirm_folder -d "_wpnonce=$confirm" >/dev/null
expect 'http_unverified stored closed' "$(state)" 'the box has to be ticked'
expect 403 "$(send -b "$work/reader" -d action=publileaf_confirm_folder -d folder_checked=1 -d "_wpnonce=$confirm")" 'an author cannot confirm'
expect 303 "$(send -b "$work/admin" -d action=publileaf_confirm_folder -d folder_checked=1 -d "_wpnonce=$confirm")" 'the confirmation is accepted'
expect "ready stored $folder" "$(state)" 'the folder is ready without a line in wp-config.php'
show ''
grep -q 'data-publileaf-check="storage" data-state="ready"' "$work/body"
[[ -z "$(nonce publileaf_create_folder)$(nonce publileaf_confirm_folder)" ]]
echo 'PASS Setup has nothing left to ask'

mkdir -m 700 "$work/config"
wp_site config set PUBLILEAF_PRIVATE_DIR "$work/config" --quiet
expect 'http_unverified config closed' "$(state)" 'wp-config.php always comes first'
wp_site config delete PUBLILEAF_PRIVATE_DIR --quiet
mv "$folder" "$work/away"
expect 'invalid stored closed' "$(state)" 'a missing folder closes the uploads'
show ''
create=$(nonce publileaf_create_folder)
grep -q 'name="folder_lost" value="1" required' "$work/body"
grep -Fq "$folder" "$work/body"
send -b "$work/admin" -d action=publileaf_create_folder -d "_wpnonce=$create" >/dev/null
[[ ! -e "$folder" ]]
echo 'PASS Setup names the missing folder and makes no empty one in its place unasked'
mv "$work/away" "$folder"
expect "ready stored $folder" "$(state)" 'the folder works again once it is back'
mv "$folder" "$work/away"
echo fictional >"$folder"
send -b "$work/admin" -d action=publileaf_create_folder -d folder_lost=1 -d "_wpnonce=$create" >/dev/null
rm "$folder"
mv "$work/away" "$folder"
expect "ready stored $folder" "$(state)" 'a new folder that could not be made does not cost the old one its confirmation'
chmod 755 "$folder"
show ''
grep -Fq "$(basename "$folder")" "$work/body"
if grep -q "PUBLILEAF_PRIVATE_DIR" "$work/body"; then
    echo 'Setup asks for lines in wp-config.php although only the permissions are wrong.' >&2
    exit 1
fi
echo 'PASS wrong permissions are put right where the folder is'
chmod 700 "$folder"
mv "$folder" "$work/away"
expect 303 "$(send -b "$work/admin" -d action=publileaf_create_folder -d folder_lost=1 -d "_wpnonce=$create")" 'whoever says that no books are lost gets a new folder'
expect 'http_unverified stored closed' "$(state)" 'the new folder has to be confirmed again'

wp_site config set PUBLILEAF_PRIVATE_DIR '' --quiet
show ''
[[ -z "$(nonce publileaf_create_folder)" ]]
echo 'PASS an empty line in wp-config.php offers no button that could not help'
