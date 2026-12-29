#!/usr/bin/env bash
# Upload a PDF and save its sample on a host without a PDF renderer, in a real browser.
# Only run against a fresh disposable loopback WordPress. Needs Node with the playwright
# package and a Chromium (CHROME_EXECUTABLE).
set -Eeuo pipefail

site=${1:?Usage: pdf-upload.sh DISPOSABLE_WORDPRESS PUBLILEAF_ZIP}
plugin=${2:?}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
wp_site eval '
if (!defined("PUBLILEAF_INTEGRATION_TEST") || true !== PUBLILEAF_INTEGRATION_TEST
    || "local" !== wp_get_environment_type() || "127.0.0.1" !== wp_parse_url(home_url(), PHP_URL_HOST)) {
    WP_CLI::error("Use a disposable local WordPress site.");
}
if (defined("PUBLILEAF_PDF_TOOLS_DIR")) {
    WP_CLI::error("This check needs a site without PDF tools.");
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
python3 "$repo_dir/tests/fixtures/generate-epubs.py" "$scratch/fixtures"

# A throwaway administrator for this run.
password=$(python3 -c 'import secrets; print(secrets.token_urlsafe(18))')
wp_site user create pdf_author pdf-author@example.invalid --role=administrator --user_pass="$password" --quiet >/dev/null

PHP_CLI_SERVER_WORKERS=4 php -d max_file_uploads=20 -S "127.0.0.1:$port" -t "$site" >"$scratch/http.log" 2>&1 &
server=$!
curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" > /dev/null

PDF_ORIGIN="$origin" PDF_SITE="$site" PDF_FIXTURES="$scratch/fixtures" PDF_PASSWORD="$password" \
    node "$repo_dir/tests/browser/pdf-upload.cjs"
