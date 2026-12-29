# shellcheck shell=bash
# The book assistant over HTTP. Sourced by run.sh, which provides the site, the logins and the helpers.

field_value() { # name [page]
    sed -n "s/.*name=\"$1\" value=\"\([A-Za-z0-9]*\)\".*/\1/p" "${2:-$work/body}" | head -n 1
}
redirect_has() {
    grep -qi "^Location: .*$1" "$work/headers" || {
        printf 'Expected a redirect with %s, got: %s\n' "$1" "$(grep -i '^Location:' "$work/headers")" >&2
        exit 1
    }
}
heading() { wp_site eval "echo esc_html__( '$1', 'publileaf' );"; }
redirected_book() { sed -n 's/^Location: .*publileaf_book=\([0-9]*\).*/\1/ip' "$work/headers"; }
draft_count() {
    wp_site post list --post_type=publileaf_book --post_status=draft --format=count
}
# What is public about a book: page, cover and sample as three digits.
visible() {
    wp_site eval "echo (int) (bool) PubliLeaf\\Catalogue\\public_listing($1), (int) (bool) PubliLeaf\\Catalogue\\public_cover($1), (int) (bool) PubliLeaf\\Catalogue\\approved_sample($1);"
}
# The assistant works under a policy that allows only files from the site itself.
assert_self_contained() {
    python3 - "$work/body" <<'PY'
import re
import sys

html = open(sys.argv[1]).read()
part = html[html.index('class="publileaf-assistant'):html.index('<!-- /publileaf-assistant -->')]
found = re.search(r'<style|<script|\sstyle=|\son[a-z]+=|="data:', part)
if found:
    sys.exit('Inline code in the assistant: ' + part[found.start() - 80:found.end() + 80])
PY
}
assistant_page() { # jar book step
    assert_status 200 -b "$1" "$library&publileaf_book=$2&publileaf_step=$3"
    grep -q "data-step=\"$3\"" "$work/body" || { echo "Expected the $3 step." >&2; exit 1; }
    assert_self_contained
    cp "$work/body" "$work/form"
}
# Send the form of the last page assistant_page() showed, also again. A redirect has no body.
# Extra arguments are passed to curl.
assistant_post() { # expected-status jar book step operation [curl arguments]
    local expected=$1 jar=$2 book=$3 step=$4 operation=$5 nonce revision
    shift 5
    nonce=$(field_value publileaf_nonce "$work/form")
    revision=$(field_value publileaf_revision "$work/form")
    test -n "$nonce" || { echo 'The assistant form is missing.' >&2; exit 1; }
    assert_status "$expected" -b "$jar" --data-urlencode "publileaf_do=$operation" \
        --data-urlencode "publileaf_nonce=$nonce" --data-urlencode "publileaf_revision=$revision" \
        --data-urlencode "publileaf_book=$book" "$@" "$library&publileaf_book=$book&publileaf_step=$step"
}
# The file step sends in the background and gets the next address instead of a redirect.
assert_upload_answer() { # jar book file pattern
    assistant_page "$1" "$2" upload
    assert_status 200 -b "$1" -H 'X-PubliLeaf-Upload: 1' -F 'publileaf_do=upload' -F "publileaf_book=$2" \
        -F "publileaf_nonce=$(field_value publileaf_nonce "$work/form")" -F "epub=@$3" "$library&publileaf_book=$2&publileaf_step=upload"
    grep -qi '^Content-Type: application/json' "$work/headers"
    grep -Eq "$4" "$work/body" || { cat "$work/body" >&2; exit 1; }
}
start_book() { # token nonce file [curl arguments]
    local token=$1 nonce=$2 file=$3
    shift 3
    assert_status 303 -b "$work/creator.cookies" -F 'publileaf_do=upload' -F "publileaf_token=$token" \
        -F "publileaf_nonce=$nonce" -F "epub=@$file" "$@" "$library&publileaf_step=upload"
}

creator="$work/creator.cookies"
admin="$work/admin.cookies"
assert_status 200 -b "$creator" "$library&publileaf_step=upload"
grep -q 'data-step="upload"' "$work/body"
grep -q 'name="epub" accept=".epub,.cbz' "$work/body"
grep -q 'src/Assistant/assistant.css' "$work/body"
grep -q 'src/Assistant/assistant.js' "$work/body"
assert_self_contained
start_token=$(field_value publileaf_token)
start_nonce=$(field_value publileaf_nonce)
test -n "$start_token" && test -n "$start_nonce"
printf 'not a book' > "$work/broken.epub"
before=$(draft_count)
assert_status 403 -b "$creator" -F 'publileaf_do=upload' -F "publileaf_token=$start_token" \
    -F "epub=@$work/broken.epub" "$library&publileaf_step=upload"
# The one check of an upload refuses a book, not only a broken file: no draft is made.
start_book "$start_token" "$start_nonce" "$work/fixtures/hostile-ncx-broken.epub"
redirect_has 'publileaf_notice=invalid_xml'
test "$(draft_count)" = "$before"
start_book "$start_token" "$start_nonce" "$work/broken.epub"
redirect_has 'publileaf_step=upload'
rejected=$(sed -n 's/^Location: .*publileaf_notice=\([a-z_]*\).*/\1/ip' "$work/headers")
test -n "$rejected"
assert_status 200 -b "$creator" "$library&publileaf_step=upload&publileaf_notice=$rejected"
grep -q 'role="alert"' "$work/body"
# The reason is said in words, without its internal code.
grep -Fq 'Die Datei ist beschädigt oder unvollständig.' "$work/body"
assert_absent "($rejected)"
test "$(draft_count)" = "$before"
# A file beyond what PHP accepts arrives as an empty request and must still be explained.
limit=$(php -r '$v = trim(ini_get("post_max_size")); echo (int) $v * array("" => 1, "K" => 1024, "M" => 1048576, "G" => 1073741824)[strtoupper(preg_replace("/[0-9]/", "", $v))];')
if (( limit > 0 && limit <= 134217728 )); then
    head -c $((limit + 1024)) /dev/zero > "$work/huge.epub"
    start_book "$start_token" "$start_nonce" "$work/huge.epub"
    redirect_has 'publileaf_notice=too_large'
    rm "$work/huge.epub"
fi
limit=$(php -r '$v = trim(ini_get("upload_max_filesize")); echo (int) $v * array("" => 1, "K" => 1024, "M" => 1048576, "G" => 1073741824)[strtoupper(preg_replace("/[0-9]/", "", $v))];')
if (( limit > 0 && limit <= 67108864 )); then
    head -c $((limit + 1024)) /dev/zero > "$work/big.epub"
    start_book "$start_token" "$start_nonce" "$work/big.epub"
    redirect_has 'publileaf_notice=too_large'
    assert_status 200 -b "$creator" "$library&publileaf_step=upload&publileaf_notice=too_large"
    grep -Fq 'Mache sie kleiner' "$work/body"
    rm "$work/big.epub"
fi
# The same submission sent twice at once, then resent after a lost response.
cp "$work/fixtures/reflowable.epub" "$work/guided.epub"
python3 - "$work/guided.epub" <<'PY'
import sys
import zipfile
with zipfile.ZipFile(sys.argv[1], 'a') as archive:
    archive.comment = b'synthetic guided copy'
PY
for attempt in 1 2; do
    curl -sS -b "$creator" -D "$work/headers-$attempt" -o /dev/null -F 'publileaf_do=upload' \
        -F "publileaf_token=$start_token" -F "publileaf_nonce=$start_nonce" -F "epub=@$work/guided.epub" "$library&publileaf_step=upload" &
    declare "upload_$attempt=$!"
done
wait "$upload_1" "$upload_2"
start_book "$start_token" "$start_nonce" "$work/guided.epub"
guided_book=$(redirected_book)
test -n "$guided_book"
redirect_has 'publileaf_step=details'
grep -q "publileaf_book=$guided_book&" "$work/headers-1"
grep -q "publileaf_book=$guided_book&" "$work/headers-2"
test "$(draft_count)" = "$((before + 1))"
# The upload reached no code that PHP complains about. A second check of the book would.
# PHP itself notes the oversized request that was sent on purpose.
if grep -E 'PHP (Warning|Notice|Deprecated|Fatal error)' "$work/http.log" | grep -v 'POST Content-Length'; then
    echo 'PHP complained while books were uploaded.' >&2
    exit 1
fi
# A reloaded form has a new token; the file fingerprint still finds the draft.
assert_status 200 -b "$creator" "$library&publileaf_step=upload"
second_token=$(field_value publileaf_token)
test "$second_token" != "$start_token"
second_nonce=$(field_value publileaf_nonce)
# Uploading the file of an archived book takes the book up again.
wp_site post meta update "$guided_book" _publileaf_archived 1 --quiet
start_book "$second_token" "$second_nonce" "$work/guided.epub"
redirect_has 'publileaf_notice=duplicate'
test "$(redirected_book)" = "$guided_book"
test "$(wp_site post meta list "$guided_book" --keys=_publileaf_archived --format=count)" = 0
# The same file as a new upload also repairs a damaged stored copy of that draft.
guided_stored="$private/site-1-book-$guided_book/$(php -r 'echo hash_file("sha256", $argv[1]);' "$work/guided.epub").epub"
test -f "$guided_stored"
printf 'damaged' >"$guided_stored"
start_book "$second_token" "$second_nonce" "$work/guided.epub"
redirect_has 'publileaf_notice=duplicate'
cmp "$work/guided.epub" "$guided_stored"
echo 'PASS the same file uploaded again repairs the damaged copy of its draft'
start_book "$second_token" "$start_nonce" "$work/guided.epub" -F 'publileaf_separate=1'
separate_book=$(redirected_book)
test "$separate_book" != "$guided_book"
test "$(draft_count)" = "$((before + 2))"
echo 'PASS upload creates one draft, survives resent requests and explains rejected and oversized files'

assert_status 200 -b "$creator" "$library"
grep -q 'publileaf-row is-next' "$work/body"
cover_url=$(grep -o 'src="[^"]*action=publileaf_preview_cover[^"]*"' "$work/body" | head -n 1 | sed 's/^src="//; s/"$//; s/&#038;/\&/g; s/&amp;/\&/g')
test -n "$cover_url"
assert_status 200 -b "$creator" "$cover_url"
grep -qi '^Content-Type: image/jpeg' "$work/headers"
wp_site config delete PUBLILEAF_VERIFIED_DIR --quiet
# The PHP server may keep the old wp-config.php cached for two seconds.
sleep 3
assert_status 200 -b "$creator" "$library"
grep -q 'class="wrap publileaf-books"' "$work/body"
assert_absent 'action=publileaf_preview_cover'
# The list says that the setup is missing, the upload step says it only once.
grep -q 'data-publileaf-hint="setup"' "$work/body"
assert_status 200 -b "$creator" "$library&publileaf_step=upload"
assert_absent 'name="epub"'
assert_absent 'data-publileaf-hint="setup"'
# An author is told whom to ask, an administrator is led to the setup.
blocked=$(wp_site eval "echo esc_html__( 'Books cannot be uploaded yet. Please ask the person who manages this website to finish the PubliLeaf setup.', 'publileaf' );")
grep -Fq "$blocked" "$work/body"
assert_absent 'page=publileaf-hosting'
assert_status 200 -b "$work/admin.cookies" "$library&publileaf_step=upload"
grep -q 'class="pla-button is-primary" href="[^"]*page=publileaf-hosting"' "$work/body"
wp_site config set PUBLILEAF_VERIFIED_DIR "$private" --quiet
sleep 3
echo 'PASS library and assistant stay usable without private storage'

# Details, read from the file. An unreachable later step shows the step that is due.
assert_status 200 -b "$creator" "$library&publileaf_book=$guided_book&publileaf_step=publish"
grep -q 'data-step="details"' "$work/body"
assistant_page "$creator" "$guided_book" details
grep -Fq 'value="Über den Beispielgarten"' "$work/body"
# ISBN, series, categories and shop links stay one link away in wp-admin.
grep -q "page=publileaf&#038;book=$guided_book&#038;publileaf_view=advanced\"" "$work/body"
grep -q 'aria-current="step"' "$work/body"
grep -q 'action=publileaf_preview_cover' "$work/body"
details=(--data-urlencode 'publileaf_title=Synthetic approved wizard title'
    --data-urlencode 'publileaf_author=Synthetic author' --data-urlencode 'publileaf_summary=Private until approved')
assistant_post 303 "$creator" "$guided_book" details details "${details[@]}"
redirect_has 'publileaf_step=sample'
# Resending the form that was already saved must not report a conflict.
assistant_post 303 "$creator" "$guided_book" details details "${details[@]}"
redirect_has 'publileaf_step=sample'
assistant_post 303 "$creator" "$guided_book" details details --data-urlencode 'publileaf_title=Changed elsewhere'
redirect_has 'publileaf_notice=stale'
assistant_page "$creator" "$guided_book" details
grep -Fq 'value="Synthetic approved wizard title"' "$work/body"
assistant_post 303 "$creator" "$guided_book" details details "${details[@]}" --data-urlencode 'publileaf_later=1'
redirect_has "page=publileaf"
if grep -qi '^Location: .*publileaf_step=' "$work/headers"; then
    echo 'Saving for later stayed in the assistant.' >&2
    exit 1
fi
assistant_page "$creator" "$guided_book" details
assistant_post 303 "$creator" "$guided_book" details details --data-urlencode 'publileaf_title='
redirect_has 'publileaf_notice=invalid_details'
echo 'PASS details come from the file, are saved once and can be left for later'

# A form from before a new sign-in saves nothing and says so; the heartbeat brings the new key.
assistant_page "$creator" "$guided_book" details
assert_status 403 -b "$creator" --data-urlencode 'publileaf_do=details' --data-urlencode 'publileaf_nonce=stale' \
    --data-urlencode "publileaf_book=$guided_book" --data-urlencode 'publileaf_title=Typed before signing in again' \
    "$library&publileaf_book=$guided_book&publileaf_step=details"
grep -Fq "$(heading 'Nothing was saved this time, because you signed in again or this page was open too long. Everything you saved before is still there.')" "$work/body"
# What was typed can be copied, also where "Back" does not bring it back.
grep -q '<textarea readonly[^>]*>Typed before signing in again</textarea>' "$work/body"
heartbeat() { # cookies step book [key of the heartbeat, outdated if not given]
    assert_status 200 -b "$1" --data-urlencode 'action=heartbeat' --data-urlencode "_nonce=${4:-stale}" \
        --data-urlencode "data[publileaf_assistant][step]=$2" --data-urlencode "data[publileaf_assistant][book]=$3" \
        "$origin/wp-admin/admin-ajax.php"
    python3 -c 'import json, sys; print(json.load(open(sys.argv[1])).get("publileaf_assistant", ""))' "$work/body"
}
test -z "$(heartbeat "$creator" details 999999)"
test -z "$(heartbeat "$creator" unknown "$guided_book")"
# Another author gets no key for this book, and an account without PubliLeaf gets none at all.
test -z "$(heartbeat "$work/other.cookies" details "$guided_book")"
login subscriber_test "$work/subscriber.cookies"
test -z "$(heartbeat "$work/subscriber.cookies" details 0)"
# The new key comes with an outdated key of the heartbeat and with a valid one.
beat=$(sed -n 's/.*heartbeatSettings = {[^}]*"nonce":"\([a-z0-9]*\)".*/\1/p' "$work/form" | head -n 1)
test -n "$beat"
test -n "$(heartbeat "$creator" details "$guided_book" "$beat")"
fresh=$(heartbeat "$creator" details "$guided_book")
test -n "$fresh"
assert_status 303 -b "$creator" --data-urlencode 'publileaf_do=details' --data-urlencode "publileaf_nonce=$fresh" \
    --data-urlencode "publileaf_revision=$(field_value publileaf_revision "$work/form")" \
    --data-urlencode "publileaf_book=$guided_book" "${details[@]}" "$library&publileaf_book=$guided_book&publileaf_step=details"
redirect_has 'publileaf_step=sample'
echo 'PASS a new sign-in costs no entries, and an outdated form says what to do'

assistant_page "$creator" "$guided_book" sample
test "$(grep -c 'name="publileaf_sections\[\]"' "$work/body")" -ge 2
grep -q 'name="publileaf_sections\[\]" value="1" checked' "$work/body"
grep -q '<progress' "$work/body"
# A text book explains that its share is freely chosen.
grep -q 'class="pla-note pla-share"' "$work/body"
edition=$(field_value publileaf_edition)
test -n "$edition"
positions=(--data-urlencode "publileaf_edition=$edition")
all_positions=("${positions[@]}")
for position in $(sed -n 's/.*name="publileaf_sections\[\]" value="\([0-9]*\)".*/\1/p' "$work/body"); do
    all_positions+=(--data-urlencode "publileaf_sections[]=$position")
done
assistant_post 303 "$creator" "$guided_book" sample sample "${all_positions[@]}"
redirect_has 'publileaf_step=publish'
assistant_page "$creator" "$guided_book" sample
# Every step has its own page title, and the screen counts the share of the text.
grep -q "<title>[^<]*3[^<]*4: $(heading 'Reading sample') " "$work/body"
grep -q 'data-budget="[0-9][0-9]*"' "$work/body"
test "$(grep -c 'data-size="[0-9][0-9]*"' "$work/body")" -eq 6
# A selection over the former 40-percent cap succeeds. Restored ticks and errors still render.
assistant_post 303 "$creator" "$guided_book" sample sample "${positions[@]}" --data-urlencode 'publileaf_sections[]=2' \
    --data-urlencode 'publileaf_sections[]=4' --data-urlencode 'publileaf_sections[]=5'
redirect_has 'publileaf_step=publish'
assert_status 200 -b "$creator" "$library&publileaf_book=$guided_book&publileaf_step=sample&publileaf_notice=sample_limit&publileaf_chosen=2,4,5"
for position in 2 4 5; do
    grep -q "name=\"publileaf_sections\[\]\" value=\"$position\"[^>]* checked" "$work/body"
done
test "$(grep -c 'name="publileaf_sections\[\]"[^>]* checked' "$work/body")" -eq 3
grep -q 'class="pla-notice is-problem" role="alert" tabindex="-1" autofocus' "$work/body"
# The selections above now succeed. Start the skip check without their private sample.
rm "$private/site-1-book-$guided_book/"*.sample.json
assistant_page "$creator" "$guided_book" sample
assistant_post 303 "$creator" "$guided_book" sample skip
redirect_has 'publileaf_step=publish'
echo 'PASS the reading sample is picked from a list and can be left out'
# A picture of a text sample reaches the preview through the site itself, with its description.
assistant_page "$creator" "$guided_book" sample
grep -Fq "$(heading 'The sample leaves out unsupported drawings and pictures that exceed safe image processing limits.')" "$work/body"
assistant_post 303 "$creator" "$guided_book" sample sample "${positions[@]}" --data-urlencode 'publileaf_sections[]=1'
assistant_page "$creator" "$guided_book" publish
grep -q 'Erfundene Abbildung</span>' "$work/body"
figure_url=$(grep -o 'src="[^"]*action=publileaf_sample_image[^"]*figure=0[^"]*"' "$work/body" | head -n 1 | sed 's/^src="//; s/"$//; s/&#038;/\&/g; s/&amp;/\&/g')
test -n "$figure_url"
assert_status 200 -b "$creator" "$figure_url"
grep -qi '^Content-Type: image/jpeg' "$work/headers"
# Skipping keeps a sample that is there, so it is removed: the checks below start without one.
rm "$private/site-1-book-$guided_book/"*.sample.json
assistant_page "$creator" "$guided_book" publish
assert_absent 'Erfundene Abbildung'
echo 'PASS pictures of a text sample are previewed with their descriptions'

assistant_page "$creator" "$guided_book" publish
grep -Fq 'Synthetic approved wizard title' "$work/body"
assert_absent 'name="publileaf_show[]"'
grep -q 'value="request"' "$work/body"
# Whoever may not publish is asked for approval, not to publish.
grep -Fq "<h1>$(heading 'All correct? Then ask for approval')</h1>" "$work/body"
# ISBN, series and shop links need the publish permission, so an author is not promised them.
grep -Fq "page=publileaf&#038;book=$guided_book&#038;publileaf_view=advanced\">$(heading 'More settings')</a>" "$work/body"
assistant_post 403 "$creator" "$guided_book" publish publish --data-urlencode 'publileaf_show[]=page' --data-urlencode 'publileaf_shown[]=page'
assistant_page "$creator" "$guided_book" publish
assistant_post 303 "$creator" "$guided_book" publish request
redirect_has 'publileaf_notice=requested'
assistant_page "$creator" "$guided_book" publish
assert_absent 'value="request"'
grep -Fq "<h1>$(heading 'Your book is waiting for approval')</h1>" "$work/body"
grep -q 'class="pla-button is-primary" href="[^"]*page=publileaf"' "$work/body"
test "$(visible "$guided_book")" = 000

# Whoever approves can send the book back, with a reason only. The author reads it and asks again.
assert_absent 'name="publileaf_reason"'
assistant_page "$admin" "$guided_book" publish
grep -q 'name="publileaf_reason"' "$work/body"
assistant_post 303 "$admin" "$guided_book" publish return --data-urlencode 'publileaf_reason= '
redirect_has 'missing_reason'
assistant_page "$admin" "$guided_book" publish
assistant_post 303 "$admin" "$guided_book" publish return --data-urlencode 'publileaf_reason=Please <b>shorten</b> the text'
redirect_has 'publileaf_notice=returned'
test "$(visible "$guided_book")" = 000
assistant_page "$creator" "$guided_book" publish
grep -Fq 'Please shorten the text' "$work/body"
assistant_post 303 "$creator" "$guided_book" publish request
redirect_has 'publileaf_notice=requested'
assistant_page "$creator" "$guided_book" publish
assert_absent 'shorten'
echo 'PASS a waiting book can be sent back with a reason and asked for again'

assistant_page "$admin" "$guided_book" publish
grep -q 'name="publileaf_show\[\]" value="page" checked' "$work/body"
grep -q 'name="publileaf_show\[\]" value="cover" checked' "$work/body"
assert_absent 'value="sample" checked'
both=(--data-urlencode 'publileaf_shown[]=page' --data-urlencode 'publileaf_shown[]=cover'
    --data-urlencode 'publileaf_show[]=page' --data-urlencode 'publileaf_show[]=cover')
# A form that no longer matches the draft cannot publish (U09).
nonce=$(field_value publileaf_nonce)
assert_status 303 -b "$admin" --data-urlencode 'publileaf_do=publish' --data-urlencode "publileaf_nonce=$nonce" \
    --data-urlencode "publileaf_revision=$(printf '0%.0s' {1..64})" --data-urlencode "publileaf_book=$guided_book" \
    "${both[@]}" "$library&publileaf_book=$guided_book&publileaf_step=publish"
redirect_has 'publileaf_notice=stale'
test "$(visible "$guided_book")" = 000
assistant_page "$admin" "$guided_book" publish
assistant_post 303 "$admin" "$guided_book" publish publish "${both[@]}"
redirect_has 'publileaf_notice=published'
test "$(visible "$guided_book")" = 110
assert_status 200 -b "$admin" "$library&publileaf_book=$guided_book&publileaf_step=publish&publileaf_notice=published"
grep -q 'class="publileaf-done"' "$work/body"
# The page address is empty once the book is offline again, so keep it from here.
page_url="$(wp_site eval "echo esc_url(PubliLeaf\\Catalogue\\book_page_url($guided_book));")"
test -n "$page_url"
grep -Fq "$page_url" "$work/body"
grep -q "publileaf_book=$guided_book\"" "$work/body"
# The administrator approved an author's book and is not told that it is theirs.
grep -q "<title>$(heading 'The book is online') " "$work/body"
assert_absent "$(heading 'Your book is online')"
grep -q '<h1 tabindex="-1" autofocus>' "$work/body"
assert_self_contained
wp_site eval "echo PubliLeaf\\Catalogue\\book_shortcode(['id' => $guided_book]);" | grep -Fq 'Synthetic approved wizard title'
echo 'PASS an author asks for approval and an administrator publishes page and cover with one button'

# A sample chosen later is offered ticked; a removed tick takes its part back and stays off.
assistant_page "$creator" "$guided_book" sample
assistant_post 303 "$creator" "$guided_book" sample sample --data-urlencode "publileaf_edition=$(field_value publileaf_edition)" \
    --data-urlencode 'publileaf_sections[]=1'
redirect_has 'publileaf_step=publish'
assistant_page "$admin" "$guided_book" publish
grep -q 'value="sample" checked' "$work/body"
shown=(--data-urlencode 'publileaf_shown[]=page' --data-urlencode 'publileaf_shown[]=cover' --data-urlencode 'publileaf_shown[]=sample')
assistant_post 303 "$admin" "$guided_book" publish publish "${shown[@]}" \
    --data-urlencode 'publileaf_show[]=page' --data-urlencode 'publileaf_show[]=sample'
test "$(visible "$guided_book")" = 101
assistant_page "$admin" "$guided_book" publish
assistant_post 303 "$admin" "$guided_book" publish publish "${shown[@]}" --data-urlencode 'publileaf_show[]=sample'
test "$(visible "$guided_book")" = 001
assert_status 200 -b "$admin" "$library&publileaf_book=$guided_book&publileaf_step=publish&publileaf_notice=published"
still=$(wp_site eval "echo esc_html( sprintf( __( 'Still public without the page: %s. Remove these ticks too if nothing should be visible.', 'publileaf' ), __( 'Reading sample', 'publileaf' ) ) );")
grep -Fq "$still" "$work/body"
assistant_page "$admin" "$guided_book" publish
assert_absent 'value="cover" checked'
assistant_post 303 "$admin" "$guided_book" publish publish "${shown[@]}"
test "$(visible "$guided_book")" = 000
assert_status 200 -b "$admin" "$library&publileaf_book=$guided_book&publileaf_step=publish&publileaf_notice=published"
grep -q 'class="publileaf-done"' "$work/body"
assert_absent "$page_url"
echo 'PASS removed ticks take back exactly their part and stay off'

# Another account can neither see nor change the book.
assert_status 403 -b "$creator" "$library&publileaf_book=$other&publileaf_step=publish"
assistant_page "$creator" "$guided_book" publish
assistant_post 403 "$creator" "$other" publish request
echo 'PASS the assistant refuses another account'

# A site owner can let an author publish without making them an administrator.
wp_site user add-cap reader_one publileaf_publish_books --quiet
assistant_page "$creator" "$guided_book" publish
assistant_post 303 "$creator" "$guided_book" publish publish "${both[@]}"
redirect_has 'publileaf_notice=published'
test "$(visible "$guided_book")" = 110
# Embed templates stay with administrators.
assert_status 200 -b "$creator" "$library&publileaf_book=$guided_book&publileaf_step=publish&publileaf_notice=published"
assert_absent 'page=publileaf-snippets'
# The finished screen speaks to authors, so it holds no shortcode.
assert_absent '[publileaf_book'
# A task such as adding the ISBN is not a change of view.
grep -q "page=publileaf&#038;book=$guided_book\"" "$work/body"
assistant_page "$creator" "$guided_book" publish
grep -Fq "page=publileaf&#038;book=$guided_book&#038;publileaf_view=advanced\">$(heading 'More settings (series, shop links)')</a>" "$work/body"
revoked_nonce=$(field_value publileaf_nonce)
revoked_revision=$(field_value publileaf_revision)
assert_status 200 -b "$creator" "$library&book=$guided_book"
cover_nonce=$(nonce_for_action publileaf_save_cover)
cover_edition=$(sed -n 's/.*name="edition" value="\([a-f0-9]*\)".*/\1/p' "$work/body" | head -n 1)
test -n "$cover_nonce" && test -n "$cover_edition"
cover_post() {
    assert_status "$1" -b "$creator" --data-urlencode 'action=publileaf_save_cover' \
        --data-urlencode "book_id=$guided_book" --data-urlencode "_wpnonce=$cover_nonce" \
        --data-urlencode "edition=$cover_edition" --data-urlencode 'cover_page=1' \
        --data-urlencode 'cover_alt=Synthetic cover' --data-urlencode "cover_operation=$2" "$save"
}
cover_post 303 approve
grep -qi '^Location: .*cover_status=approved' "$work/headers"
assert_status 200 "$save?action=publileaf_cover_image&book_id=$guided_book"
wp_site user remove-cap reader_one publileaf_publish_books --quiet
cover_post 403 withdraw
assert_status 403 -b "$creator" --data-urlencode 'publileaf_do=publish' --data-urlencode "publileaf_nonce=$revoked_nonce" \
    --data-urlencode "publileaf_revision=$revoked_revision" --data-urlencode "publileaf_book=$guided_book" \
    "${both[@]}" "$library&publileaf_book=$guided_book&publileaf_step=publish"
echo 'PASS an author with the publish permission publishes their own book, and loses that when it is revoked'

# What is saved in the one-page editor counts for the assistant too.
all_shown=("${shown[@]}" --data-urlencode 'publileaf_show[]=page' --data-urlencode 'publileaf_show[]=cover' --data-urlencode 'publileaf_show[]=sample')
assistant_page "$admin" "$guided_book" publish
assistant_post 303 "$admin" "$guided_book" publish publish "${all_shown[@]}"
test "$(visible "$guided_book")" = 111
editor_post() { # action [curl arguments]
    local action=$1 nonce
    shift
    assert_status 200 -b "$admin" "$library&book=$guided_book"
    nonce=$(nonce_for_action "$action")
    test -n "$nonce"
    assert_status 303 -b "$admin" --data-urlencode "action=$action" --data-urlencode "book_id=$guided_book" \
        --data-urlencode "_wpnonce=$nonce" "$@" "$save"
}
editor_post publileaf_save_listing --data-urlencode 'listing_operation=approve' \
    --data-urlencode 'listing_title=Corrected in the editor' --data-urlencode 'listing_author=' --data-urlencode 'listing_summary='
assistant_page "$admin" "$guided_book" publish
assistant_post 303 "$admin" "$guided_book" publish publish "${all_shown[@]}"
redirect_has 'publileaf_notice=published'
wp_site eval "echo PubliLeaf\\Catalogue\\public_listing($guided_book)['title'];" | grep -Fxq 'Corrected in the editor'
echo 'PASS details corrected in the one-page editor are not replaced by older ones'
editor_post publileaf_save_listing --data-urlencode 'listing_operation=withdraw'
editor_post publileaf_save_cover --data-urlencode 'cover_operation=withdraw'
editor_post publileaf_publish_sample --data-urlencode 'sample_operation=withdraw'
test "$(visible "$guided_book")" = 000
assistant_page "$admin" "$guided_book" publish
for part in page cover sample; do
    grep -q "value=\"$part\"" "$work/body"
    assert_absent "value=\"$part\" checked"
done
echo 'PASS parts withdrawn in the one-page editor are not ticked again'

# The one-page editor starts from what the author entered, and the request for approval stays.
editor_value() { # field name
    python3 - "$work/body" "$1" <<'PY'
import html
import re
import sys

body, name = open(sys.argv[1]).read(), sys.argv[2]
found = (re.search(r'<textarea[^>]*name="%s"[^>]*>(.*?)</textarea>' % name, body, re.S)
         or re.search(r'<input[^>]*name="%s"[^>]*value="([^"]*)"' % name, body))
print(html.unescape(found.group(1)), end='')
PY
}
assert_status 200 -b "$creator" "$library&publileaf_step=upload"
start_book "$(field_value publileaf_token)" "$(field_value publileaf_nonce)" "$work/fixtures/reflowable.epub" -F 'publileaf_separate=1'
waiting_book=$(redirected_book)
test -n "$waiting_book"
printf 'not a book' > "$work/broken.epub"
assert_upload_answer "$creator" "$waiting_book" "$work/broken.epub" '^\{"url":"[^"]*publileaf_step=upload[^"]*publileaf_notice='
assert_upload_answer "$creator" "$waiting_book" "$work/fixtures/reflowable.epub" '^\{"url":"[^"]*publileaf_book='
echo 'PASS an upload in the background is answered with the next page'
assistant_page "$creator" "$waiting_book" details
assistant_post 303 "$creator" "$waiting_book" details details --data-urlencode 'publileaf_title=Not public yet' \
    --data-urlencode 'publileaf_author=The "Pen" & Co' --data-urlencode $'publileaf_summary=Line one\nLine two'
assistant_page "$creator" "$waiting_book" sample
assistant_post 303 "$creator" "$waiting_book" sample skip
assistant_page "$creator" "$waiting_book" publish
assistant_post 303 "$creator" "$waiting_book" publish request
redirect_has 'publileaf_notice=requested'
assert_status 200 -b "$admin" "$library&book=$waiting_book"
grep -Fq "$(heading 'These fields hold changes from the assistant that are not public yet. Approving publishes them.')" "$work/body"
title=$(editor_value listing_title)
author=$(editor_value listing_author)
summary=$(editor_value listing_summary)
test "$title" = 'Not public yet'
test "$author" = 'The "Pen" & Co'
seen_draft=$(sed -n 's/.*name="listing_draft" value="\([a-f0-9]*\)".*/\1/p' "$work/body" | head -n 1)
test -n "$seen_draft"
assert_status 303 -b "$admin" --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$waiting_book" \
    --data-urlencode "_wpnonce=$(nonce_for_action publileaf_save_listing)" --data-urlencode 'listing_operation=approve' \
    --data-urlencode "listing_title=$title" --data-urlencode "listing_author=$author" --data-urlencode "listing_summary=$summary" \
    --data-urlencode "listing_draft=$seen_draft" --data-urlencode 'listing_isbn=9783161484100' "$save"
grep -qi '^Location: .*listing_status=approved' "$work/headers"
assert_status 200 -b "$admin" "$library&book=$waiting_book"
assert_status 303 -b "$admin" --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$waiting_book" \
    --data-urlencode "_wpnonce=$(nonce_for_action publileaf_save_listing)" --data-urlencode 'listing_operation=approve' \
    --data-urlencode "listing_title=$title" --data-urlencode "listing_author=$author" --data-urlencode "listing_summary=$summary" \
    --data-urlencode "listing_draft=$seen_draft" --data-urlencode 'listing_isbn=9783161484100' "$save"
grep -qi '^Location: .*listing_status=approved' "$work/headers"
wp_site eval "\$s = PubliLeaf\\Assistant\\read_state($waiting_book); \$p = PubliLeaf\\Catalogue\\public_listing($waiting_book);
    echo (int) PubliLeaf\\Assistant\\is_waiting(\$s), (int) (\$p['summary'] === \"Line one\\nLine two\"), (int) (\$s['progress']['details']['summary'] === \$p['summary']), ' ', \$p['isbn'];" |
    grep -Fxq '111 9783161484100'
assert_status 200 -b "$admin" "$library&book=$waiting_book"
assert_absent "$(heading 'These fields hold changes from the assistant that are not public yet. Approving publishes them.')"
echo 'PASS the one-page editor starts from the entries of the assistant and keeps the request for approval'

# An editor page from before the author changed something saves nothing.
assert_status 200 -b "$admin" "$library&book=$waiting_book"
seen_draft=$(sed -n 's/.*name="listing_draft" value="\([a-f0-9]*\)".*/\1/p' "$work/body" | head -n 1)
editor_nonce=$(nonce_for_action publileaf_save_listing)
assistant_page "$creator" "$waiting_book" details
assistant_post 303 "$creator" "$waiting_book" details details --data-urlencode 'publileaf_title=Changed meanwhile' \
    --data-urlencode 'publileaf_author=The "Pen" & Co' --data-urlencode 'publileaf_summary=Newer words'
typed=(--data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$waiting_book"
    --data-urlencode "_wpnonce=$editor_nonce" --data-urlencode 'listing_operation=approve'
    --data-urlencode 'listing_title=Not public yet' --data-urlencode 'listing_author=Typed "author"'
    --data-urlencode $'listing_summary=Typed\nsummary' --data-urlencode 'listing_isbn=9783161484100'
    --data-urlencode 'listing_series=Typed series' --data-urlencode 'listing_categories=One, Two'
    --data-urlencode 'listing_retailer_name[]=Typed shop' --data-urlencode 'listing_retailer_url[]=https://shop.example.invalid/book')
assert_status 303 -b "$admin" "${typed[@]}" --data-urlencode "listing_draft=$seen_draft" "$save"
grep -qi '^Location: .*listing_status=stale' "$work/headers"
wp_site eval "echo PubliLeaf\\Catalogue\\public_listing($waiting_book)['title'], '|', PubliLeaf\\Assistant\\progress($waiting_book)['details']['title'];" |
    grep -Fxq 'Not public yet|Changed meanwhile'
typed_is_still_there() {
    test "$(editor_value listing_title)" = 'Not public yet'
    test "$(editor_value listing_author)" = 'Typed "author"'
    test "$(editor_value listing_summary)" = $'Typed\nsummary'
    test "$(editor_value listing_isbn)" = 9783161484100
    test "$(editor_value listing_series)" = 'Typed series'
    test "$(editor_value listing_categories)" = 'One, Two'
    grep -q 'value="Typed shop"' "$work/body"
    grep -q 'value="https://shop.example.invalid/book"' "$work/body"
}
assert_status 200 -b "$admin" "$library&book=$waiting_book&listing_status=stale"
grep -Fq "$(heading 'This draft changed. Your entries are still in the fields. Compare them with the current ones and send the form again.')" "$work/body"
typed_is_still_there
grep -q '<dd>Changed meanwhile</dd>' "$work/body"
assert_status 200 -b "$admin" "$library&book=$waiting_book"
test "$(editor_value listing_title)" = 'Changed meanwhile'
echo 'PASS an outdated one-page editor saves nothing and keeps what was typed'

# While the author's save holds the book, the editor does not write past it.
assert_status 200 -b "$admin" "$library&book=$waiting_book"
seen_draft=$(sed -n 's/.*name="listing_draft" value="\([a-f0-9]*\)".*/\1/p' "$work/body" | head -n 1)
exec 9>>"$private/site-1-book-$waiting_book/.lock"
flock 9
filled_in_on=$(printf '0%.0s' $(seq 64))
draft_filled_in_on=$(printf '1%.0s' $(seq 64))
assert_status 303 -b "$admin" "${typed[@]}" --data-urlencode "listing_draft=$draft_filled_in_on" \
    --data-urlencode "listing_public=$filled_in_on" "$save"
flock -u 9
exec 9>&-
grep -qi '^Location: .*listing_status=busy' "$work/headers"
wp_site eval "echo PubliLeaf\\Catalogue\\public_listing($waiting_book)['title'], '|', PubliLeaf\\Assistant\\progress($waiting_book)['details']['title'];" |
    grep -Fxq 'Not public yet|Changed meanwhile'
assert_status 200 -b "$admin" "$library&book=$waiting_book&listing_status=busy"
grep -Fq "$(heading 'This book is being saved right now. Your entries are still in the fields. Send the form again in a moment.')" "$work/body"
typed_is_still_there
# The form was never compared, so it keeps what it was filled in on and is compared when sent again.
grep -q "name=\"listing_public\" value=\"$filled_in_on\"" "$work/body"
grep -q "name=\"listing_draft\" value=\"$draft_filled_in_on\"" "$work/body"
echo 'PASS the one-page editor waits for a save of the assistant'

# After a successful save nothing typed earlier comes back.
assert_status 200 -b "$admin" "$library&book=$waiting_book"
seen_draft=$(sed -n 's/.*name="listing_draft" value="\([a-f0-9]*\)".*/\1/p' "$work/body" | head -n 1)
assert_status 303 -b "$admin" "${typed[@]}" --data-urlencode "listing_draft=$seen_draft" "$save"
grep -qi '^Location: .*listing_status=approved' "$work/headers"
assert_status 200 -b "$admin" "$library&book=$waiting_book"
assert_status 303 -b "$admin" --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$waiting_book" \
    --data-urlencode "_wpnonce=$editor_nonce" --data-urlencode "listing_draft=$(sed -n 's/.*name="listing_draft" value="\([a-f0-9]*\)".*/\1/p' "$work/body" | head -n 1)" \
    --data-urlencode 'listing_operation=approve' --data-urlencode 'listing_title=Settled title' \
    --data-urlencode 'listing_author=' --data-urlencode 'listing_summary=' "$save"
grep -qi '^Location: .*listing_status=approved' "$work/headers"
assert_status 200 -b "$admin" "$library&book=$waiting_book&listing_status=busy"
test "$(editor_value listing_title)" = 'Settled title'
echo 'PASS what was typed into a refused form is forgotten after a save'

# Following the link to the other view is remembered for the account.
view_of_admin() { wp_site eval "echo (string) get_user_option('publileaf_view', get_user_by('login', 'admin_test')->ID);"; }
test -z "$(view_of_admin)"
assert_status 200 -b "$admin" "$library&publileaf_book=$waiting_book&publileaf_step=publish"
grep -Eq 'class="pla-more"><a href="[^"]*publileaf_view=advanced' "$work/body"
assert_status 200 -b "$admin" "$library&book=$waiting_book&publileaf_view=advanced"
test "$(view_of_admin)" = advanced
grep -Eq 'href="[^"]*publileaf_view=easy' "$work/body"
assert_status 200 -b "$admin" "$library&book=$waiting_book"
test "$(view_of_admin)" = advanced
assert_status 200 -b "$admin" "$library&publileaf_book=$waiting_book&publileaf_step=resume&publileaf_view=easy"
test "$(view_of_admin)" = easy
assert_status 200 -b "$admin" "$library&publileaf_view=nonsense"
test "$(view_of_admin)" = easy
echo 'PASS the view used last is remembered per account'

# A cover the host cannot prepare is explained instead of offered.
assert_status 200 -b "$creator" "$library&publileaf_step=upload"
start_book "$(field_value publileaf_token)" "$(field_value publileaf_nonce)" "$work/fixtures/large-cover.epub"
large_book=$(redirected_book)
test -n "$large_book"
assistant_page "$creator" "$large_book" details
assistant_post 303 "$creator" "$large_book" details details --data-urlencode 'publileaf_title=Large cover'
assistant_page "$creator" "$large_book" sample
assistant_post 303 "$creator" "$large_book" sample skip
assistant_page "$admin" "$large_book" publish
assert_absent 'value="cover"'
grep -Fq "$(heading 'The cover picture in the book file cannot be used. It may be too large or damaged. The book can be published without it.')" "$work/body"
assistant_post 303 "$admin" "$large_book" publish publish --data-urlencode 'publileaf_shown[]=page' --data-urlencode 'publileaf_show[]=page'
redirect_has 'publileaf_notice=published'
# A failure says what is online.
assistant_page "$admin" "$large_book" publish
assistant_post 303 "$admin" "$large_book" publish publish --data-urlencode 'publileaf_shown[]=cover' --data-urlencode 'publileaf_show[]=cover'
redirect_has 'publileaf_notice=invalid_image'
assert_status 200 -b "$admin" "$library&publileaf_book=$large_book&publileaf_step=publish&publileaf_notice=invalid_image"
grep -Fq "$(wp_site eval "echo esc_html( sprintf( __( 'Online now: %s.', 'publileaf' ), __( 'Book page', 'publileaf' ) ) );")" "$work/body"
echo 'PASS an unusable cover is left out and a failure says what is online'

# A stopped step is named on the book, can be taken up again, and an old upload file goes.
stale=$private/publication-Ab12Cd
touch -d '2 days ago' "$stale"
assert_status 200 -b "$creator" "$library&publileaf_step=upload"
start_book "$(field_value publileaf_token)" "$(field_value publileaf_nonce)" "$work/fixtures/fixed-layout.epub" -F 'publileaf_separate=1'
stopped_book=$(redirected_book)
test -n "$stopped_book"
test ! -e "$stale"
assistant_page "$creator" "$stopped_book" details
assistant_post 303 "$creator" "$stopped_book" details details --data-urlencode 'publileaf_title=Stopped sample'
wp_site eval "update_post_meta($stopped_book, '_publileaf_job', array('step'=>'sample', 'edition'=>PubliLeaf\\Import\\edition($stopped_book)['digest'], 'positions'=>array(1), 'started'=>time()));"
assistant_page "$creator" "$stopped_book" sample
grep -Fq "$(wp_site eval "echo esc_html( __( 'Building the reading sample stopped before it finished.', 'publileaf' ) );")" "$work/body"
assistant_post 303 "$creator" "$stopped_book" sample retry
redirect_has 'publileaf_step=publish'
test "$(wp_site eval "echo count(PubliLeaf\\Import\\read_sample($stopped_book, PubliLeaf\\Import\\edition($stopped_book))), get_post_meta($stopped_book, '_publileaf_job', true) ? 'open' : '';")" = 1
wp_site eval "update_post_meta($stopped_book, '_publileaf_job', array('step'=>'sample', 'edition'=>PubliLeaf\\Import\\edition($stopped_book)['digest'], 'positions'=>array(1), 'started'=>time()));"
assistant_page "$creator" "$stopped_book" publish
assistant_post 303 "$creator" "$stopped_book" publish discard
assistant_page "$creator" "$stopped_book" publish
assert_absent 'value="discard"'
echo 'PASS a stopped sample is offered again and can be dismissed'

# The ISBN is typed with the details. A mistyped one is refused, and nothing typed is lost.
wrong_isbn=$(heading 'This ISBN does not fit. Copy all 10 or 13 digits exactly as you got them, or leave the field empty.')
assistant_page "$creator" "$stopped_book" details
grep -q 'name="publileaf_isbn"' "$work/body"
assistant_post 303 "$creator" "$stopped_book" details details --data-urlencode 'publileaf_title=Numbered book' \
    --data-urlencode 'publileaf_isbn=978-3-16-148410-1'
redirect_has 'publileaf_notice=invalid_isbn'
assert_status 200 -b "$creator" "$library&publileaf_book=$stopped_book&publileaf_step=details&publileaf_notice=invalid_isbn"
grep -Fq "$wrong_isbn" "$work/body"
grep -Fq 'value="978-3-16-148410-1"' "$work/body"
grep -Fq 'value="Numbered book"' "$work/body"
assistant_page "$creator" "$stopped_book" details
assistant_post 303 "$creator" "$stopped_book" details details --data-urlencode 'publileaf_title=Numbered book' \
    --data-urlencode 'publileaf_isbn=ISBN 978-3-16-148410-0'
redirect_has 'publileaf_step=sample'
assistant_page "$creator" "$stopped_book" details
grep -Fq 'value="9783161484100"' "$work/body"
# The one-page editor names the ISBN as well and keeps what was typed.
assert_status 200 -b "$admin" "$library&book=$stopped_book"
assert_status 303 -b "$admin" --data-urlencode 'action=publileaf_save_listing' --data-urlencode "book_id=$stopped_book" \
    --data-urlencode "_wpnonce=$(nonce_for_action publileaf_save_listing)" --data-urlencode 'listing_operation=approve' \
    --data-urlencode 'listing_title=Numbered book' --data-urlencode 'listing_author=' --data-urlencode 'listing_summary=' \
    --data-urlencode 'listing_isbn=978-3-16-148410-1' "$save"
grep -qi '^Location: .*listing_status=invalid_isbn' "$work/headers"
assert_status 200 -b "$admin" "$library&book=$stopped_book&listing_status=invalid_isbn"
grep -Fq "$wrong_isbn" "$work/body"
test "$(editor_value listing_isbn)" = '978-3-16-148410-1'
echo 'PASS a mistyped ISBN is named on both screens and nothing typed is lost'
# A form that showed another ISBN than the one that counts now is old.
assistant_page "$creator" "$stopped_book" details
assistant_post 303 "$creator" "$stopped_book" details details --data-urlencode 'publileaf_title=Numbered book' \
    --data-urlencode 'publileaf_isbn=' --data-urlencode 'publileaf_isbn_seen=316148410X'
redirect_has 'publileaf_notice=stale'
echo 'PASS a details form that showed an older ISBN is refused'

