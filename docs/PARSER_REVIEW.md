# Parser and input limits (S03)

Written from the code of `main` on 2026-12-22 and updated for the changes up to `9d5cfb0`. A written review, not a penetration test or fuzzing run.

## Upload

`src/Import/editions.php`:

- Only a genuine PHP upload without error, larger than 0 bytes and at most the lower of 128 MiB and the WordPress upload limit.
- The format comes from the extension (`epub`, `cbz`, `pdf`); the parser of that format has to accept the content before the file is kept.
- The file is moved into the private directory, set to `0600` and named after its SHA-256. The uploaded name is never used as a path.
- A comic or an EPUB has to be a ZIP file from its first byte on.
- Content a book already holds is not stored again under another file type.
- A rejected or repeated upload leaves the selected edition unchanged.

## ZIP archives (EPUB and CBZ)

`src/Import/book-archive.php` opens the archive read-only and reads entries into memory. No entry is written to a path taken from the archive.

| Limit or rule | Value | Error code |
| --- | --- | --- |
| Archive size | 128 MiB | `archive_limit` |
| Entries | 8,000 | `archive_limit` |
| Declared size per entry / in total | 64 MiB / 512 MiB | `archive_limit` |
| Entry names | Valid UTF-8; no leading or double slash, backslash, colon, `#`, `?`, control character, `.` or `..` segment; no duplicate | `invalid_path` |
| Encryption | Encrypted entries and `META-INF/encryption.xml` | `encrypted_archive` |
| Links and special files (CBZ and EPUB) | Refused by their Unix mode | `unsupported_resource` |
| Image entry | 1 byte to 12 MiB | `image_limit` |
| Markup entry / all markup read | 4 MiB / 24 MiB | `markup_limit` |

Sizes are those the archive declares. Reads stop at the declared size, and a shorter result is refused. References inside a book are resolved as strings: no encoded slash, no step above the archive root, no access to the file system.

## XML and EPUB

XML must be valid UTF-8; other encodings are rejected. It is parsed with `LIBXML_NONET`, without entity substitution or DTD loading. Only the bare HTML5 document type and the usual XHTML 1.0 and 1.1 document types are accepted; internal subsets and entity declarations are rejected. This was tightened with pull request 9, which closes the point this review had left open.

The EPUB reader accepts EPUB 3 and reflowable EPUB 2. Both pass the same checks; the contents list of an EPUB 2 file (NCX) may in addition name only pages of the book. Reflowable books may carry stylesheets, unobfuscated fonts, `style` attributes and inline SVG covers; scripts, forms, audio, video, MathML, standalone SVG files and styles that load anything from outside the book are rejected. Styling is checked token by token (`src/Import/class-style-check.php`) and then discarded; for text samples only simple classes that stand for italics or bold are read from it, and nothing of the stylesheet is copied. Fixed layout accepts no styling beyond the static viewport fill, which may also be in a separate stylesheet. A text sample is rebuilt from an allowed list of elements without attributes or links. Pictures of the selected sections become marked JPEG copies, at most 12, and none under 64 pixels; GIF images and drawings are left out. See [EPUB.md](EPUB.md) for the full profile.

Author names of an EPUB are kept up to 4 KiB together.

A ZIP entry whose local header carries another name, or a second Unicode name, is rejected.

The style check is a second layer of protection, not a guarantee: a buyer downloads the original file unchanged.

## Comic archives

`src/Import/cbz-inspector.php`:

- 1 to 400 pages, JPEG, PNG or WebP by extension; the only other file allowed is `ComicInfo.xml`.
- Every page is checked at upload: detected type equals the extension, at most 5,000 pixels per side and 10 million pixels.
- From `ComicInfo.xml` only title, writer and language are read, at most 200 characters each.

## PDF

The file must start with `%PDF-` and be at most 128 MiB.

**With server tools** (`src/Import/pdf-inspector.php`, `pdf-process.php`): only `pdfinfo` and `pdftoppm` from the configured directory run, inside Bubblewrap without network and without access to the private storage; the file arrives on standard input. Limits: 512 MiB address space, 6 to 7 seconds of CPU time, 7 seconds in total, bounded output. All runs for one operation on a book share 25 seconds (filter `publileaf_pdf_time_limit`). Protected and restricted files are refused, at most 400 pages. Without Bubblewrap or `prlimit` the server does not render.

**Without server tools** (`src/Import/class-browser-pdf.php`): the author's browser reads the PDF with the bundled PDF.js and sends the page count, title, author and page images. The server does not parse the PDF. It limits the facts to 4 KiB, pages to 400 and each image to 2 MiB, and checks, re-encodes and marks every image like a comic page. It cannot verify that an image shows a page of the file, and it cannot see whether the file is protected.

## Images

`src/Import/sample-image.php` decodes with GD after the dimension check and writes a new JPEG with a longer side of at most 960 pixels and at most 400,000 bytes. A public image is therefore re-encoded, not the uploaded bytes.

## Watermarked copies

`src/Import/watermarked-export.php`: the mark is 1 to 60 letters, digits, spaces and `. · @ _ -`. The original's digest is checked first, each image is re-encoded, and the finished copy must pass the same inspection as an upload, with a size limit of 512 MiB. PDF files, reflowable EPUBs and EPUBs with more than 200 images get no copy.

## External resources

The PHP parsers open no network connection. XML is parsed with network access off. Comic archives have no references to resolve.

## Test evidence

| Behaviour | Where |
| --- | --- |
| Bad entry names, encrypted entries, references leaving the archive, archive, entry, page and image limits, wrong `mimetype`, watermark text | `tests/integration/archive-refusals.php` |
| Missing resource, broken reading order, unsupported media and markup, oversized markup; no file path in the error | `tests/integration/inspect-epubs.sh` |
| Sandbox (CI may skip it with a warning) | `tests/integration/pdf-sandbox.php` |
| Protected and encrypted EPUB, CBZ and PDF leave nothing behind | `tests/integration/run.sh` (`refuse_protected`) |
| Page limit and browser-prepared pages | `tests/integration/run.sh` (refusal without browser pages), `tests/browser/pdf-render.cjs` and `pdf-upload.sh` (run by hand) |

## Result and next step

The limits above are applied before a draft or edition is saved.
