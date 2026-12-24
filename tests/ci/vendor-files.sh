#!/usr/bin/env bash
# The bundled PDF.js is the one that bin/vendor-pdfjs.sh fetched: no file changed, missing or added.
set -euo pipefail
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "${1:-$repo_dir/src/Pdf/vendor/pdfjs}"
if ! diff <(find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum) "$repo_dir/bin/pdfjs.sha256" >&2; then
    echo 'The bundled PDF.js differs from bin/pdfjs.sha256.' >&2
    exit 1
fi
echo 'PASS the bundled PDF.js is unchanged'
