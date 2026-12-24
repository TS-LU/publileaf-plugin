#!/usr/bin/env bash
# Ask for a message about a book over HTTP. Only run against a disposable loopback WordPress site with PubliLeaf.
set -Eeuo pipefail
trap 'printf "Reservation check failed at line %s\n" "$LINENO" >&2' ERR

site=${1:?Usage: reservations.sh DISPOSABLE_WORDPRESS [ADMINISTRATOR]}
admin=${2:-setup_admin}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
origin=$(wp_site option get home)
port=$(wp_site eval 'echo wp_parse_url(home_url(), PHP_URL_PORT);')
[[ "$port" =~ ^[0-9]+$ && "$origin" == "http://127.0.0.1:$port" ]]
scratch=$(mktemp -d)
server=
trap '[[ -z "$server" ]] || kill "$server" 2>/dev/null || true; rm -f -- "$site/wp-content/mu-plugins/publileaf-test-mail.php"; rm -r -- "$scratch"' EXIT

wp_site --user="$admin" eval-file "$repo_dir/tests/integration/reservations.php" >"$scratch/rules" || { cat "$scratch/rules" >&2; exit 1; }
grep '^PASS' "$scratch/rules"
wp_site --user="$admin" eval-file "$repo_dir/tests/integration/reservation-notify.php"
book=$(sed -n 's/^BOOK //p' "$scratch/rules")
mkdir -p "$site/wp-content/mu-plugins"
cat >"$site/wp-content/mu-plugins/publileaf-test-mail.php" <<PHP
<?php
add_filter( 'pre_wp_mail', static function ( \$sent, \$mail ) { file_put_contents( '$scratch/mails', wp_json_encode( \$mail ) . "\n", FILE_APPEND ); return true; }, 10, 2 );
PHP
: >"$scratch/mails"
if ! curl -sS -o /dev/null --max-time 5 "$origin/wp-login.php" 2>/dev/null; then
    php -d sendmail_path=/usr/bin/true -S "127.0.0.1:$port" -t "$site" >"$scratch/http.log" 2>&1 &
    server=$!
    curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" >/dev/null
fi
ask() { curl -sS --max-time 20 -D "$scratch/headers" -o "$scratch/body" -w '%{http_code}' "$@"; }
entries() { wp_site eval 'global $wpdb; echo (string) $wpdb->get_var("SELECT GROUP_CONCAT(status) FROM " . PubliLeaf\Reservations\table());'; }

form="$origin/?publileaf_notify=$book"
test "$(ask -L "$origin/?publileaf_book_page=$book")" = 200
grep -q 'name="publileaf_email"' "$scratch/body"
test "$(ask "$form")" = 200
token=$(sed -n 's/.*name="publileaf_token" value="\([^"]*\)".*/\1/p' "$scratch/body" | head -1)
grep -qi '^Cache-Control:.*no-store' "$scratch/headers"
grep -qi '^X-Robots-Tag: noindex' "$scratch/headers"
send() { ask --data-urlencode "publileaf_token=$token" "$@" "$form"; }

# Nothing is taken in without the form, from a program or with a wrong address.
test "$(ask --data-urlencode 'publileaf_email=reader@example.invalid' "$form")" = 422
test "$(send --data-urlencode 'publileaf_email=nobody"><b>')" = 422
grep -q 'value="nobody&quot;&gt;&lt;b&gt;"' "$scratch/body"
test "$(send --data-urlencode 'publileaf_email=reader@example.invalid' --data-urlencode 'publileaf_website=x')" = 303
test "$(entries)" = '' && test ! -s "$scratch/mails"
test "$(send --data-urlencode 'publileaf_email=reader@example.invalid')" = 303
grep -qi '^Location: .*publileaf_notify=sent' "$scratch/headers"
test "$(entries)" = pending

mail_link() { python3 -c 'import json,re,sys; m=json.loads(open(sys.argv[1]).readlines()[-1]); print(re.search(r"\S+publileaf_notify="+sys.argv[2]+r"\S+", m["message"]).group(0))' "$scratch/mails" "$1"; }
confirm=$(mail_link confirm)
stop=$(mail_link unsubscribe)
# A program that opens the links changes nothing, the button does.
test "$(ask "$confirm")" = 200
grep -qi '^Referrer-Policy: no-referrer' "$scratch/headers"
test "$(ask "$stop")" = 200
test "$(entries)" = pending
button() { ask --data-urlencode "r=$(sed 's/.*[&]r=\([0-9]*\).*/\1/' <<<"$2")" --data-urlencode "t=${2##*t=}" "$origin/?publileaf_notify=$1"; }
test "$(button confirm "${confirm%?}0")" = 404 || test "${confirm: -1}" = 0
test "$(button confirm "$confirm")" = 200
test "$(entries)" = confirmed
# The mail program's own button sends this to the address in the header.
test "$(ask --data 'List-Unsubscribe=One-Click' "$stop")" = 200
test "$(entries)" = ''
test "$(ask "$confirm")" = 404
test "$(ask "$origin/?publileaf_notify=other")" = 404
test "$(ask "$origin/?publileaf_notify%5B%5D=1")" = 404

# One visitor cannot send the form without end.
for _ in $(seq 20); do status=$(send --data-urlencode 'publileaf_email=nobody'); done
test "$status" = 429
wp_site --user="$admin" eval "PubliLeaf\Catalogue\delete_book( $book );"
printf 'PASS readers ask for a message, confirm and leave over HTTP\n'
