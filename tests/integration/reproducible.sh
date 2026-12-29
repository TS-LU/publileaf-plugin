#!/usr/bin/env bash
# Two builds of the same sources must give the same bytes, with the license texts inside.
set -Eeuo pipefail
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT

first=$("$repo_dir/bin/build.sh" "$work/first")
sleep 2 # A later clock and another umask must not change the archive.
second=$(umask 077 && "$repo_dir/bin/build.sh" "$work/second")
if ! cmp "$first" "$second"; then
    echo 'The build is not reproducible.' >&2
    exit 1
fi
echo 'PASS two builds of the same sources are identical'

# A file that lies around in the checkout does not get into the archive.
stray="$repo_dir/src/publileaf-stray-$$.txt"
trap 'rm -rf -- "$work" "$stray"' EXIT
echo 'fictional note' > "$stray"
third=$("$repo_dir/bin/build.sh" "$work/third")
if ! cmp "$first" "$third"; then
    echo 'The build packs files that are not part of the project.' >&2
    exit 1
fi
rm -- "$stray"
echo 'PASS the build packs only files of the project'

# The ZIP includes PDF.js (Apache-2.0), so it is distributed under GPL-3.0-or-later and needs that text too.
listed=$(unzip -Z1 "$first")
for file in LICENSE LICENSE-GPL-3.0.txt NOTICE.txt src/Import/fonts/OFL.txt src/Pdf/vendor/pdfjs/LICENSE \
    src/Pdf/vendor/pdfjs/LICENSE_CORE_JS src/Pdf/vendor/pdfjs/standard_fonts/LICENSE_LIBERATION; do
    if ! grep -qxF "publileaf/$file" <<<"$listed"; then
        echo "The build lacks $file." >&2
        exit 1
    fi
done
echo 'PASS the build carries its license texts'

# Directory builds use WordPress.org language packs; the GitHub ZIP keeps local catalogues.
directory=$(PUBLILEAF_DIRECTORY_BUILD=1 "$repo_dir/bin/build.sh" "$work/directory")
python3 - "$first" "$directory" <<'PY'
import sys
import zipfile

with zipfile.ZipFile(sys.argv[1]) as archive:
    names = archive.namelist()
    for suffix in ('.po', '.mo', '.json'):
        assert any(name.startswith('publileaf/languages/') and name.endswith(suffix) for name in names), suffix
    assert 'Update URI:' in archive.read('publileaf/publileaf.php').decode()
    assert 'Domain Path:' in archive.read('publileaf/publileaf.php').decode()
with zipfile.ZipFile(sys.argv[2]) as archive:
    assert not any(name.startswith('publileaf/languages/') for name in archive.namelist())
    assert 'Update URI:' not in archive.read('publileaf/publileaf.php').decode()
    assert 'Domain Path:' not in archive.read('publileaf/publileaf.php').decode()
print('PASS directory ZIP omits bundled languages, normal ZIP retains catalogues')
PY
