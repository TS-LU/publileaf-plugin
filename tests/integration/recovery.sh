#!/usr/bin/env bash
# Update, rollback, backup and restore on disposable loopback sites.
#
# Creates its own sites and database next to the given disposable site and
# removes them again. Nothing outside those is touched.
set -Eeuo pipefail
report() {
    printf 'Recovery check failed at %s:%s\n' "${BASH_SOURCE[0]}" "$1" >&2
    if [[ -f "${work:-}/http.log" ]]; then
        tail -n 15 "$work/http.log" >&2
    fi
    if [[ -n "${site:-}" && -f "$site/wp-content/debug.log" ]]; then
        tail -n 15 "$site/wp-content/debug.log" >&2
    fi
}
trap 'report "$LINENO"' ERR

usage='Usage: recovery.sh DISPOSABLE_WORDPRESS NEW_ZIP PREVIOUS_ZIP WOOCOMMERCE_ZIP'
source_site=${1:?$usage}
new_zip=$(realpath "${2:?$usage}")
old_zip=$(realpath "${3:?$usage}")
woo_zip=$(realpath "${4:?$usage}")
container=${PUBLILEAF_DB_CONTAINER:?Set PUBLILEAF_DB_CONTAINER to the disposable MariaDB container.}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
database=publileaf_recovery

wp --path="$source_site" eval '
if (!defined("PUBLILEAF_INTEGRATION_TEST") || true !== PUBLILEAF_INTEGRATION_TEST
    || "local" !== wp_get_environment_type() || "127.0.0.1" !== wp_parse_url(home_url(), PHP_URL_HOST)) {
    WP_CLI::error("Use a disposable local WordPress site.");
}
'
origin=$(wp --path="$source_site" option get home)
port=$(wp --path="$source_site" eval 'echo wp_parse_url(home_url(), PHP_URL_PORT);')
[[ "$port" =~ ^[0-9]+$ && "$origin" == "http://127.0.0.1:$port" ]]
db_user=$(wp --path="$source_site" config get DB_USER)
db_password=$(wp --path="$source_site" config get DB_PASSWORD)
db_host=$(wp --path="$source_site" config get DB_HOST)
if curl -sS -o /dev/null --max-time 1 "$origin/" 2>/dev/null; then
    echo "The disposable HTTP port is already in use." >&2
    exit 1
fi

work=$(realpath "$(mktemp -d)")
server=
stop_server() {
    if [[ -n "$server" ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
        server=
    fi
}
database_query() {
    docker exec -i -e MYSQL_PWD="$db_password" "$container" mariadb -u"$db_user" "$@"
}
cleanup() {
    stop_server
    database_query -e "DROP DATABASE IF EXISTS $database" >/dev/null 2>&1 || true
    rm -rf -- "$work"
}
trap cleanup EXIT

site=
wp_site() { wp --path="$site" "$@"; }

# A fresh WordPress with empty plugin and upload directories.
new_site() {
    site=$1
    mkdir -p "$site"
    cp -a "$source_site/." "$site/"
    rm -rf -- "$site/wp-config.php" "$site/wp-content/plugins" "$site/wp-content/uploads" "$site/wp-content/upgrade" "$site/wp-content/debug.log"
    mkdir -p "$site/wp-content/plugins"
    database_query -e "DROP DATABASE IF EXISTS $database; CREATE DATABASE $database"
    wp_site config create --dbname="$database" --dbuser="$db_user" --dbpass="$db_password" --dbhost="$db_host" --quiet
    wp_site config set WP_ENVIRONMENT_TYPE local --quiet
    wp_site config set PUBLILEAF_INTEGRATION_TEST true --raw --quiet
    wp_site config set WP_DEBUG true --raw --quiet
    wp_site config set WP_DEBUG_DISPLAY false --raw --quiet
    wp_site config set WP_DEBUG_LOG true --raw --quiet
}
configure_storage() {
    private=$1
    [[ -d "$private" ]] || mkdir -m 700 -p "$private"
    wp_site config set PUBLILEAF_PRIVATE_DIR "$private" --quiet
    wp_site config set PUBLILEAF_VERIFIED_DIR "$private" --quiet
}
install_site() {
    wp_site core install --url="$origin" --title='PubliLeaf recovery site' --admin_user=recovery_admin \
        --admin_email=local@example.invalid --admin_password='disposable-local-setup-only' --locale=de_DE --skip-email >/dev/null
    wp_site plugin install "$woo_zip" --activate --quiet
    wp_site plugin install "$1" --activate --quiet
}
serve() {
    stop_server
    php -d sendmail_path=/usr/bin/true -S "127.0.0.1:$port" -t "$site" >"$work/http.log" 2>&1 &
    server=$!
    curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" >/dev/null
}
step() {
    PUBLILEAF_RECOVERY_STEP="$1" PUBLILEAF_RECOVERY_FIXTURES="$work/fixtures" \
        wp_site --user=recovery_admin eval-file "$repo_dir/tests/integration/recovery.php"
}
fingerprint() { step fingerprint >"$work/$1.json"; }
same_state() {
    fingerprint "$2"
    if ! diff -u "$work/$1.json" "$work/$2.json" >&2; then
        echo "The site state changed: $3" >&2
        exit 1
    fi
}
# shellcheck source=tests/integration/site-checks.sh
source "$repo_dir/tests/integration/site-checks.sh"
no_log_errors() {
    if [[ -f "$site/wp-content/debug.log" ]] && grep -E 'PHP (Fatal|Parse)|PHP (Warning|Deprecated|Notice).*publileaf' "$site/wp-content/debug.log" >&2; then
        echo 'PubliLeaf wrote errors to the debug log.' >&2
        exit 1
    fi
}

python3 "$repo_dir/tests/fixtures/generate-epubs.py" "$work/fixtures"

# 1. Update from the released pilot, then go back.
new_site "$work/update/site"
configure_storage "$work/update/private"
install_site "$old_zip"
step seed
serve
fingerprint before
check_all
wp_site plugin install "$new_zip" --force --quiet
same_state before after_update 'after the update'
check_all
# The sample page images are a cache: without them they are simply made again.
test -n "$(find "$work/update/private" -name '*.sample-*.jpg')"
find "$work/update/private" -name '*.sample-*.jpg' -delete
check_all
no_log_errors
echo 'PASS update from the previous release keeps drafts, approvals, products, permissions and downloads'
wp_site plugin install "$old_zip" --force --quiet
same_state before after_rollback 'after the rollback'
check_all
no_log_errors
echo 'PASS rollback to the previous release reads the same data'
stop_server
rm -rf -- "$work/update" "$work"/before.json "$work"/after_*.json "$work/cover.first"

# 2. Back up, lose the host, restore on another path.
new_site "$work/first-host/site"
configure_storage "$work/first-host/private"
install_site "$new_zip"
step seed
serve
check_all
# The checks download bought books, which counts against the limit: note the state the backup holds.
fingerprint before
stop_server
mkdir "$work/backup"
docker exec -e MYSQL_PWD="$db_password" "$container" mariadb-dump -u"$db_user" --single-transaction "$database" >"$work/backup/database.sql"
tar -C "$work/first-host/private" -cpf "$work/backup/private.tar" .
tar -C "$work/first-host/site/wp-content" -cpf "$work/backup/uploads.tar" uploads
rm -rf -- "$work/first-host"
database_query -e "DROP DATABASE $database"

new_site "$work/second-host/site"
database_query "$database" <"$work/backup/database.sql"
configure_storage "$work/second-host/private"
tar -C "$private" -xpf "$work/backup/private.tar"
tar -C "$site/wp-content" -xpf "$work/backup/uploads.tar"
wp_site plugin install "$woo_zip" --quiet
wp_site plugin install "$new_zip" --quiet
serve

# Stored WooCommerce paths still point at the first host: nothing may be sold or delivered.
check_pages
if grep -q 'publileaf-book-purchase' <<<"$(curl -fsS "$(address catalogue)")"; then
    echo 'A product stayed for sale with a stale download path.' >&2
    exit 1
fi
refused_download
echo 'PASS restore on another path keeps books and samples, and stops sales until downloads are relinked'

if wp_site publileaf relink-downloads >"$work/relink.log" 2>&1; then
    echo 'Relinking succeeded without an approved download directory.' >&2
    exit 1
fi
grep -q 'directory_unapproved' "$work/relink.log"
step approve-directory
wp_site publileaf relink-downloads --dry-run
refused_download
wp_site publileaf relink-downloads
same_state before after_restore 'after the restore'
check_all
no_log_errors
echo 'PASS relinking restores sales and earlier purchases; the state matches the backup'

# A restore that loses the private permissions must fail closed.
chmod 755 "$private"
expect 404 "$(address sample_text)"
expect 404 "$(address cover)"
refused_download
chmod 700 "$private"
expect 200 "$(address sample_text)"
echo 'PASS storage restored with open permissions publishes and delivers nothing'
