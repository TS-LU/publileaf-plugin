# Plugin reference

Technical reference for PubliLeaf `1.5.0`. It describes the behavior on `main`. For setup steps see the [installation guide](INSTALLATION.md).

## Roles and permissions

Activation adds the role `publileaf_creator` (**PubliLeaf creator**) and two capabilities. A third one, `publileaf_publish_books`, is not stored: every account with `manage_options` has it unless a site sets it to false for that account or role.

| Task | PubliLeaf creator | Administrator |
|---|---|---|
| Create and edit book drafts (`edit_publileaf_books`) | Own drafts | All drafts (`edit_others_publileaf_books`) |
| Upload files, create private samples, export watermarked copies | Own drafts | All drafts |
| Request approval | Yes | Not needed |
| Approve or withdraw catalogue entry, cover and sample (`publileaf_publish_books`) | Only when granted, for own books | Yes |
| Embed templates (`manage_options`) and setup (on a network `manage_network_options`) | No | Yes; on a network, setup is for network administrators |
| Create WooCommerce product drafts | No | Needs `manage_woocommerce` and `edit_products`; `edit_product` for an existing product |
| Publish and link a product, also in WooCommerce | No | Also needs `publish_products` and `publileaf_publish_books` |

WooCommerce keeps accounts without editorial rights out of wp-admin and hides their toolbar. PubliLeaf lifts this for accounts that may edit books. A block that another plugin sets for such an account at a later priority, such as the default 10, stays: PubliLeaf answers the filters `woocommerce_prevent_admin_access` and `woocommerce_disable_admin_bar` at priority 1.

On multisite, activate the plugin on each site. Network activation is refused.

## Configuration

Set these constants in `wp-config.php`. The first two are not needed when PubliLeaf created its folder itself (**PubliLeaf → Setup**, network option `publileaf_storage_folder`); once `PUBLILEAF_PRIVATE_DIR` is defined, that option is ignored.

| Constant | Required | Purpose |
|---|---|---|
| `PUBLILEAF_PRIVATE_DIR` | For uploads | Absolute path of the private storage directory. It must exist, not be a symbolic link, have mode `0700`, be writable by PHP and not overlap WordPress, `wp-content`, plugins, uploads or the document root. |
| `PUBLILEAF_VERIFIED_DIR` | For uploads | The canonical (`realpath`) form of the same directory. Setting it states that you have checked that HTTP cannot reach it. |
| `PUBLILEAF_PDF_TOOLS_DIR` | No | Directory containing `pdfinfo` and `pdftoppm`, typically `/usr/bin`. |

Opening **Setup** puts a test file into the private directory and requests it through the site's own addresses. PubliLeaf also does this before the first upload at a new place. Once the file was served, new and replacement book files are refused until a complete check no longer finds it or, where the check cannot decide, an administrator confirms on **Setup** after checking the folder. The check can only block; it never replaces `PUBLILEAF_VERIFIED_DIR`.

`PUBLILEAF_INTEGRATION_TEST` is for the disposable test site only. Never set it in production.

Options and preferences:

- **Settings → General → Public PubliLeaf language** (`publileaf_interface_language`): WordPress language or Lëtzebuergesch, for public listings and readers.
- **Profile → PubliLeaf language**: the same choice for one user's admin screens and blocks.

## Admin screens

| Menu | Page slug | Content |
|---|---|---|
| PubliLeaf → My books | `publileaf` | Book library with search by title or author (the latest 2,000 books) and an archive for books readers cannot see, publishing assistant, one-page editor |
| PubliLeaf → New book | `publileaf&publileaf_step=upload` | First step of the publishing assistant |
| PubliLeaf → Notifications | `publileaf-reservations` | Readers who wait for a message about a book; sends the message |
| PubliLeaf → Review copies and gifts | `publileaf-copies` | Links that give one person a copy of a book |
| PubliLeaf → Preorders | `publileaf-preorders` | Texts, days and offers for preorders (needs `manage_woocommerce`) |
| PubliLeaf → Help | `publileaf-help` | Short task help for authors and administrators |
| PubliLeaf → Setup | `publileaf-hosting` | Private storage, server requirements, PDF availability, shop settings and a redacted support report |
| PubliLeaf → Embed templates | `publileaf-snippets` | Named embed configurations |

## Shortcodes

| Shortcode | Attributes | Output |
|---|---|---|
| `publileaf_book` | `id`, `view`, `style`, `show_description`, `show_sample` | One approved catalogue entry |
| `publileaf_catalogue` (alias `publileaf_catalog`) | `view`, `style`, `columns`, `show_description`, `show_sample` | All approved entries, 12 per page, newest draft first, with search, filters and sorting (`filters="no"` hides them in the shortcode; the block and embed templates always show them). Search, filters and sorting cover the 2,000 newest entries |
| `publileaf_cover` | `id` | The approved cover image |
| `publileaf_sample` | `id` or `book`, `view`, `style` | Link to, or inline reader of, the approved sample |
| `publileaf_snippet` | `id` | An activated embed template |
| `publileaf_notify` | `id` | The form **Notify me** of an approved book for which it is offered |

| Attribute | Values (first is the default) |
|---|---|
| `view` for a book | `card`, `feature`, `detail` |
| `view` for the catalogue | `grid`, `list`, `shelf` |
| `view` for a sample | `button`, `inline` |
| `style` | `theme`, `classic`, `modern`, `editorial`, `visual` |
| `columns` | `auto`, `1`, `2`, `3`, `4` |
| `show_description`, `show_sample` | `yes`, `no` |

A shortcode for something that is not approved prints nothing.

```text
[publileaf_book id="42" view="feature" style="editorial"]
[publileaf_catalogue view="shelf" style="visual" columns="3"]
[publileaf_sample book="42" view="inline" style="classic"]
```

## Blocks

`publileaf/book`, `publileaf/catalog`, `publileaf/sample` and `publileaf/snippet` render on the server with the same functions as the shortcodes. Their editor pickers use two REST routes, available to users who can edit posts or pages:

- `GET /wp-json/publileaf/v1/approved-books` (`search`, `selected`): approved titles and IDs.
- `GET /wp-json/publileaf/v1/active-snippets` (`page`, `selected`): active templates.

Books themselves are not exposed through the REST API.

## Shop setting

**Settings → General → PubliLeaf download consent** (off by default) adds a required checkbox to the checkout for carts with a PubliLeaf product. See [Consent to the immediate download](COMMERCE.md#consent-to-the-immediate-download).

The `publileaf_product_book` filter (book ID or 0, product ID) lets another plugin say that a shop product has a book already, so that **Import from shop** makes no second one.

## Public endpoints and caching

An approved book has its own page at `/books/title-ID/`, or `?publileaf_book_page=ID` without pretty permalinks. The `publileaf_book_page_base` filter changes the `books` segment. The page is not cached and returns 404 for anything not approved.

PubliLeaf sends an email when a book is saved for approval (to at most 10 accounts that can approve it, for at most 10 requests of one author in an hour), when a waiting book goes online and when it is sent back (to its author). The `publileaf_approval_mail` filter gets the mail (`to`, `subject`, `message`), the event (`requested`, `approved`, `returned`), the book ID and the recipient; return `false` to send none.

Book pages print a description, Open Graph tags and schema.org `Book` data, and are listed in the WordPress sitemap. The approved cover is also served as `?publileaf_cover_file=ID` for crawlers. If an SEO plugin prints these tags, return `false` from the `publileaf_book_page_metadata` filter.

The assistant asks for the ISBN with title, author and summary; all other details are entered in the one-page editor. A book has one ISBN, not one per format. Optional book details are approved together with the catalogue entry: ISBN-10 or ISBN-13 with a correct check digit, series and volume (1 to 9999, only with a series), one of nine languages (German, French, Luxembourgish, English, Dutch, Italian, Spanish, Portuguese, Polish) and up to 8 categories of at most 60 characters. The details appear on book pages and in the `detail` view. Up to six shop links (`http` or `https`, without credentials) can be added. They appear on book pages and in every single book view. Catalogue lists show neither.

Visitors get the cover and the sample reader from the website's own address: `?publileaf_cover_file=ID` and `?publileaf_sample=ID`. They need nothing under `wp-admin`. The addresses of earlier versions (`wp-admin/admin-post.php` with `publileaf_cover_image` or `publileaf_read_sample`) keep working where that file can be reached. The reader sends no-store and `noindex` headers.

Covers wider than 240 or 480 pixels are also offered in these widths (`&size=240`, `&size=480`), named in `srcset`. The smaller copies are kept next to the approved cover in the private folder and can be deleted at any time. Other values of `size` give the cover as approved.

Covers and the page images of a sample are sent with `Cache-Control: private, no-cache` and an `ETag`. A browser may keep them but asks before every use, and gets a short 304 answer while nothing has changed. After a withdrawal the same question is answered with 404, so a withdrawn picture disappears at once. Do not configure a cache that ignores these headers.

Pages whose post content contains a PubliLeaf book, catalogue, sample or snippet shortcode or block request no caching. A page with only `publileaf_cover` does not, and neither do placements in widgets or templates. Purge the cache after approving or withdrawing a cover, and after any change if your cache ignores these headers.

## Data storage

| Data | Where |
|---|---|
| Book drafts | Private post type `publileaf_book`, always draft |
| Embed templates | Private post type `publileaf_snippet` |
| Edition, wizard state, approvals | Post meta (`_publileaf_*`) |
| Original files, private and approved samples | `PUBLILEAF_PRIVATE_DIR/site-<blog>-book-<id>/` |
| Readers who wait for a message, and counters against abuse | Tables `publileaf_reservations` and `publileaf_limits` |
| Links to review copies and gifts | Table `publileaf_copy_links` |
| Preorders | Order and order line meta (`_publileaf_*`) |
| Upload lock per author | `PUBLILEAF_PRIVATE_DIR/site-<blog>-user-<id>.lock` |

The assistant creates a draft from its file. A rejected file leaves no draft. Resending the same upload form returns the draft it already created, and a file that is the current edition or the first upload of one of the author’s drafts opens that draft unless a separate copy is requested.

Back up the database, the private directory and the uploads together. Deactivating or uninstalling the plugin removes neither drafts nor book files. See [Update, back up, restore, remove](INSTALLATION.md#9-update-back-up-restore-remove).

## File support and limits

| | EPUB 3, EPUB 2 | CBZ | PDF |
|---|---|---|---|
| Needs | ZIP, DOM; GD for image pages | ZIP, DOM, GD | GD with FreeType; on the server Linux, Poppler, Bubblewrap and `prlimit`, otherwise the author's browser prepares the pages |
| Sample | Text with basic formatting, or page images for fixed layout | Page images | Page images |
| Full watermarked copy | Fixed layout only | Yes | No |

- Upload: 128 MiB, or the lower WordPress upload limit.
- Full watermarked copy: every page is re-encoded, so the copy can be larger than the original, up to 512 MiB. Private storage briefly needs up to about 1.2 GiB for it. The request gets at least 300 seconds of PHP time; change it with the `publileaf_export_time_limit` filter. A web server with a shorter timeout of its own, often 60 seconds, can still cut off a very large book. When the web server does not take the whole copy, for example because it stopped waiting or the browser cancelled, the book screen says so the next time it is opened, until a later download of that file is sent. A server that buffers the copy may take it all before the browser has it; a download that breaks off after that is not noticed. When making the copy fails, the reason is shown on the book screen even if the browser had already given up.
- Archives: 512 MiB expanded, 8,000 entries, 64 MiB per file, 4 MiB per markup file.
- CBZ and PDF: 400 pages.
- Sample: a selection such as `1-4, 7` of up to 12 sections or pages, never all of them. Text samples are also limited to 20,000 bytes and 40% of the book text. A page image in a sample is at most 400,000 bytes, the whole stored sample at most 6,500,000 bytes.

The EPUB profile is narrow. Reflowable books may carry stylesheets, unobfuscated fonts and inline SVG covers, which are discarded. Scripts, forms, audio, video, MathML, standalone SVG files `@import` and styles that load anything from outside the book are rejected. Fixed layout accepts no styling beyond the static viewport fill. See [EPUB.md](EPUB.md) and [FORMATS.md](FORMATS.md).

## WP-CLI

Read-only checks that change nothing and print JSON:

```bash
wp publileaf inspect-epub /path/to/book.epub
wp publileaf inspect-cbz /path/to/comic.cbz
wp publileaf inspect-pdf /path/to/book.pdf
```

After a restore or a move that changed the path of the private directory, point the WooCommerce downloads at the new path. See [Restore or move](INSTALLATION.md#restore-or-move).

```bash
wp publileaf relink-downloads --dry-run
wp publileaf relink-downloads
```

## Error codes

The admin screens explain in words why a file cannot be processed and what to do. The CLI shows the short code below, and the admin screens show it only for a reason that has no explanation of its own.

| Code | Meaning |
|---|---|
| `storage_unavailable` | Private storage is not ready or not writable |
| `upload_invalid` | No file, incomplete upload or over the size limit |
| `account_full` | The file would take the account over its storage limit (**Settings → General**, filter `publileaf_account_storage_bytes`) |
| `disk_full` | Less than 256 MB would stay free on the disk (filter `publileaf_disk_reserve`). Marked copies for buyers are not made then either, so a host that always has less free needs a smaller value |
| `upload_busy` | Another action on this book is still running |
| `storage_elsewhere` | The private folder is noted as belonging to another website or an earlier address of this one |
| `storage_unconfirmed` | The private folder holds books, and nobody has confirmed yet that no other website uses it |
| `format_mismatch` | The book already has a file with this content under another file type |
| `format_ambiguous` | An earlier version stored this content under two file types, so neither can be chosen |
| `file_unchecked` | A file to be sold was not there when the catalogue entry was approved |
| `unsupported_format` | Not `.epub`, `.cbz` or `.pdf` |
| `unsupported_version`, `unsupported_package` | Not a supported EPUB 3 or EPUB 2 package |
| `unsupported_markup`, `unsupported_reference` | The EPUB uses scripts, remote content, unsupported SVG or, in fixed layout, styling outside the profile |
| `unsupported_fixed_styles` | A fixed-layout EPUB has a style file or fonts of its own that PubliLeaf cannot use yet |
| `unsupported_resource` | The EPUB or CBZ contains a file type or manifest property that is not supported, for example `scripted` |
| `unsupported_layout`, `unsupported_fixed_page` | Unsupported fixed or mixed layout |
| `encrypted_archive`, `protected_pdf` | The file is encrypted or protected |
| `archive_limit`, `markup_limit`, `metadata_limit`, `image_limit`, `pdf_page_limit`, `pdf_processing_limit`, `pdf_time_limit` | A size or time limit was exceeded |
| `invalid_watermark` | The watermark text is empty, too long or contains disallowed characters |
| Other `invalid_*`, `missing_resource`, `unreadable_file` | The file is damaged, inconsistent or outside a limit (for example `invalid_image` for images over 5,000 pixels per side or 10 megapixels) |
| `viewport_mismatch` | Page image and page size of a fixed-layout EPUB differ |
| `missing_extensions`, `missing_image_extension`, `missing_freetype` | A PHP extension is missing |
| `pdf_unavailable`, `pdf_processing_failed` | PDF tools are unavailable or failed |
| `invalid_selection`, `empty_sample`, `sample_limit` | Choose other or fewer sections |
| `edition_changed`, `sample_changed`, `stale` | The draft changed in the meantime; reload |

## Not in this version

Sold PDF files carry no copy mark, and no per-buyer watermark is burned into pictures (see [Download limits and copy mark](COMMERCE.md#download-limits-and-copy-mark)). Updates are not installed automatically. See the [roadmap](ROADMAP.md).
