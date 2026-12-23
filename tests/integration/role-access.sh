# A publisher of own books and shop managers call the preview and download addresses of
# somebody else's book. Sourced by commerce.sh, which provides wp_site, scratch and repo_dir.
wp_site --user=setup_admin eval-file "$repo_dir/tests/integration/role-access.php" "$scratch/fixtures" "$scratch/role-access.tsv"
requests=0
while IFS=$'\t' read -r expected who what cookie url body; do
    status=$(curl -sS --max-time 60 -b "$cookie" ${body:+--data "$body"} -o "$scratch/body" -w '%{http_code}' "$url")
    if [[ "$status" != "$expected" ]]; then
        echo "The $what answers $who with HTTP $status instead of $expected." >&2
        exit 1
    fi
    if [[ "$who" != 'the author' ]] && grep -aqFf "$scratch/role-access.tsv.secrets" "$scratch/body"; then
        echo "The answer to $who for the $what shows the book or its assistant." >&2
        exit 1
    fi
    if [[ "$who" == 'the author' && "$what" == 'preview of the book' ]]; then
        grep -q 'class="publileaf-assistant"' "$scratch/body"
    fi
    requests=$((requests + 1))
done <"$scratch/role-access.tsv"
test "$requests" = 20
echo 'PASS a publisher and shop managers get no preview and no download of a book that is not theirs'
