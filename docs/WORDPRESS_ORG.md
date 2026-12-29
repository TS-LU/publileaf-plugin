# WordPress.org plugin directory

## Build the upload ZIP

```sh
PUBLILEAF_DIRECTORY_BUILD=1 bin/build.sh out
```

The directory build omits the `Update URI` and `Domain Path` headers and all bundled language files (including PO, MO and PHP catalogues). WordPress.org language packs provide translations. The normal GitHub ZIP keeps its bundled catalogues. The directory delivers updates itself and does not allow it. CI runs Plugin Check against this build.

## Directory page

`.wordpress-org/` holds the icon, the banner and the screenshots. They are not part of the ZIP. A release puts them into the `assets/` folder of the SVN repository, next to `trunk/` and `tags/`. The screenshot captions are the `== Screenshots ==` list in `readme.txt`. All books and names shown are invented.

## Releasing to the directory

The workflow `WordPress.org` does this in the public repository `TS-LU/publileaf-plugin`. It starts when a release is published on GitHub; pre-releases and drafts are left out.

1. It waits until the foundation and browser checks have passed for the tagged commit.
2. It builds the directory ZIP from the tag. The tag, the plugin version and `Stable tag` in `readme.txt` must agree.
3. `bin/wordpress-org.sh` puts the package into `trunk/` and `tags/<version>/` and the graphics into `assets/`, as one commit, and compares the published tag with the build.

If any step fails before the commit, nothing is transferred. An existing version is never changed and an older version is refused. The release on GitHub, with its ZIP, comes from another workflow and does not depend on this one. Without the password the workflow ends with a notice and transfers nothing.

### Set up once, after the approval

1. In the WordPress.org profile of `tslu`, under **Account & Security → SVN credentials**, generate the SVN password. It is shown only once. It is not the login password.
2. In the public repository, under **Settings → Environments**, create `wordpress-org`. Allow only the branch `main` and tags `v*`. Add the environment secret `WORDPRESS_ORG_PASSWORD`.
3. On the plugin's page on WordPress.org, under **Advanced View → Danger Zone**, turn on release confirmation. Only the plugins team can turn it off again. Each version then waits for a click on the link in an email. Without it, a transfer reaches all sites at once.

### Run it by hand

**Actions → WordPress.org → Run workflow** takes an existing tag. It only shows the changes unless **Only show the changes, transfer nothing** is cleared. Use it to repeat a failed transfer. If a check is missing for the tagged commit, first run that check by hand with the tag selected.

The tag must contain `bin/wordpress-org.sh`, so `v1.0.0` cannot be transferred this way.

The script is tested against a throwaway SVN repository: `tests/integration/wordpress-org.sh` (needs `subversion` and `rsync`).

## Points reviewers may ask about

- Book files are stored outside the web root, so they are handled with direct file functions rather than the media library.
- The optional PDF tools run with `proc_open` in a sandbox. PDF pages can also be prepared in the browser.

## December 2026 review

Version `1.8.0` addresses the review findings supplied by Tom on 2026-12-28. No reply, directory transfer, public release or server change is authorized by this PR.

- Guideline 5: manual selections may include every reading unit, also in one-unit books. Continuing without a sample and withdrawing public sample approval provide the zero-percent option. Saved selections and approvals are not regenerated. Suggestions retain a conservative budget, configurable with `publileaf_sample_suggestion_percent` (0–100; default 40); the suggestion also retains its configurable 20,000-byte default (`publileaf_sample_suggestion_bytes`). Manual selection is independent.
- Runtime CSS and executable scripts use enqueue and inline-asset APIs. The reader prints only its own handles because it is an isolated document; its CSP is calculated from the resulting markup. Non-executable schema.org JSON-LD continues through WordPress's typed inline-script API, with hex-escaped JSON.
- Raw form fields, including arrays, use `FILTER_CALLBACK` with WordPress sanitizers. `FILTER_VALIDATE_INT` and `FILTER_VALIDATE_IP` remain strict typed validators; replacing them with number stripping would incorrectly accept malformed identifiers. The only direct nonce verification sanitizes and unslashes its value. Decoded JSON fields are allowlisted and checked; opaque archive-comment metadata is re-encoded as JSON without rendering it or altering the original metadata.
- Directory builds contain no bundled language files. Normal builds retain PO, MO and editor JSON; GitHub releases remain the documented install source until directory approval.
- External storage remains supported. Setup additionally offers a selected dedicated child of the resolved WordPress uploads directory. Other uploads and webroot paths remain rejected. In a network this uses the main site’s uploads root consistently, and each site still needs its own successful protection check. Exact Apache/IIS deny files, mode 0700, administrator confirmation and a complete successful HTTP probe of the configured uploads URL and website URLs are all required. Initial readiness requires the complete successful check. The maintenance path repeats checks and reports unavailable follow-ups in the administrator interface. Missing guard files or an exposed result close this option, including reads.

On Nginx or any host that ignores the supplied deny files, an administrator must arrange an equivalent server rule and repeat Setup's check; PubliLeaf never changes server configuration. If access protection cannot be proved, uploads storage stays disabled and the existing outside-webroot option remains available.

Retained technical protections: archive size/entry/compression limits; EPUB XML/style/reference/markup and time budgets; PDF/CBZ page and image pixel/byte budgets; a 64 MiB serialized derivative budget and 32 MiB image budget for text samples; PHP upload/POST/memory limits; administrator-set storage allowances; native WooCommerce download limits/expiry; copy-link expiry/download counts and reservation abuse controls. They protect parsing, storage, delivery and server resources and do not unlock plugin features by payment or licence.

Verification: `tests/integration/wordpress-org-review.php`, `wordpress-org-http.sh`, `reader-policy.php`, relevant assistant/sample tests and package-content checks. Local and CI results are recorded in [acceptance status](ACCEPTANCE_STATUS.md). A passing probe covers this site's tested addresses, not unknown aliases; host verification remains necessary under S01.
