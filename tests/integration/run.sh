#!/usr/bin/env bash
# Verify the packaged plugin on a freshly installed disposable local WordPress site.
set -Eeuo pipefail
trap 'printf "Integration check failed at %s:%s\n" "${BASH_SOURCE[0]}" "$LINENO" >&2' ERR

site=${1:?Usage: tests/integration/run.sh <disposable-wordpress-directory> [build-output-directory]}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }

wp_site eval '
if (!defined("PUBLILEAF_INTEGRATION_TEST") || true !== PUBLILEAF_INTEGRATION_TEST
    || "local" !== wp_get_environment_type() || "127.0.0.1" !== wp_parse_url(home_url(), PHP_URL_HOST)) {
    WP_CLI::error("Use a fresh, disposable local WordPress site.");
}
'
origin=$(wp_site option get home)
port=$(wp_site eval 'echo wp_parse_url(home_url(), PHP_URL_PORT);')
if [[ ! "$port" =~ ^[0-9]+$ ]] || [[ "$origin" != "http://127.0.0.1:$port" ]]; then
    echo "Expected a loopback HTTP URL with an explicit port." >&2
    exit 1
fi

work=$(mktemp -d)
server_pid=
configured_for_test=false
configured_for_pdf_test=false
cleanup() {
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
    fi
    if [[ "$configured_for_test" == true ]]; then
        wp_site config delete PUBLILEAF_VERIFIED_DIR >/dev/null 2>&1 || true
        wp_site config delete PUBLILEAF_PRIVATE_DIR >/dev/null 2>&1 || true
    fi
    if [[ "$configured_for_pdf_test" == true ]]; then
        wp_site config delete PUBLILEAF_PDF_TOOLS_DIR >/dev/null 2>&1 || true
    fi
    rm -f -- "$site/wp-content/mu-plugins/publileaf-test-time.php" "$site/wp-content/mu-plugins/publileaf-test-short-export" \
        "$site/wp-content/mu-plugins/publileaf-test-buffered"
    rm -f -- "${guard:-}" "${record:-}"
    rm -r -- "$work"
}
trap cleanup EXIT

archive=$("$repo_dir/bin/build.sh" "${2:-$work}")
# Records every outbound request that PubliLeaf code starts. Checked after the installation and at the end of this file.
guard="$site/wp-content/mu-plugins/publileaf-test-outbound.php"
record="$site/wp-content/publileaf-test-outbound.log"
mkdir -p "$site/wp-content/mu-plugins"
cp "$repo_dir/tests/integration/outbound-guard.php" "$guard"
: >"$record"
wp_site plugin install "$archive" --activate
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
wp_site eval-file "$repo_dir/tests/integration/foundation.php"
python3 "$repo_dir/tests/fixtures/generate-epubs.py" "$work/fixtures"
PUBLILEAF_REVIEW_FIXTURES="$work/fixtures" wp_site eval-file "$repo_dir/tests/integration/wordpress-org-review.php"
PUBLILEAF_NAMES_FIXTURE="$work/fixtures/reflowable.epub" wp_site eval-file "$repo_dir/tests/integration/section-names.php"
"$repo_dir/tests/integration/inspect-epubs.sh" "$site" "$work/fixtures"
draft=$(wp_site option get publileaf_test_draft)
other=$(wp_site option get publileaf_test_other)

"$repo_dir/tests/integration/setup-folder.sh" "$site"

mkdir -m 700 "$work/private"
private=$(php -r 'echo realpath($argv[1]);' "$work/private")
configured_for_test=true
wp_site config set PUBLILEAF_PRIVATE_DIR "$private"
wp_site config set PUBLILEAF_VERIFIED_DIR "$private"
wp_site eval 'echo PubliLeaf\Admin\setup_request_text(array(), "Warning");' | grep -Fq "$private"
if [[ -n "${PUBLILEAF_PDF_TEST_TOOLS:-}" ]]; then
    wp_site config set PUBLILEAF_PDF_TOOLS_DIR "$PUBLILEAF_PDF_TEST_TOOLS"
    configured_for_pdf_test=true
fi

if curl -s -o /dev/null --max-time 1 "$origin/"; then
    echo "The test HTTP port is already in use." >&2
    exit 1
fi
php -d log_errors=1 -d error_log= -S "127.0.0.1:$port" -t "$site" >"$work/http.log" 2>&1 &
server_pid=$!
wp_site --user=reader_one eval-file "$repo_dir/tests/integration/kept-files.php"
wp_site eval-file "$repo_dir/tests/integration/file-checksum.php"
wp_site eval-file "$repo_dir/tests/integration/reader-policy.php"
wp_site eval-file "$repo_dir/tests/integration/epub-figure-budget.php"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/sample-index.php"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/staged-cbz-sample.php"
if ! curl -fsS --retry 5 --retry-connrefused --retry-delay 1 "$origin/wp-login.php" > /dev/null 2>"$work/start-error"; then
    cat "$work/start-error" "$work/http.log" >&2
    exit 1
fi
"$repo_dir/tests/integration/large-comic.sh" "$site"

login() {
    local username=$1 jar=$2
    curl -fsS -c "$jar" "$origin/wp-login.php" > /dev/null
    curl -fsS -b "$jar" -c "$jar" -o /dev/null \
        --data-urlencode "log=$username" --data-urlencode 'pwd=only-a-disposable-test' \
        --data-urlencode 'testcookie=1' "$origin/wp-login.php"
}
assert_status() {
    local expected=$1
    shift
    local actual
    actual=$(curl -sS -D "$work/headers" -o "$work/body" -w '%{http_code}' "$@")
    if [[ "$actual" != "$expected" ]]; then
        printf 'Expected HTTP %s, received %s for %s\n' "$expected" "$actual" "${*: -1}" >&2
        exit 1
    fi
}

# The picture a browser kept is confirmed, without sending it again. curl leaves an old file alone when nothing comes.
assert_unchanged() {
    : >"$work/body"
    assert_status 304 -H "If-None-Match: $1" "$2"
    test ! -s "$work/body"
}

assert_absent() {
    if grep -Fq "$1" "$work/body"; then
        printf 'Unexpected response content: %s\n' "$1" >&2
        exit 1
    fi
}

library="$origin/wp-admin/admin.php?page=publileaf"
assert_status 404 "$origin/?post_type=publileaf_book&p=$draft"
assert_status 302 "$library"
echo 'PASS anonymous HTTP access cannot load the book or the library'
"$repo_dir/tests/integration/wordpress-org-http.sh" "$site" "$work/fixtures"

login reader_one "$work/creator.cookies"
assert_status 200 -b "$work/creator.cookies" "$library"
grep -q 'Meine Bücher' "$work/body"
grep -q 'Fictional first book' "$work/body"
if grep -q 'Fictional second book' "$work/body"; then
    echo 'Library displayed a draft owned by another user.' >&2
    exit 1
fi
nonce=$(sed -n 's/.*name="_wpnonce" value="\([^"]*\)".*/\1/p' "$work/body" | head -n 1)
test -n "$nonce"
grep -q 'class="wrap publileaf-books"' "$work/body"
grep -Fq 'Noch nicht online' "$work/body"
grep -Fq 'Es fehlen: Datei, Angaben, Leseprobe, Veröffentlichen' "$work/body"
grep -Fq '>Datei wählen<' "$work/body"
grep -Fq 'Entwurf ohne Datei anlegen' "$work/body"
test "$(grep -o '>Buch hinzufügen</a>' "$work/body" | wc -l)" = 1
grep -q 'src/Admin/library.css' "$work/body"
assert_status 200 -b "$work/creator.cookies" "$library&show=online"
assert_absent 'Fictional first book'
grep -Fq 'Hier ist noch kein Buch.' "$work/body"
echo 'PASS creator library shows state, next step and one way to add a book'

save="$origin/wp-admin/admin-post.php"
# Search by title, then put the book away and bring it back.
assert_status 200 -b "$work/creator.cookies" "$library&find=FIRST+fictional"
grep -q 'Fictional first book' "$work/body"
assert_status 200 -b "$work/creator.cookies" "$library&find=second"
assert_absent 'Fictional second book'
grep -Fq 'Kein Buch passt zu dieser Suche.' "$work/body"
assert_status 200 -b "$work/creator.cookies" "$library"
own=$(sed -n 's/.*name="book_id" value="\([0-9]*\)".*/\1/p' "$work/body" | head -n 1)
archive_nonce=$(grep -A5 "name=\"book_id\" value=\"$own\"" "$work/body" | sed -n 's/.*name="archive_nonce" value="\([^"]*\)".*/\1/p' | head -n 1)
test -n "$own" && test -n "$archive_nonce"
assert_status 403 -b "$work/creator.cookies" --data-urlencode 'action=publileaf_archive_book' --data-urlencode "book_id=$own" --data-urlencode 'archive_nonce=wrong' "$save"
assert_status 302 -b "$work/creator.cookies" --data-urlencode 'action=publileaf_archive_book' --data-urlencode "book_id=$own" --data-urlencode "archive_nonce=$archive_nonce" "$save"
assert_status 200 -b "$work/creator.cookies" "$library"
assert_absent 'Fictional first book'
assert_absent 'Dein erstes Buch'
assert_status 200 -b "$work/creator.cookies" "$library&archived=$own"
grep -Fq '„Fictional first book“ ist archiviert' "$work/body"
assert_status 200 -b "$work/creator.cookies" "$library&show=archived&find=first"
grep -q 'Fictional first book' "$work/body"
grep -Fq 'Zurückholen' "$work/body"
assert_status 302 -b "$work/creator.cookies" --data-urlencode 'action=publileaf_archive_book' --data-urlencode "book_id=$own" --data-urlencode "archive_nonce=$archive_nonce" --data-urlencode 'restore=1' "$save"
assert_status 200 -b "$work/creator.cookies" "$library"
grep -q 'Fictional first book' "$work/body"
echo 'PASS library search by title, and archiving that can be undone'
PUBLILEAF_OWN="$own" PUBLILEAF_OTHER="$other" wp_site eval '
wp_set_current_user(get_user_by("login", "reader_one")->ID);
$mine = (int) getenv("PUBLILEAF_OWN");
$other = (int) getenv("PUBLILEAF_OTHER");
$expect = static function (bool $ok, string $what): void { if (!$ok) { WP_CLI::error($what); } };
$expect("forbidden" === PubliLeaf\Catalogue\archive_book($other), "archived the book of another creator");
foreach (array(PubliLeaf\Catalogue\PUBLIC_LISTING_META, PubliLeaf\Catalogue\PUBLIC_COVER_META, PubliLeaf\Catalogue\PUBLIC_SAMPLE_META) as $key) {
    update_post_meta($mine, $key, array("test" => 1));
    $expect("public" === PubliLeaf\Catalogue\archive_book($mine), "archived a public book: $key");
    delete_post_meta($mine, $key);
    $expect("" === PubliLeaf\Catalogue\archive_book($mine), "could not archive");
    update_post_meta($mine, $key, array("test" => 2));
    $expect(!metadata_exists("post", $mine, PubliLeaf\Catalogue\ARCHIVED_META), "publishing did not restore: $key");
    delete_post_meta($mine, $key);
}
$expect("" === PubliLeaf\Catalogue\archive_book($mine), "could not archive again");
update_post_meta($mine, PubliLeaf\Assistant\PROGRESS_META, array("details" => array("title" => "Fictional first book", "author" => "Fictional Searchable Writer")));
$expect(!metadata_exists("post", $mine, PubliLeaf\Catalogue\ARCHIVED_META), "saved work did not restore");
$expect(array($mine) === PubliLeaf\Catalogue\matching_books(array($mine, $other), "searchable writer"), "search by author");
delete_post_meta($mine, PubliLeaf\Assistant\PROGRESS_META);
'
echo 'PASS only own books that nobody can see are archived, and work on them brings them back'

assert_status 403 -b "$work/creator.cookies" "$library&book=$other"
assert_status 403 -b "$work/creator.cookies" "${library}-hosting"
assert_status 403 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_save_book' --data-urlencode "book_id=$other" \
    --data-urlencode "_wpnonce=$nonce" --data-urlencode 'title=Rejected request' "$save"
assert_status 303 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_save_book' --data-urlencode 'book_id=0' \
    --data-urlencode "_wpnonce=$nonce" --data-urlencode 'title=Fictional "quoted" <i>markup</i> & escaping' "$save"
assert_status 200 -b "$work/creator.cookies" "$library"
grep -Fq 'Fictional &quot;quoted&quot; markup &amp; escaping' "$work/body"
assert_absent '&amp;amp;'
assert_absent '<i>markup'
extra=$(wp_site eval 'wp_set_current_user(get_user_by("login","reader_one")->ID); $ids=[]; for ($i=0; $i<21; $i++) { $ids[]=PubliLeaf\Catalogue\save_draft(0, "Paging fixture $i"); } echo implode(" ", $ids);')
assert_status 200 -b "$work/creator.cookies" "$library&show=offline"
grep -Eq 'show=offline(&#0?38;|&amp;|&)paged=2' "$work/body"
# shellcheck disable=SC2086 # One argument per post ID.
wp_site post delete $extra --force --quiet
echo 'PASS library escapes titles and keeps the filter while paging'
assert_status 303 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_save_book' --data-urlencode 'book_id=0' \
    --data-urlencode "_wpnonce=$nonce" --data-urlencode 'title=Fictional web draft' "$save"
assert_status 200 -b "$work/creator.cookies" "$library"
grep -q 'Fictional web draft' "$work/body"
assert_status 200 -b "$work/creator.cookies" "$library&book=$draft"
grep -q 'Buchentwurf bearbeiten' "$work/body"
edit_nonce=$(sed -n 's/.*name="_wpnonce" value="\([^"]*\)".*/\1/p' "$work/body" | head -n 1)
test -n "$edit_nonce"
assert_status 303 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_save_book' --data-urlencode "book_id=$draft" \
    --data-urlencode "_wpnonce=$edit_nonce" --data-urlencode 'title=Fictional revised title' "$save"
assert_status 200 -b "$work/creator.cookies" "$library&book=$draft"
grep -q 'Fictional revised title' "$work/body"
echo 'PASS creator HTTP workflow creates and edits drafts with object and nonce checks'

wp_site user meta update reader_one locale fr_FR --quiet
assert_status 200 -b "$work/creator.cookies" "$library&book=$draft"
grep -Fq 'Modifier le brouillon du livre' "$work/body"
grep -Fq 'Fictional revised title' "$work/body"
wp_site user meta delete reader_one locale --quiet
assert_status 200 -b "$work/creator.cookies" "$library&book=$draft"
grep -Fq 'Buchentwurf bearbeiten' "$work/body"
grep -Fq 'Fictional revised title' "$work/body"
echo 'PASS changing the creator language switches draft labels and preserves the same book'

reader_one_id=$(wp_site user get reader_one --field=ID)
wp_site eval "update_user_option($reader_one_id, 'publileaf_interface_language', 'lb_LU');"
assert_status 200 -b "$work/creator.cookies" "$library&book=$draft"
grep -Fq 'Buchentworf beaarbechten' "$work/body"
grep -Fq 'Fictional revised title' "$work/body"
perl -0777 -ne 'exit !/<html\b[^>]*\blang="de(?:-DE)?"/i' "$work/body"
wp_site eval "delete_user_option($reader_one_id, 'publileaf_interface_language');"
echo 'PASS Luxembourgish profile preference changes only PubliLeaf draft labels'

login admin_test "$work/admin.cookies"
assert_status 200 -b "$work/admin.cookies" "${library}-hosting"
grep -q 'Privater Speicher' "$work/body"
grep -q 'data-publileaf-check="storage" data-state="ready"' "$work/body"
grep -q 'Die Originaldateien deiner Bücher werden privat gespeichert' "$work/body"
grep -q 'PubliLeaf schlägt nichts auf.' "$work/body"
echo 'PASS administrator sees a ready setup in German'
assert_status 200 -b "$work/creator.cookies" "${library}&publileaf_step=upload"
grep -q 'aria-current="page">Neues Buch<' "$work/body"
# Narrow screens show the steps as bare segments; their names must stay for screen readers.
grep -q 'pla-step-spoken">Datei<' "$work/body"
assert_status 200 -b "$work/creator.cookies" "${library}-help"
grep -q '<h1>Hilfe</h1>' "$work/body"
echo 'PASS creator finds the new book screen and the help page in the menu'
assert_status 403 -b "$work/creator.cookies" --data-urlencode 'action=publileaf_create_catalogue_page' "$save"
assert_status 403 -b "$work/admin.cookies" --data-urlencode 'action=publileaf_create_catalogue_page' "$save"
assert_status 200 -b "$work/admin.cookies" "${library}-help"
page_nonce=$(sed -n 's/.*name="_wpnonce" value="\([a-f0-9]*\)".*/\1/p' "$work/body" | head -n 1)
assert_status 303 -b "$work/admin.cookies" --data-urlencode 'action=publileaf_create_catalogue_page' --data-urlencode "_wpnonce=$page_nonce" "$save"
page_id=$(sed -n 's/^Location: .*post\.php?post=\([0-9]*\)&action=edit.*/\1/ip' "$work/headers")
test -n "$page_id"
test "$(wp_site post get "$page_id" --field=post_status)" = draft
wp_site post delete "$page_id" --force --quiet
echo 'PASS one click prepares a draft page for the books, and only with a valid token'
assert_status 403 -b "$work/creator.cookies" --data-urlencode 'action=publileaf_hide_setup_hint' "$save"
echo 'PASS hiding the setup hint needs a valid request token'
wp_site eval "update_user_option($reader_one_id, 'publileaf_setup_hint_hidden', '1');"
assert_status 200 -b "$work/creator.cookies" "$library"
test -z "$(wp_site eval "echo get_user_option('publileaf_setup_hint_hidden', $reader_one_id);")"
echo 'PASS a hidden setup hint is forgotten once storage works, so a later failure shows it again'

assert_status 403 -b "$work/creator.cookies" --data-urlencode 'action=publileaf_support_report' "$save"
assert_status 403 -b "$work/admin.cookies" --data-urlencode 'action=publileaf_support_report' "$save"
assert_status 200 -b "$work/admin.cookies" "$origin/wp-admin/admin.php?page=publileaf-hosting"
report_nonce=$(php -r '$html = file_get_contents($argv[1]); preg_match("/value=\"publileaf_support_report\">\\s*<input type=\"hidden\" id=\"_wpnonce\" name=\"_wpnonce\" value=\"([a-z0-9]+)/", $html, $m); echo $m[1] ?? "";' "$work/body")
[[ -n "$report_nonce" ]]
assert_status 200 -b "$work/admin.cookies" --data-urlencode 'action=publileaf_support_report' --data-urlencode "_wpnonce=$report_nonce" "$save"
grep -q '^PubliLeaf support report$' "$work/body"
grep -q '^private storage: ready$' "$work/body"
# Neither a folder, an address, a user nor a book title.
if grep -qiE '/|@|admin_test|reader_one|Fictional|only-a-disposable-test' "$work/body"; then
    echo 'FAIL the support report gives something away' >&2
    exit 1
fi
echo 'PASS the support report is for site managers and contains no paths, users or titles'


draft_url="$library&book=$draft"
assert_status 200 -b "$work/creator.cookies" "$draft_url"
nonce_for_action() {
    awk -v action="value=\"$1\"" '
        index($0, action) { in_form=1 }
        in_form && /name="_wpnonce"/ {
            sub(/^.*name="_wpnonce" value="/, "")
            sub(/".*$/, "")
            print
            exit
        }' "$work/body"
}
import_fixture() {
    local nonce
    assert_status 200 -b "$work/creator.cookies" "$draft_url"
    nonce=$(nonce_for_action publileaf_import_epub)
    test -n "$nonce"
    assert_status 303 -b "$work/creator.cookies" \
        -F 'action=publileaf_import_epub' -F "book_id=$draft" \
        -F "_wpnonce=$nonce" -F "epub=@$work/fixtures/$1.${2:-epub}" "$save"
}
generate_sample() {
    local units=${1:-1-2} expected=${2:-sample_saved} nonce edition
    assert_status 200 -b "$work/creator.cookies" "$draft_url"
    nonce=$(nonce_for_action publileaf_make_sample)
    edition=$(sed -n 's/.*name="edition" value="\([a-f0-9]*\)".*/\1/p' "$work/body")
    test -n "$nonce"
    test -n "$edition"
    assert_status 303 -b "$work/creator.cookies" \
        --data-urlencode 'action=publileaf_make_sample' --data-urlencode "book_id=$draft" \
        --data-urlencode "_wpnonce=$nonce" --data-urlencode "edition=$edition" \
        --data-urlencode "units=$units" "$save"
    if ! grep -qi "^Location: .*epub_status=$expected" "$work/headers"; then
        grep -i '^Location:' "$work/headers" >&2
        exit 1
    fi
}

import_fixture reflowable
# A form sent after the session has ended leads to the sign-in page, and back to where it came from.
for action in save_book save_listing save_cover import_epub take_offline shop_import shop_unlink; do
    read -r status target <<<"$(curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' -e "$origin/wp-admin/admin.php?page=publileaf" \
        --data "action=publileaf_$action" "$origin/wp-admin/admin-post.php")"
    test "$status" = 302
    [[ "$target" == "$origin/wp-login.php?redirect_to="*publileaf* ]]
done
# The one-page editor explains a file that is too large, also when PHP drops the whole request.
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'admin-post.php?action=publileaf_import_epub' "$work/body"
nonce=$(nonce_for_action publileaf_import_epub)
for setting in upload_max_filesize post_max_size; do
    limit=$(php -r '$v = trim(ini_get($argv[1])); echo (int) $v * array("" => 1, "K" => 1024, "M" => 1048576, "G" => 1073741824)[strtoupper(preg_replace("/[0-9]/", "", $v))];' "$setting")
    if (( limit > 0 && limit <= 134217728 )); then
        head -c $((limit + 1024)) /dev/zero > "$work/big.epub"
        assert_status 303 -b "$work/creator.cookies" -F 'action=publileaf_import_epub' -F "book_id=$draft" \
            -F "_wpnonce=$nonce" -F "epub=@$work/big.epub" "$save?action=publileaf_import_epub&book_id=$draft"
        grep -qi '^Location: .*epub_status=too_large' "$work/headers"
        rm "$work/big.epub"
    fi
done
assert_status 200 -b "$work/creator.cookies" "$draft_url&epub_status=too_large"
grep -Fq 'Diese Datei ist zu groß.' "$work/body"
echo 'PASS the one-page editor explains files that are too large'
generate_sample
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'Über den Beispielgarten' "$work/body"
grep -q 'SAMPLE_SECTION_03' "$work/body"
grep -q 'SAMPLE_SECTION_01' "$work/body"
if grep -q 'SAMPLE_SECTION_06' "$work/body"; then
    echo 'The private sample contained an omitted section.' >&2
    exit 1
fi

sample_url="$origin/?publileaf_sample=$draft"
# The address of earlier versions, which pages elsewhere may still name.
old_sample_url="$save?action=publileaf_read_sample&book_id=$draft"
inline_sample_url="$sample_url&view=inline"
assert_status 404 "$sample_url"
grep -q 'Diese Leseprobe ist nicht verfügbar.' "$work/body"
assert_status 404 "$inline_sample_url"
assert_status 404 "$old_sample_url"
assert_status 404 "$origin/?publileaf_sample=invalid"
assert_status 404 "$origin/?publileaf_sample[]=$draft"
assert_status 403 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_publish_sample' --data-urlencode "book_id=$draft" "$save"

sample_action() {
    local nonce edition revision
    assert_status 200 -b "$work/admin.cookies" "$draft_url"
    nonce=$(nonce_for_action publileaf_publish_sample)
    edition=$(sed -n 's/.*name="sample_edition" value="\([a-f0-9]*\)".*/\1/p' "$work/body")
    revision=$(sed -n 's/.*name="sample_revision" value="\([a-f0-9]*\)".*/\1/p' "$work/body")
    test -n "$nonce"
    assert_status 303 -b "$work/admin.cookies" \
        --data-urlencode 'action=publileaf_publish_sample' --data-urlencode "book_id=$draft" \
        --data-urlencode "_wpnonce=$nonce" --data-urlencode "sample_edition=$edition" \
        --data-urlencode "sample_revision=${2:-$revision}" --data-urlencode "sample_operation=$1" "$save"
}
sample_action approve invalid_snapshot
assert_status 404 "$sample_url"
sample_action approve
assert_status 404 "$sample_url&section=1&image=1"
assert_status 200 "$sample_url"
# The book's own language and direction, so that screen readers and right-to-left text work.
grep -q '<section id="publileaf-section-1" data-position="1">' "$work/body"
grep -q '<div lang="de" dir="auto">' "$work/body"
# A section whose text starts with its own name says it only once.
wp_site eval 'exit( "<p>x</p>" === PubliLeaf\Catalogue\without_repeated_heading( "<h3>Vor &amp; zurück</h3><p>x</p>", "Vor & zurück" ) && "<h3>Anderes</h3>" === PubliLeaf\Catalogue\without_repeated_heading( "<h3>Anderes</h3>", "Vorwort" ) ? 0 : 1 );'
# The heading comes from the book itself, so it carries the book's language.
grep -q '<h2 lang="de" dir="auto">Abschnitt ' "$work/body"
grep -q '<h3>Beispielabschnitt 03</h3><p>SAMPLE_SECTION_03' "$work/body"
grep -q 'image=1&#038;figure=0[^>]*alt="Erfundene Abbildung"' "$work/body"
grep -q 'SAMPLE_SECTION_01' "$work/body"
assert_absent 'SAMPLE_SECTION_06'
# F5: every section of a text sample is visibly marked.
test "$(grep -c 'class="publileaf-mark">Leseprobe<' "$work/body")" = 2
curl -fsSI "$sample_url" | grep -qi 'cache-control:.*no-store'
assert_absent 'wp-admin'
cp "$work/body" "$work/new-address.html"
assert_status 200 "$old_sample_url"
cmp "$work/new-address.html" "$work/body"
assert_status 200 "$sample_url"
grep -qi "content-security-policy:.*frame-ancestors 'none'" "$work/headers"
grep -qi "content-security-policy:.*script-src 'self'" "$work/headers"
grep -q 'id="publileaf-settings"[^>]*data-kind="text"[^>]*hidden' "$work/body"
grep -q 'Lesestelle auf diesem Gerät merken' "$work/body"
grep -q 'id="publileaf-section-1"' "$work/body"
# Without a public listing there is no book page to name or link.
grep -q '<title>Leseprobe</title>' "$work/body"
assert_absent 'Zurück zum Buch'
grep -q 'Ende der Leseprobe' "$work/body"
assert_absent 'id="publileaf-to-book"'
reader_script=$(sed -n 's/.*<script[^>]* src="\([^"]*reader\.js[^"]*\)".*/\1/p' "$work/body")
test -n "$reader_script"
assert_status 200 "$reader_script"
grep -q 'localStorage' "$work/body"
# The pictures of a text section, after the checks on the reader's own headers and body.
assert_status 200 "$sample_url&image=1&figure=0"
grep -qi '^Content-Type: image/jpeg' "$work/headers"
assert_status 404 "$sample_url&image=1&figure=1"
assert_status 404 "$sample_url&image=2&figure=0"
assert_status 200 "$inline_sample_url"
grep -qi "content-security-policy:.*frame-ancestors 'self'" "$work/headers"
grep -qi '^X-Frame-Options: SAMEORIGIN' "$work/headers"
test "$(grep -c 'class="publileaf-mark">Leseprobe<' "$work/body")" = 1
grep -qi '^Cache-Control:.*no-store' "$work/headers"
grep -q 'SAMPLE_SECTION_03' "$work/body"
if grep -qi 'script-src' "$work/headers" || grep -q '<script' "$work/body"; then
    echo 'The framed sample must stay free of scripts.' >&2
    exit 1
fi
grep -q 'rel="next".*section=2' "$work/body"
assert_absent 'SAMPLE_SECTION_01'
assert_absent 'SAMPLE_SECTION_06'
assert_status 200 "$inline_sample_url&section=2"
grep -q 'SAMPLE_SECTION_01' "$work/body"
grep -q 'rel="prev".*section=1' "$work/body"
assert_absent 'SAMPLE_SECTION_03'
assert_absent 'rel="next"'
assert_status 404 "$inline_sample_url&section=3"
assert_status 404 "$inline_sample_url&section=invalid"
assert_status 404 "$sample_url&image=1"
sample_page_id=$(wp_site post create --post_title='Synthetic sample link' --post_status=publish \
    --post_content="[publileaf_sample id=\"$draft\"]" --porcelain)
assert_status 200 "$origin/?p=$sample_page_id"
grep -q '/?publileaf_sample=' "$work/body"
assert_absent 'SAMPLE_SECTION_'
assert_absent 'publileaf-sample-frame'
inline_sample_page_id=$(wp_site post create --post_title='Synthetic inline sample' --post_status=publish \
    --post_content="[publileaf_sample book=\"$draft\" view=\"inline\" style=\"classic\"]" --porcelain)
inline_sample_page="$origin/?p=$inline_sample_page_id"
assert_status 200 "$inline_sample_page"
grep -q 'publileaf-sample-embed publileaf-style-classic' "$work/body"
grep -q 'class="publileaf-sample-frame".*view=inline.*loading="lazy" sandbox' "$work/body"
grep -q 'Leseprobe in der Vollansicht öffnen' "$work/body"
grep -qi '^Cache-Control:.*no-store' "$work/headers"
assert_absent 'SAMPLE_SECTION_'
assert_absent 'data:image/'

inline_block_page_id=$(wp_site post create --post_title='Synthetic inline sample block' --post_status=publish \
    --post_content="<!-- wp:publileaf/sample {\"bookId\":$draft,\"view\":\"inline\",\"preset\":\"modern\"} /-->" --porcelain)
assert_status 200 "$origin/?p=$inline_block_page_id"
grep -q 'publileaf-sample-embed publileaf-style-modern' "$work/body"
grep -q 'class="publileaf-sample-frame"' "$work/body"
assert_absent 'SAMPLE_SECTION_'

catalogue_id=$(wp_site post create --post_title='Synthetic catalogue' --post_status=publish \
    --post_content='[publileaf_catalogue]' --porcelain)
card_id=$(wp_site post create --post_title='Synthetic book card' --post_status=publish \
    --post_content="[publileaf_book id=\"$draft\"]" --porcelain)
catalogue_url="$origin/?p=$catalogue_id"
card_url="$origin/?p=$card_id"
assert_status 200 "$catalogue_url"
assert_absent 'Fictional revised title'
assert_absent 'Fictional second book'
assert_status 200 "$card_url"
assert_absent 'publileaf-book'
assert_status 403 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$draft" "$save"

listing_action() {
    local nonce
    assert_status 200 -b "$work/admin.cookies" "$draft_url"
    nonce=$(nonce_for_action publileaf_save_listing)
    test -n "$nonce"
    assert_status 303 -b "$work/admin.cookies" \
        --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$draft" \
        --data-urlencode "_wpnonce=$nonce" --data-urlencode "listing_operation=$1" \
        --data-urlencode 'listing_title=Freigegebener Testtitel' \
        --data-urlencode 'listing_author=Fiktive Autorin' \
        --data-urlencode 'listing_summary=Öffentlicher Kurztext' "$save"
}
book_page="$origin/?publileaf_book_page=$draft"
assert_status 404 "$book_page"
listing_action approve
assert_status 200 "$book_page"
grep -q '<title>Freigegebener Testtitel' "$work/body"
test "$(grep -c '<h1' "$work/body")" = 1
grep -q 'publileaf-view-detail' "$work/body"
grep -q "rel=\"canonical\" href=\"$origin/?publileaf_book_page=$draft\"" "$work/body"
grep -q 'Öffentlicher Kurztext' "$work/body"
grep -q '/?publileaf_sample=' "$work/body"
grep -qi '^Cache-Control:.*no-store' "$work/headers"
# The page has the theme's title style, and the sample can open over it.
grep -q '<h1 class="wp-block-post-title" dir="auto">Freigegebener Testtitel</h1>' "$work/body"
grep -q 'data-publileaf-sample="[^"]*Freigegebener Testtitel"' "$work/body"
grep -q '/lightbox\.js' "$work/body"
assert_absent 'Fictional revised title'
assert_absent 'SAMPLE_SECTION_'
assert_status 200 "$sample_url"
grep -q '<title>Freigegebener Testtitel – Leseprobe</title>' "$work/body"
grep -q '<h1 dir="auto">Freigegebener Testtitel</h1>' "$work/body"
# The title must not replace the visible sample mark.
grep -q '<p><strong>Leseprobe</strong></p>' "$work/body"
grep -q 'data-site="/" data-book=' "$work/body"
grep -q "href=\"$origin/?publileaf_book_page=$draft\">Zurück zum Buch</a>" "$work/body"
# The reader over a page: everything of the reader, framed by this site only, without a way out of it.
assert_status 200 "$sample_url&view=overlay"
grep -qi "content-security-policy:.*script-src 'self'; frame-ancestors 'self'" "$work/headers"
grep -qi '^X-Frame-Options: SAMEORIGIN' "$work/headers"
grep -q 'id="publileaf-settings"' "$work/body"
assert_absent 'Zurück zum Buch'
# After the last page the reader leads to the book.
grep -q "id=\"publileaf-to-book\" href=\"$origin/?publileaf_book_page=$draft\">Zum Buch</a>" "$work/body"
assert_status 200 "$inline_sample_url"
assert_absent 'Zurück zum Buch'
assert_absent 'publileaf-end'
grep -q '<p><strong>Leseprobe</strong></p>' "$work/body"
for hidden in "$other" 999999 invalid; do
    assert_status 404 "$origin/?publileaf_book_page=$hidden"
    assert_absent 'Freigegebener Testtitel'
    assert_absent 'Fictional second book'
done
assert_status 200 "$catalogue_url"
grep -q "href=\"$origin/?publileaf_book_page=$draft\"" "$work/body"
private_page=$(wp_site post create --post_type=page --post_title='Unpublished private heading' \
    --post_name=private-heading --post_status=private --comment_status=open --porcelain)
for mixed in "pagename=private-heading" "page_id=$private_page" "p=$private_page" "preview=true&page_id=$private_page"; do
    assert_status 200 "$book_page&$mixed"
    assert_absent 'Unpublished private heading'
done
assert_status 404 "$origin/?publileaf_book_page%5B%5D=$draft"
assert_absent 'Array to string'

detail_action() {
    local nonce
    assert_status 200 -b "$work/admin.cookies" "$draft_url"
    nonce=$(nonce_for_action publileaf_save_listing)
    test -n "$nonce"
    assert_status 303 -b "$work/admin.cookies" \
        --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$draft" \
        --data-urlencode "_wpnonce=$nonce" --data-urlencode 'listing_operation=approve' \
        --data-urlencode 'listing_title=Freigegebener Testtitel' --data-urlencode 'listing_author=Fiktive Autorin' \
        --data-urlencode 'listing_summary=Öffentlicher Kurztext' --data-urlencode "listing_isbn=$1" \
        --data-urlencode 'listing_series=Erfundene Reihe' --data-urlencode 'listing_volume=2' \
        --data-urlencode 'listing_language=de' --data-urlencode 'listing_categories=Roman, Garten, Roman' "$save"
}
detail_action '978-3-16-148410-1'
grep -qi '^Location: .*listing_status=invalid_isbn' "$work/headers"
assert_status 200 "$book_page"
assert_absent 'publileaf-book-details'
detail_action '978-3-16-148410-0'
grep -qi '^Location: .*listing_status=approved' "$work/headers"
assert_status 200 "$book_page"
for value in '<dd>9783161484100</dd>' '<dd>Erfundene Reihe, Band 2</dd>' '<dd>Deutsch</dd>' '<dd>Roman, Garten</dd>'; do
    grep -q "$value" "$work/body"
done
assert_status 200 "$catalogue_url"
assert_absent '9783161484100'
# Re-approval without detail fields, as the assistant does it, keeps the details.
listing_action approve
assert_status 200 "$book_page"
grep -q '<dd>9783161484100</dd>' "$work/body"
echo 'PASS optional book details are validated, shown on the book page only and survive re-approval'
assert_status 200 -b "$work/admin.cookies" "$draft_url"
old_nonce=$(nonce_for_action publileaf_save_listing)
old_public=$(grep -oE 'name="listing_public" value="[a-f0-9]{64}"' "$work/body" | grep -oE '[a-f0-9]{64}')
test -n "$old_public"
# Another publisher changes the ISBN after this form was shown.
detail_action '978-0-306-40615-7'
grep -qi '^Location: .*listing_status=approved' "$work/headers"
assert_status 303 -b "$work/admin.cookies" \
    --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$draft" \
    --data-urlencode "_wpnonce=$old_nonce" --data-urlencode 'listing_operation=approve' \
    --data-urlencode "listing_public=$old_public" --data-urlencode 'listing_title=Freigegebener Testtitel' \
    --data-urlencode 'listing_author=Fiktive Autorin' --data-urlencode 'listing_summary=Öffentlicher Kurztext' \
    --data-urlencode 'listing_isbn=9783161484100' "$save"
grep -qi '^Location: .*listing_status=stale' "$work/headers"
assert_status 200 "$book_page"
grep -q '<dd>9780306406157</dd>' "$work/body"
detail_action '978-3-16-148410-0'
grep -qi '^Location: .*listing_status=approved' "$work/headers"
echo 'PASS an older form does not overwrite a newer ISBN'
# Series "007" is not series "7", so this older form was not sent before.
wp_site eval "\$entry = PubliLeaf\\Catalogue\\public_listing($draft); \$entry['series'] = '7'; update_post_meta($draft, '_publileaf_public_listing', \$entry);"
assert_status 200 -b "$work/admin.cookies" "$draft_url"
assert_status 303 -b "$work/admin.cookies" \
    --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$draft" \
    --data-urlencode "_wpnonce=$(nonce_for_action publileaf_save_listing)" --data-urlencode 'listing_operation=approve' \
    --data-urlencode "listing_public=$old_public" --data-urlencode 'listing_title=Freigegebener Testtitel' \
    --data-urlencode 'listing_author=Fiktive Autorin' --data-urlencode 'listing_summary=Öffentlicher Kurztext' \
    --data-urlencode 'listing_isbn=9783161484100' --data-urlencode 'listing_series=007' \
    --data-urlencode 'listing_volume=2' --data-urlencode 'listing_language=de' \
    --data-urlencode 'listing_categories=Roman, Garten' "$save"
grep -qi '^Location: .*listing_status=stale' "$work/headers"
detail_action '978-3-16-148410-0'
grep -qi '^Location: .*listing_status=approved' "$work/headers"
echo 'PASS series that only look alike as numbers are told apart'
shop_action() {
    local nonce
    assert_status 200 -b "$work/admin.cookies" "$draft_url"
    nonce=$(nonce_for_action publileaf_save_listing)
    test -n "$nonce"
    assert_status 303 -b "$work/admin.cookies" \
        --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$draft" \
        --data-urlencode "_wpnonce=$nonce" --data-urlencode 'listing_operation=approve' \
        --data-urlencode 'listing_title=Freigegebener Testtitel' --data-urlencode 'listing_author=Fiktive Autorin' \
        --data-urlencode 'listing_summary=Öffentlicher Kurztext' \
        --data-urlencode 'listing_retailer_name[]=Erfundene Buchhandlung' --data-urlencode "listing_retailer_url[]=$1" \
        --data-urlencode 'listing_retailer_name[]=' --data-urlencode 'listing_retailer_url[]=https://www.example.org/buch' "$save"
}
for bad in 'javascript:alert(1)' 'https://user:secret@example.org/' '//example.org/buch' 'https://example.org/a b'; do
    shop_action "$bad"
    grep -qi '^Location: .*listing_status=invalid_details' "$work/headers"
done
assert_status 200 "$book_page"
assert_absent 'publileaf-book-retailers'
shop_action 'https://shop.example.org/book?id=1&ref=2'
grep -qi '^Location: .*listing_status=approved' "$work/headers"
assert_status 200 "$book_page"
grep -q 'href="https://shop.example.org/book?id=1&#038;ref=2" rel="nofollow noopener">Erfundene Buchhandlung</a>' "$work/body"
grep -q '>example.org</a>' "$work/body"
wp_site eval '
$long = "https://" . str_repeat("a", 60) . "." . str_repeat("b", 60) . ".example.org/";
$saved = PubliLeaf\Catalogue\retailer_fields(array(array("name" => "", "url" => $long)));
if (!$saved || $saved !== PubliLeaf\Catalogue\retailer_fields($saved)) {
    WP_CLI::error("A shop link with a long host must survive a second approval.");
}
$grows = "https://shop.example.org/?q[isbn]=" . str_repeat("9", 465);
if (null !== PubliLeaf\Catalogue\retailer_fields(array(array("name" => "Shop", "url" => $grows)))) {
    WP_CLI::error("A shop link that outgrows the limit when stored must be rejected.");
}
'
assert_status 200 "$catalogue_url"
assert_absent 'shop.example.org'
assert_status 200 "$card_url"
grep -q 'Erfundene Buchhandlung' "$work/body"
listing_action approve
echo 'PASS shop links accept web addresses only and appear on single book views'
wp_site eval '
$id = (int) get_option("publileaf_test_draft");
PubliLeaf\Catalogue\approve_listing($id, "Freigegebener Testtitel", "Fiktive Autorin", "Kurz </script><b>Text</b> & mehr", array("isbn" => "9783161484100", "series" => "Erfundene Reihe", "volume" => 2, "language" => "de", "categories" => array("Roman")));
' --user=admin_test
assert_status 200 "$book_page"
grep -q '<meta property="og:type" content="book">' "$work/body"
grep -q '<meta property="og:title" content="Freigegebener Testtitel">' "$work/body"
grep -q '<meta property="book:isbn" content="9783161484100">' "$work/body"
grep -q '<meta name="description"' "$work/body"
python3 - "$work/body" "$origin/?publileaf_book_page=$draft" <<'PYTEST'
import json
import re
import sys

with open(sys.argv[1]) as page:
    blocks = re.findall(r'<script type="application/ld\+json"[^>]*>(.*?)</script>', page.read(), re.S)
assert len(blocks) == 1
data = json.loads(blocks[0])
assert data["@type"] == "Book" and data["url"] == sys.argv[2]
assert data["isbn"] == "9783161484100" and data["position"] == 2
assert data["isPartOf"]["name"] == "Erfundene Reihe" and data["author"]["name"] == "Fiktive Autorin"
PYTEST
assert_status 200 "$origin/?sitemap=index"
grep -q 'sitemap=books' "$work/body"
assert_status 200 "$origin/?sitemap=books&paged=1"
grep -q "publileaf_book_page=$draft" "$work/body"
if grep -q "publileaf_book_page=$other<" "$work/body"; then
    echo 'The sitemap listed an unapproved book.' >&2
    exit 1
fi
wp_site eval '
wp_cache_flush();
$provider = wp_sitemaps_get_server()->registry->get_provider("books");
$before = get_num_queries();
$provider->get_url_list(1);
$used = get_num_queries() - $before;
if ($used > 6) { WP_CLI::error("Sitemap used {$used} queries."); }
'
listing_action withdraw
assert_status 200 "$origin/?sitemap=index"
assert_absent 'sitemap=books'
listing_action approve
assert_status 404 "$origin/?publileaf_cover_file=$draft"
echo 'PASS share preview, structured data and sitemap expose approved books only'
wp_site rewrite structure '/%postname%/' --quiet
pretty_page="$origin/books/freigegebener-testtitel-$draft/"
assert_status 200 "$pretty_page"
grep -q "rel=\"canonical\" href=\"$pretty_page\"" "$work/body"
for old in "$origin/books/earlier-title-$draft/" "$origin/books/$draft/" "$book_page"; do
    assert_status 301 "$old"
    grep -qi "^Location: $pretty_page" "$work/headers"
done
assert_status 404 "$origin/books/freigegebener-testtitel-$other/"
assert_absent 'Freigegebener Testtitel'
assert_status 200 "$pretty_page"
grep -q 'id="wp-skip-link"' "$work/body"
wp_site rewrite structure '/index.php/%postname%/' --quiet
index_page="$origin/index.php/books/freigegebener-testtitel-$draft/"
assert_status 200 "$index_page"
grep -q "rel=\"canonical\" href=\"$index_page\"" "$work/body"
wp_site rewrite structure '/%postname%/' --quiet
block_theme=$(wp_site theme list --status=active --field=name)
themes=$(wp_site theme path)
for opens_main in yes no; do
    theme="$themes/publileaf-fixture-$opens_main"
    mkdir -p "$theme"
    printf '/*\nTheme Name: PubliLeaf fixture %s\n*/\n' "$opens_main" > "$theme/style.css"
    printf '<?php get_header(); get_footer();\n' > "$theme/index.php"
    if [[ "$opens_main" == yes ]]; then
        printf '<!DOCTYPE html><html><head><title><?php wp_title("|", true, "right"); ?></title><?php wp_head(); ?></head><body><main id="theme-main">\n' > "$theme/header.php"
        printf '</main><?php wp_footer(); ?></body></html>\n' > "$theme/footer.php"
    else
        printf '<!DOCTYPE html><html><head><title><?php wp_title("|", true, "right"); ?></title><?php wp_head(); ?></head><body><a class="skip-link" href="#primary">Skip</a>\n' > "$theme/header.php"
        printf '<?php wp_footer(); ?></body></html>\n' > "$theme/footer.php"
    fi
    wp_site theme activate "publileaf-fixture-$opens_main" --quiet
    assert_status 200 "$pretty_page"
    test "$(grep -o '<main[ >]' "$work/body" | wc -l | tr -d ' ')" = 1
    grep -q 'publileaf-page-classic' "$work/body"
    grep -q '<title>Freigegebener Testtitel' "$work/body"
    if [[ "$opens_main" == no ]]; then
        grep -q '<main id="primary" class="publileaf-page publileaf-page-classic">' "$work/body"
    fi
done
wp_site theme activate "$block_theme" --quiet
rm -r -- "$themes/publileaf-fixture-yes" "$themes/publileaf-fixture-no"
listing_action withdraw
assert_status 404 "$pretty_page"
assert_absent 'Freigegebener Testtitel'
wp_site rewrite structure '' --quiet
assert_status 404 "$book_page"
listing_action approve
echo 'PASS book page exists only for approved entries, keeps one address and disappears on withdrawal'
assert_status 200 -b "$work/creator.cookies" "$library&show=online"
grep -Fq 'Freigegebener Testtitel' "$work/body"
grep -q 'class="publileaf-online"' "$work/body"
# What readers can see cannot be put away.
if grep -A40 'Freigegebener Testtitel' "$work/body" | grep -q '>Archivieren<'; then
    echo 'An online book offered archiving.' >&2
    exit 1
fi
assert_status 200 -b "$work/creator.cookies" "$library&show=offline"
assert_absent 'Freigegebener Testtitel'
echo 'PASS library marks a listed book as online'
for public_page in "$catalogue_url" "$card_url"; do
    assert_status 200 "$public_page"
    grep -q 'Freigegebener Testtitel' "$work/body"
    grep -q 'Fiktive Autorin' "$work/body"
    grep -q 'Öffentlicher Kurztext' "$work/body"
    grep -q '/?publileaf_sample=' "$work/body"
    assert_absent 'Fictional revised title'
    assert_absent 'Fictional second book'
    assert_absent 'Über den Beispielgarten'
    assert_absent 'SAMPLE_SECTION_'
    assert_absent 'publileaf_cover_file='
    curl -fsSI "$public_page" | grep -qi 'cache-control:.*no-store'
done
styled_page_id=$(wp_site post create --post_title='Synthetic appearance options' --post_status=publish \
    --post_content="[publileaf_book id=\"$draft\" view=\"feature\" style=\"editorial\" show_description=\"no\" show_sample=\"false\"]
[publileaf_catalog view=\"shelf\" style=\"visual\" columns=\"4\" show_description=\"0\" show_sample=\"no\"]
[publileaf_book id=\"$draft\" view=\"forged-view\" style=\"forged-style\" show_description=\"no\" show_sample=\"no\"]" --porcelain)
styled_page="$origin/?p=$styled_page_id"
assert_status 200 "$styled_page"
grep -q 'publileaf-book publileaf-view-feature publileaf-style-editorial' "$work/body"
grep -q 'publileaf-catalogue publileaf-view-shelf publileaf-columns-4' "$work/body"
grep -q 'publileaf-book publileaf-view-card publileaf-style-visual' "$work/body"
grep -q 'publileaf-book publileaf-view-card publileaf-style-theme' "$work/body"
grep -q '<h2 dir="auto"><a href="[^"]*">Freigegebener Testtitel</a></h2>' "$work/body"
# Under a heading of the page itself, the book titles go one level further down.
headed_page_id=$(wp_site post create --post_title='Synthetic headed catalogue' --post_status=publish \
    --post_content='<h2>Romane</h2>[publileaf_catalog]' --porcelain)
assert_status 200 "$origin/?p=$headed_page_id"
grep -q '<h3 dir="auto"><a href="[^"]*">Freigegebener Testtitel</a></h3>' "$work/body"
assert_status 200 "$styled_page"
test "$(grep -c 'id=.publileaf-appearance-css' "$work/body")" = 1
assert_absent 'forged-view'
assert_absent 'forged-style'
assert_absent 'Öffentlicher Kurztext'
assert_absent 'publileaf_sample='
curl -fsSI "$styled_page" | grep -qi 'cache-control:.*no-store'

cover_blocks="<!-- wp:publileaf/book {\"bookId\":$draft,\"view\":\"detail\",\"preset\":\"classic\",\"showDescription\":false} /-->
<!-- wp:publileaf/catalog {\"view\":\"list\",\"preset\":\"modern\",\"showDescription\":false} /-->
<!-- wp:publileaf/sample {\"bookId\":$draft} /-->
<!-- wp:publileaf/book {\"bookId\":$other} /-->"
block_page_id=$(wp_site post create --post_title='Synthetic Gutenberg embeds' --post_status=publish \
    --post_content="$cover_blocks" --porcelain)
block_url="$origin/?p=$block_page_id"
assert_status 200 "$block_url"
# A book view above the catalogue is no heading of the page, so both titles stay on one level.
test "$(grep -c '<h2 dir="auto"><a href="[^"]*">Freigegebener Testtitel</a></h2>' "$work/body")" = 2
assert_absent '<h3 dir="auto">'
grep -q 'publileaf-view-detail publileaf-style-classic' "$work/body"
grep -q 'publileaf-view-list' "$work/body"
grep -q 'publileaf-view-card publileaf-style-modern' "$work/body"
test "$(grep -c '/?publileaf_sample=' "$work/body")" = 3
assert_absent 'Öffentlicher Kurztext'
assert_absent 'Fictional second book'
assert_absent 'SAMPLE_SECTION_'
curl -fsSI "$block_url" | grep -qi 'cache-control:.*no-store'
assert_status 401 "$origin/?rest_route=/publileaf/v1/approved-books"
wp_site --user=admin_test eval '
$request = new WP_REST_Request("GET", "/publileaf/v1/approved-books");
$request->set_query_params(["search" => "testtitel", "selected" => get_option("publileaf_test_other")]);
$response = rest_do_request($request);
$entries = $response->get_data();
if (200 !== $response->get_status() || 1 !== count($entries)
    || ["id" => (int)get_option("publileaf_test_draft"), "title" => "Freigegebener Testtitel"] !== $entries[0]) {
    WP_CLI::error("Picker must expose only an approved public title.");
}
'
echo 'PASS registered Gutenberg blocks respect public approvals and the picker hides unpublished titles'

template_url="$library-snippets"
assert_status 401 "$origin/?rest_route=/publileaf/v1/active-snippets"
assert_status 403 -b "$work/creator.cookies" "$template_url"
template_action() {
    local id=$1 operation=$2 nonce revision
    shift 2
    assert_status 200 -b "$work/admin.cookies" "$template_url&template=$id&kind=book"
    nonce=$(nonce_for_action publileaf_save_snippet)
    revision=$(sed -n 's/.*name="revision" value="\([0-9]*\)".*/\1/p' "$work/body" | head -n 1)
    test -n "$nonce"
    assert_status 303 -b "$work/admin.cookies" \
        --data-urlencode 'action=publileaf_save_snippet' --data-urlencode "_wpnonce=$nonce" \
        --data-urlencode "template=$id" --data-urlencode "revision=$revision" --data-urlencode "operation=$operation" "$@" "$save"
}
template_action 0 save --data-urlencode 'kind=book' --data-urlencode "book_id=$other" \
    --data-urlencode 'template_name=Unapproved source'
grep -qi '^Location: .*template_status=failed' "$work/headers"
template_action 0 save --data-urlencode 'kind=book' --data-urlencode "book_id=$draft" \
    --data-urlencode 'template_name=Aktives Testmotiv' --data-urlencode 'view=feature' --data-urlencode 'style=classic'
grep -qi '^Location: .*template_status=saved' "$work/headers"
template_id=$(sed -n 's/^Location: .*template=\([0-9]*\).*/\1/ip' "$work/headers")
[[ "$template_id" =~ ^[1-9][0-9]*$ ]]

template_page_id=$(wp_site post create --post_title='Synthetic template shortcode' --post_status=publish \
    --post_content="[publileaf_snippet id=\"$template_id\"]" --porcelain)
template_block_page_id=$(wp_site post create --post_title='Synthetic template block' --post_status=publish \
    --post_content="<!-- wp:publileaf/snippet {\"snippetId\":$template_id} /-->" --porcelain)
template_page="$origin/?p=$template_page_id"
template_block_page="$origin/?p=$template_block_page_id"
assert_status 200 "$template_page"
assert_absent 'Freigegebener Testtitel'
assert_status 200 "$template_block_page"
assert_absent 'Freigegebener Testtitel'
assert_status 200 -b "$work/admin.cookies" "$template_url&template=$template_id"
grep -q 'Freigegebener Testtitel' "$work/body"
grep -q 'Vorschau des gespeicherten Entwurfs' "$work/body"
# Without its script the copy button would do nothing, and the admin styles of buttons override
# a hidden button, so the script uncovers the element around it.
grep -q '<span hidden><button id="publileaf-copy-shortcode"' "$work/body"
# On a narrow screen the list of templates scrolls in a region of its own, which the keyboard reaches.
assert_status 200 -b "$work/admin.cookies" "$template_url"
grep -q '<div class="publileaf-table-scroll" tabindex="0" role="region"' "$work/body"

template_action "$template_id" activate
grep -qi '^Location: .*template_status=activated' "$work/headers"
assert_status 200 -b "$work/admin.cookies" "$template_url&template=$template_id"
template_nonce=$(nonce_for_action publileaf_save_snippet)
assert_status 303 -b "$work/admin.cookies" \
    --data-urlencode 'action=publileaf_save_snippet' --data-urlencode "_wpnonce=$template_nonce" \
    --data-urlencode "template=$template_id" --data-urlencode 'revision=1' --data-urlencode 'operation=archive' "$save"
grep -qi '^Location: .*template_status=stale' "$work/headers"
for page in "$template_page" "$template_block_page"; do
    assert_status 200 "$page"
    grep -q 'publileaf-view-feature publileaf-style-classic' "$work/body"
    grep -qi '^Cache-Control:.*no-store' "$work/headers"
    assert_absent 'Aktives Testmotiv'
done
template_action "$template_id" save --data-urlencode 'kind=book' --data-urlencode "book_id=$draft" \
    --data-urlencode 'template_name=Privater neuer Vorlagenname' --data-urlencode 'view=detail' --data-urlencode 'style=modern'
grep -qi '^Location: .*template_status=saved' "$work/headers"
assert_status 200 "$template_page"
grep -q 'publileaf-view-feature publileaf-style-classic' "$work/body"
assert_absent 'publileaf-view-detail'
wp_site --user=admin_test eval '
$response = rest_do_request(new WP_REST_Request("GET", "/publileaf/v1/active-snippets"));
$items = $response->get_data()["items"];
if ($response->get_status() !== 200 || count($items) !== 1 || $items[0]["title"] !== "Aktives Testmotiv") {
    WP_CLI::error("Picker leaked an inactive template version.");
}
'
template_action "$template_id" duplicate
grep -qi '^Location: .*template_status=duplicated' "$work/headers"
duplicate_id=$(sed -n 's/^Location: .*template=\([0-9]*\).*/\1/ip' "$work/headers")
[[ "$duplicate_id" =~ ^[1-9][0-9]*$ && "$duplicate_id" != "$template_id" ]]
assert_status 200 -b "$work/admin.cookies" "$template_url&template=$duplicate_id"
grep -q 'Kopie von Privater neuer Vorlagenname' "$work/body"

template_action "$template_id" activate
assert_status 200 "$template_block_page"
grep -q 'publileaf-view-detail publileaf-style-modern' "$work/body"
assert_absent 'Privater neuer Vorlagenname'
listing_action withdraw
assert_status 200 "$template_page"
assert_absent 'Freigegebener Testtitel'
listing_action approve
assert_status 200 "$template_page"
grep -q 'Freigegebener Testtitel' "$work/body"
template_action "$template_id" archive
grep -qi '^Location: .*template_status=archived' "$work/headers"
assert_status 200 "$template_page"
assert_absent 'Freigegebener Testtitel'
assert_status 200 "$template_block_page"
assert_absent 'Freigegebener Testtitel'
echo 'PASS private template draft, explicit activation, shared placements, duplication, archive and approval withdrawal'

template_action 0 save --data-urlencode 'kind=catalog' --data-urlencode 'template_name=Synthetischer Katalog' \
    --data-urlencode 'view=shelf' --data-urlencode 'columns=3'
catalog_template=$(sed -n 's/^Location: .*template=\([0-9]*\).*/\1/ip' "$work/headers")
template_action "$catalog_template" activate
grep -qi '^Location: .*template_status=activated' "$work/headers"
template_action 0 save --data-urlencode 'kind=sample' --data-urlencode "book_id=$draft" \
    --data-urlencode 'template_name=Synthetische Leser-Vorlage' --data-urlencode 'view=inline'
sample_template=$(sed -n 's/^Location: .*template=\([0-9]*\).*/\1/ip' "$work/headers")
template_action "$sample_template" activate
grep -qi '^Location: .*template_status=activated' "$work/headers"
additional_templates=$(wp_site post create --post_title='Synthetic catalogue and reader templates' --post_status=publish \
    --post_content="[publileaf_snippet id=\"$catalog_template\"]
[publileaf_snippet id=\"$sample_template\"]" --porcelain)
assert_status 200 "$origin/?p=$additional_templates"
grep -q 'publileaf-view-shelf publileaf-columns-3' "$work/body"
grep -q 'publileaf-sample-frame.*view=inline' "$work/body"
assert_absent 'SAMPLE_SECTION_'
template_action "$catalog_template" archive
template_action "$sample_template" archive
echo 'PASS reusable catalogue and inline reader templates share the original renderers'

import_fixture incomplete
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'SAMPLE_SECTION_03' "$work/body"
import_fixture reflowable
test "$(find "$private" -name '*.epub' | wc -l | tr -d ' ')" = 1

import_fixture fixed-layout
assert_status 200 -b "$work/creator.cookies" "$draft_url"
if grep -q 'SAMPLE_SECTION_03' "$work/body"; then
    echo 'A replacement edition exposed the old sample.' >&2
    exit 1
fi
generate_sample
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'Festes Seitenlayout' "$work/body"
grep -q 'Geometrische Testseite 03' "$work/body"
grep -q 'Geometrische Testseite 01' "$work/body"
test "$(grep -c 'data:image/jpeg;base64,' "$work/body")" = 2
test "$(find "$private" -name '*.epub' | wc -l | tr -d ' ')" = 2
assert_status 200 -b "$work/creator.cookies" "$draft_url"
export_nonce=$(nonce_for_action publileaf_export_watermarked)
export_digest=$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/fixtures/fixed-layout.epub")
test -n "$export_nonce"
# Without a session there is the sign-in page and no file.
assert_status 302 --data-urlencode 'action=publileaf_export_watermarked' \
    --data-urlencode "book_id=$draft" "$save"
grep -qi '^Location: [^ ]*/wp-login\.php' "$work/headers"
assert_status 200 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_export_watermarked' --data-urlencode "book_id=$draft" \
    --data-urlencode "_wpnonce=$export_nonce" --data-urlencode "export_edition=$export_digest" \
    --data-urlencode 'watermark=TEST COPY' "$save"
grep -qi '^Content-Type: application/epub+zip' "$work/headers"
grep -qi '^Cache-Control:.*no-store' "$work/headers"
cp "$work/body" "$work/watermarked.epub"
python3 - "$work/fixtures/fixed-layout.epub" "$work/watermarked.epub" <<'PYTEST'
import struct
import sys
import zipfile

with zipfile.ZipFile(sys.argv[1]) as source, zipfile.ZipFile(sys.argv[2]) as output:
    assert source.namelist() == output.namelist()
    assert output.infolist()[0].filename == "mimetype"
    assert output.infolist()[0].compress_type == zipfile.ZIP_STORED
    changed = 0
    for name in source.namelist():
        original, derivative = source.read(name), output.read(name)
        if name.endswith(".png"):
            assert original != derivative, name
            assert struct.unpack(">II", original[16:24]) == struct.unpack(">II", derivative[16:24])
            changed += 1
        else:
            assert original == derivative, name
    assert changed == 7
PYTEST
cmp "$work/fixtures/fixed-layout.epub" "$private/site-1-book-$draft/$export_digest.epub"
test -z "$(find "$private" -name 'watermarked-*' -o -name 'marked-image-*')"
if [[ -n "${PUBLILEAF_EPUBCHECK_JAR:-}" ]]; then
    java -jar "$PUBLILEAF_EPUBCHECK_JAR" "$work/watermarked.epub"
fi
echo 'PASS private full EPUB export changes every raster image, keeps sizes, preserves the master and removes temporary copies'

assert_status 200 "$sample_url"
grep -q 'SAMPLE_SECTION_03' "$work/body"
sample_action approve
assert_status 200 "$sample_url"
grep -q 'Geometrische Testseite 03' "$work/body"
grep -q 'Geometrische Testseite 01' "$work/body"
assert_absent 'SAMPLE_SECTION_'
assert_status 200 "$sample_url&image=1"
php -r '$size = getimagesize($argv[1]); exit($size && $size["mime"] === "image/jpeg" ? 0 : 1);' "$work/body"
cp "$work/body" "$work/first-page.jpg"
assert_status 404 "$sample_url&image=3"
# The address in the page works, the second time from the kept file.
assert_status 200 "$sample_url"
page_rev=$(grep -o 'image=1&#038;rev=[a-f0-9]*' "$work/body" | head -1 | sed 's/.*=//')
test "${#page_rev}" = 12
assert_status 200 "$sample_url&image=1&rev=$page_rev"
cmp "$work/first-page.jpg" "$work/body"
page_tag=$(sed -n 's/^ETag: \("[^"]*"\).*/\1/Ip' "$work/headers")
test "${#page_tag}" = 34
grep -qi '^Cache-Control: private, no-cache' "$work/headers"
grep -qi '^X-Robots-Tag: noindex' "$work/headers"
# An unchanged page is confirmed without sending it again, also at the address of earlier versions.
assert_unchanged "$page_tag" "$sample_url&image=1&rev=$page_rev"
assert_unchanged "W/$page_tag" "$old_sample_url&image=1&rev=$page_rev"
assert_status 200 -H 'If-None-Match: "0000"' "$sample_url&image=1&rev=$page_rev"
cmp "$work/first-page.jpg" "$work/body"
# A new approval removes the page files of earlier ones.
stale="$private/site-1-book-$draft/$(printf '0%.0s' $(seq 64)).sample-9.jpg"
touch "$stale"
sample_action approve
test ! -e "$stale"
# Each page is kept as its own file, and an address from another approval shows nothing.
test -n "$(find "$private" -name '*.sample-1.jpg')"
assert_status 404 "$sample_url&image=1&rev=000000000000"
assert_status 200 "$inline_sample_url"
grep -q 'image=1.*alt="Geometrische Testseite 03".*width="[0-9]*" height="[0-9]*"' "$work/body"
assert_absent 'Geometrische Testseite 01'
assert_absent 'data:image/'
assert_status 200 "$sample_url"
grep -q 'id="publileaf-settings"[^>]*data-kind="images"' "$work/body"
grep -q 'image=1&#038;rev=[a-f0-9]\{12\}' "$work/body"
sample_action withdraw
assert_status 404 "$sample_url"
assert_status 404 "$sample_url&image=1"
# A browser that kept the page asks, and learns that it is gone.
assert_status 404 -H "If-None-Match: $page_tag" "$sample_url&image=1"
assert_status 404 "$old_sample_url&image=1"
assert_status 404 "$old_sample_url"
test -z "$(find "$private" -name '*.sample-*.jpg')"
assert_status 404 "$inline_sample_url"
assert_status 200 "$origin/?p=$sample_page_id"
assert_absent 'publileaf_sample='
assert_status 200 "$inline_sample_page"
assert_absent 'publileaf-sample-frame'
assert_status 200 "$origin/?p=$inline_block_page_id"
assert_absent 'publileaf-sample-frame'
echo 'PASS explicit excerpt approval, bounded standalone and inline readers, replacement and withdrawal'

for fixture in reflowable fixed-layout; do
    digest=$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/fixtures/$fixture.epub")
    cmp "$work/fixtures/$fixture.epub" "$private/site-1-book-$draft/$digest.epub"
done
assert_status 302 "$draft_url"
echo 'PASS private EPUB uploads, idempotency, text and comic samples, and preserved originals'

cover_url="$origin/?publileaf_cover_file=$draft"
old_cover_url="$save?action=publileaf_cover_image&book_id=$draft"
assert_status 404 "$old_cover_url"
assert_status 404 "$cover_url"
assert_status 403 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_save_cover' --data-urlencode "book_id=$draft" "$save"

cover_action() {
    local nonce edition
    assert_status 200 -b "$work/admin.cookies" "$draft_url"
    nonce=$(nonce_for_action publileaf_save_cover)
    edition=$(sed -n 's/.*name="edition" value="\([a-f0-9]*\)".*/\1/p' "$work/body" | sort -u)
    test -n "$nonce"
    assert_status 303 -b "$work/admin.cookies" \
        --data-urlencode 'action=publileaf_save_cover' --data-urlencode "book_id=$draft" \
        --data-urlencode "_wpnonce=$nonce" --data-urlencode "edition=$edition" \
        --data-urlencode "cover_page=${2:-1}" \
        --data-urlencode "cover_operation=$1" --data-urlencode 'cover_alt=Synthetisches Testcover' "$save"
}
assert_status 200 -b "$work/admin.cookies" "$draft_url"
preview_url=$(python3 -c "
import html, re, sys
print(html.unescape(re.search(r'href=\"([^\"]*action=publileaf_preview_cover[^\"]*)\"', open(sys.argv[1]).read()).group(1)))
" "$work/body")
assert_status 200 -b "$work/admin.cookies" "$preview_url"
cp "$work/body" "$work/private-preview.jpg"
assert_status 403 -b "$work/creator.cookies" "$preview_url"
cover_action approve
assert_status 200 "$cover_url"
cmp "$work/private-preview.jpg" "$work/body"
cp "$work/body" "$work/approved-cover.jpg"
assert_status 200 "$old_cover_url"
cmp "$work/approved-cover.jpg" "$work/body"
grep -qi '^Content-Type: image/jpeg' "$work/headers"
php -r '
$size = getimagesize($argv[1]);
if (!$size || "image/jpeg" !== $size["mime"] || 48 !== $size[0] || 72 !== $size[1]) { exit(1); }
' "$work/approved-cover.jpg"
for address in "$cover_url" "$old_cover_url"; do
    assert_status 200 "$address"
    grep -qi '^Cache-Control: private, no-cache' "$work/headers"
    if grep -qi '^Expires:\|no-store' "$work/headers"; then
        echo 'The cover may not be kept by the browser.' >&2
        exit 1
    fi
    cover_tag=$(sed -n 's/^ETag: \("[^"]*"\).*/\1/Ip' "$work/headers")
    test "${#cover_tag}" = 34
    assert_unchanged "$cover_tag" "$address"
done
# Smaller copies for lists and phones: a cover of the usual size takes the place of the tiny fixture for a moment.
wp_site eval '
$cover = PubliLeaf\Catalogue\public_cover( '"$draft"' );
$image = imagecreatetruecolor( 640, 960 );
imagefill( $image, 0, 0, 0x336699 );
imagejpeg( $image, $cover["file"] );
update_post_meta( '"$draft"', PubliLeaf\Catalogue\PUBLIC_COVER_META, array( "width" => 640, "height" => 960 ) + get_post_meta( '"$draft"', PubliLeaf\Catalogue\PUBLIC_COVER_META, true ) );
'
for request in 240:240x360 480:480x720 640:640x960 7:640x960 invalid:640x960; do
    # The second answer comes from the kept file.
    for _ in 1 2; do
        assert_status 200 "$cover_url&size=${request%:*}"
        test "$(php -r '$size = getimagesize( $argv[1] ); echo $size[0], "x", $size[1];' "$work/body")" = "${request#*:}"
    done
done
test "$(find "$private" -name '*.cover-*.jpg' -perm 600 | wc -l)" = 2
test "$(wp_site eval 'echo preg_match_all( "/publileaf_cover_file=\d+&#038;v=[a-f0-9]{12}(&#038;size=(240|480))? (240|480|640)w/", PubliLeaf\Catalogue\cover_markup( '"$draft"' ) );')" = 3
cover_action withdraw
assert_status 404 "$cover_url&size=240"
test -z "$(find "$private" -name '*.cover-*.jpg')"
cover_action approve
assert_status 200 "$cover_url&size=240"
cmp "$work/approved-cover.jpg" "$work/body"
echo 'PASS smaller covers: made once, only in two sizes, gone with the approval'
cover_page_id=$(wp_site post create --post_title='Synthetic cover display' --post_status=publish \
    --post_content="[publileaf_cover id=\"$draft\"]" --porcelain)
assert_status 200 "$origin/?p=$cover_page_id"
grep -q 'alt="Synthetisches Testcover"' "$work/body"
if grep -q 'SAMPLE_SECTION_\|data:image/jpeg;base64' "$work/body"; then
    echo 'Public cover page exposed sample content.' >&2
    exit 1
fi

assert_status 200 "$catalogue_url"
grep -q 'alt="Synthetisches Testcover"' "$work/body"
assert_absent 'publileaf_sample='

sample_action approve
assert_status 200 "$sample_url"
grep -q 'Geometrische Testseite 03' "$work/body"
reflow_digest=$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/fixtures/reflowable.epub")
fixed_digest=$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/fixtures/fixed-layout.epub")
missing_digest=$(printf '%064d' 0)
tampered_digest=$(printf '%064d' 1)
login reader_two "$work/other.cookies"
assert_status 403 -b "$work/other.cookies" \
    --data-urlencode 'action=publileaf_restore_edition' --data-urlencode "book_id=$draft" \
    --data-urlencode "restore_digest=$reflow_digest" "$save"

restore_edition() {
    local nonce
    assert_status 200 -b "$work/creator.cookies" "$draft_url"
    nonce=$(nonce_for_action publileaf_restore_edition)
    test -n "$nonce"
    assert_status 303 -b "$work/creator.cookies" \
        --data-urlencode 'action=publileaf_restore_edition' --data-urlencode "book_id=$draft" \
        --data-urlencode "_wpnonce=$nonce" --data-urlencode "current_digest=$1" \
        --data-urlencode "restore_digest=$2" "$save"
    grep -i '^Location:' "$work/headers" | grep -q "epub_status=${3:-edition_restored}"
}

restore_edition "$fixed_digest" "$missing_digest" edition_missing
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'Festes Seitenlayout' "$work/body"

tampered_file="$private/site-1-book-$draft/$tampered_digest.epub"
cp "$work/fixtures/reflowable.epub" "$tampered_file"
restore_edition "$fixed_digest" "$tampered_digest" edition_integrity_failed
rm "$tampered_file"
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'Festes Seitenlayout' "$work/body"

restore_edition "$fixed_digest" "$reflow_digest"
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'Über den Beispielgarten' "$work/body"
grep -q 'SAMPLE_SECTION_03' "$work/body"
assert_absent 'Geometrische Testseite 03'
restore_edition "$fixed_digest" "$missing_digest" edition_changed
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'Über den Beispielgarten' "$work/body"

assert_status 200 "$cover_url"
cmp "$work/approved-cover.jpg" "$work/body"
assert_status 200 "$sample_url"
grep -q 'Geometrische Testseite 03' "$work/body"
assert_status 200 "$catalogue_url"
grep -q 'Freigegebener Testtitel' "$work/body"
restore_edition "$reflow_digest" "$fixed_digest"
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -q 'Geometrische Testseite 03' "$work/body"
test "$(find "$private" -name '*.epub' | wc -l | tr -d ' ')" = 2
echo 'PASS draft edition restore, stale and invalid selection checks, saved samples, and independent public approvals'
sample_action withdraw
assert_status 404 "$sample_url"

import_fixture no-cover
assert_status 200 "$cover_url"
cmp "$work/approved-cover.jpg" "$work/body"
cover_action withdraw
assert_status 404 "$cover_url"
assert_status 200 "$origin/?p=$cover_page_id"
if grep -q 'Synthetisches Testcover' "$work/body"; then
    echo 'Withdrawn cover still appears in the shortcode.' >&2
    exit 1
fi
assert_status 200 "$catalogue_url"
grep -q 'Freigegebener Testtitel' "$work/body"
assert_absent 'publileaf_cover_file='
listing_action withdraw
assert_status 200 "$catalogue_url"
assert_absent 'Freigegebener Testtitel'
assert_status 200 "$card_url"
assert_absent 'Freigegebener Testtitel'

echo 'PASS explicit cover approval, public JPEG only, retained approval across editions, and withdrawal'

wp_site publileaf inspect-cbz "$work/fixtures/comic.cbz" > "$work/comic.json"
python3 - "$work/comic.json" <<'PYTEST'
import json
import sys

with open(sys.argv[1]) as metadata_file:
    metadata = json.load(metadata_file)
assert metadata["profile"] == "comic-archive"
assert metadata["spine"] == [f"pages/page-{number}.png" for number in (1, 2, 10, 12, 20, 21)]
assert metadata["language"] == "de"
assert metadata["authors"] == ["Erfundene Autorin"]
PYTEST
import_fixture comic cbz
grep -qi '^Location: .*epub_status=saved' "$work/headers"
cbz_digest=$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/fixtures/comic.cbz")
no_cover_digest=$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/fixtures/no-cover.epub")
cmp "$work/fixtures/comic.cbz" "$private/site-1-book-$draft/$cbz_digest.cbz"
import_fixture comic cbz
grep -qi '^Location: .*epub_status=saved' "$work/headers"
# Uploading the same file again repairs a damaged stored copy.
printf 'damaged' >"$private/site-1-book-$draft/$cbz_digest.cbz"
import_fixture comic cbz
grep -qi '^Location: .*epub_status=saved' "$work/headers"
cmp "$work/fixtures/comic.cbz" "$private/site-1-book-$draft/$cbz_digest.cbz"
echo 'PASS uploading the same file again repairs a damaged stored copy'
import_fixture comic-mixed cbz
grep -qi '^Location: .*epub_status=unsupported_resource' "$work/headers"
import_fixture comic-invalid-image cbz
grep -qi '^Location: .*epub_status=invalid_image' "$work/headers"
test "$(find "$private" -name '*.cbz' | wc -l | tr -d ' ')" = 1

# F3: protected sources are refused, nothing is kept and the draft stays as it was.
stored_before=$(find "$private" -type f -exec sha256sum {} + | sort)
refuse_protected() {
    import_fixture "$1" "$2"
    grep -qi "^Location: .*epub_status=$3" "$work/headers"
    test "$stored_before" = "$(find "$private" -type f -exec sha256sum {} + | sort)"
}
refuse_protected drm epub encrypted_archive
refuse_protected zipcrypto epub encrypted_archive
refuse_protected zipcrypto cbz encrypted_archive
if [[ "$configured_for_pdf_test" == true ]]; then
    refuse_protected pdf-password pdf protected_pdf
    refuse_protected pdf-restricted pdf protected_pdf
    echo 'PASS encrypted and protected EPUB, CBZ and PDF files are refused and leave nothing behind'
else
    echo 'PASS encrypted and protected EPUB and CBZ files are refused and leave nothing behind'
fi

assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -Fq 'Synthetischer CBZ-Comic' "$work/body"
grep -Fq 'Comicarchiv (CBZ)' "$work/body"
grep -Fq 'Erste Comicseite' "$work/body"
assert_status 404 "$cover_url"
assert_status 404 "$inline_sample_url"
wp_site user meta update reader_one locale fr_FR --quiet
generate_sample
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -Fq 'alt="Page 1 de la bande dessinée"' "$work/body"
wp_site user meta delete reader_one locale --quiet
wp_site --user=admin_test eval '
$id = (int) get_option("publileaf_test_draft");
$edition = PubliLeaf\Import\edition($id);
$sample = PubliLeaf\Import\read_sample($id, $edition);
$path = PubliLeaf\Import\edition_directory($id) . "/" . $edition["digest"] . ".cbz";
$first = base64_decode($sample[1]["jpeg"], true);
$size = getimagesizefromstring($first);
if (array_keys($sample) !== [1, 2] || $first === PubliLeaf\Import\Cbz_Inspector::cover($path)
	|| [$size[0], $size[1]] !== [48, 72]) {
	WP_CLI::error("Expected exactly the marked selected CBZ pages.");
}
if ($sample[1]["jpeg"] !== PubliLeaf\Import\Cbz_Inspector::sample($path, [1], "LESEPROBE")[1]["jpeg"]) {
	WP_CLI::error("The sample image mark must follow the German edition even for a French creator.");
}
$zip = new ZipArchive();
$zip->open($path);
$unmarked = PubliLeaf\Import\Sample_Image::jpeg($zip->getFromName("pages/page-1.png"), "image/png");
$zip->close();
if ($first === $unmarked) {
	WP_CLI::error("The sample page carries no visible mark.");
}
'
# Ranges and the whole publication are allowed; unreadable selections are not.
generate_sample '1-3, 6'
assert_status 200 -b "$work/creator.cookies" "$draft_url"
test "$(grep -c 'data:image/jpeg;base64,' "$work/body")" = 4
grep -Fq 'value="1-3, 6"' "$work/body"
wp_site --user=admin_test eval '
$id = (int) get_option("publileaf_test_draft");
$edition = PubliLeaf\Import\edition($id);
$sample = PubliLeaf\Import\read_sample($id, $edition);
PubliLeaf\Catalogue\approve_sample($id, $edition["digest"], hash("sha256", PubliLeaf\Catalogue\sample_snapshot($sample)));
if (array_keys(PubliLeaf\Catalogue\approved_sample($id)) !== [1, 2, 3, 6]) {
	WP_CLI::error("The approved range must contain exactly the selected pages.");
}
PubliLeaf\Catalogue\withdraw_sample($id);
'
generate_sample '1-6'
assert_status 200 -b "$work/creator.cookies" "$draft_url"
test "$(grep -c 'data:image/jpeg;base64,' "$work/body")" = 6
for selection in '3-1' '1,1' '0' '7' 'all'; do
    generate_sample "$selection" invalid_selection
done
assert_status 200 -b "$work/creator.cookies" "$draft_url"
test "$(grep -c 'data:image/jpeg;base64,' "$work/body")" = 6
wp_site eval '
use function PubliLeaf\Import\sample_suggestion;
$actual = [sample_suggestion("reflowable", 100), sample_suggestion("comic-archive", 31), sample_suggestion("page-document", 400), sample_suggestion("fixed-layout", 2)];
if ($actual !== [2, 4, 12, 1]) {
	WP_CLI::error("Sample suggestion is incorrect: " . implode(",", $actual));
}
'
echo 'PASS selected ranges and full-book samples stay marked and validated'
generate_sample
cover_action approve
assert_status 200 "$cover_url"
php -r 'exit(getimagesize($argv[1])["mime"] === "image/jpeg" ? 0 : 1);' "$work/body"
cp "$work/body" "$work/cbz-first-cover.jpg"
assert_status 200 -b "$work/admin.cookies" "$draft_url&cover_page=3"
cbz_preview_url=$(python3 -c "
import html, re, sys
print(html.unescape(re.search(r'href=\"([^\"]*action=publileaf_preview_cover[^\"]*)\"', open(sys.argv[1]).read()).group(1)))
" "$work/body")
assert_status 200 -b "$work/admin.cookies" "$cbz_preview_url"
cp "$work/body" "$work/cbz-selected-cover.jpg"
if cmp -s "$work/cbz-first-cover.jpg" "$work/cbz-selected-cover.jpg"; then
    echo 'CBZ cover page selection returned the default image.' >&2
    exit 1
fi
assert_status 200 "$cover_url"
cmp "$work/cbz-first-cover.jpg" "$work/body"
cover_action approve 3
assert_status 200 "$cover_url"
cmp "$work/cbz-selected-cover.jpg" "$work/body"
cover_action approve 7
grep -qi '^Location: .*cover_status=failed' "$work/headers"
assert_status 200 "$cover_url"
cmp "$work/cbz-selected-cover.jpg" "$work/body"
sample_action approve
assert_status 200 "$inline_sample_url"
grep -Fq 'alt="Comicseite 1"' "$work/body"
grep -Fq '<h2 dir="auto">Seite 1</h2>' "$work/body"
assert_absent 'Comicseite 2'
assert_absent 'pages/page-'
wp_site user meta update reader_one locale fr_FR --quiet
assert_status 200 -b "$work/creator.cookies" "$inline_sample_url"
grep -Fq 'alt="Comicseite 1"' "$work/body"
wp_site user meta delete reader_one locale --quiet
wp_site option update WPLANG fr_FR --quiet
assert_status 200 "$inline_sample_url"
grep -Fq 'alt="Page 1 de la bande dessinée"' "$work/body"
grep -Fq '<h2 dir="auto">Page 1</h2>' "$work/body"
grep -Fq '<h1 dir="auto">Extrait de lecture</h1>' "$work/body"
wp_site option update WPLANG de_DE --quiet
wp_site option update publileaf_interface_language lb_LU --quiet
assert_status 200 "$inline_sample_url"
grep -Fq '<html lang="lb-LU"' "$work/body"
grep -Fq '<h1 dir="auto">Liesprouf</h1>' "$work/body"
assert_status 200 "$inline_sample_page"
perl -0777 -ne 'exit !/<html\b[^>]*\blang="de(?:-DE)?"/i' "$work/body"
grep -Fq 'lang="lb-LU"' "$work/body"
grep -Fq 'Déi ganz Liesprouf opmaachen' "$work/body"
assert_status 200 -b "$work/creator.cookies" "$library&book=$draft"
grep -Fq 'Buchentwurf bearbeiten' "$work/body"
wp_site option delete publileaf_interface_language --quiet
echo 'PASS public Luxembourgish reader and embed leave the site and editorial locale unchanged'
assert_status 200 "$inline_sample_url&section=2"
grep -Fq 'alt="Comicseite 2"' "$work/body"
assert_status 404 "$sample_url&image=3"
restore_edition "$cbz_digest" "$no_cover_digest"
assert_status 200 "$inline_sample_url"
grep -Fq 'alt="Comicseite 1"' "$work/body"
restore_edition "$no_cover_digest" "$cbz_digest"
assert_status 200 -b "$work/creator.cookies" "$draft_url"
grep -Fq 'alt="Comicseite 2"' "$work/body"
grep -Fq 'CBZ mit Wasserzeichen herunterladen' "$work/body"
export_nonce=$(nonce_for_action publileaf_export_watermarked)
test -n "$export_nonce"
assert_status 403 -b "$work/other.cookies" --data-urlencode 'action=publileaf_export_watermarked' \
    --data-urlencode "book_id=$draft" --data-urlencode "_wpnonce=$export_nonce" "$save"
assert_status 303 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_export_watermarked' --data-urlencode "book_id=$draft" \
    --data-urlencode "_wpnonce=$export_nonce" --data-urlencode "export_edition=$no_cover_digest" \
    --data-urlencode 'watermark=TEST COPY' "$save"
grep -qi '^Location: .*epub_status=edition_changed' "$work/headers"
assert_status 200 -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_export_watermarked' --data-urlencode "book_id=$draft" \
    --data-urlencode "_wpnonce=$export_nonce" --data-urlencode "export_edition=$cbz_digest" \
    --data-urlencode 'watermark=TEST COPY' "$save"
grep -qi '^Content-Type: application/vnd.comicbook+zip' "$work/headers"
grep -qi '^Content-Disposition: attachment; filename="publileaf-watermarked-.*\.cbz"' "$work/headers"
grep -qi '^Cache-Control:.*no-store' "$work/headers"
cp "$work/body" "$work/watermarked.cbz"
php -r '
$source = new ZipArchive;
$output = new ZipArchive;
if (true !== $source->open($argv[1]) || true !== $output->open($argv[2]) || $source->numFiles !== $output->numFiles) {
    exit(1);
}
$pages = 0;
for ($i = 0; $i < $source->numFiles; ++$i) {
    $name = $source->getNameIndex($i);
    if ($output->getNameIndex($i) !== $name) {
        exit(1);
    }
    if ($name === "ComicInfo.xml") {
        if ($source->getFromIndex($i) !== $output->getFromIndex($i)) {
            exit(1);
        }
        continue;
    }
    $first = imagecreatefromstring($source->getFromIndex($i));
    $second = imagecreatefromstring($output->getFromIndex($i));
    if (!$first || !$second || imagesx($first) !== imagesx($second) || imagesy($first) !== imagesy($second)) {
        exit(1);
    }
    $changed = 0;
    for ($y = 0; $y < imagesy($first); ++$y) {
        for ($x = 0; $x < imagesx($first); ++$x) {
            $changed += imagecolorat($first, $x, $y) !== imagecolorat($second, $x, $y);
        }
    }
    if ($changed < 20 || $changed > imagesx($first) * imagesy($first) / 2) {
        exit(1);
    }
    ++$pages;
}
exit($pages === 6 ? 0 : 1);
' "$work/fixtures/comic.cbz" "$work/watermarked.cbz"
wp_site publileaf inspect-cbz "$work/watermarked.cbz" > "$work/marked-comic.json"
cmp "$work/comic.json" "$work/marked-comic.json"
test -z "$(find "$private" -name 'watermarked-*' -o -name 'marked-image-*')"
assert_status 200 "$cover_url"
cmp "$work/cbz-selected-cover.jpg" "$work/body"
assert_status 200 "$inline_sample_url"
grep -Fq 'alt="Comicseite 1"' "$work/body"
echo 'PASS private full CBZ download marks every page at original dimensions and preserves the master and approvals'
sample_action withdraw
cover_action withdraw
assert_status 404 "$inline_sample_url"
assert_status 404 "$cover_url"
cmp "$work/fixtures/comic.cbz" "$private/site-1-book-$draft/$cbz_digest.cbz"
echo 'PASS private CBZ import, natural order, bounded marked sample, cover approval and mixed-format edition history'

assert_status 200 -b "$work/admin.cookies" "${library}-hosting"
if [[ "$configured_for_pdf_test" == true ]]; then
    if ! grep -q 'data-publileaf-check="pdf" data-state="ready"' "$work/body"; then
        grep -E 'data-publileaf-check="pdf"' "$work/body" >&2 || true
        exit 1
    fi
    wp_site publileaf inspect-pdf "$work/fixtures/book.pdf" > "$work/pdf.json"
    python3 - "$work/pdf.json" <<'PYTEST'
import json
import sys

with open(sys.argv[1]) as metadata_file:
    metadata = json.load(metadata_file)
assert metadata["profile"] == "page-document"
assert metadata["title"] == "Synthetic PDF fixture"
assert metadata["authors"] == ["Example PDF Author"]
assert metadata["language"] is None
assert metadata["spine"] == [1, 2, 3, 4, 5, 6]
PYTEST
    import_fixture book pdf
    grep -qi '^Location: .*epub_status=saved' "$work/headers"
    pdf_digest=$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/fixtures/book.pdf")
    cmp "$work/fixtures/book.pdf" "$private/site-1-book-$draft/$pdf_digest.pdf"
    import_fixture pdf-invalid pdf
    grep -qi '^Location: .*epub_status=invalid_pdf' "$work/headers"
    import_fixture pdf-too-many-pages pdf
    grep -qi '^Location: .*epub_status=pdf_page_limit' "$work/headers"
    test "$(find "$private" -name '*.pdf' | wc -l | tr -d ' ')" = 1
    assert_status 200 -b "$work/creator.cookies" "$draft_url"
    grep -Fq 'Seitendokument (PDF)' "$work/body"
    grep -Fq 'Synthetic PDF fixture' "$work/body"
    assert_absent 'publileaf_export_watermarked'
    assert_status 404 "$cover_url"
    assert_status 404 "$inline_sample_url"
    generate_sample
    wp_site --user=admin_test eval '
    $id = (int) get_option("publileaf_test_draft");
    $edition = PubliLeaf\Import\edition($id);
    $sample = PubliLeaf\Import\read_sample($id, $edition);
    $source = PubliLeaf\Import\edition_directory($id) . "/" . $edition["digest"] . ".pdf";
    $first = base64_decode($sample[1]["jpeg"], true);
    $first_size = getimagesizefromstring($first);
    if (array_keys($sample) !== [1, 2] || $first === PubliLeaf\Import\Pdf_Inspector::cover($source)
        || $first_size["mime"] !== "image/jpeg" || [$first_size[0], $first_size[1]] !== [800, 960]
        || $first === base64_decode($sample[2]["jpeg"], true)) {
        WP_CLI::error("Expected exactly two distinct marked PDF pages with preserved proportions.");
    }
    '
    wp_site --user=admin_test eval-file "$repo_dir/tests/integration/pdf-time-limit.php" "$draft"
    cover_action approve 3
    assert_status 200 "$cover_url"
    grep -qi '^Content-Type: image/jpeg' "$work/headers"
    sample_action approve
    assert_status 200 "$inline_sample_url"
    grep -Fq 'alt="PDF-Seite 1"' "$work/body"
    assert_absent 'PDF-Seite 2'
    assert_absent 'Synthetic PDF fixture'
    assert_status 200 "$inline_sample_url&section=2"
    grep -Fq 'alt="PDF-Seite 2"' "$work/body"
    assert_status 404 "$sample_url&image=3"
    restore_edition "$pdf_digest" "$cbz_digest"
    assert_status 200 "$inline_sample_url"
    grep -Fq 'alt="PDF-Seite 1"' "$work/body"
    restore_edition "$cbz_digest" "$pdf_digest"
    assert_status 200 -b "$work/creator.cookies" "$draft_url"
    grep -Fq 'alt="PDF-Seite 2"' "$work/body"
    grep -Fq 'Leseprobe · Seite 1' "$work/body"
    sample_action withdraw
    cover_action withdraw
    assert_status 404 "$inline_sample_url"
    assert_status 404 "$cover_url"
    cmp "$work/fixtures/book.pdf" "$private/site-1-book-$draft/$pdf_digest.pdf"
    echo 'PASS PDF capability, private import, marked selected raster pages, cover, withdrawal and immutable source'
else
    grep -q 'data-publileaf-check="pdf" data-state="optional"' "$work/body"
    import_fixture book pdf
    grep -qi '^Location: .*epub_status=pdf_unavailable' "$work/headers"
    echo 'PASS a PDF sent without prepared pages is refused when there are no host tools'
fi

wp_site --user=admin_test eval '
for ($i = 1; $i <= 13; $i++) {
	$book = PubliLeaf\Catalogue\save_draft(0, "Fictional pagination draft " . $i);
	if (is_wp_error($book) || ! PubliLeaf\Catalogue\approve_listing($book, "Katalog-Testeintrag " . $i, "", "")) {
		WP_CLI::error("Could not prepare pagination fixture.");
	}
}
'
assert_status 200 "$catalogue_url"
test "$(grep -c '<article class="publileaf-book ' "$work/body")" = 12
grep -q 'publileaf_page=2' "$work/body"
assert_status 200 "$catalogue_url&publileaf_page=2"
test "$(grep -c '<article class="publileaf-book ' "$work/body")" = 1
grep -q 'Katalog-Testeintrag 1<' "$work/body"
assert_absent 'Fictional pagination draft'
# A bookmarked page behind the end shows the last page instead of nothing.
assert_status 200 "$catalogue_url&publileaf_page=3"
test "$(grep -c '<article class="publileaf-book ' "$work/body")" = 1
grep -q 'Katalog-Testeintrag 1<' "$work/body"
assert_status 200 "$block_url"
assert_absent 'Freigegebener Testtitel'
assert_absent 'publileaf_sample='
echo 'PASS explicit catalogue metadata, separate assets, withdrawal and catalogue pagination'

# The website shows a folder inside it, but not the private one.
served="$site/wp-content/uploads/publileaf-probe-check"
mkdir -p "$served"
test "$(wp_site eval "echo PubliLeaf\\Storage\\probe('$served')['state'];")" = exposed
test "$(wp_site eval "echo PubliLeaf\\Storage\\probe('$private')['state'];")" = not_found
test -z "$(find "$served" "$private" -mindepth 1 -maxdepth 1 -name 'publileaf-probe-*')"
rmdir "$served"
echo 'PASS the folder check finds a served folder and leaves no test file behind'

# A site that answers every address with its own page, also for an ordinary file, is down for
# maintenance or cannot reach itself gets a hint and is never blocked.
answering() { # PHP value that every request gets
    wp_site eval "add_filter( 'pre_http_request', static fn() => $1 ); \$d = realpath( PUBLILEAF_PRIVATE_DIR ); \$r = PubliLeaf\\Storage\\probe( \$d ); PubliLeaf\\Storage\\record_probe( \$d, \$r ); echo \$r['state'], ' ', PubliLeaf\\Storage\\upload_directory() ? 'open' : 'closed';"
}
page() { echo "array( 'headers' => array(), 'body' => 'A page for every address', 'response' => array( 'code' => $1, 'message' => '' ), 'cookies' => array() )"; }
test "$(answering "$(page 200)")" = 'unknown open'
test "$(answering "$(page 503)")" = 'unknown open'
test "$(answering "new WP_Error( 'http_request_failed', 'synthetic' )")" = 'unknown open'
echo 'PASS other pages raise no finding, and a site that cannot reach itself is not blocked'

# A redirect to another port is not followed, also where that port would show the file.
served_again="array( 'headers' => array(), 'body' => file_get_contents( glob( \$d . '/publileaf-probe-*/*' )[0] ), 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array() )"
moved="array( 'headers' => array( 'location' => 'http://127.0.0.1:1/elsewhere' ), 'body' => '', 'response' => array( 'code' => 301, 'message' => '' ), 'cookies' => array() )"
test "$(wp_site eval "\$d = realpath( PUBLILEAF_PRIVATE_DIR ); add_filter( 'pre_http_request', static fn( \$r, \$a, \$url ) => str_contains( \$url, '127.0.0.1:1/' ) ? $served_again : $moved, 10, 3 ); echo PubliLeaf\\Storage\\probe( \$d )['state'];")" = unknown
echo 'PASS the folder check does not follow a redirect to another port'

# A finding under another address: without an answer it stays, unless its domain no longer exists.
# The mock answers every request of its process, so nothing leaves and the record of outbound requests is taken off.
ordinary_file="array( 'headers' => array(), 'body' => file_get_contents( wp_upload_dir()['basedir'] . '/' . basename( \$url ) ), 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array() )"
former() { # address of the finding, PHP value that it returns, PHP to run first
    wp_site eval "${3:-} \$d = realpath( PUBLILEAF_PRIVATE_DIR ); PubliLeaf\\Storage\\record_probe( \$d, array( 'state' => 'exposed', 'url' => '$1' ) ); remove_all_filters( 'pre_http_request' ); add_filter( 'pre_http_request', static function ( \$r, \$a, \$url ) use ( \$d ) { return str_starts_with( \$url, '$1' ) ? $2 : ( str_ends_with( \$url, '.gif' ) ? $ordinary_file : $(page 404) ); }, 10, 3 ); \$found = PubliLeaf\\Storage\\probe( \$d ); PubliLeaf\\Storage\\record_probe( \$d, \$found ); echo \$found['state'], ' ', PubliLeaf\\Storage\\upload_directory() ? 'open' : 'closed';"
}
no_answer="new WP_Error( 'http_request_failed', 'synthetic' )"
test "$(former 'http://former.invalid/' "$no_answer")" = 'not_found open'
test "$(former 'http://former.invalid/' "$served_again")" = 'exposed closed'
# An answer from it counts, and a name with an umlaut is not taken for gone.
test "$(former 'http://former.invalid/' "$(page 503)")" = 'unknown closed'
test "$(former 'http://früher.invalid/' "$no_answer")" = 'unknown closed'
# The website's own domain and an address by number stay, and so does a server error.
test "$(former "$origin/former-address/" "$no_answer")" = 'unknown closed'
test "$(former "$origin/former-address/" "$(page 503)")" = 'unknown closed'
test "$(former 'http://203.0.113.5/private/' "$no_answer")" = 'unknown closed'
# Nor is a name gone that only the system knows, or that exists without an address.
cat >"$work/names.php" <<'PHP'
<?php
namespace PubliLeaf\Storage;
function gethostbynamel( string $host ) {
	return 'hosts-file.test' === $host ? array( '192.0.2.1' ) : false;
}
function dns_get_record( string $host, int $type ) {
	return 'mail-only.test' === $host && ( $type & DNS_MX ) ? array( array( 'type' => 'MX' ) ) : array();
}
PHP
test "$(former 'http://hosts-file.test/' "$no_answer" "require '$work/names.php';")" = 'unknown closed'
test "$(former 'http://mail-only.test/' "$no_answer" "require '$work/names.php';")" = 'unknown closed'
test "$(former 'http://nowhere.test/' "$no_answer" "require '$work/names.php';")" = 'not_found open'
wp_site eval "delete_site_option( PubliLeaf\\Storage\\EXPOSED_OPTION );"
echo 'PASS only a finding under a domain that is gone can be cleared without an answer'

test "$(wp_site eval "echo wp_roles()->roles['publileaf_creator']['name'];")" = 'PubliLeaf creator'
test "$(wp_site eval "echo translate_user_role( wp_roles()->roles['publileaf_creator']['name'] );")" = 'PubliLeaf-Redaktion'
echo 'PASS the role is named in the language of the screen'

# A server with rules of its own: the check asks for every kind of file a book leaves, asks as a
# visitor would, and trusts "nothing there" only while an ordinary file is served.
cat >"$work/server-rules.php" <<'PHP'
<?php
add_filter(
	'pre_http_request',
	static function ( $response, array $args, string $url ) use ( $rule ) {
		$reply = static fn( int $code, string $body = '' ): array => array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array() );
		if ( str_ends_with( $url, '.gif' ) ) {
			return match ( $rule ) {
				'everything-refused', 'uploads-blocked' => $reply( 403 ),
				// The earlier server of a website that moved has none of the new test files.
				'earlier-server'     => $reply( 404 ),
				default              => $reply( 200, file_get_contents( wp_upload_dir()['basedir'] . '/' . basename( $url ) ) ),
			};
		}
		if ( 'three-redirects' === $rule ) {
			$hop = preg_match( '/\?hop=(\d)/', $url, $found ) ? (int) $found[1] : 0;
			return $hop < 3 ? array( 'headers' => array( 'location' => strtok( $url, '?' ) . '?hop=' . ( $hop + 1 ) ), 'body' => '', 'response' => array( 'code' => 301, 'message' => '' ), 'cookies' => array() ) : $reply( 404 );
		}
		$file = PUBLILEAF_PRIVATE_DIR . '/' . implode( '/', array_slice( explode( '/', $url ), -2 ) );
		$send = is_file( $file ) ? $reply( 200, file_get_contents( $file ) ) : $reply( 404 );
		return match ( $rule ) {
			'only-books'            => str_ends_with( $url, '.epub' ) ? $send : $reply( 403 ),
			'only-pdf'              => str_ends_with( $url, '.pdf' ) ? $send : $reply( 404 ),
			'wordpress-turned-away' => str_contains( $args['user-agent'], 'WordPress' ) ? $reply( 403 ) : $send,
			'firewall'              => $reply( 406 ),
			'own-page'              => $reply( 200, 'A page for every address' ),
			'linked-visitors-only'  => str_contains( $args['user-agent'], 'Firefox' ) && home_url( '/' ) === ( $args['headers']['referer'] ?? '' ) ? $send : $reply( 403 ),
			'no-ending-served'      => str_contains( basename( $url ), '.' ) ? $reply( 403 ) : $send,
			'earlier-server'        => $reply( 404 ),
			default                 => $reply( 403 ),
		};
	},
	10,
	3
);
PHP
under_rule() { # name of the rule
    wp_site eval "\$rule = '$1'; require '$work/server-rules.php'; \$d = realpath( PUBLILEAF_PRIVATE_DIR ); \$r = PubliLeaf\\Storage\\probe( \$d ); PubliLeaf\\Storage\\record_probe( \$d, \$r ); echo \$r['state'], ' ', PubliLeaf\\Storage\\upload_directory() ? 'open' : 'closed';"
}
test "$(under_rule everything-refused)" = 'unknown open'
test "$(under_rule folder-refused)" = 'not_found open'
test "$(under_rule only-books)" = 'exposed closed'
test "$(under_rule everything-refused)" = 'unknown closed'
test "$(under_rule folder-refused)" = 'not_found open'
test "$(under_rule wordpress-turned-away)" = 'exposed closed'
test "$(under_rule firewall)" = 'unknown closed'
test "$(under_rule folder-refused)" = 'not_found open'
test "$(under_rule only-pdf)" = 'exposed closed'
test "$(under_rule own-page)" = 'not_found open'
test "$(under_rule linked-visitors-only)" = 'exposed closed'
test "$(under_rule folder-refused)" = 'not_found open'
test "$(under_rule no-ending-served)" = 'exposed closed'
test "$(under_rule three-redirects)" = 'not_found open'
test -z "$(find "$private" -maxdepth 1 -name 'publileaf-probe-*')"
echo 'PASS the folder check is not reassured by a server that refuses only some requests'

# A move to another server gives the folder a new place on the disk, also where its path, the website
# address and the database stay. The folder is tried from the web before the first upload there.
moved_here() {
    mv "$private" "$private.before"
    cp -a "$private.before" "$private"
    rm -rf -- "$private.before"
}
first_upload() { # name of the rule; says whether uploads are open, whether the website was asked and what is noted
    wp_site eval "\$rule = '$1'; require '$work/server-rules.php'; \$asked = 0; add_filter( 'pre_http_request', static function ( \$r ) use ( &\$asked ) { ++\$asked; return \$r; }, 20 ); \$open = PubliLeaf\\Storage\\upload_directory() ? 'open' : 'closed'; echo \$open, ' ', \$asked ? 'asked' : 'quiet', ' ', PubliLeaf\\Storage\\place_result( realpath( PUBLILEAF_PRIVATE_DIR ) ) ?? 'none';"
}
test "$(first_upload only-books)" = 'open quiet not_found'
moved_here
test "$(first_upload only-books)" = 'closed asked exposed'
test "$(first_upload only-books)" = 'closed quiet exposed'
wp_site eval "delete_site_option( PubliLeaf\\Storage\\EXPOSED_OPTION );"
moved_here
test "$(first_upload everything-refused)" = 'open asked unknown'
test "$(first_upload everything-refused)" = 'open quiet unknown'
moved_here
test "$(first_upload folder-refused)" = 'open asked not_found'
# The address may still lead to the earlier server: that is no result, and the check is repeated later.
an_hour_later() {
    wp_site eval "\$n = get_option( PubliLeaf\\Storage\\CHECKED_OPTION ); \$n['time'] -= 2 * HOUR_IN_SECONDS; update_option( PubliLeaf\\Storage\\CHECKED_OPTION, \$n );"
}
moved_here
test "$(first_upload earlier-server)" = 'open asked unknown'
test "$(first_upload only-books)" = 'open quiet unknown'
an_hour_later
test "$(first_upload only-books)" = 'closed asked exposed'
wp_site eval "delete_site_option( PubliLeaf\\Storage\\EXPOSED_OPTION );"
# A request that was cut off during its check does not start over at every upload.
moved_here
wp_site eval "PubliLeaf\\Storage\\note_place( realpath( PUBLILEAF_PRIVATE_DIR ), 'checking' );"
test "$(first_upload only-books)" = 'open quiet unknown'
test -z "$(find "$site/wp-content/uploads" -maxdepth 1 -name 'publileaf-probe-*.gif')"
# A control file that a killed check left behind goes with the next check after an hour.
touch -d '2 hours ago' "$site/wp-content/uploads/publileaf-probe-0000000000000000.gif"
moved_here
test "$(first_upload folder-refused)" = 'open asked not_found'
test ! -e "$site/wp-content/uploads/publileaf-probe-0000000000000000.gif"
# Through the website the test server cannot ask itself, so the first upload screen gets no result.
moved_here
login reader_one "$work/creator.cookies"
login admin_test "$work/admin.cookies"
upload_step="$origin/wp-admin/admin.php?page=publileaf&publileaf_step=upload"
assert_status 200 -b "$work/creator.cookies" "$upload_step"
grep -q 'data-publileaf-hint="unchecked"' "$work/body"
grep -q 'name="epub"' "$work/body"
assert_absent 'Einrichtung öffnen'
assert_status 200 -b "$work/admin.cookies" "$origin/wp-admin/admin.php?page=publileaf-hosting"
checked_nonce=$(grep -A3 'value="publileaf_confirm_storage"' "$work/body" | sed -n 's/.*name="_wpnonce" value="\([^"]*\)".*/\1/p' | head -n 1)
test -n "$checked_nonce"
assert_status 403 -b "$work/creator.cookies" -d 'action=publileaf_confirm_storage' -d "_wpnonce=$checked_nonce" "$origin/wp-admin/admin-post.php"
assert_status 403 -b "$work/admin.cookies" -d 'action=publileaf_confirm_storage' -d '_wpnonce=wrong' "$origin/wp-admin/admin-post.php"
assert_status 303 -b "$work/admin.cookies" -d 'action=publileaf_confirm_storage' -d "_wpnonce=$checked_nonce" "$origin/wp-admin/admin-post.php"
assert_status 200 -b "$work/creator.cookies" "$upload_step"
assert_absent 'data-publileaf-hint="unchecked"'
grep -q 'name="epub"' "$work/body"
echo 'PASS a new place is tried before its first upload'

# A server that does not hand out the uploads leaves the check without its proof. A warning that is out
# of date can then be taken back by hand, but not while an address still opens the folder.
rules_on_the_web() { # name of the rule
    printf "<?php\n\$rule = '%s';\nrequire '%s';\n" "$1" "$work/server-rules.php" >"$site/wp-content/mu-plugins/publileaf-test-rules.php"
}
storage_status() {
    wp_site eval 'echo PubliLeaf\Storage\configured_directory_status();'
}
setup_page="$origin/wp-admin/admin.php?page=publileaf-hosting"
mkdir -p "$site/wp-content/mu-plugins"
wp_site eval "PubliLeaf\\Storage\\record_probe( realpath( PUBLILEAF_PRIVATE_DIR ), array( 'state' => 'exposed', 'url' => '$origin/publileaf-no-such-folder/' ) );"
rules_on_the_web uploads-blocked
assert_status 200 -b "$work/admin.cookies" "$setup_page"
grep -q 'data-publileaf-check="web" data-state="unproven"' "$work/body"
release_nonce=$(grep -A3 'value="publileaf_confirm_storage"' "$work/body" | sed -n 's/.*name="_wpnonce" value="\([^"]*\)".*/\1/p' | head -n 1)
test -n "$release_nonce"
confirm() { # further fields
    assert_status 303 -b "$work/admin.cookies" -d 'action=publileaf_confirm_storage' -d "_wpnonce=$release_nonce" "$@" "$origin/wp-admin/admin-post.php"
}
confirm
test "$(storage_status)" = exposed
rules_on_the_web only-books
confirm -d 'publileaf_release=1'
test "$(storage_status)" = exposed
assert_status 200 -b "$work/admin.cookies" "$setup_page"
assert_absent 'name="publileaf_release"'
rules_on_the_web uploads-blocked
confirm -d 'publileaf_release=1'
test "$(storage_status)" = ready
rm -- "$site/wp-content/mu-plugins/publileaf-test-rules.php"
# A finding that another site of a network took back is tried again from here before the next upload.
wp_site eval "PubliLeaf\\Storage\\note_place( realpath( PUBLILEAF_PRIVATE_DIR ), 'exposed' );"
test "$(first_upload only-books)" = 'closed asked exposed'
wp_site eval "delete_site_option( PubliLeaf\\Storage\\EXPOSED_OPTION ); PubliLeaf\\Storage\\note_place( realpath( PUBLILEAF_PRIVATE_DIR ), 'confirmed' );"
echo 'PASS an outdated warning can be taken back where the uploads cannot be read'

# "I have checked it" tries the folder once more: it may have opened since the check without a result.
moved_here
rules_on_the_web everything-refused
assert_status 200 -b "$work/admin.cookies" "$setup_page"
place_nonce=$(grep -A3 'value="publileaf_confirm_storage"' "$work/body" | sed -n 's/.*name="_wpnonce" value="\([^"]*\)".*/\1/p' | head -n 1)
test -n "$place_nonce"
confirm_place() {
    assert_status 303 -b "$work/admin.cookies" -d 'action=publileaf_confirm_storage' -d "_wpnonce=$place_nonce" "$origin/wp-admin/admin-post.php"
}
noted() {
    wp_site eval 'echo PubliLeaf\Storage\place_result( realpath( PUBLILEAF_PRIVATE_DIR ) );'
}
rules_on_the_web only-books
confirm_place
test "$(storage_status)" = exposed
wp_site eval "delete_site_option( PubliLeaf\\Storage\\EXPOSED_OPTION ); PubliLeaf\\Storage\\note_place( realpath( PUBLILEAF_PRIVATE_DIR ), 'unknown' );"
rules_on_the_web everything-refused
confirm_place
test "$(storage_status)" = ready
test "$(noted)" = confirmed
rm -- "$site/wp-content/mu-plugins/publileaf-test-rules.php"
echo 'PASS the own check is taken only while no address opens the folder'

# A finding closes uploads and stays until a complete check no longer opens the folder.
found() {
    wp_site eval "PubliLeaf\\Storage\\record_probe(realpath(PUBLILEAF_PRIVATE_DIR), array('state' => '$1', 'url' => '$2'));"
}
folder_state() {
    wp_site eval 'echo PubliLeaf\Storage\configured_directory_status(), " ", PubliLeaf\Storage\upload_directory() ? "open" : "closed", " ", PubliLeaf\Storage\verified_directory() ? "readable" : "unreadable";'
}
test "$(folder_state)" = 'ready open readable'
# A replacement form that was opened before the finding.
assert_status 200 -b "$work/creator.cookies" "$draft_url"
replace_nonce=$(nonce_for_action publileaf_import_epub)
test -n "$replace_nonce"
stored_books=$(find "$private" -type f \( -name '*.epub' -o -name '*.cbz' -o -name '*.pdf' \) | wc -l)
found exposed "$origin/publileaf-no-such-folder/"
test "$(folder_state)" = 'exposed closed readable'
assert_status 303 -b "$work/creator.cookies" -F 'action=publileaf_import_epub' -F "book_id=$draft" \
    -F "_wpnonce=$replace_nonce" -F "epub=@$work/fixtures/no-cover.epub" "$save"
grep -qi '^Location: .*epub_status=storage_unavailable' "$work/headers"
test "$(find "$private" -type f \( -name '*.epub' -o -name '*.cbz' -o -name '*.pdf' \) | wc -l)" = "$stored_books"
assert_status 200 -b "$work/creator.cookies" "$draft_url"
assert_absent 'id="publileaf-epub"'
found unknown ''
test "$(folder_state)" = 'exposed closed readable'
assert_status 200 -b "$work/admin.cookies" "$library"
grep -q 'data-publileaf-hint="exposed"' "$work/body"
assert_status 200 -b "$work/admin.cookies" "$library&publileaf_step=upload"
grep -q 'PubliLeaf nimmt vorerst keine neuen Buchdateien an' "$work/body"
assert_absent 'name="epub"'
# The test server answers one request at a time, so this check cannot finish and keeps the finding.
assert_status 200 -b "$work/admin.cookies" "$origin/wp-admin/admin.php?page=publileaf-hosting"
grep -q 'data-publileaf-check="storage" data-state="attention"' "$work/body"
grep -q 'data-publileaf-check="web" data-state="unknown"' "$work/body"
grep -q 'lassen sich im Web öffnen' "$work/body"
grep -q 'Zahlungsanbieter verlangen für jeden Verkauf eigene Gebühren.' "$work/body"
assert_absent 'data-publileaf-check="storage" data-state="ready"'
test "$(folder_state)" = 'exposed closed readable'
test "$(wp_site eval "\$r = PubliLeaf\\Storage\\probe(realpath(PUBLILEAF_PRIVATE_DIR)); PubliLeaf\\Storage\\record_probe(realpath(PUBLILEAF_PRIVATE_DIR), \$r); echo \$r['state'];")" = not_found
test "$(folder_state)" = 'ready open readable'
echo 'PASS a folder the website shows closes uploads until a complete check no longer opens it'
wp_site --user=admin_test eval '
foreach ( array(
	array( "Suchbuch Eins", "Fiktive Person", array( "series" => "Gartenreihe", "volume" => "1", "isbn" => "978-3-16-148410-0", "language" => "fr", "categories" => "Garten, Kochen" ) ),
	array( "Suchbuch Zwei", "Erika Ärger", array( "series" => "Gartenreihe", "volume" => "2", "language" => "de", "categories" => "Garten" ) ),
) as $entry ) {
	$book = PubliLeaf\Catalogue\save_draft(0, $entry[0]);
	$details = PubliLeaf\Catalogue\detail_fields($entry[2]);
	if (is_wp_error($book) || null === $details || ! PubliLeaf\Catalogue\approve_listing($book, $entry[0], $entry[1], "", $details)) {
		WP_CLI::error("Could not prepare search fixture.");
	}
}
'
cards() { grep -c '<article class="publileaf-book ' "$work/body" || true; }
titles() { grep -o 'Suchbuch [A-Za-z]*' "$work/body" | uniq | tr '\n' ' '; }
assert_status 200 "$catalogue_url"
grep -q '<form class="publileaf-catalogue-search"' "$work/body"
grep -q 'name="page_id" value="' "$work/body" || grep -q 'name="p" value="' "$work/body"
grep -q '<option value="Gartenreihe">Gartenreihe</option>' "$work/body"
assert_status 200 "$catalogue_url&publileaf_q=%C3%A4rger"
test "$(cards)" = 1
grep -q 'Suchbuch Zwei' "$work/body"
grep -q 'Alle Bücher anzeigen' "$work/body"
assert_status 200 "$catalogue_url&publileaf_language=fr"
test "$(titles)" = 'Suchbuch Eins '
assert_status 200 "$catalogue_url&publileaf_category=Kochen"
test "$(titles)" = 'Suchbuch Eins '
assert_status 200 "$catalogue_url&publileaf_series=Gartenreihe&publileaf_sort=series"
test "$(titles)" = 'Suchbuch Eins Suchbuch Zwei '
assert_status 200 "$catalogue_url"
test "$(titles)" = 'Suchbuch Zwei Suchbuch Eins '
assert_status 200 "$catalogue_url&publileaf_sort=title"
grep -q 'publileaf_sort=title&#038;publileaf_page=2' "$work/body"
assert_status 200 "$catalogue_url&publileaf_sort=title&publileaf_page=2"
test "$(titles)" = 'Suchbuch Eins Suchbuch Zwei '
assert_status 200 "$catalogue_url&publileaf_sort=title&publileaf_page=99"
test "$(titles)" = 'Suchbuch Eins Suchbuch Zwei '
assert_status 200 "$catalogue_url&publileaf_q=978-3-16-148410-0"
test "$(titles)" = 'Suchbuch Eins '
assert_status 200 "$catalogue_url&publileaf_q=Fictional+pagination+draft"
test "$(cards)" = 0
assert_status 200 "$catalogue_url&publileaf_q=0"
grep -q 'publileaf-catalogue-search' "$work/body"
grep -q 'Alle Bücher anzeigen' "$work/body"
wp_site --user=admin_test eval '
$book = PubliLeaf\Catalogue\save_draft(0, "Zurueckgezogen");
PubliLeaf\Catalogue\approve_listing($book, "Suchbuch Weg", "", "") || WP_CLI::error("Could not approve.");
PubliLeaf\Catalogue\withdraw_listing($book) || WP_CLI::error("Could not withdraw.");
'
assert_status 200 "$catalogue_url&publileaf_q=Suchbuch+Weg"
test "$(cards)" = 0
assert_status 200 "$catalogue_url&publileaf_q=gibtesnicht"
test "$(cards)" = 0
grep -q 'Kein Buch passt zu dieser Suche.' "$work/body"
assert_status 200 "$catalogue_url&publileaf_q%5B%5D=x&publileaf_sort=wrong"
test "$(cards)" = 12
hidden_filters=$(wp_site post create --post_title='Synthetic plain catalogue' --post_status=publish \
    --post_content='[publileaf_catalogue filters="no"]' --porcelain)
assert_status 200 "$origin/?p=$hidden_filters&publileaf_q=gibtesnicht"
assert_absent 'publileaf-catalogue-search'
test "$(cards)" = 12
echo 'PASS catalogue search, filters and sorting over approved entries only'
assert_status 200 "$catalogue_url"
assert_absent '<div inert>'
assert_status 200 -b "$work/admin.cookies" "$template_url&template=$catalog_template"
grep -q '<div inert>[[:space:]]*<form class="publileaf-catalogue-search"' "$work/body"
assert_absent 'Undefined array key'
echo 'PASS the template preview shows the search form of the website, without letting it be used'
wp_site --user=admin_test eval '
$book = (int) current( get_posts( array( "post_type" => "publileaf_book", "post_status" => "draft", "meta_key" => PubliLeaf\Catalogue\PUBLIC_LISTING_META, "fields" => "ids" ) ) );
$options = PubliLeaf\Embeds\appearance_options();
foreach ( array( "book", "catalog" ) as $type ) {
    foreach ( array_keys( $options[ $type ] ) as $view ) {
        foreach ( array_keys( $options["styles"] ) as $style ) {
            $html = PubliLeaf\Embeds\render_snippet_config( array( "type" => $type, "view" => $view, "style" => $style, "book_id" => $book ) );
            str_contains( $html, "publileaf-view-$view" ) && str_contains( $html, "publileaf-style-$style" ) || WP_CLI::error( "The $type template has no $view in $style." );
        }
    }
}
'
echo 'PASS every view and style of a book and catalogue template renders'
for kind in book sample; do
    empty_template=$(wp_site --user=admin_test eval "echo PubliLeaf\\Embeds\\create_snippet( 'Leer', array( 'type' => '$kind' ) );")
    assert_status 200 -b "$work/admin.cookies" "$template_url&template=$empty_template"
    case $kind in
        book) grep -q 'Wähle oben ein Buch, das online ist' "$work/body" ;;
        sample) grep -q 'Wähle oben ein Buch mit öffentlicher Leseprobe' "$work/body" ;;
    esac
done
echo 'PASS an empty template preview says which book to choose'

# Text from visitors and books is shown as it is, on pages with blocks and with shortcodes.
canary="$site/wp-content/mu-plugins/publileaf-test-canary.php"
ran="$site/wp-content/publileaf-test-canary.log"
cp "$repo_dir/tests/integration/canary-shortcodes.php" "$canary"
read -r block_page short_page < <(wp_site --user=admin_test eval-file "$repo_dir/tests/integration/shortcode-text.php" "$work/fixtures")
rm -f -- "$ran"
for page in "$block_page" "$short_page"; do
    assert_status 200 "$origin/?page_id=$page"
    grep -q 'other-shortcode' "$work/body"
    grep -q '&#091;publileaf_canary from=title]' "$work/body"
    grep -q 'alt="Cover &#091;publileaf_canary from=alt]"' "$work/body"
    grep -q '&#091;publileaf_canary from=summary]' "$work/body"
    assert_absent '[publileaf_canary'
    assert_status 200 "$origin/?page_id=$page&publileaf_q=%5Bpublileaf_canary+from%3Dsearch%5D"
    grep -q 'value="&#091;publileaf_canary from=search]"' "$work/body"
    assert_absent '[publileaf_canary'
    for parameter in language series category sort page; do
        assert_status 200 "$origin/?page_id=$page&publileaf_$parameter=%5Bpublileaf_canary+from%3D$parameter%5D"
        assert_absent '[publileaf_canary'
    done
done
if [[ -e "$ran" ]]; then
    echo 'Text of a book or a visitor was run as a shortcode:' >&2
    cat "$ran" >&2
    exit 1
fi
wp_site --user=admin_test eval 'foreach ( get_option( "publileaf_test_canary_posts" ) as $id ) { wp_delete_post( $id, true ); }'
rm -- "$canary"
echo 'PASS text from books and visitors is never run as a shortcode'

# shellcheck source=tests/integration/screens.sh
source "$repo_dir/tests/integration/screens.sh"
# shellcheck source=tests/integration/view-switch.sh
source "$repo_dir/tests/integration/view-switch.sh"

wp_site eval-file "$repo_dir/tests/integration/assistant.php" "$work/fixtures/reflowable.epub"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/unusual-books.php" "$work/fixtures"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/retry-sample.php" "$work/fixtures"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/abandoned-files.php"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/folder-owner.php"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/interrupted.php" "$work/fixtures"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/file-type.php" "$work/fixtures"
wp_site --user=admin_test eval-file "$repo_dir/tests/integration/storage-owner.php" "$work/fixtures"

# A listing form shown before the file was replaced approves only the file that it showed.
cat >"$work/store-edition.php" <<'PHPTEST'
<?php
list( $book, $file ) = $args;
$book = (int) $book ? (int) $book : PubliLeaf\Catalogue\save_draft( 0, 'Fixture for a listing form' );
PubliLeaf\Import\with_edition_lock(
	$book,
	static function ( string $directory ) use ( $book, $file ): void {
		$temporary = tempnam( $directory, 'publication-' );
		copy( $file, $temporary );
		PubliLeaf\Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
		if ( is_file( $temporary ) ) {
			unlink( $temporary );
		}
	}
);
echo $book;
PHPTEST
listed=$(wp_site --user=admin_test eval-file "$work/store-edition.php" 0 "$work/fixtures/reflowable.epub")
assert_status 200 -b "$work/admin.cookies" "$library&book=$listed"
listing_nonce=$(nonce_for_action publileaf_save_listing)
shown=$(grep -oE 'name="listing_file" value="epub:[a-f0-9]{64}"' "$work/body" | grep -oE '[a-f0-9]{64}')
wp_site --user=admin_test eval-file "$work/store-edition.php" "$listed" "$work/fixtures/no-cover.epub" >/dev/null
assert_status 303 -b "$work/admin.cookies" --data-urlencode 'action=publileaf_save_listing' \
    --data-urlencode "book_id=$listed" --data-urlencode "_wpnonce=$listing_nonce" --data-urlencode 'listing_operation=approve' \
    --data-urlencode "listing_file=epub:$shown" --data-urlencode 'listing_title=Fictional listing' \
    --data-urlencode 'listing_author=Fictional creator' --data-urlencode 'listing_summary=Synthetic summary' "$save"
grep -qi '^Location: .*listing_status=approved' "$work/headers"
# A form that met a busy book keeps the file it showed for the next attempt.
exec 8>>"$private/site-1-book-$listed/.lock"
flock 8
assert_status 303 -b "$work/admin.cookies" --data-urlencode 'action=publileaf_save_listing' \
    --data-urlencode "book_id=$listed" --data-urlencode "_wpnonce=$listing_nonce" --data-urlencode 'listing_operation=approve' \
    --data-urlencode "listing_file=epub:$shown" --data-urlencode 'listing_title=Fictional listing' \
    --data-urlencode 'listing_author=Fictional creator' --data-urlencode 'listing_summary=Synthetic summary' "$save"
flock -u 8
exec 8>&-
grep -qi '^Location: .*listing_status=busy' "$work/headers"
assert_status 200 -b "$work/admin.cookies" "$library&book=$listed&listing_status=busy"
grep -Fq "name=\"listing_file\" value=\"epub:$shown\"" "$work/body"
wp_site eval "if (!PubliLeaf\\Catalogue\\file_was_reviewed($listed, 'epub', '$shown') || PubliLeaf\\Catalogue\\file_was_reviewed($listed, 'epub', PubliLeaf\\Import\\edition($listed)['digest'])) { WP_CLI::error('An approval covers a file that its form did not show.'); }"
wp_site post delete "$listed" --force --quiet
echo 'PASS an approval covers only the file that its form showed'

# Some hosts switch these functions off. The folder is noted all the same.
mkdir "$work/no-links"
echo 'disable_functions=link,chown,chmod' >"$work/no-links/limits.ini"
cat >"$work/no-links.php" <<'PHPTEST'
<?php
if ( function_exists( 'link' ) || function_exists( 'chown' ) || function_exists( 'chmod' ) ) {
	WP_CLI::error( 'The functions are not switched off.' );
}
$folder = sys_get_temp_dir() . '/publileaf-no-links-' . bin2hex( random_bytes( 6 ) );
mkdir( $folder, 0700 );
$note = $folder . '/' . PubliLeaf\Storage\OWNER_FILE;
if ( ! PubliLeaf\Storage\accepts_files( $folder ) || 'mine' !== PubliLeaf\Storage\owner_state( $folder ) || 0600 !== ( fileperms( $note ) & 0777 ) ) {
	WP_CLI::error( 'The folder is not noted where link, chown and chmod are switched off.' );
}
unlink( $note );
rmdir( $folder );
// A book is stored all the same.
$book = PubliLeaf\Catalogue\save_draft( 0, 'Fixture without chmod' );
PubliLeaf\Import\with_edition_lock(
	$book,
	static function ( string $directory ) use ( $book, $args ): void {
		$temporary = tempnam( $directory, 'publication-' );
		copy( $args[0], $temporary );
		PubliLeaf\Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
	}
);
if ( ! PubliLeaf\Import\edition( $book ) ) {
	WP_CLI::error( 'No book is stored where chmod is switched off.' );
}
wp_delete_post( $book, true );
PHPTEST
PHP_INI_SCAN_DIR=":$work/no-links" wp_site --user=admin_test eval-file "$work/no-links.php" "$work/fixtures/no-cover.epub"
echo 'PASS the folder is noted and a book stored on a host that switched off link, chown and chmod'

# A folder noted for another installation: only an administrator takes it over, and only with the box ticked.
owner="$private/publileaf-owner.json"
mine=$(cat "$owner")
printf '{"address":"copy.invalid","database":"0"}' >"$owner"
assert_status 200 -b "$work/admin.cookies" "${library}-hosting"
grep -q 'data-publileaf-check="storage" data-state="attention"' "$work/body"
takeover=$(nonce_for_action publileaf_claim_storage)
test -n "$takeover"
# The way to take it over is offered also while the web shows the folder.
# The mock answers every request of its process, so the record of outbound requests is taken off.
wp_site --user=admin_test eval '
remove_all_filters( "pre_http_request" );
add_filter( "pre_http_request", static fn() => new WP_Error( "down", "down" ) );
PubliLeaf\Storage\record_probe( realpath( PUBLILEAF_PRIVATE_DIR ), array( "state" => "exposed", "url" => "http://former.invalid/" ) );
ob_start();
PubliLeaf\Admin\render_setup();
$page = ob_get_clean();
delete_site_option( PubliLeaf\Storage\EXPOSED_OPTION );
$warning = esc_html__( "A copy of this website with an older version of PubliLeaf ignores which website the folder belongs to and can delete the original files. Give every copy a folder of its own.", "publileaf" );
$stay = esc_html__( "If this website is a copy of another one, do not move the folder, because the original uses it. Give the copy a folder of its own.", "publileaf" );
if ( ! str_contains( $page, "former.invalid" ) || ! str_contains( $page, "publileaf_claim_storage" ) || ! str_contains( $page, "copy.invalid" ) || ! str_contains( $page, $warning ) || ! str_contains( $page, $stay ) ) {
	WP_CLI::error( "An open folder of another website cannot be taken over, or a copy is not told to leave it." );
}
'
claim=(--data-urlencode 'action=publileaf_claim_storage' --data-urlencode "_wpnonce=$takeover")
assert_status 403 -b "$work/creator.cookies" "${claim[@]}" --data-urlencode 'storage_mine=1' "$save"
assert_status 303 -b "$work/admin.cookies" "${claim[@]}" "$save"
grep -q 'copy.invalid' "$owner"
assert_status 303 -b "$work/admin.cookies" "${claim[@]}" --data-urlencode 'storage_mine=1' "$save"
test "$(cat "$owner")" = "$mine"
echo 'PASS an administrator takes over the private folder after saying nothing else uses it'

mkdir "$work/small-upload" "$work/no-images"
echo 'upload_max_filesize=1M' >"$work/small-upload/limits.ini"
printf '%s\n' 'upload_max_filesize=1M' \
    'disable_functions=imagecreatefromstring,imagecreatetruecolor,imagettftext,imagettfbbox,imagetypes,imagejpeg,imagepng,imagewebp' \
    >"$work/no-images/limits.ini"
for host in small-upload no-images; do
    PHP_INI_SCAN_DIR=":$work/$host" wp_site --user=admin_test eval-file "$repo_dir/tests/integration/limited-host.php" "$work/fixtures" "$host"
done


wp_site eval-file "$repo_dir/tests/integration/saved-work.php" "$work/fixtures/reflowable.epub"

# A full copy may take longer than PHP allows by default, and one that runs out of time leaves nothing behind.
php -r '
$page = imagecreatetruecolor(2500, 3500);
imagefilledrectangle($page, 0, 0, 2499, 3499, imagecolorallocate($page, 240, 236, 228));
imagefilledellipse($page, 1250, 1750, 1800, 2400, imagecolorallocate($page, 40, 90, 160));
ob_start();
imagejpeg($page, null, 75);
$jpeg = ob_get_clean();
$zip = new ZipArchive;
$zip->open($argv[1], ZipArchive::CREATE);
for ($i = 1; $i <= 30; $i++) {
    $zip->addFromString(sprintf("page-%02d.jpg", $i), $jpeg);
}
$zip->close();
' "$work/fixtures/slow-comic.cbz"
import_fixture slow-comic cbz
grep -qi '^Location: .*epub_status=saved' "$work/headers"
slow_digest=$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/fixtures/slow-comic.cbz")
export_slow_comic() {
    assert_status 200 -b "$work/creator.cookies" "$draft_url"
    assert_status "$1" -b "$work/creator.cookies" \
        --data-urlencode 'action=publileaf_export_watermarked' --data-urlencode "book_id=$draft" \
        --data-urlencode "_wpnonce=$(nonce_for_action publileaf_export_watermarked)" \
        --data-urlencode "export_edition=$slow_digest" --data-urlencode 'watermark=TEST COPY' "$save"
}
time_probe="$site/wp-content/mu-plugins/publileaf-test-time.php"
mkdir -p "$(dirname "$time_probe")"
probe_dir=$(dirname "$time_probe")
cat >"$time_probe" <<'PHP'
<?php
add_action( 'admin_post_publileaf_export_watermarked', static function (): void {
	// A host that stops PHP after one second, or one that allows ten minutes.
	set_time_limit( is_file( __DIR__ . '/publileaf-test-long-host' ) ? 600 : 1 );
	// How the request ended, recorded before the plugin's own cleanup runs.
	register_shutdown_function( static function (): void {
		$left = array_merge(
			(array) glob( PUBLILEAF_PRIVATE_DIR . '/site-1-book-*/watermarked-*' ),
			(array) glob( PUBLILEAF_PRIVATE_DIR . '/site-1-book-*/marked-image-*' )
		);
		file_put_contents(
			__DIR__ . '/publileaf-test-shutdown',
			ini_get( 'max_execution_time' ) . "\n" . count( $left ) . "\n" . ( error_get_last()['message'] ?? '' ) . "\n"
		);
	} );
	// A host with output buffering, which would hold a whole large copy in memory.
	ob_start( static function ( string $chunk ): string {
		if ( str_starts_with( $chunk, 'PK' ) ) {
			touch( __DIR__ . '/publileaf-test-buffered' );
		}
		return $chunk;
	} );
}, 0 );
if ( is_file( __DIR__ . '/publileaf-test-short-export' ) ) {
	add_filter( 'publileaf_export_time_limit', static fn(): int => 1 );
}
if ( is_file( __DIR__ . '/publileaf-test-failing-export' ) ) {
	// The copy cannot be written once it has been started and noted.
	add_action( 'added_post_meta', static function ( $meta_id, $book, $key ): void {
		$folder = PUBLILEAF_PRIVATE_DIR . '/site-1-book-' . $book;
		if ( '_publileaf_export_unfinished' === $key && chmod( $folder, 0500 ) ) {
			register_shutdown_function( 'chmod', $folder, 0700 );
		}
	}, 10, 3 );
}
if ( is_file( __DIR__ . '/publileaf-test-slow-export' ) ) {
	// Long enough for the browser to give up before anything is sent.
	add_action( 'admin_post_publileaf_export_watermarked', static function (): void {
		sleep( 3 );
	}, 1 );
}
PHP
# Whether the book screen says that a copy did not arrive.
reports_missed_copy() {
    assert_status 200 -b "$work/creator.cookies" "$draft_url"
    grep -q 'publileaf-export-missed' "$work/body"
}
probed() { # line of the record the last export left
    assert_status 200 -b "$work/creator.cookies" "$draft_url"
    sed -n "$1p" "$probe_dir/publileaf-test-shutdown"
}
# Files a killed PHP process left two days ago, and one a request is still writing.
book_dir="$private/site-1-book-$draft"
printf x >"$book_dir/publication-left-behind"
printf x >"$book_dir/sample-in-use"
php -r 'touch($argv[1], time() - 2 * 86400);' "$book_dir/publication-left-behind"
problems=''
export_slow_comic 200
grep -qi '^Content-Type: application/vnd.comicbook+zip' "$work/headers"
test "$(head -c 2 "$work/body")" = PK
test ! -e "$probe_dir/publileaf-test-buffered"
python3 - "$work/body" <<'PY' || problems+=' the page images were compressed again;'
import sys, zipfile
sys.exit(0 if all(entry.compress_type == zipfile.ZIP_STORED for entry in zipfile.ZipFile(sys.argv[1]).infolist()) else 1)
PY
[[ ! -e "$book_dir/publication-left-behind" ]] || problems+=' an old temporary file was kept;'
test -e "$book_dir/sample-in-use"
rm -- "$book_dir/sample-in-use"
rm -f -- "$book_dir/publication-left-behind"
[[ "$(probed 1)" == 300 ]] || problems+=' the host limit of one second was not raised;'
touch "$probe_dir/publileaf-test-long-host"
export_slow_comic 200
[[ "$(probed 1)" == 600 ]] || problems+=' a longer host limit was lowered;'
rm -- "$probe_dir/publileaf-test-long-host"
! reports_missed_copy || problems+=' a copy that was sent is reported as lost;'
touch "$probe_dir/publileaf-test-short-export"
export_slow_comic 500
# It stopped at the time limit, with private files on disk at that moment.
[[ "$(probed 2)" -ge 1 ]]
[[ "$(probed 3)" == 'Maximum execution time'* ]]
test -z "$(find "$private" -name 'watermarked-*' -o -name 'marked-image-*')"
reports_missed_copy || problems+=' a copy stopped by the time limit is not reported;'
rm -- "$probe_dir/publileaf-test-short-export"
export_slow_comic 200
! reports_missed_copy || problems+=' the report stayed after a copy that was sent;'
# A browser that hangs up before the copy is sent.
touch "$probe_dir/publileaf-test-slow-export"
assert_status 200 -b "$work/creator.cookies" "$draft_url"
curl -sS --max-time 1 -o /dev/null -b "$work/creator.cookies" \
    --data-urlencode 'action=publileaf_export_watermarked' --data-urlencode "book_id=$draft" \
    --data-urlencode "_wpnonce=$(nonce_for_action publileaf_export_watermarked)" \
    --data-urlencode "export_edition=$slow_digest" --data-urlencode 'watermark=TEST COPY' "$save" 2>/dev/null || true
# The test server answers one request at a time, so this one comes after the export.
reports_missed_copy || problems+=' a copy nobody received is not reported;'
rm -- "$probe_dir/publileaf-test-slow-export"
export_slow_comic 200
# A copy that cannot be made: the reason arrives with the redirect, or else on the next visit.
touch "$probe_dir/publileaf-test-failing-export"
export_slow_comic 303
failed_address=$(sed -n 's/^[Ll]ocation: //p' "$work/headers" | tr -d '\r')
[[ "$failed_address" == *epub_status=export_failed* ]]
assert_status 200 -b "$work/creator.cookies" "$failed_address"
! grep -q 'publileaf-export-missed' "$work/body" || problems+=' a reason was told twice on one screen;'
! reports_missed_copy || problems+=' a reason that arrived was told again;'
export_slow_comic 303
reports_missed_copy || problems+=' the reason of a copy that failed unseen is lost;'
! reports_missed_copy || problems+=' the reason of a failed copy stayed for good;'
rm -- "$time_probe" "$probe_dir/publileaf-test-failing-export" "$probe_dir/publileaf-test-shutdown"
if [[ -n "$problems" ]]; then
    echo "Full copy:$problems" >&2
    exit 1
fi
echo 'PASS a full copy gets its own time limit, and one that runs out of time leaves no private files'

wp_site --user=admin_test eval-file "$repo_dir/tests/integration/export-note.php" "$draft"

wp_site eval-file "$repo_dir/tests/integration/archive-refusals.php"

delete_screen="$library&book=$draft&delete=1"
assert_status 200 -b "$work/admin.cookies" "$delete_screen"
assert_status 403 -b "$work/other.cookies" "$delete_screen"
assert_status 403 -b "$work/admin.cookies" --data-urlencode 'action=publileaf_delete_book' \
    --data-urlencode "book_id=$draft" --data-urlencode 'confirm=1' "$save"
[[ "$(wp_site post get "$draft" --field=post_status)" == 'draft' ]]
echo 'PASS deleting a book needs access to it and the form of its confirmation screen'

wp_site eval-file "$repo_dir/tests/integration/deletion.php" "$work/fixtures/reflowable.epub"
wp_site eval-file "$repo_dir/tests/integration/book-history.php" "$work/fixtures/reflowable.epub"
wp_site eval-file "$repo_dir/tests/integration/account-storage.php" "$work/fixtures/reflowable.epub"
wp_site eval-file "$repo_dir/tests/integration/sign-in-advice.php"

wp_site plugin deactivate publileaf
wp_site plugin activate publileaf
wp_site plugin deactivate publileaf
wp_site plugin uninstall publileaf
[[ "$(wp_site post get "$draft" --field=post_status)" == 'draft' ]]
echo 'PASS deactivation, reactivation and default uninstall preserve the draft'

if [[ -s "$record" ]]; then
    echo 'PubliLeaf started these requests:' >&2
    cat "$record" >&2
    exit 1
fi
echo 'PASS PubliLeaf code started no request through the WordPress HTTP API'
