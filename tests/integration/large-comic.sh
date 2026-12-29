#!/usr/bin/env bash
# Complete 400-page comic sample, in bounded generation requests, followed by every anonymous image URL.
set -Eeuo pipefail
site=${1:?Usage: large-comic.sh DISPOSABLE_WORDPRESS [ADMINISTRATOR]}
admin=${2:-admin_test}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { php -d max_execution_time=25 "$(command -v wp)" --path="$site" --user="$admin" "$@"; }
origin=$(wp_site option get home)
[[ "$origin" =~ ^http://127\.0\.0\.1:[0-9]+$ ]]
work=$(mktemp -d)
book=
cleanup() {
    if [[ -n "$book" ]]; then wp_site eval-file "$repo_dir/tests/integration/large-comic.php" delete "$book"; fi
    rm -r -- "$work"
}
trap cleanup EXIT
start=$(python3 -c 'import time; print(time.monotonic())')
php "$repo_dir/tests/fixtures/generate-review-comic.php" "$work/comic.cbz"
book=$(wp_site eval-file "$repo_dir/tests/integration/large-comic.php" setup "$work/comic.cbz")
[[ "$book" =~ ^[0-9]+$ ]]
curl -fsS -c "$work/cookies" -o /dev/null "$origin/wp-login.php"
curl -fsS -b "$work/cookies" -c "$work/cookies" -o /dev/null --data-urlencode "log=$admin" \
    --data-urlencode 'pwd=only-a-disposable-test' --data-urlencode 'testcookie=1' "$origin/wp-login.php"
curl -fsS -b "$work/cookies" "$origin/wp-admin/admin.php?page=publileaf&book=$book" > "$work/form"
readarray -t fields < <(python3 - "$work/form" <<'PYCODE'
from html.parser import HTMLParser
import pathlib,sys
class Form(HTMLParser):
    active=False
    def handle_starttag(self,tag,attrs):
        data=dict(attrs)
        if tag=='form':
            self.active='data-publileaf-sample-stage' in data
            if self.active: print(data['data-sample-nonce'])
        if self.active and tag=='input' and data.get('name')=='edition': print(data['value'])
Form().feed(pathlib.Path(sys.argv[1]).read_text())
PYCODE
)
[[ "${fields[0]}" =~ ^[a-z0-9]+$ && "${fields[1]}" =~ ^[a-f0-9]{64}$ ]]
finished=false
stages=0
previous=0
while [[ "$finished" != true ]]; do
    stages=$((stages + 1))
    [[ "$stages" -lt 100 ]]
    elapsed=$(curl -fsS --max-time 25 -b "$work/cookies" -o "$work/stage.json" -w '%{time_total}' \
        --data-urlencode 'action=publileaf_generate_sample_stage' --data-urlencode "book_id=$book" \
        --data-urlencode "_wpnonce=${fields[0]}" --data-urlencode "edition=${fields[1]}" \
        --data-urlencode 'positions=1-400' "$origin/wp-admin/admin-ajax.php")
    finished=$(python3 - "$work/stage.json" "$elapsed" "$previous" "$stages" <<'PYCODE'
import json,sys
result=json.load(open(sys.argv[1])); assert result['success'], result
stage=result['data']; assert stage['total']==400, stage
assert int(sys.argv[3])<=stage['done']<=int(sys.argv[3])+25, stage
assert float(sys.argv[2])<10, sys.argv[2]
print('true' if stage['finished'] else 'false')
print(f"BENCHMARK large_comic_stage: stage={sys.argv[4]} done={stage['done']} seconds={sys.argv[2]}", file=sys.stderr)
PYCODE
)
    previous=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["data"]["done"])' "$work/stage.json")
done
[[ "$stages" -gt 1 ]]
wp_site eval-file "$repo_dir/tests/integration/large-comic.php" approve "$book"
for page in $(seq 1 400); do
    status=$(curl -sS --max-time 25 -D "$work/headers" -o "$work/page.jpg" -w '%{http_code}' "$origin/?publileaf_sample=$book&image=$page")
    if [[ "$status" != 200 ]] || ! grep -qi '^Content-Type: image/jpeg' "$work/headers"; then
        printf 'Page %s: expected JPEG HTTP 200, received %s\n' "$page" "$status" >&2
        exit 1
    fi
done
python3 - "$start" <<'PY'
import sys, time
print(f'BENCHMARK large_comic: pages=400 dimensions=1988x3056 stage_pages_max=25 http_200=400 seconds={time.monotonic() - float(sys.argv[1]):.6f}')
PY
