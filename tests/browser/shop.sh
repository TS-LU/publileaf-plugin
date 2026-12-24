#!/usr/bin/env bash
# Buy and download in a real browser. Only run against a fresh disposable loopback WordPress store.
# Needs Docker (local mail trap), Node with the playwright package and a Chromium (CHROME_EXECUTABLE).
set -Eeuo pipefail

site=${1:?Usage: shop.sh DISPOSABLE_WORDPRESS PUBLILEAF_ZIP WOOCOMMERCE_ZIP}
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
if curl -sS -o /dev/null --max-time 1 "$origin/" 2>/dev/null; then
    echo "The disposable HTTP port is already in use." >&2
    exit 1
fi

scratch=$(mktemp -d)
server=
mailbox="publileaf-test-mail-$$"
mu_plugin="$site/wp-content/mu-plugins/publileaf-test-mail.php"
cleanup() {
    if [[ -n "$server" ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    docker rm -fv "$mailbox" >/dev/null 2>&1 || true
    rm -f -- "$mu_plugin"
    wp_site config delete PUBLILEAF_PRIVATE_DIR >/dev/null 2>&1 || true
    wp_site config delete PUBLILEAF_VERIFIED_DIR >/dev/null 2>&1 || true
    rm -r -- "$scratch"
}
trap cleanup EXIT

# Mail goes to a trap on this machine and nowhere else.
docker run -d --name "$mailbox" -p 127.0.0.1::1025 -p 127.0.0.1::8025 axllent/mailpit:v1.34.1 >/dev/null
smtp_port=$(docker port "$mailbox" 1025/tcp | head -1 | sed 's/.*://')
mail_port=$(docker port "$mailbox" 8025/tcp | head -1 | sed 's/.*://')
mkdir -p "$(dirname "$mu_plugin")"
cat > "$mu_plugin" <<PHP
<?php
// Written by tests/browser/shop.sh and removed by it.
add_filter( 'wp_mail_from', static fn() => 'shop@example.invalid' );
add_action( 'phpmailer_init', static function ( \$mailer ): void {
	\$mailer->isSMTP();
	\$mailer->Host        = '127.0.0.1';
	\$mailer->Port        = $smtp_port;
	\$mailer->SMTPAuth    = false;
	\$mailer->SMTPAutoTLS = false;
}, 1000 );
// A slow shop: what a buyer enters in the block checkout is saved after half a second, and an order
// that has read the session goes on a second later. An order sent during a save then always meets it.
\$method = \$_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? \$_SERVER['REQUEST_METHOD'] ?? '';
if ( str_contains( rawurldecode( \$_SERVER['REQUEST_URI'] ?? '' ), '/wc/store/v1/checkout' ) ) {
	if ( 'PUT' === \$method ) {
		add_action( 'shutdown', static fn() => usleep( 500000 ), 5 );
	} elseif ( 'POST' === \$method ) {
		add_action( 'woocommerce_load_cart_from_session', static fn() => usleep( 1000000 ) );
	}
}
PHP

mkdir -m 700 "$scratch/private"
private=$(php -r 'echo realpath($argv[1]);' "$scratch/private")
wp_site config set PUBLILEAF_PRIVATE_DIR "$private"
wp_site config set PUBLILEAF_VERIFIED_DIR "$private"
wp_site plugin install "$woo" --activate --quiet
wp_site plugin install "$plugin" --activate --quiet
python3 "$repo_dir/tests/fixtures/generate-epubs.py" "$scratch/fixtures"

PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$port" -t "$site" >"$scratch/http.log" 2>&1 &
server=$!
curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" > /dev/null

fixture() {
    PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" PUBLILEAF_COMMERCE_STEP="$1" \
        wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/commerce.php"
}
default_block_cart=$(wp_site option get woocommerce_cart_page_id)
default_block_checkout=$(wp_site option get woocommerce_checkout_page_id)
# A published product with several formats, as the shop test builds it.
fixture pending >/dev/null
fixture replace >/dev/null
PUBLILEAF_BLOCK_CART="$default_block_cart" PUBLILEAF_BLOCK_CHECKOUT="$default_block_checkout" \
    fixture checkout-pages > "$scratch/pages.json"
node "$repo_dir/tests/browser/accessibility.cjs" "$origin"
wp_site option update publileaf_digital_consent 1 --quiet
# WooCommerce's withdrawal form, tested together with the download consent.
wp_site option update woocommerce_feature_order_withdrawal_enabled yes --quiet

# A throwaway password for the two throwaway customers of this run.
password=$(python3 -c 'import secrets; print(secrets.token_urlsafe(18))')
wp_site option update woocommerce_custom_orders_table_data_sync_enabled yes --quiet
for hpos in no yes; do
    wp_site wc hpos sync --quiet
    wp_site option update woocommerce_custom_orders_table_enabled "$hpos" --quiet
    if [[ "$hpos" == yes ]]; then
        wp_site option update woocommerce_custom_orders_table_data_sync_enabled no --quiet
    fi
    for checkout in block classic; do
        wp_site option update woocommerce_cart_page_id "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$scratch/pages.json" "${checkout}_cart")" --quiet
        wp_site option update woocommerce_checkout_page_id "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$scratch/pages.json" "${checkout}_checkout")" --quiet
        # WooCommerce takes one withdrawal request per address every 30 seconds; all runs share one.
        wp_site eval 'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}wc_rate_limits WHERE rate_limit_key LIKE \"order_withdrawal%\"" );' >/dev/null
        buyer="buyer-$checkout-$hpos@example.invalid"
        wp_site wc customer create --user=setup_admin --email="$buyer" --username="buyer-$checkout-$hpos" --password="$password" --quiet >/dev/null
        SHOP_ORIGIN="$origin" SHOP_PAGES="$scratch/pages.json" SHOP_SITE="$site" SHOP_FIXTURES="$scratch/fixtures" \
            SHOP_MAIL="http://127.0.0.1:$mail_port" SHOP_BUYER="$buyer" SHOP_PASSWORD="$password" \
            SHOP_CHECKOUT="$checkout" SHOP_SHOTS="${SHOP_SHOTS:-}" \
            node "$repo_dir/tests/browser/shop.cjs"
        printf 'PASS browser purchase, mail and account downloads (%s checkout, HPOS: %s)\n' "$checkout" "$hpos"
    done
done
