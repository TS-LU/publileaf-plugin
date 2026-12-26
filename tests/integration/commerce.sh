#!/usr/bin/env bash
# Only run against a fresh disposable loopback WordPress store.
set -Eeuo pipefail

site=${1:?Usage: commerce.sh DISPOSABLE_WORDPRESS PUBLILEAF_ZIP WOOCOMMERCE_ZIP}
plugin=${2:?}
woo=${3:?}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
wp_site eval '
if (!defined("PUBLILEAF_INTEGRATION_TEST") || true !== PUBLILEAF_INTEGRATION_TEST
    || "local" !== wp_get_environment_type() || "127.0.0.1" !== wp_parse_url(home_url(), PHP_URL_HOST)) {
    WP_CLI::error("Use a disposable local WordPress site.");
}
'
origin=$(wp_site option get home)
port=$(wp_site eval 'echo wp_parse_url(home_url(), PHP_URL_PORT);')
[[ "$port" =~ ^[0-9]+$ && "$origin" == "http://127.0.0.1:$port" ]]
if curl -sS -o /dev/null --max-time 1 "$origin/"; then
    echo "The disposable HTTP port is already in use." >&2
    exit 1
fi

scratch=$(mktemp -d)
server=
pdf_configured=false
cleanup() {
    if [[ -n "$server" ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    wp_site config delete PUBLILEAF_PRIVATE_DIR >/dev/null 2>&1 || true
    wp_site config delete PUBLILEAF_VERIFIED_DIR >/dev/null 2>&1 || true
    if [[ "$pdf_configured" == true ]]; then
        wp_site config delete PUBLILEAF_PDF_TOOLS_DIR >/dev/null 2>&1 || true
    fi
    rm -f -- "${guard:-}" "${record:-}"
    rm -r -- "$scratch"
}
trap cleanup EXIT
# Most checks are a bare test or grep. Say which one failed.
trap 'printf "commerce.sh: check failed at line %s: %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR
mkdir -m 700 "$scratch/private"
private=$(php -r 'echo realpath($argv[1]);' "$scratch/private")
wp_site config set PUBLILEAF_PRIVATE_DIR "$private"
wp_site config set PUBLILEAF_VERIFIED_DIR "$private"
if [[ -n "${PUBLILEAF_PDF_TEST_TOOLS:-}" ]]; then
    wp_site config set PUBLILEAF_PDF_TOOLS_DIR "$PUBLILEAF_PDF_TEST_TOOLS"
    pdf_configured=true
fi
wp_site plugin install "$woo" --activate --quiet
# Records every outbound request that PubliLeaf code starts. Checked after the installation and at the end of this file.
guard="$site/wp-content/mu-plugins/publileaf-test-outbound.php"
record="$site/wp-content/publileaf-test-outbound.log"
mkdir -p "$site/wp-content/mu-plugins"
cp "$repo_dir/tests/integration/outbound-guard.php" "$guard"
: >"$record"
wp_site plugin install "$plugin" --activate --quiet
# The guard must notice a request from a plugin file, or an empty record proves nothing.
probe="$site/wp-content/plugins/publileaf/guard-probe.php"
printf '<?php wp_remote_get( "http://127.0.0.1:1/guard-probe" );\n' >"$probe"
wp_site eval 'include WP_PLUGIN_DIR . "/publileaf/guard-probe.php";'
rm -- "$probe"
if [[ "$(cat "$record")" != 'http://127.0.0.1:1/guard-probe' ]]; then
    echo 'The guard is blind, or activating PubliLeaf already started a request:' >&2
    cat "$record" >&2
    exit 1
fi
: >"$record"
python3 "$repo_dir/tests/fixtures/generate-epubs.py" "$scratch/fixtures"

php -d sendmail_path=/usr/bin/true -S "127.0.0.1:$port" -t "$site" >"$scratch/http.log" 2>&1 &
server=$!
curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" > /dev/null

fixture() {
    PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" PUBLILEAF_COMMERCE_STEP="$1" \
        wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/commerce.php"
}
if [[ -z "${PUBLILEAF_ONLY_SELL_STEP:-}" ]]; then
    PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/shop-import.php"
fi
if [[ -n "${PUBLILEAF_ONLY_SHOP_IMPORT:-}" ]]; then exit 0; fi
json_value() {
    python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get(sys.argv[2], ""))' "$1" "$2"
}

# The optional step of the assistant that sells a book: first its rules, then the form.
PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/waiting-product.php"
PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/variants.php"
PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/shop-display.php"
if wp_site publileaf make-cover-copies; then exit 1; fi
wp_site option update publileaf_shop_cover_image 1
wp_site publileaf make-cover-copies
wp_site option update publileaf_shop_cover_image 0
PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/sell-step.php" >"$scratch/sell-step.json" || { cat "$scratch/sell-step.json" >&2; exit 1; }
# For half a minute after its activation WooCommerce leads the first admin request to its own setup.
wp_site transient delete _wc_activation_redirect >/dev/null
sell_book=$(json_value "$scratch/sell-step.json" book)
sell_cookie=$(json_value "$scratch/sell-step.json" cookie)
sell_url="$origin/wp-admin/admin.php?page=publileaf&publileaf_book=$sell_book&publileaf_step=sell"
curl -fsS -b "$sell_cookie" "$sell_url" -o "$scratch/body"
grep -q 'data-step="sell"' "$scratch/body"
hidden_value() { sed -n "s/.*name=\"$1\" value=\"\([^\"]*\)\".*/\1/p" "$scratch/body" | head -1; }
sell_nonce=$(hidden_value publileaf_nonce)
sell_edition=$(hidden_value sale_edition)
sell_seen=$(hidden_value sale_seen)
test -n "$sell_nonce" && test -n "$sell_edition"
post_sell() {
    curl -sS --max-time 20 -D "$scratch/headers" -o /dev/null -w '%{http_code}' -b "$sell_cookie" \
        --data-urlencode "publileaf_nonce=$sell_nonce" --data-urlencode "publileaf_book=$sell_book" \
        --data-urlencode "sale_edition=$sell_edition" --data-urlencode 'publileaf_do=sell' \
        --data-urlencode "sale_seen=$sell_seen" --data-urlencode "sale_limit=${sell_limit:-5}" --data-urlencode 'sale_expiry=30' --data-urlencode 'sale_mark=1' \
        --data-urlencode "sale_formats[cbz]=${sell_comic:-}" "$@" "$sell_url"
}
# A refused form comes back with everything that was entered.
sell_limit=2
sell_comic=$(json_value "$scratch/sell-step.json" comic)
test "$(post_sell --data-urlencode 'publileaf_price=1.250')" = 303
grep -qi '^Location: .*publileaf_notice=invalid_price' "$scratch/headers"
curl -fsS -b "$sell_cookie" "$(awk 'tolower($1)=="location:" { sub(/\r$/, "", $2); print $2 }' "$scratch/headers")" -o "$scratch/body"
grep -q 'name="publileaf_price"[^>]*value="1.250"' "$scratch/body"
grep -q 'name="sale_limit" value="2"' "$scratch/body"
grep -q 'name="sale_expiry" value="30"' "$scratch/body"
grep -q "name=\"sale_mark\" value=\"1\" *checked" "$scratch/body"
grep -q "value=\"$sell_comic\" *selected" "$scratch/body"
sell_comic=
test "$(post_sell --data-urlencode 'publileaf_price=4,90')" = 303
grep -qi '^Location: .*publileaf_notice=on_sale' "$scratch/headers"
# The page from before the sale cannot change its price, and an address cannot fill the field.
test "$(post_sell --data-urlencode 'publileaf_price=2')" = 303
grep -qi '^Location: .*publileaf_notice=sale_changed' "$scratch/headers"
curl -fsS -b "$sell_cookie" "$sell_url&publileaf_notice=invalid_price&publileaf_price=77" -o "$scratch/body"
grep -q 'name="publileaf_price"[^>]*value="4[.,]90"' "$scratch/body"
sell_nonce=wrong
test "$(post_sell --data-urlencode 'publileaf_price=1')" = 403
curl -fsS -b "$sell_cookie" "$sell_url" -o "$scratch/body"
grep -q 'name="publileaf_price"[^>]*value="4[.,]90"' "$scratch/body"
printf 'PASS a book goes on sale from the assistant\n'
wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/buyer-help.php"

# After a move the setup points the products at the files in the new folder.
relink() { PUBLILEAF_RELINK_STEP="$1" wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/relink-setup.php"; }
setup_url="$origin/wp-admin/admin.php?page=publileaf-hosting"
relink break >/dev/null
curl -fsS -b "$sell_cookie" "$setup_url" -o "$scratch/body"
relink_nonce=$(python3 -c '
import re, sys
form = re.search(r"value=\"publileaf_relink\".*?name=\"_wpnonce\" value=\"([^\"]+)\"", open(sys.argv[1]).read(), re.S)
print(form.group(1) if form else "")' "$scratch/body")
[[ -n "$relink_nonce" ]] || { echo 'The setup does not offer to repair the downloads.' >&2; exit 1; }
[[ "$(curl -sS -b "$sell_cookie" -o /dev/null -w '%{http_code}' -d action=publileaf_relink "$origin/wp-admin/admin-post.php")" == 403 ]]
[[ "$(relink check)" == '1 stale' ]]
relink hide
[[ "$(curl -sS -b "$sell_cookie" -o /dev/null -w '%{redirect_url}' -d action=publileaf_relink -d "_wpnonce=$relink_nonce" "$origin/wp-admin/admin-post.php")" == *publileaf_relinked=files ]]
[[ "$(relink check)" == '1 stale' ]]
relink show
[[ "$(curl -sS -b "$sell_cookie" -o /dev/null -w '%{http_code}' -d action=publileaf_relink -d "_wpnonce=$relink_nonce" "$origin/wp-admin/admin-post.php")" == 303 ]]
[[ "$(relink check)" == '0 stale' ]]
curl -fsS -b "$sell_cookie" "$setup_url" -o "$scratch/body"
if grep -q 'publileaf_relink' "$scratch/body"; then echo 'The setup still offers the repair.' >&2; exit 1; fi
printf 'PASS the setup repairs download paths after a move\n'

bash "$repo_dir/tests/integration/reservations.sh" "$site" setup_admin
PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" bash "$repo_dir/tests/integration/copy-links.sh" "$site" setup_admin
PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" bash "$repo_dir/tests/integration/preorders.sh" "$site" setup_admin
PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" bash "$repo_dir/tests/integration/preorder-delivery.sh" "$site" setup_admin
if [[ -n "${PUBLILEAF_ONLY_SELL_STEP:-}" ]]; then exit 0; fi
download_status() {
    local expected=$1 url=$2 status
    status=$(curl -sS --max-time 10 -D "$scratch/headers" -o "$scratch/body" -w '%{http_code}' "$url")
    if [[ "$status" != "$expected" ]]; then
        printf 'Expected WooCommerce HTTP %s, got %s.\n' "$expected" "$status" >&2
        exit 1
    fi
}

verify_bundle_downloads() {
    local urls=$1 format bundle_url source
    for format in epub cbz pdf; do
        bundle_url=$(json_value "$urls" "$format")
        case "$format" in
            epub) source=reflowable.epub ;;
            cbz) source=comic.cbz ;;
            pdf)
                if [[ "$pdf_configured" == false ]]; then continue; fi
                source=book.pdf
                ;;
        esac
        test -n "$bundle_url"
        download_status 200 "$bundle_url"
        cmp "$scratch/fixtures/$source" "$scratch/body"
        grep -qi "^Content-Disposition: attachment;.*\.$format" "$scratch/headers"
    done
}

left_copies() { find "$private" -name 'watermarked-*'; }
no_left_copies() {
    local left
    left=$(left_copies)
    if [[ -n "$left" ]]; then
        printf 'Marked copies stayed in the private folder:\n%s\n' "$left" >&2
        exit 1
    fi
}

# Eight requests at once for a file with two downloads: two get it. A second server with
# several workers answers them, in its own process group so that all of its workers can be stopped.
verify_parallel_downloads() {
    local url=$1 other=$((port + 1)) workers request
    test -n "$url"
    PHP_CLI_SERVER_WORKERS=8 setsid php -d sendmail_path=/usr/bin/true -S "127.0.0.1:$other" -t "$site" >"$scratch/parallel.log" 2>&1 &
    workers=$!
    curl -fsS --retry 5 --retry-connrefused --retry-delay 1 --connect-to "127.0.0.1:$port:127.0.0.1:$other" "$origin/wp-login.php" >/dev/null
    local requests=()
    for request in 1 2 3 4 5 6 7 8; do
        curl -sS --max-time 40 -o /dev/null -w '%{http_code}\n' --connect-to "127.0.0.1:$port:127.0.0.1:$other" "$url" >"$scratch/parallel.$request" &
        requests+=($!)
    done
    wait "${requests[@]}"
    # Stopped too early, a worker could not remove its copy any more. What stays is a fault all the same.
    for _ in $(seq 50); do [[ -n "$(left_copies)" ]] || break; sleep 0.1; done
    kill -- "-$workers"
    no_left_copies
    if [[ "$(cat "$scratch"/parallel.[1-8] | grep -c '^200$')" != 2 ]]; then
        echo "Parallel requests passed the download limit: $(cat "$scratch"/parallel.[1-8] | tr '\n' ' ')" >&2
        exit 1
    fi
}

# Marked copies differ from the file, carry the code, keep the file usable and repeat byte for byte.
verify_copy_mark() {
    local code format url source
    fixture copy-mark > "$scratch/mark.json"
    code=$(json_value "$scratch/mark.json" code)
    for format in epub cbz; do
        url=$(json_value "$scratch/mark.json" "$format")
        source=reflowable.epub
        [[ "$format" == epub ]] || source=comic.cbz
        test -n "$url"
        download_status 200 "$url"
        grep -qi "^Content-Disposition: attachment;.*\.$format" "$scratch/headers"
        cp "$scratch/body" "$scratch/marked.$format"
        python3 "$repo_dir/tests/integration/copy-mark.py" "$scratch/fixtures/$source" "$scratch/marked.$format" "$code"
        # Times in the archive have a resolution of two seconds.
        sleep 2
        download_status 200 "$url"
        cmp "$scratch/marked.$format" "$scratch/body"
    done
    download_status 200 "$(json_value "$scratch/mark.json" named)"
    python3 - "$scratch/body" <<'PY'
import sys, zipfile
from xml.dom import minidom

with zipfile.ZipFile(sys.argv[1]) as book:
    for name in book.namelist():
        text = book.read(name)
        if name.endswith("publileaf-owner.xhtml"):
            minidom.parseString(text)
            assert b"Synthetic Reader &amp; &lt;Friend&gt;" in text, "owner page lacks the name"
        else:
            assert b"Synthetic Reader" not in text, "name outside the owner page: " + name
PY
    verify_parallel_downloads "$(json_value "$scratch/mark.json" raced)"
    verify_parallel_downloads "$(json_value "$scratch/mark.json" plain)"
    url=$(json_value "$scratch/mark.json" unmarked)
    download_status 200 "$url"
    cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
    url=$(json_value "$scratch/mark.json" broken)
    download_status 503 "$url"
    ! grep -aq '^PK' "$scratch/body"
    grep -aq -e 'could not be prepared' -e 'nicht vorbereitet' "$scratch/body"
    download_status 503 "$url"
    fixture copy-failure
    download_status 403 "$(json_value "$scratch/mark.json" spent)"
    ! grep -aq '^PK' "$scratch/body"
    no_left_copies
}

verify_checkout_order() {
    local key=$1
    [[ "$key" =~ ^wc_order_[[:alnum:]]+$ ]]
    PUBLILEAF_CHECKOUT_ORDER_KEY="$key" fixture checkout-paid > "$scratch/checkout-downloads.json"
    download_status 403 "$(json_value "$scratch/checkout-downloads.json" unpaid)"
    PUBLILEAF_CHECKOUT_ORDER_KEY="$key" PUBLILEAF_CHECKOUT_MARK_PAID=yes fixture checkout-paid > "$scratch/checkout-downloads.json"
    verify_bundle_downloads "$scratch/checkout-downloads.json"
}

verify_checkout_routes() {
    local product block_checkout classic_checkout classic_cart block_cart cart_token nonce order_key store_status page_id
    PUBLILEAF_BLOCK_CART="$default_block_cart" PUBLILEAF_BLOCK_CHECKOUT="$default_block_checkout" \
        fixture checkout-pages > "$scratch/checkout-pages.json"
    product=$(json_value "$scratch/checkout-pages.json" product)
    block_cart=$(json_value "$scratch/checkout-pages.json" block_cart)
    block_checkout=$(json_value "$scratch/checkout-pages.json" block_checkout)
    classic_cart=$(json_value "$scratch/checkout-pages.json" classic_cart)
    classic_checkout=$(json_value "$scratch/checkout-pages.json" classic_checkout)
    for page_id in "$product" "$block_cart" "$block_checkout" "$classic_cart" "$classic_checkout"; do
        [[ "$page_id" =~ ^[1-9][0-9]*$ ]]
    done

    wp_site option update woocommerce_cart_page_id "$block_cart" --quiet
    wp_site option update woocommerce_checkout_page_id "$block_checkout" --quiet
    curl -fsS -D "$scratch/cart-headers" "$origin/?rest_route=/wc/store/v1/cart" -o "$scratch/store-cart.json"
    cart_token=$(awk 'tolower($1)=="cart-token:" { sub(/\r$/, "", $2); print $2 }' "$scratch/cart-headers")
    test -n "$cart_token"
    curl -fsS -H "Cart-Token: $cart_token" -H 'Content-Type: application/json' \
        --data-binary "{\"id\":$product,\"quantity\":1}" "$origin/?rest_route=/wc/store/v1/cart/add-item" -o "$scratch/store-cart.json"
    cat > "$scratch/store-input.json" <<'JSON'
{"billing_address":{"first_name":"Synthetic","last_name":"Reader","address_1":"1 Rue du Test","city":"Luxembourg","postcode":"1234","country":"LU","email":"synthetic-block@example.invalid","phone":"+352621123456"},"payment_method":"cheque"}
JSON
    if [[ -n "$consent" ]]; then
        store_status=$(curl -sS -o "$scratch/store-order.json" -w '%{http_code}' -H "Cart-Token: $cart_token" -H 'Content-Type: application/json' \
            --data-binary "@$scratch/store-input.json" "$origin/?rest_route=/wc/store/v1/checkout")
        test "$store_status" = 400
        grep -q 'publileaf/digital-consent\|publileaf\\/digital-consent' "$scratch/store-order.json"
        sed -i 's|"payment_method":"cheque"}|"payment_method":"cheque","additional_fields":{"publileaf/digital-consent":true}}|' "$scratch/store-input.json"
    fi
    store_status=$(curl -sS -o "$scratch/store-order.json" -w '%{http_code}' -H "Cart-Token: $cart_token" -H 'Content-Type: application/json' \
        --data-binary "@$scratch/store-input.json" "$origin/?rest_route=/wc/store/v1/checkout")
    if [[ "$store_status" != 200 && "$store_status" != 201 ]]; then
        printf 'Block checkout failed (HTTP %s, error %s).\n' "$store_status" "$(json_value "$scratch/store-order.json" code)" >&2
        exit 1
    fi
    order_key=$(json_value "$scratch/store-order.json" order_key)
    verify_checkout_order "$order_key"
    if [[ -n "$consent" ]]; then
        PUBLILEAF_CHECKOUT_ORDER_KEY="$order_key" fixture consent
    fi

    wp_site option update woocommerce_cart_page_id "$classic_cart" --quiet
    wp_site option update woocommerce_checkout_page_id "$classic_checkout" --quiet
    curl -fsS -L --max-redirs 3 -c "$scratch/checkout-cookies" "$origin/?add-to-cart=$product" -o /dev/null
    curl -fsS -b "$scratch/checkout-cookies" "$origin/?page_id=$classic_cart" -o "$scratch/classic-cart"
    grep -q 'woocommerce-cart-form' "$scratch/classic-cart"
    curl -fsS -b "$scratch/checkout-cookies" -c "$scratch/checkout-cookies" "$origin/?page_id=$classic_checkout" -o "$scratch/classic-form"
    nonce=$(sed -n 's/.*name="woocommerce-process-checkout-nonce" value="\([^"]*\)".*/\1/p' "$scratch/classic-form" | head -n 1)
    test -n "$nonce"
    local consent_data=()
    if [[ -n "$consent" ]]; then
        grep -q 'name="publileaf_digital_consent"' "$scratch/classic-form"
        curl -fsS -b "$scratch/checkout-cookies" \
            --data-urlencode "woocommerce-process-checkout-nonce=$nonce" \
            --data-urlencode 'billing_first_name=Synthetic' --data-urlencode 'billing_last_name=Reader' \
            --data-urlencode 'billing_address_1=1 Rue du Test' --data-urlencode 'billing_city=Luxembourg' \
            --data-urlencode 'billing_postcode=1234' --data-urlencode 'billing_country=LU' \
            --data-urlencode 'billing_email=synthetic-classic@example.invalid' --data-urlencode 'billing_phone=+352621123456' \
            --data-urlencode 'payment_method=cheque' --data-urlencode 'terms=1' --data-urlencode 'terms-field=1' \
            --data-urlencode 'publileaf_digital_consent_shown=alone' \
            "$origin/?wc-ajax=checkout" -o "$scratch/classic-order.json"
        test "$(json_value "$scratch/classic-order.json" result)" = failure
        grep -q 'name="publileaf_digital_consent_shown" value="alone"' "$scratch/classic-form"
        consent_data=(--data-urlencode 'publileaf_digital_consent=1' --data-urlencode 'publileaf_digital_consent_shown=alone')
    else
        if grep -q 'publileaf_digital_consent' "$scratch/classic-form"; then
            echo 'The consent box appeared although the setting is off.' >&2
            exit 1
        fi
    fi
    curl -fsS -b "$scratch/checkout-cookies" \
        "${consent_data[@]}" \
        --data-urlencode "woocommerce-process-checkout-nonce=$nonce" \
        --data-urlencode 'billing_first_name=Synthetic' --data-urlencode 'billing_last_name=Reader' \
        --data-urlencode 'billing_address_1=1 Rue du Test' --data-urlencode 'billing_city=Luxembourg' \
        --data-urlencode 'billing_postcode=1234' --data-urlencode 'billing_country=LU' \
        --data-urlencode 'billing_email=synthetic-classic@example.invalid' --data-urlencode 'billing_phone=+352621123456' \
        --data-urlencode 'payment_method=cheque' --data-urlencode 'terms=1' --data-urlencode 'terms-field=1' \
        "$origin/?wc-ajax=checkout" -o "$scratch/classic-order.json"
    test "$(json_value "$scratch/classic-order.json" result)" = success
    order_key=$(python3 - "$scratch/classic-order.json" <<'PYTEST'
import json
import sys
from urllib.parse import parse_qs, urlparse

with open(sys.argv[1]) as order:
    print(parse_qs(urlparse(json.load(order)["redirect"]).query)["key"][0])
PYTEST
)
    verify_checkout_order "$order_key"
    if [[ -n "$consent" ]]; then
        PUBLILEAF_CHECKOUT_ORDER_KEY="$order_key" fixture consent
    fi
}

consent=
default_block_cart=$(wp_site option get woocommerce_cart_page_id)
default_block_checkout=$(wp_site option get woocommerce_checkout_page_id)
wp_site option update woocommerce_custom_orders_table_data_sync_enabled yes --quiet
for hpos in no yes; do
    wp_site wc hpos sync --quiet
    wp_site option update woocommerce_custom_orders_table_enabled "$hpos" --quiet
    if [[ "$hpos" == yes ]]; then
        wp_site option update woocommerce_custom_orders_table_data_sync_enabled no --quiet
    fi
    pending=$(fixture pending)
    page_id=$(wp_site eval 'echo get_option("publileaf_commerce_fixture")["page"];')
    curl -fsS "$origin/?p=$page_id" -o "$scratch/body"
    grep -q 'publileaf-book-purchase' "$scratch/body"
    grep -q 'Im Shop ansehen' "$scratch/body"
    if grep -Fq "$private" "$scratch/body"; then
        echo 'A public catalogue page exposed the private download path.' >&2
        exit 1
    fi
    download_status 403 "$pending"
    paid=$(fixture paid)
    wp_site option update woocommerce_file_download_method redirect --quiet
    curl -fsS "$origin/?p=$page_id" -o "$scratch/body"
    if grep -Fq 'publileaf-book-purchase' "$scratch/body"; then
        echo 'A product remained for sale with incompatible shop download settings.' >&2
        exit 1
    fi
    download_status 200 "$paid"
    cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
    grep -qi '^Content-Disposition: attachment;.*\.epub' "$scratch/headers"
    grep -qi '^Cache-Control:.*no-store' "$scratch/headers"
    wp_site option update woocommerce_file_download_method force --quiet
    fixture replace > "$scratch/urls.json"
    verify_bundle_downloads "$scratch/urls.json"
    verify_checkout_routes
    verify_copy_mark
    download_status 200 "$paid"
    cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
    kept=$(PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" PUBLILEAF_DELETION_STEP=sold \
        wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/deletion-shop.php") || { printf '%s\n' "$kept" >&2; exit 1; }
    download_status 200 "$kept"
    cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
    PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" PUBLILEAF_DELETION_STEP=unsold \
        wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/deletion-shop.php"
    echo 'PASS a sold book can only be taken offline and its download keeps working'
    download_status 403 "$paid"
    for denied in expired cancelled refunded; do
        download_status 403 "$(fixture "$denied")"
    done
    printf 'PASS WooCommerce block and classic checkout, multi-format downloads and prior edition access (HPOS: %s)\n' "$hpos"
done

# Consent to the immediate download, with WooCommerce order withdrawal enabled alongside.
wp_site option update publileaf_digital_consent 1 --quiet
wp_site option update woocommerce_feature_order_withdrawal_enabled yes --quiet
consent=yes
verify_checkout_routes
# A payment refresh rebuilds the classic form from post_data; the tick has to survive it.
curl -fsS -L --max-redirs 3 -b "$scratch/checkout-cookies" -c "$scratch/checkout-cookies" "$origin/?add-to-cart=$(json_value "$scratch/checkout-pages.json" product)" -o /dev/null
curl -fsS -b "$scratch/checkout-cookies" -c "$scratch/checkout-cookies" "$origin/?page_id=$(json_value "$scratch/checkout-pages.json" classic_checkout)" -o "$scratch/classic-form"
security=$(sed -n 's/.*"update_order_review_nonce":"\([^"]*\)".*/\1/p' "$scratch/classic-form" | head -n 1)
test -n "$security"
curl -fsS -b "$scratch/checkout-cookies" --data-urlencode "security=$security" \
    --data-urlencode 'post_data=publileaf_digital_consent=1&publileaf_digital_consent_shown=alone' \
    "$origin/?wc-ajax=update_order_review" -o "$scratch/body"
python3 -c 'import json,re,sys; html="".join(json.load(open(sys.argv[1]))["fragments"].values()); sys.exit(0 if re.search(r"name=\"publileaf_digital_consent\"[^>]*checked", html) else "The payment refresh cleared the consent.")' "$scratch/body"
# A tick given for the other wording is not carried over to the box that is shown now.
curl -fsS -b "$scratch/checkout-cookies" --data-urlencode "security=$security" \
    --data-urlencode 'post_data=publileaf_digital_consent=1&publileaf_digital_consent_shown=beside' \
    "$origin/?wc-ajax=update_order_review" -o "$scratch/body"
python3 -c 'import json,re,sys; html="".join(json.load(open(sys.argv[1]))["fragments"].values()); sys.exit("A tick for another wording was kept." if re.search(r"name=\"publileaf_digital_consent\"[^>]*checked", html) else 0)' "$scratch/body"
wp_site option update publileaf_interface_language lb_LU --quiet
fixture consent-label
wp_site option delete publileaf_interface_language --quiet
plain=$(fixture plain-product)
wp_site option update woocommerce_checkout_page_id "$default_block_checkout" --quiet
curl -fsS -D "$scratch/cart-headers" "$origin/?rest_route=/wc/store/v1/cart" -o "$scratch/store-cart.json"
cart_token=$(awk 'tolower($1)=="cart-token:" { sub(/\r$/, "", $2); print $2 }' "$scratch/cart-headers")
curl -fsS -H "Cart-Token: $cart_token" -H 'Content-Type: application/json' \
    --data-binary "{\"id\":$plain,\"quantity\":1}" "$origin/?rest_route=/wc/store/v1/cart/add-item" -o "$scratch/store-cart.json"
sed -i 's|,"additional_fields":{[^}]*}||' "$scratch/store-input.json"
curl -fsS -H "Cart-Token: $cart_token" -H 'Content-Type: application/json' \
    --data-binary "@$scratch/store-input.json" "$origin/?rest_route=/wc/store/v1/checkout" -o "$scratch/store-order.json"
account=$(wp_site option get woocommerce_myaccount_page_id)
curl -fsS "$origin/?page_id=$account&withdraw-order" -o "$scratch/body"
grep -qi 'withdraw\|widerruf' "$scratch/body"
wp_site option delete publileaf_digital_consent woocommerce_feature_order_withdrawal_enabled --quiet 2>/dev/null \
    || { wp_site option delete publileaf_digital_consent --quiet; wp_site option delete woocommerce_feature_order_withdrawal_enabled --quiet; }
consent=
printf 'PASS consent to the immediate download in both checkouts, only for book products\n'

# Creators have no editorial rights. WooCommerce must still let them reach their books.
fixture admin-access > "$scratch/admin-access.json"
creator=$(json_value "$scratch/admin-access.json" creator)
customer=$(json_value "$scratch/admin-access.json" customer)
admin_status() {
    curl -sS --max-time 20 -D "$scratch/headers" -o "$scratch/body" -w '%{http_code}' -b "$1" "$origin/$2"
}
expect_admin_status() {
    local status
    status=$(admin_status "$2" "$3")
    if [[ "$status" != "$1" ]]; then
        printf 'Expected HTTP %s, got %s for %s.\n' "$1" "$status" "$3" >&2
        exit 1
    fi
}
expect_admin_status 200 "$creator" 'wp-admin/admin.php?page=publileaf'
grep -q 'publileaf-books' "$scratch/body"
expect_admin_status 200 "$creator" 'wp-admin/index.php'
if grep -Eq "href=['\"](edit\.php|users\.php|plugins\.php|options-general\.php)|page=(publileaf-snippets|publileaf-hosting|wc-orders|wc-settings|wc-admin)" "$scratch/body"; then
    echo 'The creator was offered an administration screen.' >&2
    exit 1
fi
for screen in 'admin.php?page=publileaf-snippets' 'admin.php?page=publileaf-hosting' 'users.php'; do
    expect_admin_status 403 "$creator" "wp-admin/$screen"
done
# WooCommerce refuses its order list itself (order tables on, as here): status 500 and an error
# page without a message. A PHP fatal error would carry one.
expect_admin_status 500 "$creator" 'wp-admin/admin.php?page=wc-orders'
grep -qF '<div class="wp-die-message"></div>' "$scratch/body"
expect_admin_status 200 "$creator" ''
grep -q 'id="wpadminbar"' "$scratch/body"
expect_admin_status 403 "$customer" 'wp-admin/admin.php?page=publileaf'
expect_admin_status 302 "$customer" 'wp-admin/index.php'
grep -qiF "Location: $(json_value "$scratch/admin-access.json" account)" "$scratch/headers"
expect_admin_status 200 "$customer" ''
if grep -q 'id="wpadminbar"' "$scratch/body"; then
    echo 'A customer got the toolbar.' >&2
    exit 1
fi
printf 'PASS creators reach their books with WooCommerce active; customers stay out\n'

expect_admin_status 200 "$(json_value "$scratch/admin-access.json" owner)" 'wp-admin/options-privacy.php?tab=policyguide'
grep -qF "$(json_value "$scratch/admin-access.json" policy)" "$scratch/body"
echo 'PASS the privacy guide suggests a text for PubliLeaf'

# The sell form makes no product of an unchecked file unless its box is ticked.
fixture sale-form > "$scratch/sale-form.json"
seller=$(json_value "$scratch/sale-form.json" cookie)
sale_book=$(json_value "$scratch/sale-form.json" book)
expect_admin_status 200 "$seller" "wp-admin/admin.php?page=publileaf&book=$sale_book"
grep -q 'name="sale_unchecked"' "$scratch/body"
sale_nonce=$(awk 'index($0, "value=\"publileaf_save_product\"") { form=1 } form && /name="_wpnonce"/ { sub(/^.*name="_wpnonce" value="/, ""); sub(/".*$/, ""); print; exit }' "$scratch/body")
test -n "$sale_nonce"
post_sale() {
    curl -sS --max-time 20 -D "$scratch/headers" -o /dev/null -w '%{http_code}' -b "$seller" \
        --data-urlencode 'action=publileaf_save_product' --data-urlencode "book_id=$sale_book" \
        --data-urlencode "_wpnonce=$sale_nonce" --data-urlencode "sale_edition=$(json_value "$scratch/sale-form.json" digest)" \
        --data-urlencode 'product_operation=create' "$@" "$origin/wp-admin/admin-post.php"
}
test "$(post_sale)" = 303
grep -qi '^Location: .*commerce_status=file_unchecked' "$scratch/headers"
test "$(post_sale --data-urlencode 'sale_unchecked=1')" = 303
grep -qi '^Location: .*commerce_status=created.*#publileaf-shop' "$scratch/headers"
expect_admin_status 200 "$seller" "wp-admin/admin.php?page=publileaf&book=$sale_book&commerce_status=created"
grep -q '<h2 id="publileaf-shop">' "$scratch/body"
grep -q '<div class="notice notice-success inline">' "$scratch/body"
# A link to another product does not carry the earlier result with it.
grep -q 'sale_product=[0-9]*#publileaf-shop"' "$scratch/body"
test "$(grep -c 'href="[^"]*commerce_status[^"]*#publileaf-shop"' "$scratch/body")" = 0
printf 'PASS the sell form asks before it makes a product of an unchecked file\n'
wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/roles.php" "$scratch/fixtures"
# shellcheck source=tests/integration/role-access.sh
source "$repo_dir/tests/integration/role-access.sh"
# shellcheck source=tests/integration/private-files.sh
source "$repo_dir/tests/integration/private-files.sh"

wp_site plugin deactivate woocommerce --quiet
curl -fsS "$origin/?p=$page_id" -o "$scratch/body"
grep -q 'Synthetic catalogue edition' "$scratch/body"
if grep -Eq 'publileaf-book-purchase|Fatal error|Warning:' "$scratch/body"; then
    echo 'The catalogue did not stay usable without WooCommerce.' >&2
    exit 1
fi
wp_site plugin activate woocommerce --quiet
curl -fsS "$origin/?p=$page_id" -o "$scratch/body"
grep -q 'publileaf-book-purchase' "$scratch/body"
printf 'PASS catalogue without WooCommerce and sales restored after reactivation\n'

if [[ -s "$record" ]]; then
    echo 'PubliLeaf started these requests:' >&2
    cat "$record" >&2
    exit 1
fi
echo 'PASS PubliLeaf code started no request through the WordPress HTTP API'
