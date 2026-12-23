# HTTP assertions on a site seeded by recovery.php, for recovery.sh and hosts.sh.
#
# Source this file. The caller sets $work (scratch directory) and $private (the
# private directory path the site uses) and defines step() to run recovery.php.

address() {
    python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$work/addresses.json" "$1"
}
status() {
    curl -sS --max-time 20 -D "$work/headers" -o "$work/body" -w '%{http_code}' "$1"
}
expect() {
    local code
    code=$(status "$2")
    if [[ "$code" != "$1" ]]; then
        printf 'Expected HTTP %s, received %s for %s\n' "$1" "$code" "$2" >&2
        exit 1
    fi
}
check_pages() {
    step addresses >"$work/addresses.json"
    expect 200 "$(address catalogue)"
    grep -q 'Recovery text edition' "$work/body"
    grep -q 'Recovery comic edition' "$work/body"
    if grep -Eq 'Recovery unpublished draft|Fatal error|Warning:' "$work/body"; then
        echo 'The catalogue page showed private or broken content.' >&2
        exit 1
    fi
    if grep -Fq "$private" "$work/body"; then
        echo 'A public page exposed the private path.' >&2
        exit 1
    fi
    expect 200 "$(address sample_text)"
    grep -q 'SAMPLE_SECTION_03' "$work/body"
    if grep -q 'SAMPLE_SECTION_06' "$work/body"; then
        echo 'The public sample contained an omitted section.' >&2
        exit 1
    fi
    expect 200 "$(address sample_pages)"
    grep -q 'image=1' "$work/body"
    expect 200 "$(address sample_pages)&image=1"
    grep -qi '^Content-Type: image/jpeg' "$work/headers"
    expect 404 "$(address sample_pages)&image=6"
    expect 404 "$(address sample_hidden)"
    expect 200 "$(address cover)"
    cp "$work/body" "$work/cover.current"
    if [[ -f "$work/cover.first" ]]; then
        cmp "$work/cover.first" "$work/cover.current"
    else
        cp "$work/cover.current" "$work/cover.first"
    fi
}
check_downloads() {
    expect 200 "$(address epub)"
    cmp "$work/fixtures/reflowable.epub" "$work/body"
    expect 200 "$(address cbz)"
    cmp "$work/fixtures/comic.cbz" "$work/body"
}
refused_download() {
    local code
    code=$(status "$(address epub)")
    if [[ "$code" != 403 && "$code" != 404 ]] || cmp -s "$work/fixtures/reflowable.epub" "$work/body"; then
        printf 'A download that must be refused answered HTTP %s.\n' "$code" >&2
        exit 1
    fi
}
check_sale() {
    expect 200 "$(address catalogue)"
    grep -q 'publileaf-book-purchase' "$work/body"
}
check_all() {
    check_pages
    check_sale
    check_downloads
}
