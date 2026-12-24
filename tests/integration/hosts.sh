#!/usr/bin/env bash
# PubliLeaf on disposable web server, PHP and database combinations (Docker).
#
# Runs on demand and in the "Hosting checks" workflow before a release, not on every pull request. Every container, network and volume it creates
# carries the prefix publileaf-hosts (or PUBLILEAF_HOST_PREFIX) and is removed again.
#
# Usage: hosts.sh PUBLILEAF_ZIP WOOCOMMERCE_ZIP WP_CLI_PHAR [CELL...]
# PUBLILEAF_HOST_PORT sets the loopback port (default 8813).
set -Eeuo pipefail

usage='Usage: hosts.sh PUBLILEAF_ZIP WOOCOMMERCE_ZIP WP_CLI_PHAR [CELL...]'
plugin_zip=$(realpath "${1:?$usage}")
woo_zip=$(realpath "${2:?$usage}")
wp_cli=$(realpath "${3:?$usage}")
shift 3
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
port=${PUBLILEAF_HOST_PORT:-8813}
origin="http://127.0.0.1:$port"
prefix=${PUBLILEAF_HOST_PREFIX:-publileaf-hosts}
[[ "$prefix" =~ ^[a-z0-9-]+$ ]]
db_password=disposable-test-database
private=/var/publileaf-private
nginx_image=nginx:1.30

# name | web server | PHP | WordPress | database image | required or info
# "network" is one WordPress network with two sites, "full-disk" has its private folder on a disk of 3 MB.
# "info" cells are below the plugin's declared minimums. They lift the header
# check in a copy of the ZIP and never fail the run.
cells=(
    'apache|apache|8.3|7.2|mariadb:10.11.14|required'
    'nginx-fpm|nginx|8.3|7.2|mariadb:10.11.14|required'
    'proxy-cache|proxy|8.3|7.2|mariadb:10.11.14|required'
    'mysql|apache|8.3|7.2|mysql:8.4|required'
    'php84|apache|8.4|7.2|mariadb:10.11.14|required'
    'php85|apache|8.5|7.2|mariadb:10.11.14|required'
    'php86|apache|8.6|7.2|mariadb:10.11.14|required'
    'php82|apache|8.2|7.2|mariadb:10.11.14|info'
    'wp71|apache|8.3|7.1|mariadb:10.11.14|info'
    'network|apache|8.3|7.2|mariadb:10.11.14|network'
    'full-disk|apache|8.3|7.2|mariadb:10.11.14|full-disk'
    # Time and memory with books at the upper limits; runs only when named.
    'limits|apache|8.3|7.2|mariadb:10.11.14|measure'
)

work=$(realpath "$(mktemp -d)")
remove_containers() {
    docker rm -f -v "$prefix-proxy" "$prefix-web" "$prefix-db" >/dev/null 2>&1 || true
    docker volume rm "$prefix-www" >/dev/null 2>&1 || true
    docker network rm "$prefix" >/dev/null 2>&1 || true
}
cleanup() {
    remove_containers
    rm -rf -- "$work"
}
trap cleanup EXIT

if curl -sS -o /dev/null --max-time 1 "$origin/" 2>/dev/null; then
    echo "The disposable HTTP port $port is already in use." >&2
    exit 1
fi

# shellcheck source=tests/integration/site-checks.sh
source "$repo_dir/tests/integration/site-checks.sh"
python3 "$repo_dir/tests/fixtures/generate-epubs.py" "$work/fixtures"
chmod 755 "$work" "$work/fixtures"
printf 'sendmail_path=/bin/true\n' >"$work/php.ini"
cat >"$work/status.php" <<'PHP'
<?php
// Test-only must-use plugin: the storage status as the web server sees it.
add_action( 'init', static function (): void {
    if ( isset( $_GET['publileaf_status'] ) ) {
        nocache_headers();
        header( 'Content-Type: text/plain' );
        echo \PubliLeaf\Storage\configured_directory_status(), ' ', PHP_SAPI;
        exit;
    }
} );
PHP
chmod 644 "$work/php.ini" "$work/status.php"

cat >"$work/fpm.conf" <<'NGINX'
server {
    listen 80;
    root /var/www/html;
    index index.php;
    client_max_body_size 128m;
    location / { try_files $uri $uri/ /index.php?$args; }
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass HOST_PREFIX-web:9000;
    }
}
NGINX
# A caching reverse proxy that honours the headers of the site behind it.
cat >"$work/proxy.conf" <<'NGINX'
proxy_cache_path /tmp/proxy-cache keys_zone=publileaf:10m;
server {
    listen 80;
    client_max_body_size 128m;
    location / {
        proxy_pass http://HOST_PREFIX-web:80;
        proxy_set_header Host $http_host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_cache publileaf;
        proxy_cache_key $scheme$http_host$request_uri;
        proxy_cache_valid 200 10m;
        add_header X-Cache-Status $upstream_cache_status;
    }
}
NGINX
sed -i "s/HOST_PREFIX/$prefix/" "$work/fpm.conf" "$work/proxy.conf"
chmod 644 "$work/fpm.conf" "$work/proxy.conf"

x() {
    docker exec -u www-data -e HOME=/tmp "$prefix-web" php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html "$@"
}
step() {
    docker exec -u www-data -e HOME=/tmp -e PUBLILEAF_RECOVERY_STEP="$1" -e PUBLILEAF_RECOVERY_FIXTURES=/fixtures \
        "$prefix-web" php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html --user=host_admin eval-file /repo/tests/integration/recovery.php
}
wait_for() {
    for _ in $(seq 90); do
        if "$@" >/dev/null 2>&1; then
            return 0
        fi
        sleep 2
    done
    echo "Timed out: $*" >&2
    return 1
}
database_ready() {
    docker exec -e MYSQL_PWD="$db_password" "$prefix-db" sh -c 'command -v mariadb-admin >/dev/null && a=mariadb-admin || a=mysqladmin; $a -h127.0.0.1 -uroot ping'
}
files_ready() {
    docker exec "$prefix-web" sh -c 'test -f /var/www/html/wp-includes/version.php && test -f /var/www/html/wp-config.php'
}

# A plugin ZIP whose declared minimums are lifted, for the info cells only.
lifted_zip() {
    mkdir -p "$work/lifted"
    (
        cd "$work/lifted"
        unzip -qo "$plugin_zip"
        sed -i 's/^\( \* Requires at least: \).*/\17.1/; s/^\( \* Requires PHP: \).*/\18.2/' publileaf/publileaf.php
        rm -f publileaf.zip
        zip -qr publileaf.zip publileaf
    )
    chmod 755 "$work/lifted"
    echo "$work/lifted/publileaf.zip"
}

no_errors_logged() {
    if docker exec "$prefix-web" sh -c 'test -f /var/www/html/wp-content/debug.log && grep -E "PHP (Fatal|Parse)|PHP (Warning|Deprecated|Notice).*publileaf" /var/www/html/wp-content/debug.log'; then
        echo 'PubliLeaf wrote errors to the debug log.' >&2
        return 1
    fi
}

check_host() {
    local server=$1 php=$2 wordpress=$3 database=$4 zip=$5 kind=$6 variant=apache publish=() disk=()
    [[ "$server" == nginx ]] && variant=fpm
    [[ "$server" == apache ]] && publish=(-p "127.0.0.1:$port:80")
    # 33 is www-data in these images.
    [[ "$kind" == full-disk ]] && disk=(--tmpfs "$private:size=3m,mode=0700,uid=33,gid=33")

    remove_containers
    rm -f "$work/cover.first"
    docker network create "$prefix" >/dev/null
    docker volume create "$prefix-www" >/dev/null
    docker run -d --label publileaf-ci --name "$prefix-db" --network "$prefix" \
        -e MARIADB_DATABASE=wordpress -e MARIADB_ROOT_PASSWORD="$db_password" \
        -e MYSQL_DATABASE=wordpress -e MYSQL_ROOT_PASSWORD="$db_password" "$database" >/dev/null
    wait_for database_ready
    docker run -d --label publileaf-ci --name "$prefix-web" --network "$prefix" ${publish[@]+"${publish[@]}"} ${disk[@]+"${disk[@]}"} \
        -e WORDPRESS_DB_HOST="$prefix-db" -e WORDPRESS_DB_USER=root \
        -e WORDPRESS_DB_PASSWORD="$db_password" -e WORDPRESS_DB_NAME=wordpress \
        -v "$prefix-www:/var/www/html" \
        -v "$wp_cli:/usr/local/bin/wp:ro" -v "$work/php.ini:/usr/local/etc/php/conf.d/zz-publileaf.ini:ro" \
        -v "$repo_dir/tests:/repo/tests:ro" -v "$work/fixtures:/fixtures:ro" \
        -v "$zip:/zips/publileaf.zip:ro" -v "$woo_zip:/zips/woocommerce.zip:ro" \
        "wordpress:$wordpress-php$php-$variant" >/dev/null
    wait_for files_ready
    if [[ "$server" == nginx ]]; then
        docker run -d --label publileaf-ci --name "$prefix-proxy" --network "$prefix" -p "127.0.0.1:$port:80" \
            -v "$prefix-www:/var/www/html:ro" -v "$work/fpm.conf:/etc/nginx/conf.d/default.conf:ro" "$nginx_image" >/dev/null
    elif [[ "$server" == proxy ]]; then
        docker run -d --label publileaf-ci --name "$prefix-proxy" --network "$prefix" -p "127.0.0.1:$port:80" \
            -v "$work/proxy.conf:/etc/nginx/conf.d/default.conf:ro" "$nginx_image" >/dev/null
    fi
    wait_for curl -fsS -o /dev/null "$origin/wp-admin/install.php"

    x core install --url="$origin" --title='PubliLeaf host check' --admin_user=host_admin \
        --admin_email=local@example.invalid --admin_password='disposable-local-setup-only' --skip-email
    x config set WP_ENVIRONMENT_TYPE local --quiet
    x config set PUBLILEAF_INTEGRATION_TEST true --raw --quiet
    x config set WP_DEBUG true --raw --quiet
    x config set WP_DEBUG_DISPLAY false --raw --quiet
    x config set WP_DEBUG_LOG true --raw --quiet
    if [[ "$kind" == network ]]; then
        check_network
        no_errors_logged
        return
    fi
    docker exec "$prefix-web" install -d -m 700 -o www-data -g www-data "$private"
    x config set PUBLILEAF_PRIVATE_DIR "$private" --quiet
    x config set PUBLILEAF_VERIFIED_DIR "$private" --quiet
    if [[ "$kind" == full-disk ]]; then
        x plugin install /zips/publileaf.zip --activate --quiet
        x --user=host_admin eval-file /repo/tests/integration/full-disk.php /fixtures
        no_errors_logged
        return
    fi
    x plugin install /zips/woocommerce.zip --activate --quiet
    x plugin install /zips/publileaf.zip --activate --quiet
    if [[ "$kind" == measure ]]; then
        measure_limits
        return
    fi
    step seed
    docker exec -u www-data "$prefix-web" mkdir -p /var/www/html/wp-content/mu-plugins
    docker cp "$work/status.php" "$prefix-web:/var/www/html/wp-content/mu-plugins/publileaf-status.php"

    printf 'Server: %s\n' "$(curl -fsSI "$origin/wp-login.php" | tr -d '\r' | sed -n 's/^Server: //p' | head -1)"
    printf 'PHP %s, WordPress %s\n' "$(docker exec "$prefix-web" php -r 'echo PHP_VERSION;')" "$(x core version)"
    [[ "$(curl -fsS "$origin/?publileaf_status=1")" == ready\ * ]]

    check_all
    private_stays_private
    if [[ "$server" == proxy ]]; then
        proxy_never_serves_withdrawn_content
    fi

    # The web server must see a storage directory inside its document root as such.
    docker exec "$prefix-web" install -d -m 700 -o www-data -g www-data /var/www/html/wp-content/private-inside
    x config set PUBLILEAF_PRIVATE_DIR /var/www/html/wp-content/private-inside --quiet
    x config set PUBLILEAF_VERIFIED_DIR /var/www/html/wp-content/private-inside --quiet
    sleep 3 # PHP revalidates cached scripts every two seconds.
    [[ "$(curl -fsS "$origin/?publileaf_status=1")" == overlap\ * ]]
    expect 404 "$(address cover)"

    no_errors_logged
}

# Two sites of one network share the private folder that PubliLeaf makes itself.
check_network() {
    local first second
    x core multisite-convert --title='PubliLeaf network' --quiet
    first=$(x site list --field=url | head -1)
    second=$(x site create --slug=second --porcelain)
    second=$(x site list --site__in="$second" --field=url)
    x plugin install /zips/publileaf.zip --quiet
    if x plugin activate publileaf --network >/dev/null 2>&1; then
        echo 'PubliLeaf was activated for the whole network at once.' >&2
        return 1
    fi
    x --url="$first" plugin activate publileaf --quiet
    x --url="$second" plugin activate publileaf --quiet
    # The folder lies where www-data may write, as the home of a hosting account does.
    docker exec "$prefix-web" sh -c 'chown www-data /var'
    x --url="$first" --user=host_admin eval-file /repo/tests/integration/network.php /fixtures create
    x --url="$first" --user=host_admin eval-file /repo/tests/integration/network.php /fixtures book
    x --url="$second" --user=host_admin eval-file /repo/tests/integration/network.php /fixtures book
}

# One heavy operation in its own process, with the PHP web defaults.
perf() {
    docker exec -u www-data -e HOME=/tmp -e PUBLILEAF_PERF_STEP="$1" -e PUBLILEAF_PERF_FILE="/tmp/perf/$2" \
        -e PUBLILEAF_TIME_LIMIT="${3:-30}" "$prefix-web" \
        php -d opcache.enable_cli=1 /usr/local/bin/wp --path=/var/www/html --user=host_admin eval-file /repo/tests/integration/performance.php 2>&1 |
        grep -E '^(PERF|PHP Fatal)' | cut -c1-200
    return "${PIPESTATUS[0]}"
}
measure_limits() {
    local book problems=0
    docker exec -u www-data "$prefix-web" php -d memory_limit=1G /repo/tests/fixtures/generate-large.php /tmp/perf
    for book in large-comic.cbz large-fixed.epub large-text.epub; do
        perf upload "$book" || problems=1
        perf sample "$book" || problems=1
        perf publish "$book" || problems=1
    done
    # A full copy with the time the plugin asks for.
    perf export large-comic.cbz 300 || problems=1
    perf export large-fixed.epub 300 || problems=1
    # A request that hits its time limit leaves nothing behind.
    if perf export large-comic.cbz 3; then
        echo 'The export should not finish within 3 seconds.' >&2
        problems=1
    fi
    perf intact large-comic.cbz || problems=1
    return "$problems"
}

# No original publication may be reachable as a file below the document root.
private_stays_private() {
    local originals served
    originals=$(docker exec "$prefix-web" sh -c "find $private -type f \\( -name '*.epub' -o -name '*.cbz' \\) -exec sha256sum {} +" | awk '{print $1}' | sort -u)
    [[ -n "$originals" ]]
    served=$(docker exec "$prefix-web" sh -c 'find /var/www/html -type f \( -name "*.epub" -o -name "*.cbz" -o -size +1k -path "*/uploads/*" \) -exec sha256sum {} +' | awk '{print $1}' | sort -u)
    if [[ -n "$served" ]] && grep -qxF -f <(printf '%s\n' "$originals") <<<"$served"; then
        echo 'An original publication is below the document root.' >&2
        exit 1
    fi
}

# The proxy caches what the site lets it cache. Approvals and purchases that
# end must take effect on the very next request.
proxy_never_serves_withdrawn_content() {
    expect 200 "$origin/wp-includes/css/buttons.css"
    expect 200 "$origin/wp-includes/css/buttons.css"
    grep -qi '^X-Cache-Status: HIT' "$work/headers" # Control: the cache works.
    local name
    for name in sample_text cover epub; do
        expect 200 "$(address "$name")"
        expect 200 "$(address "$name")"
        if grep -qi '^X-Cache-Status: HIT' "$work/headers"; then
            echo "The proxy cached $name." >&2
            exit 1
        fi
    done
    step withdraw
    expect 404 "$(address sample_text)"
    expect 404 "$(address cover)"
    step refund
    refused_download
}

selected=("$@")
failed=()
for name in ${selected[@]+"${selected[@]}"}; do
    if [[ " $(printf '%s\n' "${cells[@]}" | cut -d'|' -f1 | tr '\n' ' ')" != *" $name "* ]]; then
        echo "There is no host named $name." >&2
        exit 1
    fi
done
for cell in "${cells[@]}"; do
    IFS='|' read -r name server php wordpress database kind <<<"$cell"
    if ((${#selected[@]})) && [[ " ${selected[*]} " != *" $name "* ]]; then
        continue
    fi
    if ((${#selected[@]} == 0)) && [[ "$kind" == measure ]]; then
        continue
    fi
    printf '== %s: %s, PHP %s, WordPress %s, %s (%s)\n' "$name" "$server" "$php" "$wordpress" "$database" "$kind"
    zip=$plugin_zip
    if [[ "$kind" == info ]]; then
        zip=$(lifted_zip)
    fi
    # A subshell so one failing combination does not hide the others.
    set +e
    (
        set -Eeuo pipefail
        trap 'printf "Host check failed at line %s: %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR
        check_host "$server" "$php" "$wordpress" "$database" "$zip" "$kind"
    )
    result=$?
    set -e
    if ((result == 0)); then
        echo "PASS host $name"
    else
        echo "FAIL host $name ($kind)"
        docker logs --tail 20 "$prefix-web" >&2 2>/dev/null || true
        [[ "$kind" == info ]] || failed+=("$name")
    fi
    remove_containers
done

if ((${#failed[@]})); then
    printf 'Failed required hosts: %s\n' "${failed[*]}" >&2
    exit 1
fi
