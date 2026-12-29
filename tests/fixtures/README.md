# Neutral fixtures

Run `python3 tests/fixtures/generate-epubs.py tests/fixtures/generated` to create original, synthetic EPUB fixtures. CI validates the conforming books with EPUBCheck 5.3.0. Do not commit any private manuscript, commercially published book or personal cover.

- Reflowable: six short XHTML sections, each with a unique marker such as SAMPLE_SECTION_01 through SAMPLE_SECTION_06, a synthetic cover and local images, title "Sample Stories", author "Example Author". Include chapters with Unicode and non-empty descriptions.
- Fixed layout: six original simple image or XHTML pages, each with a numeric viewport, unique page identifier and alternative text; title "Sample Panels".
- Edge cases: missing cover, missing optional identifier, one-section book, non-Latin metadata, valid but unsupported layout, malformed or oversized input constructed exclusively for local tests.
- Fixture generator should be deterministic, use only original public-domain/synthetic text and graphics, and write outputs beneath tests/fixtures/generated/. Verify valid fixtures with a pinned EPUBCheck version.
- Preview acceptance: selecting two units must not publish the markers or assets for the other four. Test both profiles and authorized/public read paths.
- PDF: six fictional fixed pages (different dimensions where supported), unique page marker and noncritical visible sample area; verify selected rendered page images and marking. Exercise host-capability unavailable state and supported static PDF profiles.
- CBZ: six synthetic page images, filenames chosen to verify deterministic natural numeric ordering; no real artwork. Optional supported metadata fixture. Verify selected page markers only.
- Multi-format title: synthetic EPUB and PDF editions derived from the same fictional material; verify explicit sample source and allowed purchase delivery. For optional personalised copies use fictional orders and opaque identifiers; assert no direct private customer details embedded.

`php tests/fixtures/generate-review-comic.php /tmp/fictional-comic.cbz` creates the full-resolution review regression: 400 synthetic gray JPEG pages of 1988 × 3056 pixels, with fictional page labels. `tests/integration/large-comic.sh` creates and removes this fixture automatically; no Pillow or ImageMagick dependency is needed.
