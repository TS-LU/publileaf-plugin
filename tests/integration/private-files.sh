# Private book files stay private for someone who manages the shop but not the book.
# Sourced by commerce.sh, which provides wp_site, json_value, download_status, origin, scratch,
# private and repo_dir.
private_step() {
    PUBLILEAF_PRIVATE_STEP="$1" PUBLILEAF_COMMERCE_FIXTURES="$scratch/fixtures" \
        wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/private-files.php"
}
private_step setup >"$scratch/private.json"
value() { json_value "$scratch/private.json" "$1"; }

for content in all publileaf_book publileaf_snippet product; do
    curl -fsS --max-time 60 -b "$(value cookie)" "$origin/wp-admin/export.php?download=true&content=$content" -o "$scratch/export.xml"
    grep -q '<wp:wxr_version>' "$scratch/export.xml"
    for secret in 'Unreleased Manuscript Heron' 'Unreleased template Heron' "$(value digest)" "$(value sold_digest)" "$private"; do
        if grep -Fq "$secret" "$scratch/export.xml"; then
            echo "The export of $content by a shop manager contains: $secret" >&2
            exit 1
        fi
    done
done
echo 'PASS a WordPress export by a shop manager holds no books, templates, checksums or private paths'

# The shop interface must answer a shop manager without the private location.
rest() {
    local expected=$1 auth=$2 method=$3 route=$4 status
    status=$(curl -sS --max-time 60 -u "$auth" -X "$method" -H 'Content-Type: application/json' ${5:+--data-binary "$5"} \
        -o "$scratch/rest.json" -w '%{http_code}' "$origin/?rest_route=$route")
    if [[ "$status" != "$expected" ]]; then
        printf 'Expected HTTP %s from %s %s, got %s.\n' "$expected" "$method" "$route" "$status" >&2
        head -c 600 "$scratch/rest.json" >&2
        exit 1
    fi
}
shown() {
    python3 -c 'import json,sys; print(sys.argv[2] in json.dumps(json.load(open(sys.argv[1]))).replace("\\/", "/"))' "$scratch/rest.json" "$1"
}
rest 200 "$(value admin)" GET "/wc/v3/products/$(value product)"
test "$(shown "$private")" = True
for route in "/wc/v3/products/$(value product)" "/wc/v2/products/$(value product)" "/wc/v1/products/$(value product)" \
    "/WC/v3/products/$(value product)" "/wC/v2/products/$(value product)" \
    /wc/v3/products "/wc/v3/customers/$(value customer)/downloads" /wc-analytics/reports/downloads; do
    rest 200 "$(value auth)" GET "$route"
    for secret in "$private" "$(value sold_digest)"; do
        if [[ "$(shown "$secret")" != False ]]; then
            echo "The answer of $route shows a shop manager: $secret" >&2
            exit 1
        fi
    done
done
private_step csv
private_step other-ways
echo 'PASS the shop interface and the product export hide private paths from a shop manager'

# A shop manager builds their own product on the unreleased file and buys it.
order_for() {
    rest 201 "$(value auth)" POST /wc/v3/orders "{\"set_paid\":true,\"billing\":{\"email\":\"synthetic-buyer@example.invalid\"},\"line_items\":[{\"product_id\":$1,\"quantity\":1}]}"
    json_value "$scratch/rest.json" id
}
link_of() { PUBLILEAF_PRIVATE_ORDER="$1" private_step link; }
refused() {
    local label=$1 product=$2 url=$3 status
    status=$(curl -sS --max-time 60 -o "$scratch/body" -w '%{http_code}' "$url")
    if [[ "$status" != 404 ]] || cmp -s "$scratch/fixtures/comic.cbz" "$scratch/body"; then
        echo "A product $label delivered a private file (HTTP $status)." >&2
        exit 1
    fi
    if [[ "$(PUBLILEAF_PRIVATE_PRODUCT="$product" private_step purchasable)" != no ]]; then
        echo "A product $label can be bought." >&2
        exit 1
    fi
}
file=$(value path)
uuid=3f2b8c1e-5d4a-4f6b-9a7c-1e2d3c4b5a69
base="\"name\":\"Synthetic copy\",\"type\":\"simple\",\"virtual\":true,\"downloadable\":true,\"regular_price\":\"0\",\"status\":\"publish\",\"downloads\":[{\"id\":\"$uuid\",\"name\":\"x\",\"file\":\"$file\"}]"
release="{\"key\":\"_publileaf_release\",\"value\":{\"book\":$(value book),\"filename\":\"x\",\"files\":{\"$uuid\":{\"format\":\"cbz\",\"digest\":\"$(value digest)\"}}}}"
rest 201 "$(value auth)" POST /wc/v3/products "{$base}"
plain=$(json_value "$scratch/rest.json" id)
plain_link=$(link_of "$(order_for "$plain")")
refused 'without a release record' "$plain" "$plain_link"
rest 201 "$(value auth)" POST /wc/v3/products "{$base,\"meta_data\":[$release,{\"key\":\"_publileaf_release_book\",\"value\":$(value book)},{\"key\":\"_publileaf_release_digest\",\"value\":\"$(value digest)\"}]}"
forged=$(json_value "$scratch/rest.json" id)
forged_link=$(link_of "$(order_for "$forged")")
refused 'with a forged release record' "$forged" "$forged_link"
PUBLILEAF_PRIVATE_PRODUCT="$forged" private_step forge-proof
refused 'with a forged proof on the book' "$forged" "$forged_link"
private_step spellings
echo 'PASS a product a shop manager built on a private file neither sells nor delivers it'

# Sales made with PubliLeaf keep working, also for a copy made in the shop.
download_status 200 "$(link_of "$(value order)")"
cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
rest 200 "$(value auth)" POST "/wc/v3/products/$(value product)/duplicate"
copy=$(json_value "$scratch/rest.json" id)
# Putting it on sale takes the right to publish books, which a shop manager does not have.
rest 200 "$(value auth)" PUT "/wc/v3/products/$copy" '{"status":"publish"}'
test "$(json_value "$scratch/rest.json" status)" = draft
wp_site --user=setup_admin post update "$copy" --post_status=publish --quiet
test "$(PUBLILEAF_PRIVATE_PRODUCT="$copy" private_step purchasable)" = yes
copy_order=$(order_for "$copy")
download_status 200 "$(link_of "$copy_order")"
cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
echo 'PASS a copy of a book product sells and delivers the same files'

private_step before-update
download_status 200 "$(link_of "$(value order)")"
cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
test "$(PUBLILEAF_PRIVATE_PRODUCT="$copy" private_step purchasable)" = yes
refused 'without a release record, after an update' "$plain" "$plain_link"
refused 'with a forged release record, after an update' "$forged" "$forged_link"
echo 'PASS sales from before the update keep working; products built by hand stay refused'

# The first requests after the update arrive together. Each proof they leave has to count.
mu="$site/wp-content/mu-plugins"
mkdir -p "$mu"
cat >"$mu/publileaf-test-together.php" <<'PHP'
<?php
// Holds the processes of one round until all of them have loaded WordPress, and then draws out
// their writes, so that they overlap however fast the machine is.
add_action(
    'init',
    static function (): void {
        $start = (float) getenv( 'PUBLILEAF_TEST_START' );
        if ( $start > microtime( true ) ) {
            time_sleep_until( $start );
        }
    },
    4
);
add_filter(
    'query',
    static function ( string $query ): string {
        if ( getenv( 'PUBLILEAF_TEST_START' ) && str_starts_with( $query, 'INSERT' ) && str_contains( $query, 'publileaf_sale_key' ) ) {
            usleep( random_int( 0, 200000 ) );
        }
        return $query;
    }
);
add_filter(
    'update_post_metadata',
    static function ( $check, $post, $key ) {
        if ( getenv( 'PUBLILEAF_TEST_START' ) && str_starts_with( (string) $key, '_publileaf_sale_' ) ) {
            usleep( random_int( 0, 1000000 ) );
        }
        return $check;
    },
    10,
    3
);
PHP
for round in 1 2 3 4; do
    private_step fresh-update
    start=$(python3 -c 'import time; print(time.time() + 6)')
    requests=()
    for request in 1 2 3 4 5 6 7 8; do
        PUBLILEAF_TEST_START=$start wp_site eval 'echo "";' &
        requests+=("$!")
    done
    for request in "${requests[@]}"; do
        wait "$request"
    done
    if [[ "$(PUBLILEAF_PRIVATE_PRODUCT="$copy" private_step recorded)" != yes ]]; then
        echo "Requests that arrived together left a sale without a valid proof (round $round)." >&2
        exit 1
    fi
done
rm -f -- "$mu/publileaf-test-together.php"
download_status 200 "$(link_of "$(value order)")"
echo 'PASS requests that overlap after the update leave every proof valid'

# A book that left the catalogue and was archived keeps its buyers.
PUBLILEAF_PRIVATE_PRODUCT="$copy" private_step archive
private_step before-update
download_status 200 "$(link_of "$(value order)")"
cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
echo 'PASS buyers of an archived book keep their download after the update'

# A product put on sale in the shop's own editor left nothing on the book. Once the book is out
# of the catalogue, the update cannot tell that it was sold, and an administrator has to.
private_step forget-current
private_step before-update
download_status 404 "$(link_of "$(value order)")"
# What record-sale --list says about one product, or nothing.
listed() {
    wp_site publileaf record-sale --list >"$scratch/record.list"
    python3 -c 'import json,sys
for line in open(sys.argv[1]):
    if line.startswith("{") and json.loads(line)["product"] == int(sys.argv[2]):
        row = json.loads(line)
        print(row["result"], row["orders"])' "$scratch/record.list" "$1"
}
test "$(listed "$(value product)")" = 'would_record 1'
test "$(listed "$forged")" = 'creator_cannot_sell 1'
test "$(listed "$copy")" = 'creator_cannot_sell 1'
test "$(listed "$plain")" = ''
wp_site publileaf record-sale "$(value product)" --dry-run >"$scratch/record.json"
test "$(json_value "$scratch/record.json" result)" = would_record
download_status 404 "$(link_of "$(value order)")"
# A negated flag means what it says.
wp_site publileaf record-sale "$(value product)" --no-list --dry-run >"$scratch/record.json"
test "$(json_value "$scratch/record.json" result)" = would_record
wp_site publileaf record-sale "$(value product)" --no-dry-run >"$scratch/record.json"
test "$(json_value "$scratch/record.json" result)" = recorded
download_status 200 "$(link_of "$(value order)")"
cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
# The copy made in the shop sells only files that a recorded product sells now.
test "$(listed "$(value product)")" = ''
test "$(listed "$copy")" = 'would_record 1'
wp_site publileaf record-sale "$copy" >"$scratch/record.json"
test "$(json_value "$scratch/record.json" result)" = recorded
download_status 200 "$(link_of "$copy_order")"
cmp "$scratch/fixtures/reflowable.epub" "$scratch/body"
for refusal in "$plain not_a_book_product" "$forged creator_cannot_sell"; do
    read -r product reason <<<"$refusal"
    if wp_site publileaf record-sale "$product" >"$scratch/record.json" 2>"$scratch/record.err"; then
        echo "record-sale accepted a product that a shop manager built: $product." >&2
        exit 1
    fi
    grep -q "$reason" "$scratch/record.err"
done
refused 'built by hand, after recording another one' "$forged" "$forged_link"
echo 'PASS an administrator can record a missed sale; products built by hand stay refused'

wp_site publileaf record-sale "$(value product)" --made-after-update --dry-run >"$scratch/record.json"
test "$(json_value "$scratch/record.json" result)" = already_recorded
PUBLILEAF_PRIVATE_PRODUCT="$forged" private_step record-by-hand
echo 'PASS record-sale shows the files, refuses changed and later products and needs the signing key'

later="$(private_step later-product)"
if wp_site publileaf record-sale "$later" --no-made-after-update --dry-run >"$scratch/record.json" 2>"$scratch/record.err"; then
    echo 'record-sale --no-made-after-update lets a later product through.' >&2
    exit 1
fi
grep -q made_after_update "$scratch/record.err"
wp_site publileaf record-sale "$later" --made-after-update --dry-run >"$scratch/record.json" 2>"$scratch/record.err"
test "$(json_value "$scratch/record.json" result)" = would_record
if ! grep -qE '^Warning: .*(catalogue|Katalog)' "$scratch/record.err"; then
    echo 'record-sale does not warn about a file without an approval note.' >&2
    exit 1
fi
# A file noted at an approval brings no warning.
wp_site post meta update "$(value sold)" _publileaf_reviewed_files "[\"epub:$(value sold_digest)\"]" --format=json >/dev/null
wp_site publileaf record-sale "$later" --made-after-update --dry-run >"$scratch/record.json" 2>"$scratch/record.err"
if grep -q '^Warning:' "$scratch/record.err"; then
    echo 'record-sale warns about an approved file.' >&2
    exit 1
fi
wp_site post meta delete "$(value sold)" _publileaf_reviewed_files >/dev/null
wp_site post delete "$later" --force >/dev/null
echo 'PASS a later product is recorded only on request, with a warning for a file nobody approved'

private_step key-race
echo 'PASS a signing key that another request wrote is kept'
