#!/usr/bin/env bash
# Preorders on their day, with the download over HTTP. Only run against a disposable loopback WordPress shop with PubliLeaf.
# PUBLILEAF_COMMERCE_FIXTURES names the folder with the synthetic books.
set -Eeuo pipefail
trap 'printf "Preorder delivery check failed at line %s\n" "$LINENO" >&2' ERR

site=${1:?Usage: preorder-delivery.sh DISPOSABLE_WORDPRESS [ADMINISTRATOR]}
admin=${2:-setup_admin}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
origin=$(wp_site option get home)
port=$(wp_site eval 'echo wp_parse_url(home_url(), PHP_URL_PORT);')
[[ "$port" =~ ^[0-9]+$ && "$origin" == "http://127.0.0.1:$port" ]]
scratch=$(mktemp -d)
server=
trap '[[ -z "$server" ]] || kill "$server" 2>/dev/null || true; rm -r -- "$scratch"' EXIT

wp_site --user="$admin" eval-file "$repo_dir/tests/integration/preorder-delivery.php" >"$scratch/rules" || { cat "$scratch/rules" >&2; exit 1; }
grep '^PASS' "$scratch/rules"
sed -n 's/^JSON //p' "$scratch/rules" >"$scratch/json"
value() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$scratch/json" "$1"; }
if ! curl -sS -o /dev/null --max-time 5 "$origin/wp-login.php" 2>/dev/null; then
    PHP_CLI_SERVER_WORKERS=4 php -d sendmail_path=/usr/bin/true -S "127.0.0.1:$port" -t "$site" >"$scratch/http.log" 2>&1 &
    server=$!
    curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" >/dev/null 2>&1
fi
get() { curl -sS -o "$scratch/body" -w '%{http_code}' "$@"; }
is_book() { [[ "$(head -c 2 "$scratch/body")" == PK ]]; }

test "$(get "$(value locked)")" = 403
if is_book; then exit 1; fi
# Nor does the book open when PubliLeaf is switched off.
wp_site plugin deactivate publileaf --quiet
off=$(get "$(value locked)")
wp_site plugin activate publileaf --quiet
test "$off" = 403
if is_book; then exit 1; fi
open=$(value open)
test "$(get "$open")" = 200
grep -q 'name="publileaf_consent"' "$scratch/body"
token=$(sed -n 's/.*name="publileaf_token" value="\([^"]*\)".*/\1/p' "$scratch/body")
# No tick, a changed token and a token of another time get the question again.
for data in "publileaf_token=$token" "publileaf_consent=1&publileaf_token=${token}0" "publileaf_consent=1&publileaf_token=1.${token#*.}" 'publileaf_consent=1'; do
    test "$(get --data "$data" "$open")" = 200
    if is_book; then exit 1; fi
done
test "$(get --data "publileaf_consent=1&publileaf_token=$token" "$open")" = 200
is_book
test "$(wp_site eval "echo count( PubliLeaf\\Commerce\\download_consents( wc_get_order( $(value order) ) ) );")" = 1
test "$(get "$open")" = 200
is_book
echo 'PASS a download asks for consent once and stays locked before the day'

wp_site option delete publileaf_preorders publileaf_digital_consent --quiet
wp_site option delete publileaf_preorder_alerts --quiet
wp_site --user="$admin" eval "foreach ( wc_get_orders( array( 'limit' => -1, 'billing_email' => 'synthetic@example.invalid' ) ) as \$o ) { \$o->delete( true ); } foreach ( array( $(value products) ) as \$id ) { wc_get_product( \$id )->delete( true ); } wp_unschedule_hook( PubliLeaf\\Commerce\\DELIVERY_HOOK );"

# WooCommerce hands out the lines of an order differently in its own tables.
stored=$(wp_site option get woocommerce_custom_orders_table_enabled 2>/dev/null || echo no)
synced=$(wp_site option get woocommerce_custom_orders_table_data_sync_enabled 2>/dev/null || echo no)
wp_site option update woocommerce_custom_orders_table_data_sync_enabled yes --quiet
for hpos in no yes "$stored"; do
    wp_site wc hpos sync --quiet
    wp_site option update woocommerce_custom_orders_table_enabled "$hpos" --quiet
    wp_site --user="$admin" eval-file "$repo_dir/tests/integration/preorder-first-mail.php" "$hpos"
done
wp_site option update woocommerce_custom_orders_table_data_sync_enabled "$synced" --quiet
