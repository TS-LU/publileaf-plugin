#!/usr/bin/env bash
# Run WordPress Plugin Check against the packaged plugin on a disposable site.
set -Eeuo pipefail

site=${1:?Usage: plugin-check.sh DISPOSABLE_WORDPRESS PUBLILEAF_ZIP PLUGIN_CHECK_ZIP [--update]}
plugin=${2:?}
checker=${3:?}
repo_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
wp_site() { wp --path="$site" "$@"; }
wp_site eval '
if (!defined("PUBLILEAF_INTEGRATION_TEST") || true !== PUBLILEAF_INTEGRATION_TEST
    || "local" !== wp_get_environment_type()) {
    WP_CLI::error("Use a disposable local WordPress site.");
}
'
report=$(mktemp)
trap 'rm -- "$report"' EXIT
wp_site plugin install "$checker" --activate --force --quiet
wp_site plugin install "$plugin" --force --quiet
# Force English so the success line below is stable on a translated site.
wp_site --exec='WP_CLI::add_wp_hook("pre_determine_locale", function () { return "en_US"; });' \
    plugin check publileaf --format=csv >"$report"
# An empty or unrecognized report means the checker did not run; the gate must not pass then.
# A clean run has no FILE blocks, only the success line.
grep -q -e '^FILE: ' -e '^Success: Checks complete\. No errors found\.' "$report"
python3 "$repo_dir/bin/quality-gate.py" plugin-check "$report" ${4:+"$4"}
