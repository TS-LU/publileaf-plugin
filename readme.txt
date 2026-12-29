=== PubliLeaf ===
Contributors: tslu
Tags: books, ebooks, publishing, comics, woocommerce
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Publish a finished book file with a book page, a cover and a protected reading sample.

== Description ==

PubliLeaf is for independent creators who have a finished book file (EPUB, CBZ or PDF) and want to show it on their own WordPress site.

* A publishing assistant in four steps: file, details, sample, publish.
* Separate approval of the book page, the cover and the reading sample.
* Original files stay in a folder outside the web root.
* Book, catalogue and sample blocks and shortcodes, with search and filters.
* Optional sales through WooCommerce, with download limits and, if you choose, a mark of the order in every sold EPUB and comic.
* Preorders that are delivered on the day a book comes out.
* Import of products you already sell as books.
* A message to readers who asked for it when a book is out.
* Time-limited links for review copies and gifts.
* Emails when a book waits for approval, is online or is sent back with a reason.

EPUB 3 is accepted, and EPUB 2 for text books. Not every file passes: scripts, forms, audio, video, formulas, encrypted files and anything loaded from outside the book are rejected. Reflowable books may bring their own styles, unobfuscated fonts, web links and an SVG cover.

A sample mark, an order mark and a download limit discourage copying. None of them is DRM, and none can prevent copying.

PubliLeaf uses no external service, account, analytics or advertising. PubliLeaf itself sends requests only to test the private folder. They go to the addresses your website is configured with, and to an address under which the folder was found open earlier, such as a former domain or another site of a network.

The package contains PDF.js (Apache 2.0) and fonts under their own licenses, listed in NOTICE.txt. Because of PDF.js the package as a whole is distributed under GPL 3 or later.

== Source code ==

PubliLeaf: https://github.com/TS-LU/publileaf-plugin

PDF files are read in the browser with PDF.js 6.5.438 (Apache 2.0). The package contains files from its npm release pdfjs-dist 6.5.438, unchanged except for their names:

* The minified PDF.js library and worker. Readable source and build instructions: https://github.com/mozilla/pdf.js/tree/v6.5.438
* The JPEG 2000 decoder openjpeg_nowasm_fallback.js, compiled from OpenJPEG. Build sources: https://github.com/mozilla/pdf.js.openjpeg
* The JBIG2 decoder jbig2_nowasm_fallback.js, compiled from PDFium. Build sources: https://github.com/mozilla/pdf.js.jbig2

The script bin/vendor-pdfjs.sh in the PubliLeaf source repository downloads the pinned release and copies these files. It does not compile them.

== Installation ==

PubliLeaf needs the PHP extensions ZIP, DOM and GD with FreeType.

1. Upload the ZIP under Plugins, Add Plugin, Upload Plugin, and activate it.
2. Open PubliLeaf, Setup, and choose "Create the folder". It keeps your original book files outside the website.
3. Confirm that no other domain shows this folder. If your host does not allow PubliLeaf to create it, Setup lists the steps for `wp-config.php`.
4. Open PubliLeaf, New book.

PDF pages are prepared in the author's browser, or on a Linux server with Poppler, Bubblewrap and prlimit.

With JavaScript enabled, large CBZ samples generate across requests with page progress, at most 25 pages per stage and a proactive 10-second wall-clock budget, below the archive's 25-second limit. The final sample is limited to 64 MiB (approx. 48 MiB of image data). If a single page takes too long, choose fewer or smaller pages.

== Frequently Asked Questions ==

= Can visitors download my whole book? =

Visitors can read and save the approved sample, which may include the whole book if you select it. Only approved samples and covers are public. Buyers download the original file through WooCommerce.

= Does uninstalling delete my books? =

No. Drafts, settings and private files stay. Single books can be deleted under My books while the plugin is active.

== Screenshots ==

1. Choose what people may read first.
2. Decide what becomes public: book page, cover and reading sample.
3. The catalogue of published books.
4. A book page.
5. The reading sample opens over the page.
6. Your books: what is left to do, and what readers see.

== Upgrade Notice ==

= 1.8.0 =
Back up first. Existing sample selections and storage paths stay in place; full-book samples and protected uploads storage are optional.

= 1.7.3 =
Small fixes for cover-copy cleanup reliability.

= 1.7.2 =
Theme avarello-creative: update it to 1.48.0 first. Also small fixes for cover copies.

= 1.7.1 =
Recommended update if the shop shows PubliLeaf covers, back up first.

= 1.7.0 =
Back up first. The new shop button and cover are off until you switch them on.

= 1.6.3 =
Recommended update if you sell preorders, back up first.

= 1.6.2 =
Recommended update if you sell preorders, back up first.

= 1.6.1 =
Recommended update if you sell preorders, back up first.

= 1.6.0 =
Back up first. If you sell preorders, have the new texts of the checkout checked for your shop.

= 1.5.1 =
Recommended update if you sell variations, back up first.

= 1.5.0 =
Back up first. Variants and variations are optional. Books and products you have stay as they are.

= 1.4.0 =
Back up first. The book files of one account may now take 5 GB. Change this under Settings, General. Nothing that is already stored is removed.

= 1.3.0 =
Back up first. Preorders and the message to readers stay off until you switch them on. Both need scheduled tasks (WP-Cron) to run.

= 1.2.0 =
Back up first. Afterwards PubliLeaf sends emails about approval. Covers and samples have new addresses; the earlier ones keep working.

= 1.1.0 =
Recommended update, back up first. Book files are checked more strictly, also the ZIP data of comics.

= 1.0.0 =
Back up first. Afterwards open PubliLeaf, Setup, and confirm the private folder. Check shop products made by an earlier version for square brackets in their texts.

== Changelog ==

= 1.8.0 =

* Choose any reading sample up to the whole book; existing selections stay in place.
* WordPress-managed reader assets and sanitized inputs and stored metadata.
* Bundled translations are omitted only from WordPress.org packages.
* Optional protected storage in WordPress uploads with mandatory HTTP verification.

= 1.7.3 =

* Cover-copy cleanup is more reliable.

= 1.7.2 =

* The built-in additions for the avarello-creative theme are gone; the theme brings them itself.
* The setting for the reading sample button names its shortcode.
* Incomplete cover copies are cleaned up.
* After an interrupted run, the next request makes the cover copy at once.

= 1.7.1 =

* A product picture that an earlier add-on plugin had tied to a book stays visible until the copy of its approved cover exists.
* `wp publileaf make-cover-copies` makes all copies of the covers in one run.
* The WooCommerce analytics API gets the stored product picture, like the management API.

= 1.7.0 =

* A “Reading sample” button on the product page of a book, which follows the chosen edition. Switch it on under Settings, General.
* The approved cover of a book can stand as the picture of its product, also for each edition. Switch it on under Settings, General.
* A product and each edition can name the book it shows. The book list says which books are in the shop.

= 1.6.3 =

* With the PubliLeaf email about a release switched off, the order note no longer asks you to write to a buyer whom WooCommerce writes to.
* The description of that email in the WooCommerce settings says what happens when you switch it off.

= 1.6.2 =

* The classic checkout loads the whole page again when a preorder was added in another tab, so that all its boxes are there.
* With the PubliLeaf email about a release switched off, the buyer gets WooCommerce's email about the completed order.

= 1.6.1 =

* A mixed order whose preordered book was refunded ends with WooCommerce's usual email, also when the book has no file yet.
* The classic checkout refuses a consent given for the text of an older cart.

= 1.6.0 =

* Several books and copies can be preordered in one order, also together with e-books that are delivered at once.
* In such a mixed order the box for the immediate download speaks only of the e-books available at once.
* A printed edition beside an e-book preorder can be bought.

= 1.5.1 =

* A converted product that is made simple by hand cannot be bought without its file.
* A new file no longer overwrites a price changed meanwhile.
* The classic sale screen starts with the limits of the variation before.

= 1.5.0 =

* Variants of a book in other languages, each with its own file, sample, cover and release day.
* The variants are sold as the variations of one WooCommerce product. PubliLeaf connects them by language or makes the variations.
* A new file of such a book gets a new variation. Earlier buyers keep their download.
* A printed edition can stand in the shop as not published yet, with its day, beside the e-books on sale.
* A product that was sold and then got variations keeps serving its buyers, also after LinguaCart converted it.

= 1.4.0 =

* Setup can make the private folder itself, without a change to wp-config.php.
* After a move, Setup repairs the downloads of book products with one button.
* A history per book: who changed the file, sent it for approval or put it online, and when.
* A storage limit per account, 5 GB at first, and a reserve that always stays free on the disk.
* Setup recommends a second step at sign-in for accounts that may approve books.
* The sample reader allows only its own styles. A plugin that rewrites the HTML of whole pages must leave it out.

= 1.3.0 =

* Preorders: buyers pay at once and get the book on the day it comes out, with an email.
* A shop product can be made before the book file is finished. Nobody can buy it until it has its file, except as a preorder.
* A connected shop product without a file can be taken over, so that PubliLeaf delivers it.
* Personal links for review copies and gifts, limited in time and number of downloads.
* Readers can leave an email address and get one message when a book is out.
* The consent to a download names the withdrawal period, and the order keeps its text and time.

= 1.2.0 =

* A fifth, optional step in the assistant puts a book on sale. Only people who manage the shop see it.
* Text books in the EPUB 2 format are accepted.
* The upload shows its progress and can be cancelled.
* Emails when a book waits for approval, when it is online and when it is sent back with a reason.
* Buyers read how to get their book onto a phone, computer or e-reader.
* The end of a reading sample leads to the book page.
* Covers and samples no longer need wp-admin, load less and are kept by the browser.
* Regional and formal languages use the nearest translation.
* A hint on the plugins screen when books are still on sale.

= 1.1.0 =

* A preview of every section or page while you choose the reading sample.
* My books shows books that are not online first, with the next step for each.
* Import from shop makes private drafts from existing WooCommerce products. The products stay unchanged.
* New book products allow 5 downloads per bought file for 365 days; both numbers can be changed.
* Optionally, per product, every sold EPUB and comic is marked with a code of the order.
* EPUB files are checked more strictly. A new upload that passed before can be refused; the message says what to change.
* The download limit holds for requests that arrive together.
* Fixes for hosts without chmod() or mbstring, and for a second click while a PDF is prepared.

= 1.0.0 =
First stable release.

* A publishing assistant that leads from the file to the book page: upload, details with ISBN, cover, reading sample, catalogue entry and, if wanted, the shop.
* EPUB books with normal styling are accepted; text samples keep italics, bold, chapter names and pictures.
* PDF pages can be prepared in the browser where the server has no PDF tools.
* Book pages and catalogue in the design of the website, with the reading sample opening over the page.
* Private book files are delivered only through shop products that PubliLeaf made. The private folder belongs to one website, and each book folder to its book.
* Stopped processing can be taken up again, a damaged stored book can be repaired, and a book can be deleted.
* Setup check, help page, support report; German, French and Luxembourgish translations.

The full history is in CHANGELOG.md of the source repository.
