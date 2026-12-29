#!/usr/bin/env bash
# Every real-browser check, each on a fresh disposable WordPress. Run by the "Browser checks"
# workflow before a release, not on every pull request.
#
# Needs PHP, WP-CLI, gettext (for the build), Docker, Node with the playwright and axe-core packages and its
# Chromium, and a disposable MariaDB or MySQL server: PUBLILEAF_DB_HOST (host:port),
# PUBLILEAF_DB_PASSWORD (of root), with an existing database PUBLILEAF_DB_NAME.
set -Eeuo pipefail

work=${1:?Usage: run.sh EMPTY_WORK_DIRECTORY PUBLILEAF_ZIP WOOCOMMERCE_ZIP}
plugin=$(realpath "${2:?}")
woo=$(realpath "${3:?}")
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
: "${PUBLILEAF_DB_HOST:?}" "${PUBLILEAF_DB_PASSWORD:?}" "${PUBLILEAF_DB_NAME:?}"
mkdir -p "$work"
work=$(realpath "$work")

wp core download --path="$work/core" --version=7.2 --locale=de_DE --force

fresh_site() { # name
    local site="$work/$1" port
    rm -rf -- "$site"
    cp -a "$work/core" "$site"
    wp --path="$site" config create --dbname="$PUBLILEAF_DB_NAME" --dbprefix="$1_${RANDOM}_" --dbuser=root --dbpass="$PUBLILEAF_DB_PASSWORD" --dbhost="$PUBLILEAF_DB_HOST" --skip-check --force --quiet
    wp --path="$site" config set WP_ENVIRONMENT_TYPE local --quiet
    wp --path="$site" config set PUBLILEAF_INTEGRATION_TEST true --raw --quiet
    port=$(shuf -i 20000-29999 -n 1)
    wp --path="$site" core install --url="http://127.0.0.1:$port" --title='PubliLeaf fixture site' --admin_user=setup_admin \
        --admin_email=local@example.invalid --admin_password='disposable-local-setup-only' --locale=de_DE --skip-email --quiet
}

node "$repo_dir/tests/browser/pdf-render.cjs"
node "$repo_dir/tests/browser/assistant.cjs"
fresh_site keyboard
bash "$repo_dir/tests/browser/keyboard.sh" "$work/keyboard" "$plugin"
fresh_site pdf
bash "$repo_dir/tests/browser/pdf-upload.sh" "$work/pdf" "$plugin"
fresh_site cbz
bash "$repo_dir/tests/browser/staged-sample.sh" "$work/cbz" "$plugin"
fresh_site shop
bash "$repo_dir/tests/browser/shop.sh" "$work/shop" "$plugin" "$woo"
echo 'ALL BROWSER CHECKS PASSED'
