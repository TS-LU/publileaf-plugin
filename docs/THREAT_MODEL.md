# Threat model (S01)

Written from the code of `main` on 2026-12-22 and updated for the changes up to `9d5cfb0`. It describes what the plugin does there, not everything [SECURITY_FIRST.md](SECURITY_FIRST.md) asks for in the end. It is not an audit and no certification. Update it when an entry point or a storage rule changes.

## What is protected

| Asset | Where it lives |
| --- | --- |
| Original files and earlier editions | `PUBLILEAF_PRIVATE_DIR/site-<blog>-book-<id>/<sha256>.<format>` |
| Sample drafts, approved samples and covers, page facts of PDFs | The same directory, as separate files |
| Titles, approvals, release records | WordPress posts and post meta |
| Paid downloads | WooCommerce products that point at the private original |
| Buyer and order data | WooCommerce; PubliLeaf keeps no copy |

## Who can act

| Actor | Trusted with |
| --- | --- |
| Visitor, buyer | Approved listings, covers and samples; own purchased downloads through WooCommerce |
| PubliLeaf creator (`edit_publileaf_books`) | Own drafts: upload, sample selection, restoring an edition, watermarked copy, deleting a book that is not online |
| Publisher (`publileaf_publish_books`; administrators by default) | Approving and withdrawing listing, sample and cover of books they may edit |
| Shop manager (`manage_woocommerce` and `edit_products`) | Creating shop products from books they may edit |
| Administrator | Storage setting, embed templates, other people's drafts |
| Server operator, other plugins, anyone with database or file access | Everything. The plugin does not defend against them |

## Entry points

| Entry point | Who | Checks |
| --- | --- | --- |
| Admin forms (`admin-post.php?action=publileaf_*`) | Signed in | Capability, access to the object and a nonce |
| The stored PDF, fetched back for the reading sample (`publileaf_pdf_source`, only on hosts without PDF tools) | Signed in | Access to that draft and a nonce; only the stored edition whose checksum matches, sent with `Cache-Control: no-store` |
| Assistant forms (posted to the page that shows the assistant) | Signed in | Capability, own book and a nonce |
| Checkout consent field | Buyer | Required for carts with a PubliLeaf product when switched on |
| Language and consent settings, profile language | WordPress settings and profile screens | WordPress capability and nonce |
| REST `publileaf/v1/approved-books`, `active-snippets` | `edit_posts` or `edit_pages` | Approved titles and active templates only, marked `private, no-store` |
| Sample reader, sample page images and cover | Anyone | Book and page numbers as integers; only approved files; 404 otherwise |
| Book pages, catalogue with search and filters, shortcodes, blocks, sitemap | Anyone | Only books with an approved listing; the search reads approved fields of the 2,000 newest entries |
| WooCommerce download | Buyer | WooCommerce entitlement, then product shape, path and SHA-256 of the file (for the cart, downloads and links to copies remembered for at most a day, until device, inode, size or times of the file change; a change that leaves all of these alone, such as damage on the disk, is noticed after that day) |
| WP-CLI | Server shell | Trusted |

## Threats and what answers them

| Threat | Control in the code | What remains |
| --- | --- | --- |
| An original is fetched by URL | The private directory must not overlap WordPress, its content, plugin and upload directories or the document root; mode `0700`; no symlink; files `0600`; no attachment is created. A test file is requested through the website itself | See "Storage check" below |
| Another book or a copy of the website reaches into the private folder | Each book folder is bound to its book by a random mark. The private folder notes the address and database it belongs to; another installation changes and deletes nothing until an administrator takes the folder over, and a folder with books is confirmed once before anything is removed | Give a copy of the website a private folder of its own |
| Storage becomes unsafe later | Path and permissions are checked on every use; uploads, samples, covers and downloads stop. A folder found open on the web blocks new book files | Listings and book pages stay visible, because they come from the database. PubliLeaf tries the folder again on **Setup** and before the first upload at a new place; after changing the web server configuration, open **Setup** and check |
| A full book leaks through a sample | At most 12 units and never the whole book; text samples also at most 20,000 bytes and 40 % of the text, with up to 12 marked picture copies; the public reads a separate approved file whose SHA-256 must match | A person approves the content; the plugin does not judge it |
| Guessing IDs | Public output needs an approval record; admin actions need access to that draft | Approved books are meant to be public |
| Forged requests | Nonce on every admin form; WordPress checks the REST nonce | |
| Markup or code in book details | Public listings, catalogues, samples, covers and new shop products show it as text | Products created by earlier versions are not rewritten |
| Upload of a hostile file | Type by extension and content, size and structure limits, archive entries are not unpacked to their own paths, PDF tools run in a sandbox | See [PARSER_REVIEW.md](PARSER_REVIEW.md) |
| An author sends page images that are not from the PDF (hosts without PDF tools) | Images are checked, re-encoded and marked; the person approves what they see | The server cannot prove the images come from the file. The author already controls the content |
| A shop account that may edit products, but not the book, tries to get its file | A private file is sold and delivered only through a product recorded on the book with a per-site signature. Product exports and the shop REST API leave out file locations for everyone but an administrator, webhooks and the point of sale catalogue never carry them, and books are not part of WordPress exports | Product and order screens in wp-admin show file path or name to a shop manager. Administrators and people with database access are trusted |
| Deleting a book takes away a purchase | A book with an order or a download permission is kept, except for cancelled and abandoned checkout orders older than a week without access; test orders count | A file that another product delivers blocks deletion; a single old edition is removed only by hand |
| A buyer passes a bought file or its link on | Download links have a number and an expiry date (5 and 365 days for new products); optionally each EPUB and comic carries a code of the order | A deterrent only: the file is not encrypted, the mark can be edited out, PDF files carry none |
| Server-side request forgery | PubliLeaf's own code sends requests only to test the private folder, to addresses the website is configured with. Redirects are followed only within those host names | Requests made by WordPress, WooCommerce and other plugins are outside this |
| Diagnostics leak data | The support report has versions and check results only; no own log. The WooCommerce log gets the order ID, and the error text if there is one, when delivering a preorder fails or is stopped | Web server logs hold page addresses with book numbers, and the complete links to review copies, gifts, confirmation and unsubscribing. Whoever reads the logs can use such a link until it ends |
| Load from anonymous requests | Responses are bounded in size | Only the “Notify me” form (per visitor, per mailbox and for the whole website) and the links to review copies (per link, and per visitor for wrong links) have a rate limit. Each allowed request of a marked download link first writes a copy of the file. On a busy site use a page cache or a limit at the web server |

## Storage check: what it proves

The plugin checks the path and the permissions, and on **Setup** it asks the website's own addresses for a test file. This can only block: it does not try other domains, aliases, redirects, a second virtual host or a CDN origin. A directory counts as ready only when an administrator also sets `PUBLILEAF_VERIFIED_DIR` to the same real path after their own test, or, for a folder that PubliLeaf created itself, confirms it on **Setup**. So readiness stays an attestation, so check the folder yourself after a move, a restore or a server change. PubliLeaf also tries it before the first upload at a new place.

## A folder that PubliLeaf creates

Setup can create the private folder and keep its path in the database (`publileaf_storage_folder`). Only an administrator (on a network a network administrator) can start this, with a nonce. The path is PubliLeaf's own suggestion and never part of the request. It creates one folder with mode `0700`, follows no link, changes no folder that exists, and takes only an empty one or this website's own. The checks above apply on every use. `PUBLILEAF_PRIVATE_DIR` in `wp-config.php` always wins. What remains: whoever can write to the database can name another folder that meets the checks. Such a person already controls the website; to rule it out, set both constants.

## Data that stays

- Deactivating or uninstalling keeps drafts, files and settings.
- Deleting a book removes its draft and its folder. Backups, cached copies and old cancelled orders remain; see [PRIVACY.md](PRIVACY.md#deletion-and-logs-s07-review).
- Originals and backups are not encrypted by the plugin.
- Working files that a stopped request left in a book's folder are removed after a day, the next time that book is saved or published.
- Earlier purchases keep their download when a book is taken offline.

## Target hosting

Private storage, samples, covers and protected downloads were run on the combinations in the [installation guide](INSTALLATION.md#1-requirements), and the storage was probed on one Plesk host. Every installation still needs its own check.
