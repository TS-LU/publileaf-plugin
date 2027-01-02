# Changelog


## 1.8.1 (2027-01-02)

Everything merged since 1.8.0.

### Fixed

- When the publishing assistant approves a reading sample, the full sample data is released from memory before the approval step, reducing peak memory use during publication.
- Restoring an earlier book file now removes any pending reading sample files left by an interrupted generation run.
- Deactivating the plugin while a cover-copy lock is held no longer discards the pending cleanup list; the activation handler picks up the remaining books on the next activation.
- Pending cover-copy cleanup is also processed on every non-AJAX admin page load, reducing the delay when WP-Cron runs infrequently. Entries are removed only after their book is processed, preserving pending work after an interruption or while a book is locked.
- Trashed cover copies are now included in cover-copy cleanup.
- Media library attachments in the trash with cover-copy filenames are now included when determining which files to protect from deletion.
- Cover copies are now found regardless of whether their media library entry carries the `inherit` or `private` post status.
- Dismissing a storage directory warning now saves the directory as confirmed if the warning clears, preventing unnecessary re-confirmation on the next page load.


Everything merged since 1.7.3. Not deployed or submitted to WordPress.org.

### Changed

- Creators can choose any sections or pages, including the entire book and single-unit editions, or continue without a sample. The 12-unit, all-but-one, 40-percent and 20,000-byte restrictions are removed from the assistant, classic editor, EPUB/CBZ/PDF adapters and PDF browser preparation. Existing saved selections and independent public approvals are preserved. The text suggestion's default 40-percent budget is configurable through `publileaf_sample_suggestion_percent`; it never restricts a manual selection.
- Reader and private preview CSS and the reader script use WordPress asset queues. Content Security Policy still names inline styles by their actual hashes. Copy-link address cleanup uses the script queue and retains its early execution.
- Previously raw scalar and array form inputs use WordPress sanitization callbacks. The assistant sanitizes and unslashes its nonce before verification. Decoded sample fields, stored browser PDF facts, copy-link digests and deletion history are checked individually.
- WordPress.org builds omit bundled translations; normal GitHub ZIPs retain PO, compiled MO and editor JSON translations. The directory ZIP omits the corresponding Domain Path header.
- Setup offers a dedicated child of `wp_upload_dir()` as an additional storage option with Apache/IIS deny rules and a mandatory successful HTTP isolation probe before first use. Existing external storage remains supported. Network sites share the main site’s uploads root, and the WordPress upload parent is prepared only after explicit selection in Setup.
- Resource protections remain: format/parser/image/time budgets, upload/POST limits, administrator-controlled storage and download allowances and a 64 MiB serialized sample budget. Text-sample images have a 32 MiB processing budget instead of a fixed picture-count quota.

### Fixed

- CBZ samples in the classic editor and publishing assistant now generate across resumable AJAX stages with page progress, a proactive 10-second deadline and at most 25 pages per request. Individual private JPEGs and a metadata-only descriptor replace repeated large intermediate snapshots. Selection changes, edition replacement, withdrawal, deletion and abandoned working-file cleanup remove pending work. Completion streams the final snapshot; explicit public approval creates reader indexes/images. Approval and authenticated editor previews request WordPress's admin memory allowance. Staging size and account checks include base64 overhead, enforcing the 64 MiB snapshot budget at approximately 48 MiB of image data. Synchronous CBZ sample timeouts also suggest choosing fewer pages.

- Post-review corrections (2026-12-29): missing sample images and missing or corrupt reader indexes recover from the fingerprint-checked original approval snapshot, including 1.8.0 approvals. Legacy index migration locks its writes and retains the original sample when the lock is busy. Replacing or withdrawing approval removes obsolete reader indexes as well as images.
- Browser PDF metadata is decoded before individual field sanitization, preserving titles containing less-than signs. Upload preparation uses `crypto.getRandomValues()` on HTTP hosts where `crypto.randomUUID()` is unavailable. Reservation form values are sanitized before display, and storage preflight includes the complete configured plugins directory and retains the actual plugin path guard for symlinked installations.
- Browser PDF samples upload in batches of at most 15 pages, also bounded by the host upload allowance. The server combines the checked batches and removes their temporary files after generation, so selections over 20 pages work with PHP's default upload count.
- Public samples store page images separately and use a checked metadata index for readers, page counts and book lists. Existing approvals are indexed on first use without changing their approval fingerprints.
- One-unit books have no suggested selection. The remaining selection-limit helpers, blocking script and obsolete restriction messages are removed. Invalid shop URLs remain visible as entered in refused forms; scalar request fields reject arrays before sanitization.
- Review and gift links use the site's configurable download allowance under Settings, General (1–255 per format; default 5), including existing links.
- Improve storage probe reliability, EPUB import memory use and script ordering.

## 1.7.3 (2026-12-27)

Everything merged since 1.7.2.

### Fixed

- Cover-copy cleanup retries busy books through WP-Cron and rechecks approval, its source and the cover switch after releasing the lock. Deactivation clears pending work and makes a cleanup attempt without scheduling retries; activation processes pending cleanup.
- Each run uses its own upload filename, and lock release atomically compares the owner token before deleting the lock.
- Cleanup protects the main file, recorded sizes, edit originals and backup sizes of media library entries, regardless of MIME type or cover-copy metadata. Directory scans replace glob patterns, while direct JPEG and WebP deletion remains available for upload storage that cannot list directories.

## 1.7.2 (2026-12-26)

Everything merged since 1.7.1.

### Changed

- The built-in additions for the `avarello-creative` theme (book card frame and colors, shop font and divider in the sample reader) are gone. That theme and its child themes must bring them themselves before this version is installed; `avarello-creative` 1.48.0 does. [docs/EMBEDS.md](docs/EMBEDS.md) names the general ways for any theme.
- The setting for the “Reading sample” button names the shortcode `[publileaf_product_sample]`, for product pages that a theme builds itself.

### Fixed

- Incomplete cover copies are cleaned up.
- After an interrupted run, the next request now makes the cover copy at once, not only the one after it.

## 1.7.1 (2026-12-26)

Everything merged since 1.7.0.

### Added

- `wp publileaf make-cover-copies` makes the copies of all approved covers the shop shows in one run, and names the books whose copy could not be made.

### Fixed

- A product picture that the earlier cover plugin had tied to a book showed the placeholder while the copy of its approved cover was still missing. The stored picture now stays until the copy exists. Without an approved cover the placeholder stays.
- The WooCommerce analytics API (`/wc-analytics/`) gets the stored product picture, like the management API.

## 1.7.0 (2026-12-26)

Everything merged since 1.6.3. It takes over what two add-on plugins did for one shop.

### Added

- A “Reading sample” button on the WooCommerce product page of a book with an approved sample. With editions it follows the chosen one. The shortcode `[publileaf_product_sample]` places it by hand. Off until switched on under Settings, General.
- The approved cover of a book as the picture of its product and of its editions, in every size of the media library. The picture stored in the product stays; withdrawing the approval or switching off removes the copy. Off until switched on under Settings, General.
- A choice of book in every product and edition. Without one, the book the product sells or was imported from counts.
- The book list says which books are in the shop, with a link to the product. Books sold there are not asked for a page of their own.
- One button that takes over product connections stored by the earlier add-on plugins. Their fields stay unchanged.

### Fixed

- An order whose status cannot be changed to completed after a preorder delivery is no longer treated as completed.

## 1.6.3 (2026-12-26)

Everything merged since 1.6.2.

### Fixed

- With the PubliLeaf email about a release switched off, the order note says that WooCommerce’s email about the completed order goes out. Before, it asked the shop to write to the buyer. It still asks when WooCommerce sends nothing, for example while the order is not completed.
- The description of the email under WooCommerce’s settings, in all shipped languages, says what happens when you switch it off. It was outdated since 1.6.2.

## 1.6.2 (2026-12-26)

Everything merged since 1.6.1.

### Fixed

- In the classic checkout, the whole page is loaded again when the cart changed in another tab and a box is missing or shows an older text. Before, the box and the note for a preorder appeared only after reloading by hand. The message and the billing details stay; ticks and order notes have to be entered again.
- When the shop switched off the PubliLeaf email about a release, WooCommerce’s email about the completed order goes out. Before, the buyer got no email at all.

### Project

- The deployment of 1.6.0 is recorded.

## 1.6.1 (2026-12-25)

Everything merged since 1.6.0.

### Fixed

- A mixed order whose preordered book was refunded before its day is completed with WooCommerce’s usual email. Before, nobody wrote to the buyer.
- The same order no longer stays in “processing” when the refunded book has no file yet.
- In the classic checkout, a tick for the immediate download is refused when the cart changed in another tab and the box therefore showed another wording. The page then shows the current box, so the order keeps the text the buyer read.

### Project

- The roadmap lists three more ideas for later: e-books as gifts, series companions and class licences.

## 1.6.0 (2026-12-25)

Everything merged since 1.5.1.

### Preorders

- Buyers can preorder several copies of a book, and several books and language editions with their own quantities, in one order, in both checkouts. Quantities follow WooCommerce as for a normal purchase: a download limit counts for each copy, and copies that were refunded before the day add no downloads.
- Preordered books can be ordered together with items that are delivered at once, in both checkouts. Available files open after payment, preordered ones on their day. A box for the immediate download ticked at checkout no longer counts for a preordered file, which asks before its download. In a mixed order the box and the confirmation speak of the e-books available at once, and the note above the payment methods speaks of the preordered ones.
- When the shop completes an order itself shortly after a release, WooCommerce’s email about it goes out. Only the completion by PubliLeaf after a delivery stays quiet.
- “Regenerate download permissions” no longer leaves a waiting mixed order without the e-books delivered at once.

### Fixed

- A printed edition beside an e-book preorder whose file is already there can be bought.
- A variation whose only orders were cancelled or refunded can be removed again. When a removal is refused, the product editor says why.
- A shipped product that was set back to “simple” by hand is no longer held back for a missing file.

## 1.5.1 (2026-12-24)

Everything merged since 1.5.0.

### Fixed

- A product that was converted into editions while it waited for its file, and is then set back to “simple” by hand in WooCommerce, cannot be bought without a file.
- When a new file of a book is put on sale, a price or setting changed meanwhile on the variation before it is no longer overwritten by the form that was open. The form shows the current values first.
- The classic sale screen starts with the download limits and copy mark of the variation before, as the assistant does.

### Project

- Added a code of conduct.

### Known limitation

This states the limitation of 1.5.0 more precisely. LinguaCart refuses to turn editions back into one product once one of them was ordered, a paid preorder included. Without an order it can: a product that had no file when it was converted then waits for its file again, also if an edition got one meanwhile, and the price from before the conversion applies.

## 1.5.0 (2026-12-24)

Everything merged since 1.4.0.

### Variants of a book

- A book can have variants in other languages. Each is a book of its own, with its file, reading sample, cover and release day; the one-page editor of a book adds them, joins books you have already and takes them apart again.
- The variants are sold as the variations of one WooCommerce product. PubliLeaf connects each to the virtual variation in its language where there is exactly one, or makes the variation, or a new product with variations.
- A new file of a book that a variation sells gets a new variation. The earlier one is switched off, and who bought it keeps the download.
- Preorders, download limits, the copy mark and the delivery checks work for a variation as for a simple product.
- A variation in another language, new or connected, takes the download limits and copy mark of the variation that has them. A connected variation keeps limits of its own. Only a variation on sale is followed.

### What stays with a variation

- A variation that sold a book file cannot be removed, neither can its product.
- The sale step for a new file starts with the price, download limit and copy mark of the variation before it.
- A new file takes over the SKU and GTIN (unless it has its own), description, picture, tax setting and discount of the variation before it.

### Printed editions that are not out yet

- A shipped product or variation can be marked **Not published yet**, with the day it comes out if there is one. The shop shows it and says so, and it cannot be bought until then. On the day the page is refreshed.

### Also fixed

- The book library no longer raises a PHP 8.5 deprecation notice.
- A shop product that was made before its book file, and then sold, takes variations of the shop's own again, such as a paperback; they could not be bought.

### Products that were sold already

- A product that was sold and then got variations keeps serving its earlier buyers.
- PubliLeaf tells LinguaCart that it goes on serving them, so that LinguaCart can convert such a product into editions and turn it back. This needs a LinguaCart version that asks, newer than 0.1.0.

## 1.4.0 (2026-12-24)

Everything merged since 1.3.0.

### Setup without a command line

- After a move, **PubliLeaf → Setup** names the products that look for their book files in the earlier folder and repairs them with one button. So far this needed `wp publileaf relink-downloads`, which stays.
- **PubliLeaf → Setup** can create the private folder itself. It chooses a place outside the website, lets only the system account that runs the website open the folder, and tries it from the web. Books are accepted once an administrator has confirmed that no other domain shows it.
- The email about preorders that cannot be delivered names what helps: set up the private folder again, approve it in WooCommerce, or repair the downloads.
- Lines in `wp-config.php` keep working and always come first. Existing websites change nothing.

### A history per book

- The one-page editor of a book shows who chose a new file, saved the book for approval, sent it back, put the page, cover or reading sample online, took them offline, or archived the book, and when. The latest 100 notes are kept. It starts with this version; earlier events are not known.
- **My books** lists the books deleted last, with name, time and account, for accounts that may edit every book.

### Storage limits

- The book files of one account may take 5 GB. **Settings → General → PubliLeaf storage per account** changes this; 0 switches it off. Accounts that may edit every book have no limit. Nothing that is already stored is removed.
- A file that would leave less than 256 MB free on the disk is refused, and Setup warns below 1 GB.

### Advice on signing in

- Setup recommends a second step at sign-in for accounts that may approve books. With the plugin Two Factor it names the accounts that have none. PubliLeaf changes nothing about signing in.

### Accessibility

- The browser checks look at every screen in PubliLeaf’s menu, the catalogue, the book page and the reading sample with axe-core, on a wide and a narrow screen.
- In the sample step a preview link is now named by the words it shows, so that people who steer by voice can call it.

### Stricter reader pages and builds

- The sample reader allows only its own styles, each by its content, and sends no forms. Styles that a theme adds through `publileaf_reader_styles` keep working; style attributes written into the page do not. A plugin that rewrites the HTML of whole pages, for example to shrink it, must leave the reader out (`/?publileaf_sample=`), or the reader appears without its styles.
- The build packs only files that belong to the project, and CI compares the bundled PDF.js with a list of checksums, so that an accidental change is noticed.

### More kinds of hosting

- A new workflow, started by hand before a release, checks PubliLeaf on nginx, MySQL, PHP 8.4 to 8.6, behind a page cache, on a WordPress network with two sites and on a full disk.

## 1.3.0 (2026-12-24)

Everything merged since 1.2.0.

### Preorders

- Buyers can preorder a book: they pay at once and get it on the day it comes out. Off by default. It opens only with the owner's text for a required box, a published terms page and a day in the future.
- PubliLeaf, Preorders sets the day of many books at once and offers them. There is a test mode for people who manage the shop. A day that is moved is shown for earlier orders too. The page says that this does not change what these buyers were promised, and what to offer them.
- Taking a book offline also ends its preorders, for a shop product that was taken over as well. The product becomes a draft, and orders that are already paid stay. Orders that are not paid yet cannot be paid any more.
- Price, day and the box stand above the payment methods in the block and the classic checkout, and the button says that the order has to be paid. The text the buyer agreed to is kept with the order and repeated in the email. Express buttons cannot preorder.
- On its day each preordered book is delivered by itself: the download opens, the buyer gets an email with the link, and the order is completed once all its books are out. Until then the download is locked, also when the file is there already. The look of the email can be changed under WooCommerce, Settings, Emails.
- If the file is missing on the day, the shop gets one email. The delivery follows as soon as the book has its file.
- With the consent to the immediate download switched on, buyers confirm before the first download of a preordered book while they can still withdraw. PubliLeaf asks for 21 days after the order or its payment, because the period of 14 days can end later after a weekend or a holiday. They get the confirmation by email.

### Shop products before the book is finished

- A shop product can be made before the book file exists. Nobody can buy it until the file is put into it. That works once, and the files of the product never change afterwards.
- A connected shop product that has no file can be taken over, so that PubliLeaf delivers it. Its name, price, categories, texts and address stay. As long as it has no file it can be given back.
- The assistant puts the book file into a product that waits for it instead of making a second one.

### Review copies and gifts

- **PubliLeaf → Review copies and gifts** makes a link that gives one person a copy of a book, also before the book is public and without a shop. You send the link yourself; PubliLeaf shows it once and stores only a checksum of it, and no address.
- A link works for 7, 30 or 90 days and for 5 downloads of each file, and can be ended at any time. It opens a page with a button for each file. EPUB and comic files get a page that names them as a review copy or a gift, with a code that leads back to the link. PDF files are sent without a mark.

### Notify me when the book is out

- A book page can offer **Notify me** before the book is out, also without a book file: readers leave an email address and confirm it through a link. Switch it on per book in **My books**, with the day the book comes out if it is known; `[publileaf_notify id="…"]` puts the form on another page. The form disappears once the book can be bought.
- Addresses that are not confirmed are deleted after 7 days, all others after 24 months at the latest. Every email has a link to unsubscribe, and the WordPress tools for personal data export and erase them.
- **PubliLeaf → Notifications** shows how many people wait for each book. The message goes out only after a look at its text and one click, once per person and in small portions. Authors see the numbers; the addresses are for administrators and accounts with the capability `publileaf_read_reservations`.
- The text readers agree to says that they can withdraw their consent at any time. It is set under **Settings → General**. The filters `publileaf_reservation_allowed`, `publileaf_reservation_mail`, `publileaf_reservation_mails_per_hour`, `publileaf_reservation_batch` and `publileaf_visitor_address` adapt the form, for example with a captcha or behind a proxy.

### Wording of consent and privacy

- The box for the download before the withdrawal period ends, and its confirmation, follow the wording of the law more closely in all four languages. The order keeps the text and the time in both checkouts, so that an email sent again later says what the buyer agreed to.
- The suggested text for the privacy policy covers preorders, names the legal basis of **Notify me** and says how long the counters against abuse are kept. Check your own privacy policy against it.
- French and Luxembourgish: corrected terms, for example on the order button of a preorder, and protected spaces in French.

### Corrections

- Before a book is deleted, PubliLeaf also looks at products that only the book still names. Taking the book offline takes them off sale too.
- Variations that a shop adds to a book product, such as a paperback, stay on sale beside the book. A downloadable one without a file cannot be bought, nor can any while the book is offered for preorder. That lasts until someone chooses **Take no more preorders**, not only until the day the book comes out.
- Whoever ticks a box or changes an address in the block checkout and orders right away no longer reads that the cart changed. With a book in the cart, the order waits until the shop has saved the entry.
- Putting a book on sale takes the right to publish books. Without it the product stays a draft, and a scheduled one keeps its date.
- A book that a shop manager gives a buyer by hand, or adds to a paid order, carries the copy mark if its product has it. Several notices of the same payment lead to one copy code.
- After a move, or on a copy of the website that still names the private folder of the original, marked downloads are made in the server's temporary directory instead of that folder, until the folder is confirmed under **PubliLeaf → Setup**.
- A product with damaged details no longer breaks the book page and the catalogue. The settings of products made with early versions show the copy mark again.
- The book page names a connected product only to accounts that may see it, and shows no empty link for a deleted one.
- Search and page links of a catalogue shown on an archive stay on that archive. Pages with only a cover are kept out of page caches too.
- A PDF whose preparation in the browser hangs is reported after a while instead of leaving the form waiting.
- An upload or import that finds no usable folder leaves no empty draft. A book without a file, but with a picture from the shop, is not deleted while its folder cannot be emptied.
- Withdrawing a cover or sample while something else works on the book leaves no pictures or outdated notes behind.
- After the session has ended, the forms of the shop import lead to the sign-in page. A marked copy can also be exported on hosts that switch off `ignore_user_abort`.

## 1.2.0 (2026-12-24)

Everything merged since 1.1.0.

### Faster and simpler delivery of covers and samples

- Covers and reading samples have addresses of the website itself (`/?publileaf_cover_file=ID`, `/?publileaf_sample=ID`) instead of `wp-admin`. They also work on websites that close `wp-admin` for visitors. Earlier addresses keep working.
- Browsers may keep covers and sample pages and only ask whether they are still current. An unchanged picture is not sent again; a withdrawn one is gone at once, as before.
- Covers are also offered 240 and 480 pixels wide, so that lists and phones load less. The copies are made when they are first asked for and removed with the approval.
- The checksum of a stored book file is remembered for a day while the file stays untouched. Previews of large books, the cart and downloads no longer read the whole file for every request. Any change to the file makes PubliLeaf read it again, and approving a cover or publishing a product always reads it.

### Help for buyers

- The order page, the list of downloads in the account and the email with the downloads say how to get the book onto a phone, computer or e-reader, for the formats that were bought. It appears once the order can be downloaded.
- The plugins screen says when book products are still on sale, so that they are taken off sale before PubliLeaf is deactivated.

### Sell from the assistant

- Whoever manages the shop gets a fifth, optional step **Sell** once a book is online: type the price, choose further formats and the download settings, and put the book on sale without opening WooCommerce. **Save, not on sale yet** keeps it as a draft. Authors without shop rights see four steps as before.

### EPUB 2

- Text books in the older EPUB 2 format are accepted, with their contents list, cover and reading sample. They pass the same checks as EPUB 3. Books with a fixed layout still need EPUB 3.

### Uploading a book

- The file step shows how much of the file has arrived, and an upload can be cancelled. If the connection breaks, the page says so and the file can be chosen again. Without JavaScript the form works as before.

### Emails about approval

- When an author saves a book for approval, everybody who can approve it gets an email with a link. The author gets one when the book is online. Emails come from the website itself, in the language each account uses; the `publileaf_approval_mail` filter changes or stops them.
- Whoever approves can send a waiting book back with a reason. The author gets it by email and sees it with the book until it is saved for approval again.

### Reading sample, languages and PDF

- After the last page the sample reader says that the sample ends and leads to the book page, where the shop links are. Over a page it closes the sample or opens the book page.
- Sites and profiles in a regional or formal variant, such as German (Austria), German (formal) or French (Canada), show PubliLeaf in the nearest translation instead of English.
- For a PDF the assistant says that its pages are hard to read on a phone and that an EPUB from the manuscript serves readers better.

## 1.1.0 (2026-12-24)

Everything merged since 1.0.0.

### Stricter book check

- The check of uploaded EPUB files is stricter. A new upload can be refused now; the message names the page and what to change. Stored books keep working.

### Import from shop

- **PubliLeaf → Import from shop** makes private drafts from existing WooCommerce products: title, description, ISBN, private copies of EPUB, CBZ or PDF sale files that lie in the uploads folder, and the product picture as a cover to approve when the file has none. The author is added by hand.
- The product stays unchanged and keeps selling its own files. An approved book page shows its price and leads to it. Copies sold through such a product are not marked.
- A product gets one book. A book with the same title is connected instead of doubled, and the connection can be undone on the book. Other plugins can name an existing book through the `publileaf_product_book` filter. An import that was cut off goes on with its draft, whoever starts it again.

### A clearer list of your books

- **My books** is easier to read. Books that are not online come first, with their four steps, what is still missing and one button for the next step. Online books follow in a compact list. The search and filter line shows how many books there are. **Archive** moved behind the **⋯** button of a book, and the separate "Continue" card is gone.

### See what you unlock

- The step "Reading sample" shows a preview for every page or section: a small picture, or the first words of a text section. A click opens it large, with previous and next and a tick to make it free to read without leaving the preview.
- This now also works for text EPUB, fixed-layout EPUB and PDF files over 20 MB that your browser draws. Previews are shown only to people who may edit the book.

### WordPress.org plugin directory

- `PUBLILEAF_DIRECTORY_BUILD=1 bin/build.sh` builds the ZIP for the WordPress.org plugin directory, without the `Update URI` header.
- Plugin Check reports no errors for that ZIP. Temporary files are removed with WordPress functions.
- Icon, banner and screenshots for the directory are in `.wordpress-org/`.
- A release published on GitHub can be transferred to the WordPress.org directory automatically. This stays off until the directory has approved the plugin and the password is stored.

### Protection for sold copies

- New book products allow 5 downloads per bought file for 365 days. Both numbers are fields in the sales section of a book and can be changed there later; 0 means no limit.
- Optionally, per product, every bought EPUB and comic is marked with a random code of the order: a page with the code at the end of the book and notes inside the file. A second option per product also shows the buyer's billing name on that page; buyers are told before they order. No email or postal address is written into a file. The page takes the cover of the book and, in reflowable EPUB, its stylesheets. The stored file stays unchanged; PDF files are delivered unmarked.
- The code is shown on the order, in order emails and in the export of a buyer's personal data, and the order search finds the order by it.
- The download limit holds for requests that arrive together, and a second request does not wait for a running transfer. It discourages repeated downloads but does not strictly prevent them, because WooCommerce lets an interrupted download finish.

### Robustness

- The check of uploaded books is stricter. It can now refuse an EPUB or comic whose ZIP data contradicts itself, or a page that names another encoding than UTF-8; packing or exporting the book again usually helps.
- Uploading, reading samples, covers and export work on hosts that switch `chmod()` off.
- **Import from shop** works without the PHP extension `mbstring`.
- A second click while a PDF is prepared in the browser no longer drops the prepared pages.

## 1.0.0 (2026-12-23)

Everything merged since `0.1.0-alpha.20`.

**After the update:** open **PubliLeaf → Setup** and confirm the private folder. Shop products that an earlier version created keep their texts. Check their titles and descriptions for square brackets, which WordPress can read as a shortcode, and replace them with round ones.

### Finishing touches to the public pages

- On a phone the book grid of the catalogue shows two books side by side, unless the page asks for one column.
- Book titles in a catalogue follow the page title as second-level headings; where the page text has such a heading above the catalogue they are one level lower.
- The finished styles show the sample link as a button, and price, formats and shop button on lines of their own.
- In list view, a book without a cover lines up with the others. Longer descriptions of a featured book and on a phone book page read from the left.
- The sample over the page shows a turning ring while it loads, is as wide as intended, has a quieter close button, and Forward opens it again after Back.
- The avarello.lu theme's reader has its rose under the title.
- The search fields have a clearly visible border on avarello.lu. The cover at the top of a book page loads at once.
- Child themes of the avarello.lu theme get the same additions as the theme itself.
- A tap on the empty strip beside the close button no longer closes the sample, and Escape works while its pictures still load.
- A book page keeps the spacing a theme sets on its own page template.
- The build also works with WP-CLI 3.

### ISBN in the publishing assistant

- The step with the book details has an optional ISBN field. Authors can fill it in too; it is public once the entry is approved. One ISBN per book.
- A mistyped ISBN has its own message in the assistant and in the one-page editor, and nothing typed is lost. A number copied with “ISBN” in front or with long dashes is accepted.
- The publish step says when saving takes the public ISBN off the book page.

### Book pages in the design of the website

- The book page takes the spacing and title style of the theme's own pages. On wide screens cover and text stand side by side.
- With the “Website style”, books are cards and the sample and shop links are buttons, built from the colors of the active theme. The avarello.lu theme also gets its frame, red buttons and shop font.
- “Read the sample” opens the reader over the page. Escape, the close button and Back close it. Without JavaScript the link leads to the reader as before.
- The sample reader uses the colors and fonts of the website. A reading color chosen by the reader still wins.

### Book drafts, file checks and privacy

- Books are always drafts and have no trash. Deleting a book in PubliLeaf removes it for good, as before.
- The decision to sell a file that nobody checked, and that a product has been on sale, are now noted on the book. What earlier versions noted on the products is carried over once.
- A product that no longer matches the book file it was made for stays a draft and says so.
- **Settings → Privacy** suggests a text about what PubliLeaf stores, and a buyer's consent to an immediate download is part of the export of their personal data.

### EPUB books from Calibre and LibreOffice

- The suggested sample of a text book starts with sections that have text. Sections without text say so on their card. Short comics, PDF and fixed-layout books suggest up to three pages instead of the title page alone.
- The message about EPUB 2 files and the upload help name the way to EPUB 3 in LibreOffice and Calibre.
- A rejected fixed-layout book names its style file or fonts as the reason (`unsupported_fixed_styles`).
- The sample step of a text book says that the sample has no design of its own and that buyers get the file unchanged.
- After creating or publishing a shop product the page shows the result, and “sell it in the shop” leads there.
- A book without a cover picture says how to add one. Three German messages use “du”.
- “Continue without a sample” is not offered once there is a sample: with one of an earlier file online, the button says that it stays, and an earlier page cannot skip past a new sample.

### Italics and bold from stylesheets

- Text samples keep italics and bold that an EPUB sets through simple classes of its stylesheet, as
  Calibre and LibreOffice do.
- A fixed layout EPUB may keep the one accepted fill rule for its image pages in a separate
  stylesheet.

### Pictures in text samples

- Text samples of EPUB books show the pictures of the chosen sections as copies with the visible
  watermark. Very small ornaments, GIF images, drawings and pictures beyond the twelfth are left
  out.
- Table headings are kept. Contents lists of older readers and files in META-INF must be
  well-formed. An uploaded book is checked once instead of twice.
- The previews show the description of each picture, and the sample step says which pictures are
  left out.

### Chapter names and paragraphs in samples

- The sections of a text book are offered with their names from the table of contents, also before they are picked. A sample keeps those names.
- The private preview of a sample in the assistant shows the paragraphs as readers see them.
- Only a shop product that delivers a book's file brings an archived book back.

### Recording sales by hand

- `wp publileaf record-sale` shows the format, checksum, date and edition of the files a product sells, and warns when PubliLeaf has no note that one of them was approved in the catalogue. For the products the update saw, changing their author entry afterwards has no effect. It refuses a product that changed since the update or since it had been recorded, and, unless told otherwise with `--made-after-update`, one that was not there when the update recorded the sales.
- Without a signing key nothing is recorded and nothing counts as recorded.
- A site whose object cache missed the update no longer takes a database lock on every request.

### Catalogue pages, right-to-left books and ended sessions

- A link to a catalogue page that no longer exists shows the last page. Before, the whole catalogue disappeared from the page.
- A book card takes its writing direction from the text, so right-to-left titles, names and descriptions read correctly.
- A form sent after the session has ended leads to the sign-in page instead of an empty error.

### PDF tools under a low limit of open files

- Where PubliLeaf cannot list the open files of a process, it now takes the server’s limit of open files into account when it starts the PDF tools.

### Downloads that did not arrive

- When the web server stops waiting before a watermarked copy is sent, the book screen says so when you open it again, or gives the reason if the copy could not be made. The form says that making the copy can take several minutes.
- The next export of a book removes the temporary pictures that a stopped export left behind, instead of after a day.

### The private folder is checked again after a move

- Before the first upload on a new server, or after the folder was copied, PubliLeaf tries to open it from the web. If a web address opens it, no file is accepted and the screen leads to the setup.
- If that check cannot finish, uploading works and a note asks you to check the folder yourself.
- Where the server does not hand out the uploads, an administrator can take an outdated warning back under **PubliLeaf → Setup** after checking the folder.

### Long author lists

- The author names of an EPUB are stored up to 4 KB together. A longer list keeps the names that fit and ends with "…" instead of the rest.

### Hardening before 1.0

- The PDF tools no longer inherit anything PHP holds open, such as the database connection or a book lock.
- A book lock is released at once, also while a stopped tool is still ending.
- The folder check asks with the headers of a browser, and its 20 seconds now also cover redirects and the final counter-check.
- When publishing runs out of time, the sample no longer goes public ahead of the cover.

### One time limit for preparing a PDF

- The PDF tools of the server may now run for 25 seconds in all for one operation on a book, not only seven seconds per page. When the time is up, the book is free again and a message says what to do.

### Folder check: files without an ending

- The check of the private folder also tries a file without an ending, and asks like a visitor who follows a link on the website.
- Note for 1.0.0: check the titles, short descriptions and download names of shop products that were made earlier for square brackets, and replace them with round ones.

### PDF samples in the browser

- A loading or drawing problem no longer leaves the page stuck or interrupts a sample that is being saved. The manuals no longer name HTTPS as a requirement for PDF samples.

### Proofread French, Luxembourgish and English texts

- Luxembourgish: spelling and grammar corrected with spellchecker.lu and the dictionary lod.lu, and one word each for a catalogue entry (“Katalogfiche”), a file (“Datei”), the private folder (“Dossier”), the cover (“Couverture”), the website (“Websäit”) and your own shop (“Shop”).
- French: the same word, “importer”, for adding a file, and “validation” throughout the book assistant.
- English: six unclear sentences rewritten, for example on the last step of the book assistant.

### Wording for approvers and empty previews

- On the publish step and after publishing, whoever approves another person’s book is no longer addressed as its author.
- An empty template preview says what is missing.

### Security: private book files in the shop

- Private book files are only sold and delivered through products that PubliLeaf created for the book, and copies of those products made in the shop. A product set up or imported by hand on such a file cannot be bought and delivers nothing; delete it and create it again with PubliLeaf.
- Products that PubliLeaf created in earlier builds keep selling and delivering; they are recorded once after the update. A book that had neither a public listing nor a product linked by PubliLeaf at that moment is left out. Whoever has server access can list such products with `wp publileaf record-sale --list` and record one with `wp publileaf record-sale <product-id>` (see [INSTALLATION.md](docs/INSTALLATION.md#a-buyer-cannot-download-a-book-bought-before-the-update)).
- WordPress exports no longer contain books or embed templates.
- Product exports and the shop's programming interface no longer give private file locations to anyone but an administrator, and webhooks and the point of sale catalogue never carry them.
- A shop manager who reads a book product through the shop’s programming interface and writes it back together with its downloads gets an error (400), because the answer leaves the private location out.

### EPUB books with normal styling

- Reflowable EPUB books with linked stylesheets, embedded unobfuscated fonts, style attributes and blocks, a bare HTML5 doctype, an encoding declaration, web or mail links and inline SVG covers are accepted. Styling is discarded and never rendered.
- Text samples keep headings, paragraphs, emphasis, lists, quotations and tables. All attributes, links and drawings are left out.
- Text samples show the pictures of the selected sections as marked copies, up to 12 per sample. Pictures under 64 pixels, GIF images and SVG drawings are left out.
- A selected page without text, such as a cover page, is left out of the sample.
- Styles may only use listed CSS functions and rules, and `url()` may only name files of the book or embedded images and fonts. A rejection names the file and the cause. `image-set()` and `@import` are rejected.
- A file whose local ZIP header carries another name, or a second Unicode name, is rejected, so readers and the check see the same files.
- Marked copies check every picture the way uploads do, before it is decoded. Text samples
  are closed markup, and the contents list of older readers is checked for declarations.

### Book files stay what you checked, where you keep them

- A book file keeps the file type it came with.
- The shop asks before it sells a file that was not there when the catalogue entry was approved. A product draft with such a file that was never on sale stays a draft, also when it is published in WooCommerce. Entries approved before this version ask once for a new or draft product.
- Where you confirm a catalogue entry again, a note says when the book file has changed since the last approval, or that there is no note of the file, as for entries approved before this version.
- The private folder is only changed by the website it belongs to. A folder that already holds books asks once after the update to confirm under **PubliLeaf → Setup** that no other website uses it; until then PubliLeaf removes no book files. After a move to a new address or database, confirm the folder there again.
- A copy of the website that runs an older version of PubliLeaf ignores which website the folder belongs to and can delete the original files. Give every copy a folder of its own.

### Stopped processing can be taken up again

- When the server stops while it stores the file of a book or builds its reading sample, for example at its time limit, the book says so and offers to try again or to discard the attempt. Nothing that was saved or public before changes. A first upload that stops before the book exists is simply uploaded again.
- Files that a stopped first upload left behind are removed after a day by the next upload.
- A request that stops between two database writes while the shop product is created no longer leaves a second product draft behind when the action is repeated.

### Safer public pages and folder check

- Public book listings, catalogues and new shop products are hardened against crafted text.
- New shop products show round brackets where a title or summary has square ones.
- The check of the private folder is more thorough.

### A private folder belongs to one book

- A new book does not get the files of an earlier book that had the same internal number, which can happen after a database is restored or reset. The files stay where they are. This cannot undo a mix that happened before this version: a folder in which a later book had already stored its own file counts as that book's. Existing books keep working without any step.
- Taking a busy book offline no longer writes older notes of the book assistant over what was saved while it waited.

### Easier on a phone and after signing in

- On a narrow screen the steps are shorter: the cover picture of the details step is left to the last step, the preview there is a small card, and the button that saves the reading sample stays at the bottom of the screen.
- A button that was pressed says **Please wait …** until the next page is there. If the sending was stopped, the button is back after a minute, or after ten minutes when files were being uploaded.
- When more than half of the pages of a book are chosen as reading sample, a note next to the button says so. Nothing is blocked.
- The finished screen no longer shows a shortcode, and its heading has no frame around it. Administrators find the shortcode under **More settings**.
- An account that manages nothing but books lands on them after signing in, unless the login or another plugin names another page.
- The large **Continue** card of the book list only offers your own books. A book that waits for your approval says who submitted it.
- The message at the limit of the reading sample names the numbers, such as “at most 11 of the 12 pages”, instead of speaking of half the book.
- A draft of another account that was not submitted for approval says whose it is, and opens at its details instead of the publish step.
- The one-page editor shows the name a book got in the assistant, and a new name given there is the name in the assistant too.
- Leaving a step of the assistant with something entered and not saved, also by way of **More settings**, asks first.

### One file choice for PDFs without host tools

- Where the browser prepares PDF pages, the reading sample no longer asks for the file again. The stored PDF is fetched back, only for someone who may edit that draft, and is not cached.
- The section cards of that step show small page pictures, drawn in the browser as they come into view. If the file cannot be loaded, is larger than 20 MB or the browser asks to save data, the cards keep their page numbers.
- A cover approved from a later page while the server still had PDF tools now stays online. Before, every publication with the cover ticked failed.

### Clearer messages

- German texts use one word for each thing: “Titelbild” for the cover, “Verwaltung” for the administrator, “Ordner” for the private folder, and the same “Versuche es noch einmal” everywhere.
- Error messages say what to do next: a sample selection that does not work, a catalogue entry or cover that was not saved, a folder not yet approved in WooCommerce, and, for buyers, an unavailable download.
- On new installations, the PubliLeaf creator role is named in the language of the person looking at it.
- Signing in again while a step of the book assistant is open no longer costs what was typed; a form that is too old says what to do and shows what was typed.
- The selling section of the setup says that payment providers charge their own fees and PubliLeaf adds none.
- The preview of a catalogue template shows the search form that visitors see.
- The book editor names the language of the file, such as “German”, instead of its code.
- A book of pictures, such as a comic or a PDF, speaks of pages: in the reading sample, in the book assistant and in the book editor.

### The folder check after a change of address

- A warning found under a domain that no longer exists can be cleared again. Every other address still has to answer that it does not show the folder.
- The check follows redirects only to the ports of the website itself.
- The setup screen says when a new check could not finish while a warning stands.

### Taking a busy book offline

- “Take offline” on a busy book keeps the warning about older entries and says so when something stays public. An older catalogue form no longer overwrites a newer ISBN, series or shop link without notice.

### Samples, protected files and retries

- Every section of a text reading sample now carries a visible mark, as image pages already did.
- A PDF that needs a password is reported as protected instead of as a failed processing.
- When the request stops while the shop product is being created, the same action again completes that product instead of adding a second one.

### Selling brings an archived book back

- A book whose shop product is put on sale leaves the **Archived** view by itself, also when that is done in WooCommerce.

### Narrow screens

- On a screen 320 pixels wide, "More settings", the embed templates and the catalogue search field no longer reach past the edge. The list of templates scrolls inside its own frame.
- The "Copy shortcode" button appears only when its script runs.
- The embed templates ask for the number of columns only for layouts that have columns.
- In Safari the file field of "More settings" no longer makes the page wider than a narrow screen.
- In the book assistant the keyboard focus ring has more contrast, screen readers hear the names of the four steps on narrow screens too, and a ticked box is not read out twice.

### Search and archive in My books

- **My books** can be searched by title and author.
- A book that readers cannot see can be archived. It moves to the **Archived** view, nothing is deleted, and it can be brought back. Publishing a book brings it back by itself.

### Support report

- **Setup** offers a text file with versions and check results for support requests. It contains no book text, titles, credentials, buyer data or paths.

### A sturdier sample reader

- Page images of a sample are stored one by one and served without reading the whole sample each time. A withdrawn sample stays blocked at once.
- Text of a sample carries the book's language and direction.
- A sample that is not available, or a page that cannot be loaded, is explained in words. Addresses of renewed pages and scripts change, so caches cannot mix old and new.
- Fixes to the remembered reading place and support for plugin files served from another host.

### The view used last, and embedding the assistant

- "Change" in "My books" opens a book where this account worked last: in the assistant, which is the start, or in the one-page editor reached with "More settings". "Check" and "Continue" always lead to the steps of the assistant.
- `docs/EMBEDDING.md` describes how a page outside wp-admin shows the assistant.
- Every step of the assistant has its own page title, and the message about the last action gets the focus, so screen readers read it.
- The reading sample of a text book shows how full it is, keeps the ticks when it is refused, and no longer suggests or accepts a tick that would show too much text.
- On narrow screens the buttons keep the order the keyboard follows.
- The one-page editor shows what is public now beside changes that are not public yet.
- A form the editor refuses comes back with what was typed into it. It waits while the assistant is saving the same book.
- While one account publishes a book, nobody else can publish or save it. The second one is asked to try again or to look at the current version first.
- "Take offline" waits for a publication that is running. If the book stays busy, it is off the website and the person is asked to try again, so a publication cannot quietly bring it back.
- After the page of a book saved before the assistant was updated is withdrawn, the editor says that the entries of the assistant may be older.

### PDFs without host tools

- Where the server cannot render PDFs, the pages are now prepared in the author's browser during upload and sample creation. This needs JavaScript. Such an image cannot be checked against the file, so the private review before publication stays required.

### A damaged stored book can be repaired

- Uploading the same book file again now replaces a damaged stored copy. Before, it was refused.

### PubliLeaf tries to open the private folder itself

- The setup screen puts a test file into the private folder and asks this website for it. If it can be opened, a clear warning names the address, also on the other PubliLeaf screens.
- While the folder can be opened, PubliLeaf accepts no new book files, also no replacements. What is already stored stays and is still served, and previews, covers and marked copies can still be made from it.
- When the folder or the website address changes, administrators are asked to check again.
- Other domains, aliases and redirects cannot be tried this way, and the screen says so.

### Delete a book

- A book can be deleted with its files from its screen under **My books**. A confirmation lists what disappears. A book that was ordered in the shop cannot be deleted; it can be taken offline, and buyers keep their downloads.
- Deleting a book also permanently deletes the shop products of that book which were never ordered. A book whose product is on sale, or was on sale within the last hour, cannot be deleted yet.

### Plain messages for rejected files

- A rejected upload, sample or marked copy now says in words what is wrong and what to do, instead of showing a reason code. Only an unknown reason still shows its code, to pass on to whoever manages the website.
- A file over the size limit is answered with the limit and what helps, in the assistant and in the one-page editor. The editor no longer shows an empty page when the file is larger than the server accepts.

### A page for the books with one click

- The help page can prepare a page with the catalogue. It stays a draft until someone publishes it, and once such a page exists the help page links to it instead.
- People who cannot edit pages are no longer told to do so.
- An empty list of embed templates says how to make the first one.

### Safer setup instructions

- The suggested private folder has a name of its own for each installation and lies above every folder on the way that looks like a website.
- The suggested private folder no longer lies inside another website’s folder, as it could for further domains kept below a main site.
- The command that sets folder permissions never names an existing folder that holds other things, and the steps say that PubliLeaf needs the folder to itself.
- On a network, only network administrators see the setup with its server paths.
- A hidden setup hint comes back if the private storage fails after it had worked.

### Menu and help page

- The PubliLeaf menu names each task: **My books**, **New book** and **Help**, followed by **Setup** and **Embed templates** for administrators.
- The new help page explains in short how to add a book, how to show books on the website, what visitors can see and what to check when an upload fails.

### A new publishing assistant

- The assistant has four steps that each ask one question: file, details, reading sample, publish. The separate review step is gone, because the last step shows what readers will see.
- A file is uploaded as soon as it is chosen or dropped. Sample sections are picked by tapping them, with a count of how many are allowed and one link that takes the suggestion.
- Page, cover and sample are published with one button. Each has its own tick, and removing a tick takes exactly that part back. Without the publishing permission the author saves for approval, and "My books" tells whoever may publish how many books wait.
- "My books" says for online books what readers can see, including the shop price, and for the others what comes next and how long it takes.
- The screens work on phones, by keyboard and without JavaScript. They use no inline styles or scripts, so a page can embed them under a strict content security policy.
- The former advanced mode is reached with "More settings" at the foot of each step.
- A form is refused as outdated when something was published or withdrawn since it was shown, so an older tab cannot bring a withdrawn part back. Parts withdrawn under "More settings" stay unticked, and public details corrected there are kept.
- The fields under "More settings" start from what was entered in the assistant and say when that is not public yet. Saving there keeps a request for approval, and a form shown before the author changed something is refused. For books saved before this update the public texts stay in the fields, with the other entries of the assistant listed above them.
- A cover picture that cannot be prepared is not offered, and nothing is published when one ticked part cannot be. Parts you untick are withdrawn first. After a failure the message names what is online.
- Sections of a text book are named by their title or first heading where the book data has one.
- A file the server refuses for its size is reported as too large, and a line break in the description counts as one character.

### Watermarked copies of large books

- A full watermarked copy of a large book no longer fails. It may be up to 512 MiB, gets at least 300 seconds of PHP time (filter `publileaf_export_time_limit`) and is downloaded without output buffering.
- Temporary files in private storage are removed when PHP stops at the time or memory limit. What a killed process left in a book's folder is removed the next time someone works on that book, once it is a day old. A first upload that was killed can still leave its file in the storage folder.

### Creators can work while WooCommerce is active

- WooCommerce sent accounts with the role PubliLeaf creator from wp-admin to the shop account, so they could not reach their books. Accounts that may edit books now get into wp-admin and keep the toolbar. A block that another plugin sets for them at the default priority or later stays in force.

### Book page spacing

- On block themes without their own side spacing, the book page no longer touches the screen edge on phones.

### Catalogue search

- Visitors can search the catalogue, filter it by language, series and category, and sort it by title or by series and volume. Only approved public fields are searched. `[publileaf_catalogue filters="no"]` hides the form.

### Tests, tooling and documentation

- CI runs on the project's own runner and checks WordPress coding standards, PHP compatibility and Plugin Check against recorded baselines, and each test run uses its own port.
- Development dependencies and CI actions are updated monthly by pull request.
- The plugin reference, installation guide, manuals, README and acceptance status were added.
- Tests buy and download in a real browser against a local mail trap (run by hand), and check which stored files are kept.
- A threat model, a review of the parser limits and a `readme.txt` in the package.
- A separate **Browser checks** workflow for releases: publishing by keyboard alone, shortcode copy, sample reader, block editor, PDF in the browser and a shop purchase. A merge to `main` whose files a pull request run has already tested does not repeat the long tests.
- Which editions and working files are kept is written down in `docs/COMMERCE.md`.
- A refused first upload names its reason. Plain messages have since replaced most reason codes.

### Guided first setup

- The hosting check is now **PubliLeaf → Setup**. It says in plain words what is ready and what is missing, lists the steps for private storage with lines to copy, offers a text to send to the hosting provider, and checks the shop’s download settings.
- While private storage is missing, administrators are led to the setup from the book list and the upload step, and authors are asked to contact the person who manages the site. The Plugins screen links to the setup.

### Publishing has its own permission

- Approving and withdrawing the catalogue entry, cover and reading sample now needs the capability `publileaf_publish_books`. Administrators have it without any step after the update. Grant it to an account to let its owner publish their own books.
- Whoever may publish is not told to wait for their own book, and the number of waiting books is shown only to accounts that may publish the books of others.

### A clearer library

- "My books" shows each book with its cover, whether it is online and what to do next, with one card that continues the latest unfinished book and a filter for online books.
- There is one button to add a book. Creating a draft without a file moved into a collapsed section below the list.

### Reading settings in the sample reader

- The standalone sample reader offers text size or page zoom, automatic, light, sepia and dark colors, and an opt-in reading place with an explicit link to continue there.
- Settings and place stay in the browser. Nothing is sent to the website, and without JavaScript the sample reads as before. The framed inline sample stays script-free.
- The sample carries the book title and links back to the public book page, once the book has a public listing.

### Host checks, licenses and reproducible build

- The ZIP carries the GPL-3.0 text and a notice: because it includes PDF.js, the package as a whole is distributed under GPL-3.0-or-later.
- The same sources now build the same ZIP.
- `tests/integration/hosts.sh` checks Apache, Nginx, a caching proxy, MySQL and further PHP versions in containers, and measures books near the upload limits.

### Update, backup and restore checks

- Add `wp publileaf relink-downloads`. WooCommerce stores absolute file paths, so a restore or move that changes the private directory stops affected sales until this command relinks the downloads.
- CI updates a seeded site from the pilot build and back, and restores a backup onto another path.

### Consent to the immediate download

- Shops can require buyers of PubliLeaf books to consent to an immediate download, in the classic and the Block checkout. The order records the consent and the order email repeats it. The setting under Settings → General is off by default, and the wording needs a legal check before sales.

### Flexible reading sample ranges

- A sample can be a selection such as "1-4, 7" with up to 12 sections or pages and never the whole publication. The text limit for reflowable books is unchanged.
- The suggestion is a tenth of the reading order, rounded up, capped at 2 text sections or 12 pages.

### Upload-first drafts and safe retries

- The publishing assistant starts with the book file and creates the draft from it. Rejected files leave no draft behind.
- A resent upload returns the draft of the first attempt, and a file the author already uploaded opens its existing draft unless a separate copy is requested.
- Resending saved book details or the decision to skip the sample no longer reports a conflict.

### WooCommerce compatibility declaration

- Declare compatibility with High-Performance Order Storage and the cart and checkout blocks, which the shop tests exercise. The tests now also cover order email links, account download history, repeated order events and a shop that is deactivated after products exist.

### Book pages

- Book pages carry a description, a share preview with the approved cover, schema.org data and an entry in the WordPress sitemap. The `publileaf_book_page_metadata` filter switches the page tags off for sites that manage them elsewhere.
- Administrators can add up to six shop links to a catalogue entry, so a book can be sold without WooCommerce. They appear on single book views and are plain links without tracking.
- Administrators can add an ISBN, series and volume, language and categories to a catalogue entry. They are validated, approved with the entry and shown in the detail view and on the book page.
- Every approved catalogue entry has its own public page inside the active theme, at `/books/title-ID/` or `?publileaf_book_page=ID` without pretty permalinks. Catalogue and book cards link to it, and the address disappears when the entry is withdrawn. The `publileaf_book_page_base` filter changes the `books` segment.

## 0.1.0-alpha.20 and earlier

### Guided publishing assistant

- Add a resumable five-stage workflow for private import, curated catalogue details, an optional reading sample, review and publication. Creators can save a draft for approval, and administrators can publish the reviewed catalogue entry and open the preselected embed builder.
- Keep existing standalone cover, sample and WooCommerce controls available from the publication step. Changes to the edition, details or preview require a fresh guided review.

### Luxembourgish pilot translation

- Package Luxembourgish translations for review. Independent settings in the WordPress profile and Settings → General enable Luxembourgish for the PubliLeaf editor and public components without requiring a WordPress core language pack.
- Mark the language of localized public reader controls for assistive technology. Publication content and previous approvals are preserved.

### French pilot translation and localized samples

- Package French translations for review alongside German and use WordPress script translations for block editor strings. WordPress profile and site language settings control the interface in their respective contexts, with English source fallback.
- Newly generated image sample marks use the edition language when supplied and the site locale otherwise. Numbered CBZ and PDF image descriptions use the interface locale when rendered. Existing samples keep their stored marks and descriptions.

### WooCommerce products with multiple formats

- Added optional EPUB, PDF and CBZ downloads in the same product. Each version comes from the same book's private edition history and gets its own native download entitlement. A changed selection creates a separate product, and previous purchases keep their original downloads.

### Optional WooCommerce book sales

- Added creation and explicit publication of native WooCommerce virtual, downloadable products from approved PubliLeaf books. Each product keeps its original edition, and later editions get separate products.
- The catalogue links to the current purchasable product and renders the native WooCommerce price. Downloads use WooCommerce permissions and validate the approved private file and checksum before serving.

### Private PDF import and previews

- Added capability-gated private PDF import with title, author, numbered pages, selectable cover and limited marked raster samples. The normal Linux back end uses locally installed Poppler under filesystem and network isolation. Original PDFs stay in the private edition store, and public sample and cover approval continue to be independent.

### Reusable embed templates

- Added an administrator library for named book, catalogue and sample templates. Private drafts can be previewed, duplicated and activated separately. Existing template placements update on activation, and archiving hides them.
- Added the dynamic **PubliLeaf Embed Template** Gutenberg block with an active-template picker, and the matching `publileaf_snippet` shortcode for other editors.

### Full watermarked CBZ export

- Added a private CBZ download with a translucent diagonal mark burned into every page at its original dimensions. The copy preserves page order, image formats and ComicInfo metadata. The master and existing public approvals are preserved.

### Private CBZ import

- Added private CBZ import with natural page order, optional ComicInfo metadata and marked samples. Administrators can preview a selected cover page before approving it. CBZ and EPUB versions share the draft's edition history and the existing explicit sample and cover approval workflow.

### Inline reading samples

- Added the inline reading sample to the Gutenberg block and shortcode. A lazy, sandboxed same-origin frame displays one approved section at a time, and a separate link opens the complete approved sample. Withdrawing the sample removes both views and their image access.

### Book and catalogue presentation

- Added book card, featured and detail layouts, plus grid, list and cover gallery layouts for the catalogue. Gutenberg and shortcodes share five style presets, optional descriptions and sample links, and responsive catalogue columns. The `publileaf_catalogue` shortcode keeps its existing pagination.

### Unreleased — native embeds and full comic watermark

- Added dynamic Gutenberg blocks for a book card, paginated catalogue and sample link. The editor picker uses approved catalogue titles and the same public renderers as the shortcodes.
- Added a private fixed-layout EPUB copy with a centered, translucent diagonal watermark on every packaged image, including the cover. The original, image dimensions and package navigation are preserved. Comic samples use the diagonal mark as well.

### Edition history

- Select an earlier EPUB and its saved private sample from the draft. The restore action checks the stored file checksum, re-inspects the format, and rejects a stale request if the active edition has changed.
- Cover, catalogue and sample approvals remain independent when an earlier private edition is selected.

### Public catalogue

- Approve public titles, author credits and summaries independently of the private book draft and its EPUB data.
- Embed a paginated catalogue or a single approved book in a WordPress Shortcode block. Separately approved covers and excerpts appear automatically.

### Public excerpt approval

- Approve the exact excerpt viewed in the book draft as a separate public snapshot. Creating another draft sample or uploading an edition does not replace the approved excerpt.
- Add a shortcode link, accessible standalone reader and approved image endpoint. Withdrawal removes access to both reader and images. Page embeds contain no excerpt bytes.

### Fixed-layout export compatibility

- Recognize the static viewport-fill rule for single-image fixed-layout EPUB pages. Samples are generated from the packaged image and must preserve the viewport aspect ratio.
- Add a synthetic fixture for that export style and reject a fixture requiring image cropping.

### Cover approval

- Added administrator-only cover preview, approval and withdrawal. The cover shortcode serves only a freshly generated JPEG for the approved edition. Replacing the private EPUB leaves the approved cover in place until an administrator changes it.

### Private EPUB pilot

- Added private EPUB uploads for titled WordPress book drafts. Identical uploads are idempotent and replacements preserve immutable original files.
- Added metadata review and private marked samples for selected reflowable or image-led fixed-layout sections. The sample never contains every section.

### Foundation and EPUB inspection

- Added bounded, read-only EPUB 3 inspection via WP-CLI. It reports the supported text or image-led profile, metadata, cover and declared reading order for synthetic fixtures.

- Defined the product scope, initial EPUB compatibility profiles and optional WooCommerce integration.
- Added architecture decisions, development roadmap, acceptance criteria, research and maintainer handoff.
- Expanded research-backed admin, Easy/Advanced mode, wizard, view/preset and localization specifications.
- Added EPUB/PDF/CBZ roadmap, mandatory visible sample watermark and optional privacy-preserving order marking strategy.
- Added the installable development foundation, private draft library, capability checks, German translation, read-only storage diagnostics and clean-site integration tests.

- Compared existing WordPress ebook, reading, watermark and commerce plugins with public user feedback; mapped selected findings to additional acceptance and regression gates.
