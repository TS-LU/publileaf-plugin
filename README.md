<h1 align="center">
  <img src=".wordpress-org/banner-1544x500.png" width="772" alt="PubliLeaf: your book, its own page and a reading sample on your website">
</h1>

<p align="center">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue" alt="License: GPL-2.0-or-later"></a>
  <img src="https://img.shields.io/badge/WordPress-7.2%2B-21759b?logo=wordpress&logoColor=white" alt="WordPress 7.2 or newer">
  <img src="https://img.shields.io/badge/PHP-8.3%2B-777bb4?logo=php&logoColor=white" alt="PHP 8.3 or newer">
</p>

<p align="center">
  <strong>Publish your own books on your own WordPress site. Open source, no external accounts, no cloud.</strong>
</p>

PubliLeaf is made for independent authors, comic creators and small
publishers. It turns a DRM-free EPUB, CBZ or PDF file into a public book
listing with a reading sample you choose and, if you want to sell, a
downloadable WooCommerce product. Everything runs on your own server.

> **Version 1.8.1** (2027-01-02): cover-copy cleanup and storage
> confirmation reliability improvements. Since 1.8.0: freely choose reading samples up to
> the whole book, WordPress-managed reader assets, sanitized inputs and decoded
> metadata, directory-specific translation packaging, and an optional protected
> folder in WordPress uploads. CBZ samples generate in resumable stages with page
> progress; PDF samples upload in small batches. Public readers
> load image metadata and individual page files, with checked snapshot recovery for
> missing or damaged derived assets. Review and gift link download
> allowances are configurable (default 5). Existing selections and storage paths stay in place.
> Since 1.7.3: cover-copy cleanup retries busy books,
> checks approval and the switch after releasing the lock, and protects media files.
> Since 1.7.2: incomplete cover copies are cleaned up, and
> after an interrupted run the next request makes the cover copy at once. The
> additions for the `avarello-creative` theme are no longer part of the plugin;
> that theme brings them itself since 1.48.0.
> Since 1.7.1: pictures tied to a book by an earlier add-on
> plugin stay visible until the copy of the approved cover exists, and
> `wp publileaf make-cover-copies` makes all copies in one run.
> Since 1.7.0: reading sample button and approved cover on the product page, for
> each edition, both off until you switch them on.
> Since 1.6.3: the order note and the email setting are right for shops that
> switched off the release email.
> Since 1.6.2: fixes for preorders added in another tab of the classic checkout
> and for shops that switched off the release email.
> Since 1.6.1: fixes for refunded preorders in mixed orders and for the consent
> box of the classic checkout.
> Since 1.6.0: preorders of several books and copies in one order, also together
> with e-books that are delivered at once.
> Since 1.5.0: variants of a book in several languages, sold as the variations
> of one WooCommerce product, each with its own file, reading sample and release
> day. Printed editions can stand beside them as not published yet.
> [Acceptance status](docs/ACCEPTANCE_STATUS.md) lists what is verified and
> what is still open. See also the [changelog](CHANGELOG.md) and the
> [roadmap](docs/ROADMAP.md).

![A catalogue page with two books, each with cover, description and a link to the reading sample](docs/images/catalogue.png)

## Screenshots

| | |
|:---:|:---:|
| ![The step "Reading sample": the chapters of a book, one of them ticked](.wordpress-org/screenshot-1.png) | ![The last step: preview of the entry with one tick each for page, cover and sample](.wordpress-org/screenshot-2.png) |
| ![A public book page with cover, author, description and a button to read the sample](.wordpress-org/screenshot-4.png) | ![The reading sample open over the book page](.wordpress-org/screenshot-5.png) |
| ![The list of all books with their covers and online status](.wordpress-org/screenshot-6.png) | |

All books and names in the pictures are invented.

## What PubliLeaf adds to WordPress and WooCommerce

| | WordPress + WooCommerce | With PubliLeaf |
|---|:---:|:---:|
| Pages, blocks, checkout and download permissions | ✓ | ✓ |
| [Publishing assistant for a finished book file](#an-assistant-instead-of-a-blank-page) | – | ✓ |
| Title, author and cover read from the book file | – | ✓ |
| [Reading sample made from the file](#a-reading-sample-you-control) | – | ✓ |
| [Separate approval of catalogue entry, cover and sample](#you-decide-what-is-public) | – | ✓ |
| [Book files kept outside the web root, with earlier editions](#your-files-stay-private) | – | ✓ |
| [Book, catalogue and sample blocks with templates](#embeds-for-any-page) | – | ✓ |
| [A public page for every approved book](#a-page-for-every-book) | – | ✓ |
| Language variants of a book, each with its own file and sample, sold as variations of one product | – | ✓ |

### An assistant instead of a blank page

**The usual way:** you create a page or product by hand, copy the title and the
blurb, cut a cover to size and upload the file somewhere.

**With PubliLeaf:** you upload the book file. PubliLeaf reads title, author,
language and cover, and leads you through four steps: file, details, sample
and publishing. You can stop at any point and continue later. A rejected file
is explained in plain words, and a help page sits in the PubliLeaf menu.

![The step "Details" with the data read from an EPUB file](docs/images/details.png)

### A reading sample you control

**The usual way:** a sample is a second file you make and keep up to date
yourself.

**With PubliLeaf:** you pick any sections or pages, including the whole book, or continue without a sample. Readers get exactly
that selection, every section or page with a visible mark, and you see it privately first.
While you pick, a preview shows what is on each page or in each section.
In the full sample reader they can change text size or zoom and colors, and
have their browser remember where they were.

![The last step: preview of the book entry with one tick each for page, cover and sample](docs/images/review.png)

### You decide what is public

Catalogue entry, cover and sample are approved one by one, and each approval
can be withdrawn on its own. Changing a file does not silently change what is
already online.

### A page for every book

Every approved book gets its own page inside your theme, without any setup.
You can add ISBN, series and volume, language, categories and links to up to six
shops. Book pages come with a share preview, search engine data and an entry in
the WordPress sitemap.

### Embeds for any page

Gutenberg blocks and shortcodes for a single book, the catalogue or a sample,
with several layouts and styles. Save your settings as a template and use it on
several pages.

The sample reader takes its colors and fonts from your theme, and a theme can
add its own styling to embeds and reader
([how](docs/EMBEDS.md#appearance-presets-independently-of-view)). Where a theme
builds the product page itself, `[publileaf_product_sample]` places the
reading sample button.

Visitors can search the catalogue, filter it and sort it. The help page can
prepare a catalogue page as a draft.

![Settings of a catalogue template: layout, style, columns](docs/images/embed.png)

### Your files stay private

Original files are stored in a protected directory, preferably outside the web root,
which you check and confirm yourself. Setup also offers a dedicated folder in
WordPress uploads, enabled only after a successful HTTP protection check. When you open **Setup**, PubliLeaf also asks your own
website for a test file from that folder. If it can be opened, no new book files
are accepted until a later check no longer finds it. It cannot try other domains
or aliases. Earlier editions are kept, and buyers keep the edition they bought.

**My books** lists the books that are not online first, with the next step for each.
It can be searched, and a book that is not online can be archived.
You can also delete a book together with its files. A book that was ordered in the
shop cannot be deleted, only taken offline.

### Selling, if you want to

With WooCommerce, an approved book becomes a virtual, downloadable product,
optionally with several formats. Whoever manages the shop sets the price and
puts the book on sale in the last step of the assistant. New book products
allow 5 downloads per bought file for 365 days. Per product you can also mark
every bought EPUB and comic with a code of the order; without the mark, and for
PDF files, buyers download the approved file unchanged. Neither is DRM, and
neither can prevent copying.

Products you already sell can be taken over as books with **Import from shop**.
They stay unchanged and keep delivering their own files, without mark or limit
from PubliLeaf.
An optional checkbox at checkout asks for consent to the immediate download.

### Before the book is out

Readers can leave their email address on a book page and get one message when the
book is out. You send it with one click. With WooCommerce, readers can also
preorder: they pay at once, and PubliLeaf delivers the book on its day. From
version 1.6.0, one order can hold several books and language
editions, each with its own quantity, together with items delivered at once.

### Review copies and gifts

Make a link that gives one person a copy of a book for a limited time, also
before the book is public. You send the link yourself.

### Watermarked copies by hand

For image-based EPUBs and CBZ files, PubliLeaf can also create a watermarked
full copy that you download yourself. It is not part of the shop download. A
watermark discourages sharing. It is not DRM and cannot prevent copying.

### Help with problems

**Setup** says what is ready and what is missing. It also offers a support
report with versions and check results, without book texts, titles, passwords,
buyer data or folder names.

The screenshots show a test installation with invented books.

## Requirements

| | Minimum |
|---|---|
| WordPress | 7.2 (activate per site on multisite) |
| PHP | 8.3 with ZIP, DOM and GD (FreeType for watermarks) |
| Storage | A directory outside the web root, mode `0700`, writable by PHP |
| PDF | On a Linux host with Poppler, Bubblewrap and `prlimit` the server prepares the pages. Elsewhere the author's browser does, which needs JavaScript |
| CBZ performance | With JavaScript enabled, large samples generate across requests with page progress, at most 25 pages per stage and a proactive 10-second wall-clock budget, below the archive's 25-second limit. The final sample is limited to 64 MiB (approx. 48 MiB of image data). If a single page takes too long, choose fewer or smaller pages. |
| Sales (optional) | WooCommerce 11.4.1 |

Not every EPUB is accepted: scripts, forms, audio, video, formulas, encrypted
files and anything loaded from outside the book are rejected. Reflowable books may bring
their own styles, unobfuscated fonts, web links and an SVG cover.

CI tests one combination: WordPress 7.2, PHP 8.3, MariaDB 10.11.14 and
WooCommerce 11.4.1.

The interface is available in German, French, Luxembourgish and English.
French and Luxembourgish still need review by fluent speakers. The
documentation is in English; Luxembourgish, German and French versions are
planned. PubliLeaf has no
external accounts, cloud services, analytics, ads or paid tiers.

## Quick start

1. Download the plugin ZIP from the latest
   [release](https://github.com/TS-LU/publileaf-plugin/releases), or build it
   with `bin/build.sh`.
2. In WordPress, upload it under **Plugins → Add Plugin → Upload Plugin** and
   activate it.
3. Open **PubliLeaf → Setup** and create the
   [private folder](docs/INSTALLATION.md#3-set-up-private-storage).
4. Open **PubliLeaf → New book**.

The step-by-step guide is the [installation guide](docs/INSTALLATION.md).

## Documentation

| For | Read |
|---|---|
| Site operators | [Installation](docs/INSTALLATION.md) · [Security](docs/SECURITY_FIRST.md) · [Privacy](docs/PRIVACY.md) · [Threat model](docs/THREAT_MODEL.md) · [Parser limits](docs/PARSER_REVIEW.md) |
| Authors | [Manual for authors](docs/MANUAL_AUTHORS.md) |
| Administrators | [Manual for administrators](docs/MANUAL_ADMIN.md) · [WooCommerce](docs/COMMERCE.md) · [Content protection](docs/PROTECTION.md) |
| Developers | [Plugin reference](docs/PLUGIN.md) · [Embeds](docs/EMBEDS.md) · [Embedding the assistant](docs/EMBEDDING.md) · [Formats](docs/FORMATS.md) · [EPUB profile](docs/EPUB.md) · [Localization](docs/LOCALIZATION.md) · [Build and test](docs/FOUNDATION.md) |
| Project | [Product](docs/PRODUCT.md) · [Architecture](docs/ARCHITECTURE.md) · [Decisions](docs/DECISIONS.md) · [Roadmap](docs/ROADMAP.md) · [Acceptance criteria](docs/ACCEPTANCE.md) · [License policy](docs/LICENSE_POLICY.md) |

Design notes for developers: how the screens were planned
([UX](docs/UX.md), [assistant steps](docs/WIZARD_SPEC.md)), what was looked at
beforehand ([research on publishing tools](docs/RESEARCH.md),
[comparison with other products](docs/COMPETITIVE_ANALYSIS.md)) and how the result
is judged against them ([market quality checks](docs/MARKET_QA.md)).

## Contributing

Bug reports, ideas and pull requests are welcome. Please read
[CONTRIBUTING.md](CONTRIBUTING.md) first; the [introduction for maintainers](START_HERE.md)
describes where the project stands and where to continue. Report security problems as described in
[SECURITY.md](SECURITY.md), not in public issues. Use only fictional books in
issues and tests.

## Author

PubliLeaf is written and maintained by
[Tom Schockmel](https://github.com/TS-LU).

## License

PubliLeaf is released under GPL-2.0-or-later. See
[LICENSE](LICENSE). The bundled DM Sans font is licensed under the
[SIL Open Font License](src/Import/fonts/OFL.txt).

The plugin ZIP also contains PDF.js (Apache-2.0), so the package as a whole is
distributed under [GPL-3.0-or-later](LICENSE-GPL-3.0.txt). See [NOTICE.txt](NOTICE.txt)
and the [dependency inventory](docs/DEPENDENCIES.md).
