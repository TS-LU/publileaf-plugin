# Foundation development snapshot

PubliLeaf provides a German WordPress admin library for creating and editing private titled book drafts. Assign the **PubliLeaf creator** role to a fictional author in a disposable site. The role can open its own drafts. An administrator can manage drafts across authors and open **PubliLeaf → Setup**. Publishing, approving and withdrawing need the capability `publileaf_publish_books`: administrators have it, and a site can grant it to an author for their own books. Use one site at a time for activation.

The setup screen reports whether an existing absolute directory defined by `PUBLILEAF_PRIVATE_DIR` is separate from known web roots and writable with mode `0700`. It also puts short-lived test files into that folder, one of each kind a book leaves there, and asks the website's own addresses for them. It trusts an address without a file only while the server also hands out an ordinary public file. If a test file comes back, no new publication file is accepted until a complete check no longer opens it. A check without a finding releases nothing: `PUBLILEAF_VERIFIED_DIR` stays required, and host aliases, other domains and reverse-proxy rules require separate verification before any publication file is stored.

## Build and verification

Run `bin/build.sh` with Bash, Info-ZIP, GNU gettext and WP-CLI 2.12.0 to create `dist/publileaf-<version>.zip`. Install that ZIP on a disposable WordPress site. It contains the plugin, compiled German, French and Luxembourgish PHP and editor translations, and the GPL license. On each pull request update and main-branch push that changes more than Markdown, CI runs on GitHub-hosted runners. It installs and verifies the exact ZIP it later uploads as `publileaf-tested-build`. One exception: when a push to `main` holds exactly the files a pull request run has already tested, the long tests are not repeated. The uploaded ZIP is then rebuilt from the same sources, has its own checksum, and `BUILD.txt` names the run that tested them. That artifact includes `SHA256SUMS` and `BUILD.txt` with the tested source revision. To verify a CI ZIP after extracting the artifact, run `sha256sum -c SHA256SUMS` or `shasum -a 256 -c SHA256SUMS`.

The packaged foundation passed local integration tests on WordPress 7.2 (de_DE), PHP 8.3.36 and MariaDB 12.3.2. WooCommerce is optional for the project and has no role in the foundation. The [WordPress hosting matrix](https://make.wordpress.org/hosting/handbook/compatibility/) documents the platform combinations. See [the workflow](../.github/workflows/foundation.yml) for the automated job.

To run the same integration checks locally, install a fresh German WordPress with a working default theme, on a fresh database and a loopback URL such as `http://127.0.0.1:8794`. Keep that HTTP port free so the suite can start its own server. Enable the two constants only on this disposable site.

```bash
wp --path=/path/to/disposable-wordpress config set WP_ENVIRONMENT_TYPE local
wp --path=/path/to/disposable-wordpress config set PUBLILEAF_INTEGRATION_TEST true --raw
wp --path=/path/to/disposable-wordpress language core install fr_FR
tests/integration/run.sh /path/to/disposable-wordpress
```

The test builds and installs the ZIP, creates fictional accounts and drafts, exercises real authenticated HTTP requests, and uninstalls the plugin to check draft retention. Use a fresh database and plugin directory for each run.

## Coding standards and Plugin Check

CI runs PHPCS (WordPress Coding Standards and PHPCompatibilityWP, `phpcs.xml.dist`) and WordPress Plugin Check on the packaged ZIP. Existing findings are recorded per file and code in `tests/quality/`; a change fails when it adds one. This is a ratchet, not a claim of conformance. After fixing findings, update the baselines:

```bash
composer install
vendor/bin/phpcs -q --report-json=/tmp/phpcs.json
python3 bin/quality-gate.py phpcs /tmp/phpcs.json --update
tests/integration/plugin-check.sh /path/to/disposable-wordpress dist/publileaf-<version>.zip plugin-check.zip --update
```

## Recorded findings: security and behaviour

Reviewed on 2026-12-22. None of the recorded findings needed a code change. Most are comment, naming and layout rules. The baselines allow somewhat more findings than exist; lowering them all is left until the open branches are merged. Three unused security allowances for the edition screen were removed now from the PHPCS baseline; the Plugin Check baseline has some slack as well. The findings that could matter for security or behaviour are kept for these reasons:

| Finding | Where | Why it stays |
| --- | --- | --- |
| Input not sanitized or unslashed | request method, editor `_locale`, profile language, `book_id`, `DOCUMENT_ROOT` | The first two are only compared with a fixed word, the language passes through an allow-list, the ID through an integer filter, and the document root is a path that sanitizing would change. |
| Output not escaped | catalogue page navigation | The value is one of two fixed language attributes from the code. |
| Unknown capability | shop product permissions | The capabilities come from WooCommerce. |
| Empty `catch` | private storage, previews, shop publishing | On purpose: storage errors and native messages can hold private paths, so the page shows nothing or a neutral message. |
| `proc_open`, `move_uploaded_file` | PDF sandbox, upload | The sandbox starts its tools without a shell. The WordPress upload functions would put the file into the public uploads folder. |
| Direct file system calls (`unlink`, `rename`, `chmod` and others) | private storage | The store lies outside the website and needs exact permissions and atomic renames, which `WP_Filesystem` does not give. |
| Errors silenced with `@` | file operations in storage and import | The result of each call is checked; the native warning could hold a private path. |
| `readfile`, slow meta queries, `load_plugin_textdomain` | downloads and pictures, book and shop lookups, translations | Files are streamed without loading them whole, the lookups need the post meta, and the translations ship inside the plugin. |
| base64 functions | sample pictures | Picture bytes inside the stored sample, not hidden code. |
| Unreachable code, unclear boolean order, assignment in a condition | CBZ inspector, WP-CLI guard, book block | The first is a false alarm after `match`; the other two do what they say. |
| Missing direct access protection | `src/Import/cli.php` | The file ends at once unless WP-CLI runs; the checker does not recognise that form. |
| Own updater detected | `Update URI` header | It keeps a plugin of the same name in the WordPress directory from replacing this one. A directory submission would have to remove it. |
| Constant without prefix | `DONOTCACHEPAGE` | The name caching plugins look for. |

## Acceptance scope

| Gate | Foundation coverage |
| --- | --- |
| A1 | Packaged install, activation, deactivation, reactivation and default uninstall without WooCommerce. Draft survives uninstall. |
| A2 / S01 | Missing, invalid and overlapping directories and loose permissions are checked. Host HTTP verification, upload limits and format dependencies belong to the import milestone. |
| A5 / S02 | Explicit site roles, object checks, scoped library queries, denial of anonymous retrieval, no book REST route and nonce-bound saves. Publishing has its own permission; a preview role remains to be implemented. |
| U01 / U05 / U06 / U09 / U22 | Packaged translations and the four-step assistant are tested through authenticated HTTP, including resume, private review and role-aware catalogue approval. Full screen-reader, upload recovery and creator usability checks remain open. |

## EPUB inspection

Generate the fictional fixtures with `python3 tests/fixtures/generate-epubs.py tests/fixtures/generated`. From a WordPress directory with PubliLeaf active, run `wp publileaf inspect-epub /path/to/fixed-layout.epub`. It returns JSON with the profile, title, authors, language, cover presence and spine IDs in declared order.

Use `wp publileaf inspect-cbz /path/to/comic.cbz` for the synthetic comic. The CBZ output lists pages in natural order. The book draft accepts either supported format in its private upload form. See [CBZ limits and host requirements](FORMATS.md#cbz-profile).

The private upload form also offers PDF when **Setup → PDF books** shows **Ready**. Use `wp publileaf inspect-pdf /path/to/book.pdf` on a configured pilot host to inspect the synthetic fixture. See [PDF host requirements](FORMATS.md#pdf-design).

This is a read-only operator command. It adds no drafts, derives no images and stores no EPUBs. Author names are kept up to 4096 bytes together; further names are left out and the list ends with "…". The initial profile accepts local supported XHTML and JPEG/PNG/WebP assets, plus a legacy NCX manifest entry. In reflowable books, stylesheets, unobfuscated fonts, page templates, style attributes and blocks, a bare HTML5 doctype, an encoding declaration, web and mail links and inline SVG drawings such as a wrapped cover are accepted. Styling is never rendered or copied into a sample. Because the publication itself is sold as uploaded, a book is rejected when a stylesheet, style attribute, style block or SVG attribute points outside the book, uses `@import`, or is not UTF-8. Elements marked `hidden` and templates never reach a sample. Content hidden only by CSS does. Scripts, event handlers, forms, frames, multimedia, MathML, standalone SVG files, encrypted or obfuscated assets, remote images or stylesheets, and mixed-layout spine overrides stay outside this inspection profile. Fixed-layout books remain strict: the only stylesheet accepted is the exact internal padding, margin and viewport-fill rule for a single-image export. Sample images must match the declared viewport proportions within 2%. Image integrity and full EPUB conformance are separate checks. CI runs EPUBCheck 5.3.0 against the conforming fictional fixtures, including imitations of Calibre, Word, Vellum and InDesign markup (not real exports of those tools), and exercises the packaged command with valid and rejected input.

## Private EPUB workflow

After checking HTTP isolation on the intended host, set `PUBLILEAF_PRIVATE_DIR` and `PUBLILEAF_VERIFIED_DIR` to the canonical path of the dedicated private directory. The setup screen reports whether that exact path is enabled. Recheck it if serving rules change. Set PHP upload and POST limits for the expected file size. Fixed-layout samples require GD.

Create a titled draft, import an EPUB and review extracted metadata. The book remains a draft. Choose sections or pages as numbers and ranges (at most 12, never all) and save the private sample. The text profile rebuilds headings, paragraphs, emphasis, lists, quotations and tables without any attributes or links. Pictures of the selected sections become marked JPEG copies (at most 12, none under 64 pixels). It limits selected content to 20,000 bytes and 40% of the book text. A selected page without text is left out. Emphasis that exists only through a stylesheet class is not preserved. The comic profile produces proportional JPEGs with a visible mark. The sample cannot include every reading unit. Originals are stored once per checksum per book, and an interrupted or rejected replacement leaves the previous edition selected. Retrying an identical upload keeps the existing edition and sample.

The pilot displays a cover declaration and retains the original EPUB. Cover and excerpt approval are independent. Commerce is planned.


## Select a previous private edition

After a replacement upload, **Previous EPUB editions** offers earlier immutable originals from that book. Entries show the import time and the first characters of the file fingerprint. Select an entry to review that edition's metadata and its previously saved private sample in the same draft. No new EPUB upload is required. The server verifies the selected original's checksum and format before switching the draft. If a file is missing, invalid or from another draft, the selected edition stays in place. A stale form must be reloaded after a change to the active edition.

The current draft selection is separate from all public approvals. Published catalogue metadata, the approved cover and the public sample will keep using their independently approved versions until somebody who may publish changes those approvals.

## Publish only the cover

In a book draft with an EPUB cover, open **Public cover** with an account that may publish. Use the private preview to check the exact image. Enter its alternative text and approve it, then paste the displayed `[publileaf_cover id="…"]` shortcode into a WordPress Shortcode block. Before approval, the shortcode emits nothing and the image URL returns HTTP 404. The public response delivers a resized JPEG without EPUB metadata, text or sample files. EPUB imports, previews and original files use the existing private workflow.

If a new edition is uploaded, the previously approved cover stays public until a new cover is approved or the previous cover withdrawn. Withdrawal blanks the shortcode and returns HTTP 404 for new image requests. Browsers may keep the image but ask before every use (`no-cache` with an `ETag`); cache rules must respect that. A previously saved image copy cannot be recalled.


## Publish and withdraw an excerpt

After generating a private sample, check the exact sections shown in the draft and select **Approve public sample** with an account that may publish. Paste the displayed `[publileaf_sample id="…"]` shortcode into a WordPress Shortcode block. The surrounding page contains a link to the standalone reader. Only the approved text and selected watermarked comic images may be served by that reader. Cover approval does not grant access to samples.

An approval freezes the selected excerpt. A new private preview or a replacement edition leaves the public copy in place until another sample is explicitly approved or the public one is withdrawn. A concurrent change to the preview invalidates the displayed approval form. Before approval and after withdrawal the reader and its image URLs return HTTP 404. The reader sends no-store headers, its page images `no-cache` with an `ETag`, and both a noindex directive.

The standalone reader has one small local script for reading settings: text size for text samples or zoom for page images, a color choice, and a checkbox to remember the place. They are kept in the browser's local storage (`publileaf-reader` and, only while the checkbox is set, `publileaf-place-` plus the site path and the book ID) and are never sent to the website. The framed inline sample runs no script.


## Publish catalogue entries

Whoever may publish enters the exact public title, author credit and summary under **Public catalogue entry** on a draft. Only the title is required. Values from the private draft and EPUB are not copied into these fields. Approval makes the entry eligible for the catalogue and single-book shortcode. It does not publish an EPUB, cover or sample.

Use `[publileaf_catalogue]` in a WordPress Shortcode block to show up to twelve approved entries per page with pagination. Visitors can search the approved title, author, summary, series, categories and ISBN, filter by language, series and category, and sort by title or by series and volume. Use `[publileaf_book id="…"]` for one book. A card adds the cover or reader link only when that asset has its own approval. Updating an EPUB or private draft keeps the approved public fields. Withdrawing the entry removes both shortcode appearances while leaving independent asset approvals in place. Direct shortcode pages request no-store headers. Purge any page cache that ignored these headers after changing an approval.


## Book pages

Every approved catalogue entry has a public page at `/books/title-ID/`, or `?publileaf_book_page=ID` without pretty permalinks. It shows only the approved title, author, summary, optional details (ISBN with a checked check digit, series and volume, language, categories), up to six shop links (web addresses only), cover, sample link and shop link. Unapproved and withdrawn books return 404. A renamed title or an old address form redirects to the current one, and the page is sent with no-cache headers so that withdrawal takes effect at once. Catalogue and book cards link to it, and the editor offers **Open book page**.

Each book page prints a description, Open Graph tags and a schema.org `Book` built from the approved entry, and appears in the WordPress sitemap. Because crawlers must not fetch `wp-admin` addresses, the share preview uses `?publileaf_cover_file=ID`, which serves only the approved cover. A site whose SEO plugin prints these tags can return `false` from `publileaf_book_page_metadata`.

## Use native Gutenberg blocks

In the block inserter, choose **PubliLeaf Book**, **PubliLeaf Catalogue** or **PubliLeaf Reading Sample**. For a single book or sample link, search by approved title and choose a result. The picker returns only published catalogue titles and IDs. The editor preview and front end use the existing renderers and approval checks. Existing shortcodes continue to work.

Select a book or catalogue block and open **Style** in the block settings to choose its layout, preset and visibility options. The grid and cover gallery also offer a maximum column count. Classic editor users can set the same options with the book and catalogue shortcodes. See [shortcode attributes](EMBEDS.md#shortcode-contract).

For a reading sample, choose **Inline reader** in the block settings or set `view="inline"` in the shortcode. The browser loads the sandboxed, same-origin frame near the viewport. The frame displays one approved section at a time with previous and next links. A separate link opens all approved sections in the standalone reader. If an installation serves the WordPress admin endpoint on another origin, the standalone link remains usable and the inline frame requires matching origins.

To reuse the same settings on several pages, open **PubliLeaf → Embed templates** as an administrator. Choose a book, catalogue or sample layout, save the named draft and check the preview. Activate it, then choose its name in the **PubliLeaf Embed Template** block or paste the displayed shortcode into a shortcode field. Changes saved in the draft take effect in existing placements after the next activation. The archive action hides those placements until reactivation.

The real-browser smoke script is `tests/integration/blocks-editor.cjs`. Pass the disposable loopback WordPress URL, a draft page ID and the ID of an approved synthetic book titled `Synthetischer Gutenberg-Testtitel`. The fourth argument is the expected editor locale, defaulting to `de_DE`; `fr_FR`, `en_US` and `lb_LU` are also supported. Set the matching WordPress profile language for German, French and English. In the Luxembourgish test the script sets the independent PubliLeaf preference through the profile form and also checks the public site setting. Supply Playwright through `NODE_PATH` when installed outside the repository. Set `CHROME_EXECUTABLE` for an existing Chrome installation. The script inserts blocks, selects the synthetic title using localized controls, checks the rendered preview and saves and reopens the draft page.

## Download a full watermarked comic copy

For an eligible image-led fixed-layout EPUB or CBZ draft, enter a short label in the watermarked-copy form and download the file in its original format. The current book editor's permissions and a book-specific nonce protect the action. The export validates the source against its stored checksum, then burns a centered, translucent diagonal mark into every image without changing pixel dimensions. This includes all declared EPUB raster images and all CBZ pages. The CBZ retains its paths, page order and ComicInfo metadata. The archive is checked again before delivery, and temporary files are held outside the web root and removed after the request. If the server kills PHP before that, they are removed the next time someone works on the book, once they are a day old.

The source and existing public approvals are preserved. Export requires supported image codecs and FreeType. Generated raster files are limited to 12 MiB each and 512 MiB combined. Images smaller than 32 pixels in either direction and unsupported or oversized packages cannot be exported. The EPUB export handles up to 200 images and rejects mixed layouts or undeclared entries. The CBZ export inherits the private-import limit of 400 pages. Full reflowable copies remain planned. Sold copies can carry an order code instead, see [Download limits and copy mark](COMMERCE.md#download-limits-and-copy-mark). Raster text uses DM Sans under the bundled SIL Open Font License.
