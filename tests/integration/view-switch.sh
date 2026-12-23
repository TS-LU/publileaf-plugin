# shellcheck shell=bash
# Switching between the assistant and the one-page editor in the middle of a saved draft.
# Sourced by run.sh after screens.sh, whose helpers it uses.

view_of_creator() { wp_site eval "echo (string) get_user_option('publileaf_view', get_user_by('login', 'reader_one')->ID);"; }
progress_of() { wp_site eval "\$s = PubliLeaf\\Assistant\\read_state($1); echo \$s['step'] . ' ' . \$s['shown'] . ' ' . implode(',', array_keys(\$s['sample']));"; }
creator_view=$(view_of_creator)
admin_view=$(view_of_admin)

assert_status 200 -b "$creator" "$library&publileaf_step=upload"
start_book "$(field_value publileaf_token)" "$(field_value publileaf_nonce)" "$work/fixtures/reflowable.epub" -F 'publileaf_separate=1'
switched=$(redirected_book)
test -n "$switched"
assistant_page "$creator" "$switched" details
assistant_post 303 "$creator" "$switched" details details --data-urlencode 'publileaf_title=Named in the assistant' \
    --data-urlencode 'publileaf_author=Switching author' --data-urlencode 'publileaf_summary=Kept in both views'
assistant_page "$creator" "$switched" sample
assistant_post 303 "$creator" "$switched" sample sample --data-urlencode "publileaf_edition=$(field_value publileaf_edition)" \
    --data-urlencode 'publileaf_sections[]=2'
redirect_has 'publileaf_step=publish'

# The same book with the same entries, selection and progress, there and back.
before=$(progress_of "$switched")
assert_status 200 -b "$creator" "$library&book=$switched&publileaf_view=advanced"
test "$(view_of_creator)" = advanced
test "$(view_of_admin)" = "$admin_view"
test "$(editor_value title)" = 'Named in the assistant'
test "$(editor_value units)" = 2
# The other view gives no rights the account does not have.
assert_absent 'name="listing_operation"'
assert_status 200 -b "$creator" "$library&publileaf_book=$switched&publileaf_step=resume&publileaf_view=easy"
grep -q 'data-step="publish"' "$work/body"
test "$(view_of_creator)" = easy
assistant_page "$creator" "$switched" details
grep -Fq 'value="Named in the assistant"' "$work/body"
grep -Fq 'value="Switching author"' "$work/body"
grep -Fq 'Kept in both views' "$work/body"
assistant_page "$creator" "$switched" sample
grep -q 'name="publileaf_sections\[\]" value="2"[^>]* checked' "$work/body"
test "$(grep -c 'name="publileaf_sections\[\]"[^>]* checked' "$work/body")" -eq 1
test "$(progress_of "$switched")" = "$before"
test "$(visible "$switched")" = 000
echo 'PASS a switch of the view keeps book, entries, selection, progress and visibility'

# A name given in the other view is the name in the assistant, and an open request stays open.
assistant_page "$creator" "$switched" publish
assistant_post 303 "$creator" "$switched" publish request
redirect_has 'publileaf_notice=requested'
assert_status 200 -b "$creator" "$library&book=$switched"
title_nonce=$(sed -n 's/.*name="_wpnonce" value="\([^"]*\)".*/\1/p' "$work/body" | head -n 1)
assert_status 303 -b "$creator" --data-urlencode 'action=publileaf_save_book' --data-urlencode "book_id=$switched" \
    --data-urlencode "_wpnonce=$title_nonce" --data-urlencode 'title=Renamed & kept' "$save"
assistant_page "$creator" "$switched" details
grep -Fq 'value="Renamed &amp; kept"' "$work/body"
grep -Fq 'value="Switching author"' "$work/body"
test "$(wp_site eval "echo (int) PubliLeaf\\Assistant\\is_waiting(PubliLeaf\\Assistant\\read_state($switched));")" = 1
assert_status 200 -b "$admin" "$library&book=$switched"
test "$(editor_value title)" = 'Renamed & kept'
test "$(editor_value listing_title)" = 'Renamed & kept'
test "$(editor_value listing_summary)" = 'Kept in both views'
echo 'PASS a name given in the other view reaches the assistant and keeps the request open'

# While something else works on the book, neither name is changed.
title_before=$(wp_site post get "$switched" --field=post_title)
exec 9>>"$private/site-1-book-$switched/.lock"
flock 9
assert_status 303 -b "$creator" --data-urlencode 'action=publileaf_save_book' --data-urlencode "book_id=$switched" \
    --data-urlencode "_wpnonce=$title_nonce" --data-urlencode 'title=Written while busy' "$save"
redirect_has 'error=save_failed'
exec 9>&-
test "$(wp_site post get "$switched" --field=post_title)" = "$title_before"
assistant_page "$creator" "$switched" details
grep -Fq 'value="Renamed &amp; kept"' "$work/body"
echo 'PASS a name is not half saved while the book is busy'

# The checks that follow find things as they were.
wp_site --user=admin_test eval "PubliLeaf\\Catalogue\\delete_book($switched);"
wp_site eval "\$id = get_user_by('login', 'reader_one')->ID; '' === '$creator_view' ? delete_user_option(\$id, 'publileaf_view') : update_user_option(\$id, 'publileaf_view', '$creator_view');"
