#!/usr/bin/env bash
# Real CBZ staging in both editors on a fresh disposable loopback WordPress.
set -Eeuo pipefail
site=${1:?Usage: staged-sample.sh DISPOSABLE_WORDPRESS PUBLILEAF_ZIP}
plugin=${2:?}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
wp_site eval '
if (!defined("PUBLILEAF_INTEGRATION_TEST") || true !== PUBLILEAF_INTEGRATION_TEST
    || "local" !== wp_get_environment_type() || "127.0.0.1" !== wp_parse_url(home_url(), PHP_URL_HOST)) {
    WP_CLI::error("Use a disposable local WordPress site.");
}'
origin=$(wp_site option get home)
[[ "$origin" =~ ^http://127\.0\.0\.1:[0-9]+$ ]]
if curl -sS -o /dev/null --max-time 1 "$origin/" 2>/dev/null; then
    echo 'The disposable HTTP port is already in use.' >&2
    exit 1
fi
work=$(mktemp -d)
server=
user_created=false
cleanup() {
    if [[ -n "$server" ]]; then kill "$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true; fi
    if [[ "$user_created" == true ]]; then wp_site user delete admin_test --yes >/dev/null 2>&1 || true; fi
    wp_site config delete PUBLILEAF_PRIVATE_DIR >/dev/null 2>&1 || true
    wp_site config delete PUBLILEAF_VERIFIED_DIR >/dev/null 2>&1 || true
    rm -r -- "$work"
}
trap cleanup EXIT
mkdir -m 700 "$work/private"
wp_site config set PUBLILEAF_PRIVATE_DIR "$work/private" --quiet
wp_site config set PUBLILEAF_VERIFIED_DIR "$work/private" --quiet
wp_site plugin install "$plugin" --activate --quiet
password=$(python3 -c 'import secrets; print(secrets.token_urlsafe(18))')
wp_site user create admin_test staged-sample@example.invalid --role=administrator --user_pass="$password" --quiet >/dev/null
user_created=true
php -d max_execution_time=25 -S "${origin#http://}" -t "$site" >"$work/http.log" 2>&1 &
server=$!
curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" >/dev/null
STAGE_SITE="$site" STAGE_ORIGIN="$origin" STAGE_PASSWORD="$password" node "$repo_dir/tests/browser/staged-sample.cjs"
