#!/usr/bin/env bash
# Inspect synthetic files via the installed plugin and verify expected outcomes.
set -euo pipefail

site=${1:?Usage: inspect-epubs.sh <disposable-wordpress-directory> <generated-fixtures>}
fixtures=${2:?Pass the generated fixtures directory.}
wp_site() { wp --path="$site" "$@"; }

wp_site eval '
if (!defined("PUBLILEAF_INTEGRATION_TEST") || true !== PUBLILEAF_INTEGRATION_TEST
    || "local" !== wp_get_environment_type() || "127.0.0.1" !== wp_parse_url(home_url(), PHP_URL_HOST)) {
    WP_CLI::error("Use a fresh, disposable local WordPress site.");
}
'

check_profile() {
    local file=$1
    local expected_profile=$2
    local expected_title=$3
    local expected_language=$4
    local expected_cover=$5
    wp_site publileaf inspect-epub "$fixtures/$file.epub" |
        python3 -c '
import json, sys
profile, title, language, cover = sys.argv[1:]
data = json.load(sys.stdin)
assert data == {
    "profile": profile, "title": title, "language": language,
    "authors": ["Example Author"], "cover": cover == "yes",
    "spine": ["unit-03", "unit-01", "unit-06", "unit-02", "unit-04", "unit-05"],
}, data
' "$expected_profile" "$expected_title" "$expected_language" "$expected_cover"
    printf 'PASS %s inspection and declared spine order\n' "$file"
}

check_error() {
    local file=$1
    local expected=$2
    local result
    if result=$(wp_site publileaf inspect-epub "$fixtures/$file.epub" 2>&1); then
        printf 'Expected inspection to fail for %s\n' "$file" >&2
        exit 1
    fi
    if [[ "$result" != *"($expected)."* ]] || [[ "$result" == *"$fixtures"* ]]; then
        printf 'Unexpected inspection failure for %s\n%s\n' "$file" "$result" >&2
        exit 1
    fi
    printf 'PASS %s rejected with code %s\n' "$file" "$expected"
}

check_profile reflowable reflowable 'Über den Beispielgarten' de yes
check_profile fixed-layout fixed-layout 'Sample Panels' de yes
check_profile no-cover reflowable '試験の本' ja no
# Lists of books search the author names, so together they are limited to 4096 bytes.
check_authors() {
    local file=$1 kept=$2 shortened=$3
    wp_site publileaf inspect-epub "$fixtures/$file.epub" |
        python3 -c '
import json, sys
kept, shortened = int(sys.argv[1]), sys.argv[2] == "yes"
names = json.load(sys.stdin)["authors"]
expected = [f"{index:02d}" + "\u00e9" * 255 for index in range(kept)] if kept > 1 else ["a" * 4096]
assert names == expected + (["\u2026"] if shortened else []), (len(names), names[-1][:20])
' "$kept" "$shortened"
    printf 'PASS %s keeps the author names that fit\n' "$file"
}
check_authors export-authors-limit 8 no
check_authors export-many-authors 8 yes
check_authors export-long-author 1 yes
for tool in calibre word vellum indesign; do
    check_profile "export-$tool" reflowable "Fixture $tool" de yes
done
check_profile older-epub2 reflowable 'Fixture EPUB 2' de yes
wp_site eval-file "$(dirname "$0")/epub-samples.php" "$fixtures"
wp_site eval-file "$(dirname "$0")/hostile-fixtures.php" "$fixtures"
check_error hostile-script unsupported_markup
check_error hostile-handler unsupported_markup
check_error hostile-remote-image invalid_reference
check_error hostile-script-link invalid_reference
check_error hostile-data-link invalid_reference
check_error hostile-svg-script unsupported_markup
check_error hostile-svg-foreign unsupported_markup
check_error hostile-svg-remote invalid_reference
check_error hostile-refresh unsupported_markup
check_error hostile-remote-style invalid_reference
check_error hostile-preload unsupported_markup
check_error hostile-doctype invalid_xml
for name in svg-paint css-attribute css-block css-file css-escape css-comment css-image-set css-encoding css-set-after-data css-set-scheme-only css-url-scheme-only css-backslashes; do
    check_error "hostile-$name" unsupported_reference
done
check_error hostile-ping unsupported_markup
check_error hostile-css-instruction unsupported_markup
check_error incomplete missing_resource
check_error broken-spine invalid_spine
check_error unsupported-media unsupported_resource
check_error fixed-stylesheet unsupported_fixed_styles
check_error oversized-markup markup_limit
check_error unsupported-crop unsupported_markup
