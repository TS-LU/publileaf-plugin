#!/usr/bin/env bash
# Preorders over HTTP in both checkouts. Only run against a disposable loopback WordPress shop with PubliLeaf.
# PUBLILEAF_COMMERCE_FIXTURES names the folder with the synthetic books.
set -Eeuo pipefail
trap 'printf "Preorder check failed at line %s\n" "$LINENO" >&2' ERR

site=${1:?Usage: preorders.sh DISPOSABLE_WORDPRESS [ADMINISTRATOR]}
admin=${2:-setup_admin}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
origin=$(wp_site option get home)
port=$(wp_site eval 'echo wp_parse_url(home_url(), PHP_URL_PORT);')
[[ "$port" =~ ^[0-9]+$ && "$origin" == "http://127.0.0.1:$port" ]]
scratch=$(mktemp -d)
server=
trap '[[ -z "$server" ]] || kill "$server" 2>/dev/null || true; rm -r -- "$scratch"' EXIT

pages=$(wp_site option get woocommerce_checkout_page_id 2>/dev/null || true)
wp_site --user="$admin" eval-file "$repo_dir/tests/integration/preorders.php" >"$scratch/rules" || { cat "$scratch/rules" >&2; exit 1; }
grep '^PASS' "$scratch/rules"
sed -n 's/^JSON //p' "$scratch/rules" >"$scratch/json"
value() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$scratch/json" "$1"; }
product=$(value product); other=$(value other); french=$(value french); english=$(value english)
if ! curl -sS -o /dev/null --max-time 5 "$origin/wp-login.php" 2>/dev/null; then
    PHP_CLI_SERVER_WORKERS=4 php -d sendmail_path=/usr/bin/true -S "127.0.0.1:$port" -t "$site" >"$scratch/http.log" 2>&1 &
    server=$!
    curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" >/dev/null 2>&1
fi
order() { wp_site eval "\$o = wc_get_order( wc_get_order_id_by_order_key( '$1' ) ); echo count( PubliLeaf\Commerce\preordered_items( \$o ) ), PubliLeaf\Commerce\preorder_terms( \$o ), 'consent=', (int) PubliLeaf\Commerce\consent_given( \$o );"; }

# The box for the immediate download is on as well. A preorder does not ask for it.
wp_site option update publileaf_digital_consent 1 --quiet
rest="$origin/?rest_route=/wc/store/v1"
curl -fsS -D "$scratch/headers" "$rest/cart" -o "$scratch/body"
token=$(awk 'tolower($1)=="cart-token:" { sub(/\r$/, "", $2); print $2 }' "$scratch/headers")
api() { curl -sS -o "$scratch/body" -w '%{http_code}' -H "Cart-Token: $token" -H 'Content-Type: application/json' --data-binary "$2" "$rest/$1"; }
test "$(api cart/add-item "{\"id\":$product,\"quantity\":1}")" = 201
address='{"first_name":"Synthetic","last_name":"Reader","address_1":"1 Rue du Test","city":"Luxembourg","postcode":"1234","country":"LU","email":"synthetic@example.invalid","phone":"+352621123456"}'
pay() { api checkout "{\"billing_address\":$address,\"payment_method\":\"cheque\"$1}"; }
test "$(pay '')" = 400
grep -q 'preorder-terms' "$scratch/body"
test "$(pay ',"additional_fields":{"publileaf/preorder-terms":false}')" = 400
# Together with a book that is delivered at once, each of the two boxes is required.
key_of() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["order_key"])' "$scratch/body"; }
test "$(api cart/add-item "{\"id\":$other,\"quantity\":1}")" = 201
test "$(pay ',"additional_fields":{"publileaf/preorder-terms":true}')" = 400
test "$(pay ',"additional_fields":{"publileaf/digital-consent-mixed":true}')" = 400
# The box for an order without a preorder does not answer for a mixed one.
test "$(pay ',"additional_fields":{"publileaf/preorder-terms":true,"publileaf/digital-consent":true}')" = 400
status=$(pay ',"additional_fields":{"publileaf/preorder-terms":true,"publileaf/digital-consent-mixed":true}')
[[ "$status" = 200 || "$status" = 201 ]] || { cat "$scratch/body" >&2; false; }
test "$(order "$(key_of)")" = '1Synthetic preorder termsconsent=1'
noted() { wp_site eval "\$o = wc_get_order( wc_get_order_id_by_order_key( '$1' ) ); \$n = PubliLeaf\\Commerce\\noted_consent( \$o ); echo (int) ( PubliLeaf\\Commerce\\consent_label( $2 ) === \$n['text'] && PubliLeaf\\Commerce\\consent_confirmation( $2 ) === \$n['note'] );"; }
test "$(noted "$(key_of)" true)" = 1
echo 'PASS the block checkout takes a preorder together with a book delivered at once'
test "$(api cart/add-item "{\"id\":$product,\"quantity\":1}")" = 201
# The box for a book delivered at once is not shown, and a request that ticks it all the same changes nothing.
status=$(pay ',"additional_fields":{"publileaf/preorder-terms":true,"publileaf/digital-consent":true}')
[[ "$status" = 200 || "$status" = 201 ]] || { cat "$scratch/body" >&2; false; }
test "$(order "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["order_key"])' "$scratch/body")")" = '1Synthetic preorder termsconsent=0'
echo 'PASS the block checkout takes a preorder only with its box'

# Several preordered books with their own quantities share one order, in both checkouts.
several() { wp_site eval "\$o = wc_get_order( wc_get_order_id_by_order_key( '$1' ) ); \$q = array(); foreach ( PubliLeaf\\Commerce\\preordered_items( \$o ) as \$i ) { \$q[ \$i->get_product_id() ] = \$i->get_quantity(); } echo \$q[$product] ?? 0, ',', \$q[$french] ?? 0, ',', \$q[$english] ?? 0, ',', \$o->get_total(), ',', PubliLeaf\\Commerce\\preorder_terms( \$o );"; }
for item in "$product:3" "$french:2" "$english:1"; do
    test "$(api cart/add-item "{\"id\":${item%:*},\"quantity\":${item#*:}}")" = 201
done
status=$(pay ',"additional_fields":{"publileaf/preorder-terms":true}')
[[ "$status" = 200 || "$status" = 201 ]] || { cat "$scratch/body" >&2; false; }
test "$(several "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["order_key"])' "$scratch/body")")" = '3,2,1,54.00,Synthetic preorder terms'
echo 'PASS the block checkout takes several preorders with their quantities'

# Note and box stand above the payment methods.
cookies="$scratch/cookies"
curl -fsS -L -c "$cookies" "$origin/?add-to-cart=$product" -o /dev/null
curl -fsS -b "$cookies" "$origin/?page_id=$(value block)" -o "$scratch/page"
python3 - "$scratch/page" <<'PY'
import sys
page = open(sys.argv[1], encoding="utf-8").read()
at = [page.index(x) for x in ("publileaf-preorder-note", 'data-block-name="woocommerce/checkout-additional-information-block"', 'data-block-name="woocommerce/checkout-payment-block"')]
assert at == sorted(at), at
assert page.count('data-block-name="woocommerce/checkout-additional-information-block"') == 1
assert "data-place-order-button-label=" in page
PY
wp_site option update woocommerce_checkout_page_id "$(value classic)" --quiet
curl -fsS -b "$cookies" -c "$cookies" "$origin/?page_id=$(value classic)" -o "$scratch/page"
grep -q 'publileaf-preorder-note' "$scratch/page"
grep -q 'name="publileaf_preorder_terms"' "$scratch/page"
if grep -q 'name="publileaf_digital_consent"' "$scratch/page"; then exit 1; fi
nonce=$(sed -n 's/.*name="woocommerce-process-checkout-nonce" value="\([^"]*\)".*/\1/p' "$scratch/page" | head -n 1)
classic() {
    curl -fsS -b "$cookies" --data-urlencode "woocommerce-process-checkout-nonce=$nonce" --data-urlencode 'billing_address_1=1 Rue du Test' \
        --data 'billing_first_name=Synthetic&billing_last_name=Reader&billing_city=Luxembourg&billing_postcode=1234&billing_country=LU&billing_email=synthetic@example.invalid&billing_phone=621123456&payment_method=cheque&terms=1&terms-field=1' \
        "$@" "$origin/?wc-ajax=checkout" -o "$scratch/body"
    python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["result"])' "$scratch/body"
}
test "$(classic --data publileaf_preorder_terms_shown=1)" = failure
# A day that moves while the page is open is not accepted unseen.
move() { wp_site --user="$admin" eval "PubliLeaf\Reservations\save_settings( $(value first), false, wp_date( 'Y-m-d', strtotime( '$1' ) ) );"; }
move '+31 days'
test "$(classic --data publileaf_preorder_terms=1)" = failure
move '+30 days'
# Nor is a price that changes meanwhile.
price() { wp_site --user="$admin" eval "\$p = wc_get_product( $product ); \$p->set_regular_price( (string) ( (float) \$p->get_regular_price() + $1 ) ); \$p->save();"; }
price 2
test "$(classic --data publileaf_preorder_terms=1)" = failure
price -2
test "$(classic --data publileaf_preorder_terms=1)" = success
test "$(order "$(grep -o 'wc_order_[[:alnum:]]*' "$scratch/body" | head -n 1)")" = '1Synthetic preorder termsconsent=0'
echo 'PASS the classic checkout takes a preorder only with its box'

for item in "$product" "$other"; do
    curl -fsS -L -b "$cookies" -c "$cookies" "$origin/?add-to-cart=$item" -o /dev/null
done
curl -fsS -b "$cookies" -c "$cookies" "$origin/?page_id=$(value classic)" -o "$scratch/page"
grep -q 'name="publileaf_preorder_terms"' "$scratch/page"
grep -q 'name="publileaf_digital_consent"' "$scratch/page"
grep -q 'e-books available at once\|sofort verfügbaren E-Books' "$scratch/page"
nonce=$(sed -n 's/.*name="woocommerce-process-checkout-nonce" value="\([^"]*\)".*/\1/p' "$scratch/page" | head -n 1)
test "$(classic --data publileaf_preorder_terms=1 --data publileaf_digital_consent_shown=beside)" = failure
grep -q 'name="publileaf_digital_consent_shown" value="beside"' "$scratch/page"
beside='publileaf_digital_consent=1&publileaf_digital_consent_shown=beside'
test "$(classic --data publileaf_preorder_terms_shown=1 --data "$beside")" = failure
# After a "reload" answer the browser loads the page again, which shows the messages and clears them.
reload() { curl -fsS -b "$cookies" -c "$cookies" "$origin/?page_id=$(value classic)" -o "$scratch/page"; }
# A tick for the other wording, as from a tab that shows an older cart, is not taken.
test "$(classic --data publileaf_preorder_terms=1 --data publileaf_digital_consent=1 --data publileaf_digital_consent_shown=alone)" = failure
grep -q '"reload":true' "$scratch/body"
# The reloaded page still says why, and it has both boxes.
reload
grep -q 'consent to the immediate download\|dem sofortigen Download zu' "$scratch/page"
grep -q 'name="publileaf_preorder_terms_shown"' "$scratch/page"
# A box that was shown and not ticked needs no reload, one that was not shown does.
test "$(classic --data publileaf_preorder_terms_shown=1 --data "$beside")" = failure
grep -q '"reload":false' "$scratch/body"
test "$(classic --data "$beside")" = failure
grep -q '"reload":true' "$scratch/body"
reload
test "$(classic --data publileaf_preorder_terms=1 --data publileaf_digital_consent=1)" = failure
reload
test "$(classic --data publileaf_preorder_terms=1 --data "$beside")" = success
key=$(grep -o 'wc_order_[[:alnum:]]*' "$scratch/body" | head -n 1)
test "$(order "$key")" = '1Synthetic preorder termsconsent=1'
test "$(noted "$key" true)" = 1
echo 'PASS the classic checkout takes a preorder together with a book delivered at once'

for item in "$product:3" "$french:2" "$english:1"; do
    curl -fsS -L -b "$cookies" -c "$cookies" "$origin/?add-to-cart=${item%:*}&quantity=${item#*:}" -o /dev/null
done
curl -fsS -b "$cookies" -c "$cookies" "$origin/?page_id=$(value classic)" -o "$scratch/page"
nonce=$(sed -n 's/.*name="woocommerce-process-checkout-nonce" value="\([^"]*\)".*/\1/p' "$scratch/page" | head -n 1)
test "$(classic --data publileaf_preorder_terms=1)" = success
test "$(several "$(grep -o 'wc_order_[[:alnum:]]*' "$scratch/body" | head -n 1)")" = '3,2,1,54.00,Synthetic preorder terms'
echo 'PASS the classic checkout takes several preorders with their quantities'

# An order made by hand and paid with its link.
read -r id key < <(wp_site eval "\$o = wc_create_order(); \$o->add_product( wc_get_product( $product ) ); \$o->set_billing_email( 'synthetic@example.invalid' ); \$o->calculate_totals(); \$o->save(); echo \$o->get_id(), ' ', \$o->get_order_key(), PHP_EOL;")
link="$origin/?page_id=$(value classic)&order-pay=$id&pay_for_order=true&key=$key"
curl -fsS -b "$cookies" -c "$cookies" "$link" -o "$scratch/page"
grep -q 'name="publileaf_preorder_terms"' "$scratch/page"
nonce=$(sed -n 's/.*name="woocommerce-pay-nonce" value="\([^"]*\)".*/\1/p' "$scratch/page" | head -n 1)
settle() { curl -sS -b "$cookies" -c "$cookies" -o "$scratch/body" -w '%{http_code}' --data-urlencode "woocommerce-pay-nonce=$nonce" --data 'woocommerce_pay=1&payment_method=cheque&terms=1&terms-field=1' "$@" "$link"; }
test "$(settle)" = 200
test "$(order "$key")" = '1consent=0'
test "$(settle --data publileaf_preorder_terms=1 --data publileaf_preorder_details=old)" = 200
test "$(order "$key")" = '1consent=0'
details=$(sed -n 's/.*name="publileaf_preorder_details" value="\([^"]*\)".*/\1/p' "$scratch/page")
wp_site post update "$product" --post_status=draft --quiet
test "$(settle --data publileaf_preorder_terms=1 --data "publileaf_preorder_details=$details")" = 200
test "$(order "$key")" = '1consent=0'
wp_site post update "$product" --post_status=publish --quiet
test "$(settle --data publileaf_preorder_terms=1 --data "publileaf_preorder_details=$details")" = 302
test "$(order "$key")" = '1Synthetic preorder termsconsent=0'
echo 'PASS an existing order with a preorder is paid only with its box'

wp_site option update woocommerce_checkout_page_id "${pages:-0}" --quiet
wp_site option delete publileaf_preorders publileaf_digital_consent --quiet
wp_site --user="$admin" eval "foreach ( wc_get_orders( array( 'limit' => -1, 'billing_email' => 'synthetic@example.invalid' ) ) as \$o ) { \$o->delete( true ); } foreach ( array( $product, $other, $french, $english ) as \$id ) { wc_get_product( \$id )->delete( true ); }"
