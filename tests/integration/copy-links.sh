#!/usr/bin/env bash
# Links to review copies and gifts over HTTP. Only run against a disposable loopback WordPress site with PubliLeaf.
# PUBLILEAF_COMMERCE_FIXTURES names the folder with the synthetic books.
set -Eeuo pipefail
trap 'printf "Copy link check failed at line %s\n" "$LINENO" >&2' ERR

site=${1:?Usage: copy-links.sh DISPOSABLE_WORDPRESS [ADMINISTRATOR]}
admin=${2:-setup_admin}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
origin=$(wp_site option get home)
port=$(wp_site eval 'echo wp_parse_url(home_url(), PHP_URL_PORT);')
[[ "$port" =~ ^[0-9]+$ && "$origin" == "http://127.0.0.1:$port" ]]
scratch=$(mktemp -d)
server=
trap '[[ -z "$server" ]] || kill "$server" 2>/dev/null || true; rm -f -- "$site/wp-content/mu-plugins/publileaf-copy-head-test.php"; rm -r -- "$scratch"' EXIT

wp_site --user="$admin" eval-file "$repo_dir/tests/integration/copy-links.php" >"$scratch/rules" || { cat "$scratch/rules" >&2; exit 1; }
grep '^PASS' "$scratch/rules"
sed -n 's/^JSON //p' "$scratch/rules" >"$scratch/json"
value() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$scratch/json" "$1"; }
book=$(value book); link=$(value url); cookie=$(value cookie)
if ! curl -sS -o /dev/null --max-time 5 "$origin/wp-login.php" 2>/dev/null; then
    PHP_CLI_SERVER_WORKERS=4 php -d sendmail_path=/usr/bin/true -S "127.0.0.1:$port" -t "$site" >"$scratch/http.log" 2>&1 &
    server=$!
    curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" >/dev/null 2>&1
fi
ask() { curl -sS --max-time 60 -D "$scratch/headers" -o "$scratch/body" -w '%{http_code}' "$@"; }
id=$(sed 's/.*publileaf_copy=\([0-9]*\).*/\1/' <<<"$link")
fetch() { ask --data-urlencode "t=${link##*t=}" --data-urlencode "format=$1" "$origin/?publileaf_copy=$id"; }
used() { wp_site eval "global \$wpdb; echo \$wpdb->get_var( 'SELECT CONCAT( epub_downloads, pdf_downloads ) FROM ' . PubliLeaf\Copies\table() . ' WHERE id = $id' );"; }

# A normal head hook must run after the address preparation script.
mkdir -p "$site/wp-content/mu-plugins"
cat > "$site/wp-content/mu-plugins/publileaf-copy-head-test.php" <<'PHP'
<?php
if ( defined( 'PUBLILEAF_INTEGRATION_TEST' ) && PUBLILEAF_INTEGRATION_TEST && 'local' === wp_get_environment_type() ) {
    add_action( 'wp_print_scripts', static function (): void {
        echo '<script id="publileaf-copy-head-probe"></script>';
    }, PHP_INT_MIN );
}
PHP

# Opening the link takes nothing. It works although the book has no public page.
test "$(ask "$link")" = 200
python3 - "$scratch/body" <<'PYCODE'
import pathlib,sys
html=pathlib.Path(sys.argv[1]).read_text()
assert -1 < html.index('history.replaceState') < html.index('id="publileaf-copy-head-probe"')
PYCODE
grep -qi '^Cache-Control:.*no-store' "$scratch/headers"
grep -qi '^Referrer-Policy: no-referrer' "$scratch/headers"
grep -qi '^X-Robots-Tag: noindex' "$scratch/headers"
if grep -q 'publileaf_cover_image' "$scratch/body"; then exit 1; fi
test "$(used)" = 00
test "$(fetch cbz)" = 200
grep -q 'role="alert"' "$scratch/body"
test "$(fetch pdf)" = 200
grep -qi '^Content-Type: application/pdf' "$scratch/headers"
test "$(sha256sum <"$scratch/body" | cut -d' ' -f1)" = "$(value pdf)"
test "$(fetch epub)" = 200
grep -qi '^Content-Disposition: attachment; filename="[A-Za-z0-9._-]*\.epub"' "$scratch/headers"
python3 -c 'import sys,zipfile; assert zipfile.ZipFile(sys.argv[1]).testzip() is None' "$scratch/body"
test "$(used)" = 11
# Requests sent together do not get more than the link allows.
for n in 1 2 3 4 5 6 7 8; do
    curl -sS --max-time 60 -o "$scratch/many-$n" --data-urlencode "t=${link##*t=}" --data-urlencode 'format=epub' "$origin/?publileaf_copy=$id" &
    requests[n]=$!
done
wait "${requests[@]}"
sent=$(grep -la '^PK' "$scratch"/many-* | wc -l)
test "$sent" -ge 1
test "$(used)" = "$((sent + 1))1"
while [[ "$(used)" != 51 ]]; do
    test "$(fetch epub)" = 200
    grep -qi '^Content-Type: application/epub+zip' "$scratch/headers"
done
test "$(fetch epub)" = 200
if grep -qi '^Content-Type: application/epub+zip' "$scratch/headers"; then exit 1; fi
test "$(used)" = 51
test -z "$(find "$(wp_site eval "echo PubliLeaf\Import\edition_directory( $book );")" -name 'watermarked-*')"
test "$(ask "${link%?????}00000")" = 404
test "$(ask "$origin/?publileaf_copy=$id")" = 404
test "$(ask "$origin/?publileaf_copy%5B%5D=$id")" = 404

# The form shows the link once. Without its nonce it makes none.
screen="$origin/wp-admin/admin.php?page=publileaf-copies&book=$book"
test "$(ask -b "$cookie" "$screen")" = 200
hidden() { sed -n "s/.*name=\"$1\" value=\"\([^\"]*\)\".*/\1/p" "$scratch/body" | head -1; }
# Other notices on the screen can have forms too, so this takes the nonce right before the form's own field.
nonce=$(python3 -c 'import re,sys; page=open(sys.argv[1]).read(); print(re.findall(r"name=\"_wpnonce\" value=\"([^\"]*)", page[:page.index("name=\"copy_request\"")])[-1])' "$scratch/body"); request=$(hidden copy_request); edition=$(hidden copy_edition)
make() { ask -b "$cookie" --data-urlencode "_wpnonce=$1" --data-urlencode "copy_request=$request" --data-urlencode "copy_edition=$edition" --data 'copy_kind=gift&copy_days=7&copy_label=%3Cb%3Eblog' "$screen"; }
test "$(make wrong)" = 403
status=$(make "$nonce")
[[ "$status" = 200 ]] || { printf 'The form answered %s: ' "$status"; sed 's/<[^>]*>//g' "$scratch/body" | grep -v '^[[:space:]]*$' | tail -5; false; } >&2
grep -q 'id="publileaf-new-link"[^>]*publileaf_copy=' "$scratch/body"
if grep -q '<b>blog' "$scratch/body"; then exit 1; fi
test "$(make "$nonce")" = 200
if grep -q 'id="publileaf-new-link"' "$scratch/body"; then exit 1; fi

# One visitor cannot keep the server busy.
for _ in $(seq 60); do status=$(ask "$origin/?publileaf_copy=1&t=x"); [[ "$status" = 429 ]] && break; done
test "$status" = 429
# A real link still opens from there, and its secret leaves the address bar first.
test "$(ask "$link")" = 200
python3 -c 'import sys; page=open(sys.argv[1]).read(); assert -1 < page.index("history.replaceState") < page.index("<link")' "$scratch/body"
wp_site --user="$admin" eval "PubliLeaf\Catalogue\delete_book( $book ); \$GLOBALS['wpdb']->query( 'DELETE FROM ' . PubliLeaf\Reservations\limits_table() );"
printf 'PASS a link gives its files over HTTP, five times at most\n'
