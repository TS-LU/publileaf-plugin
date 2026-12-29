#!/usr/bin/env bash
# Focused HTTP regressions; the caller provides a running disposable site and generated fixtures.
set -Eeuo pipefail
site=${1:?Usage: wordpress-org-http.sh DISPOSABLE_WORDPRESS FIXTURES}
fixtures=${2:?}
wp_review() { "${PHP_BIN:-php}" "$(command -v wp)" --path="$site" "$@"; }
wp_review eval 'if (!defined("PUBLILEAF_INTEGRATION_TEST") || true !== PUBLILEAF_INTEGRATION_TEST || "local" !== wp_get_environment_type() || "127.0.0.1" !== wp_parse_url(home_url(), PHP_URL_HOST)) { WP_CLI::error("Use a disposable loopback test site."); }'
work=$(mktemp -d)
book=
cleanup() {
    if [[ -n "$book" ]]; then wp_review --user=admin_test eval "PubliLeaf\\Catalogue\\delete_book($book);" >/dev/null; fi
    rm -f -- "$site/wp-content/mu-plugins/publileaf-review-input.php"
    rm -rf -- "$work"
}
trap cleanup EXIT
cat > "$work/seed.php" <<'PHP'
<?php
use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;
$book = Catalogue\save_draft( 0, 'Fictional review HTTP' );
Import\with_edition_lock( $book, static function ( string $directory ) use ( $book ): void {
    $temporary = tempnam( $directory, 'publication-' );
    copy( getenv( 'PUBLILEAF_REVIEW_HTTP_FIXTURE' ), $temporary );
    Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
} );
$state = Assistant\read_state( $book );
Assistant\save_step( $book, 'details', $state['revision'], array( 'title' => 'Fictional review HTTP', 'author' => 'Invented author', 'summary' => '' ) );
Import\generate_sample( $book, $state['digest'], array( 1 ) );
$sample = Import\read_sample( $book, Import\edition( $book ) );
Catalogue\approve_sample( $book, $state['digest'], hash( 'sha256', Catalogue\sample_snapshot( $sample ) ) );
echo $book;
PHP
book=$(PUBLILEAF_REVIEW_HTTP_FIXTURE="$fixtures/reflowable.epub" wp_review --user=admin_test eval-file "$work/seed.php")
[[ "$book" =~ ^[0-9]+$ ]]
origin=$(wp_review option get home)
curl -fsS -c "$work/cookies" -o /dev/null "$origin/wp-login.php"
curl -fsS -b "$work/cookies" -c "$work/cookies" -o /dev/null --data-urlencode 'log=admin_test' --data-urlencode 'pwd=only-a-disposable-test' --data-urlencode 'testcookie=1' "$origin/wp-login.php"
# Probe the shared scalar boundary over actual HTTP (filter_input ignores CLI superglobals).
mkdir -p "$site/wp-content/mu-plugins"
cat > "$site/wp-content/mu-plugins/publileaf-review-input.php" <<'PHP'
<?php
add_action( 'init', static function (): void {
    if ( ! isset( $_GET['publileaf_scalar_probe'] ) ) { return; }
    if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() || ! current_user_can( 'manage_options' ) ) { exit; }
    $called = false;
    $value = PubliLeaf\request_string( INPUT_POST, 'single', static function ( string $value ) use ( &$called ): string {
        $called = true;
        return sanitize_textarea_field( $value );
    } );
    wp_send_json( array( 'value' => $value, 'called' => $called ) );
} );
PHP
for field in 'single[]=wrong' 'single[nested][]=wrong'; do
    curl -fsS -b "$work/cookies" --data-urlencode "$field" "$origin/?publileaf_scalar_probe=1" > "$work/scalar"
    python3 - "$work/scalar" <<'PYCODE'
import json,sys
assert json.load(open(sys.argv[1])) == {'value': None, 'called': False}
PYCODE
done
curl -fsS -b "$work/cookies" --data-urlencode $'single=<b>Fictional</b> title\nSecond line' "$origin/?publileaf_scalar_probe=1" > "$work/scalar"
python3 - "$work/scalar" <<'PYCODE'
import json,sys
assert json.load(open(sys.argv[1])) == {'value': 'Fictional title\nSecond line', 'called': True}
PYCODE
echo 'PASS scalar fields reject arrays before sanitizing and preserve textarea line breaks'

page="$origin/wp-admin/admin.php?page=publileaf&publileaf_book=$book&publileaf_step=sample"
curl -fsS -b "$work/cookies" "$page" > "$work/form"
nonce=$(sed -n 's/.*name="publileaf_nonce" value="\([a-z0-9]*\)".*/\1/p' "$work/form" | head -1)
digest=$(sed -n 's/.*name="publileaf_edition" value="\([a-f0-9]*\)".*/\1/p' "$work/form" | head -1)
[[ -n "$nonce" && -n "$digest" ]]
fields=(--data-urlencode 'publileaf_do=sample' --data-urlencode "publileaf_book=$book" --data-urlencode "publileaf_edition=$digest")
for position in 1 2 3 4 5 6; do fields+=(--data-urlencode "publileaf_sections[]=$position"); done
status=$(curl -sS -b "$work/cookies" -o "$work/body" -w '%{http_code}' "${fields[@]}" --data-urlencode 'publileaf_nonce=invalid' "$page")
[[ "$status" == 403 ]]
# Nonce sanitization is deliberately exercised, not just ordinary verification.
status=$(curl -sS -b "$work/cookies" -D "$work/headers" -o "$work/body" -w '%{http_code}' "${fields[@]}" --data-urlencode "publileaf_nonce= <b>$nonce</b> " "$page")
[[ "$status" == 303 ]]
grep -q '^Location: .*publileaf_step=publish' "$work/headers"
PUBLILEAF_REVIEW_HTTP_BOOK="$book" wp_review --user=admin_test eval '
$id = (int) getenv("PUBLILEAF_REVIEW_HTTP_BOOK");
$edition = PubliLeaf\Import\edition($id);
$sample = PubliLeaf\Import\read_sample($id, $edition);
if (array_keys($sample) !== range(1,6) || array_keys(PubliLeaf\Catalogue\approved_sample($id)) !== [1]) { WP_CLI::error("Full selection or frozen approval changed unexpectedly."); }
PubliLeaf\Catalogue\approve_sample($id, $edition["digest"], hash("sha256", PubliLeaf\Catalogue\sample_snapshot($sample)));
'
echo 'PASS HTTP rejects an invalid nonce, sanitizes a valid nonce, and saves the whole book without changing its prior approval'
curl -fsS -b "$work/cookies" "$origin/wp-admin/admin.php?page=publileaf&book=$book" > "$work/form"
listing_nonce=$(python3 - "$work/form" <<'PYCODE'
import pathlib,re,sys
html=pathlib.Path(sys.argv[1]).read_text()
form=next(part for part in html.split('</form>') if 'name="action" value="publileaf_save_listing"' in part)
print(re.findall(r'name="_wpnonce" value="([^"]+)"',form)[-1])
PYCODE
)
status=$(curl -sS -b "$work/cookies" -D "$work/headers" -o "$work/body" -w '%{http_code}' \
    --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$book" \
    --data-urlencode "_wpnonce=$listing_nonce" --data-urlencode 'listing_operation=approve' \
    --data-urlencode 'listing_title=<b>Fictional review HTTP</b>' --data-urlencode 'listing_author=Invented author' \
    --data-urlencode $'listing_summary=First line\nSecond line' --data-urlencode 'listing_retailer_name[]=Fictional shop' \
    --data-urlencode 'listing_retailer_url[]=https://example.invalid/book%20name?q=%C3%A9' "$origin/wp-admin/admin-post.php")
[[ "$status" == 303 ]]
grep -q '^Location: .*listing_status=approved' "$work/headers"
PUBLILEAF_REVIEW_HTTP_BOOK="$book" wp_review --user=admin_test eval '
$listing = PubliLeaf\Catalogue\public_listing((int) getenv("PUBLILEAF_REVIEW_HTTP_BOOK"));
if ($listing["title"] !== "Fictional review HTTP" || $listing["summary"] !== "First line\nSecond line" || $listing["retailers"][0]["url"] !== "https://example.invalid/book%20name?q=%C3%A9") { WP_CLI::error("Context-specific request sanitization damaged valid content."); }
'
echo 'PASS HTTP cleans title markup and preserves summary line breaks and URL percent encoding'
for bad in 'javascript:alert(1)' 'https://user:secret@example.invalid/' '//example.invalid/book' 'https://example.invalid/a b' 'https://example.invalid/a%20b c'; do
    status=$(curl -sS -b "$work/cookies" -D "$work/headers" -o "$work/body" -w '%{http_code}' \
        --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$book" \
        --data-urlencode "_wpnonce=$listing_nonce" --data-urlencode 'listing_operation=approve' \
        --data-urlencode 'listing_title=Fictional review HTTP' --data-urlencode 'listing_author=Invented author' \
        --data-urlencode $'listing_summary=First line\nSecond line' --data-urlencode 'listing_retailer_name[]=Fictional shop' \
        --data-urlencode "listing_retailer_url[]=$bad" "$origin/wp-admin/admin-post.php")
    [[ "$status" == 303 ]]
    grep -q '^Location: .*listing_status=invalid_details' "$work/headers"
done
echo 'PASS HTTP rejects unsafe, relative, credential-bearing and space-containing shop URLs'
curl -fsS -b "$work/cookies" "$origin/wp-admin/admin.php?page=publileaf&book=$book&listing_status=invalid_details" > "$work/form"
python3 - "$work/form" <<'PYCODE'
from html.parser import HTMLParser
import pathlib,sys
class Fields(HTMLParser):
    def handle_starttag(self,tag,attrs):
        data=dict(attrs)
        if tag=='input' and data.get('name')=='listing_retailer_url[]':
            values.append(data.get('value',''))
values=[]
Fields().feed(pathlib.Path(sys.argv[1]).read_text())
assert 'https://example.invalid/a%20b c' in values, values
assert 'publileaf-invalid-url' not in values
PYCODE
echo 'PASS an invalid shop address is returned to the user unchanged'



for mode in standalone inline overlay unavailable; do
    reader="$origin/?publileaf_sample=$book"
    expected=200
    if [[ "$mode" == unavailable ]]; then reader="$origin/?publileaf_sample=2147483647"; expected=404;
    elif [[ "$mode" != standalone ]]; then reader="$reader&view=$mode"; fi
    status=$(curl -sS -D "$work/headers" -o "$work/body" -w '%{http_code}' "$reader")
    [[ "$status" == "$expected" ]]
    python3 - "$work/headers" "$work/body" "$mode" <<'PY'
import base64, hashlib, pathlib, re, sys
headers=pathlib.Path(sys.argv[1]).read_text()
html=pathlib.Path(sys.argv[2]).read_text()
mode=sys.argv[3]
csp=re.search(r'^Content-Security-Policy: (.*)$',headers,re.I|re.M).group(1)
styles=re.findall(r'<style\b[^>]*>(.*?)</style\s*>',html,re.I|re.S)
assert styles and 'unsafe-inline' not in csp
for css in styles:
    digest=base64.b64encode(hashlib.sha256(css.replace('\r\n','\n').replace('\r','\n').encode()).digest()).decode()
    assert "'sha256-"+digest+"'" in csp
scripts=re.findall(r'<script\b[^>]*>',html,re.I)
assert len(scripts)==(1 if mode in ('standalone','overlay') else 0), (mode,scripts)
if scripts:
    assert 'reader.js' in scripts[0] and 'defer' in scripts[0]
if mode!='unavailable':
    assert len(re.findall(r'<section id="publileaf-section-',html))==(1 if mode=='inline' else 6)
print('PASS enqueued assets, strict CSP and approved selection over HTTP:',mode)
PY
done
