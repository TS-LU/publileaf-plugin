#!/usr/bin/env bash
# Keyboard publishing, shortcode copy, sample reader, sample over the book page and block editor in a real browser.
# Only run against a fresh disposable loopback WordPress. Needs Node with the playwright and axe-core
# packages and a Chromium (CHROME_EXECUTABLE).
set -Eeuo pipefail

site=${1:?Usage: keyboard.sh DISPOSABLE_WORDPRESS PUBLILEAF_ZIP}
plugin=${2:?}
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
cleanup() {
    local status=$?
    if (( status != 0 )) && [[ -s "$scratch/http.log" ]]; then
        echo 'Last lines of the PHP server log:' >&2
        tail -n 40 "$scratch/http.log" >&2
    fi
    if [[ -n "$server" ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    wp_site config delete PUBLILEAF_PRIVATE_DIR >/dev/null 2>&1 || true
    wp_site config delete PUBLILEAF_VERIFIED_DIR >/dev/null 2>&1 || true
    rm -r -- "$scratch"
}
trap cleanup EXIT
mkdir -m 700 "$scratch/private"
private=$(php -r 'echo realpath($argv[1]);' "$scratch/private")
wp_site config set PUBLILEAF_PRIVATE_DIR "$private"
wp_site config set PUBLILEAF_VERIFIED_DIR "$private"
wp_site plugin install "$plugin" --activate --quiet
python3 "$repo_dir/tests/browser/fixtures.py" "$scratch/fixtures"

PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$port" -t "$site" >"$scratch/http.log" 2>&1 &
server=$!
curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" > /dev/null

ASSISTANT_ORIGIN="$origin" ASSISTANT_FIXTURES="$scratch/fixtures" ASSISTANT_RESULT="$scratch/books" \
    node "$repo_dir/tests/browser/keyboard.cjs"
read -r text_book comic_book template < "$scratch/books"
[[ "$(wp_site eval "echo do_shortcode('[publileaf_snippet id=\"$template\"]');")" == *'Synthetischer Gutenberg-Testtitel'* ]]
echo 'PASS the activated template shows its book'
node "$repo_dir/tests/browser/reader.cjs" "$origin" "$text_book" "$comic_book"
node "$repo_dir/tests/browser/lightbox.cjs" "$origin" "$text_book"
shelf=$(wp_site post create --post_type=page --post_status=publish --post_title='Shelf check' \
    --post_content='[publileaf_catalog view="grid"] [publileaf_catalog view="shelf" style="visual"] [publileaf_catalog view="list" style="modern"]' --porcelain)
node "$repo_dir/tests/browser/accessibility.cjs" "$origin" "$text_book" "$comic_book" "$shelf" \
    "$(wp_site eval "echo PubliLeaf\\Catalogue\\book_page_url($text_book);")"
page=$(wp_site post create --post_type=page --post_status=publish --post_title='Block check' --porcelain)
node "$repo_dir/tests/integration/blocks-editor.cjs" "$origin" "$page" "$text_book"
