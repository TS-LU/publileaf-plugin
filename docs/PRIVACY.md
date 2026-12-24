# Privacy and publication safety

Publication and access control are release prerequisites, not optional enhancements. SECURITY_FIRST.md is the overarching engineering policy and acceptance gate.

- Keep originals and staged materials in a non-public storage root, preferably outside the web document root. On hosts that cannot guarantee this, use an independently verified protected configuration; otherwise fail closed and disable import/publication/delivery as appropriate. Do not rely solely on obscurity, random URLs, file extensions or Apache-only rules.
- Only generated sample assets may be public, after explicit review and publication. Private previews require book-specific access permission and are not publicly cacheable. Never expose source data, file-system paths or original file URLs through public meta, media, REST responses, logs, diagnostic exports or error messages.
- Use scoped WordPress capabilities (book edit/publish, manage settings, commerce authority) and per-object checks. Use standard CSRF protections for state changes, validate and escape data with WordPress APIs. Serve user-originated content with restrictive, reviewed defaults; do not execute publisher scripts or load external resources. Use trusted components for archive, XML and markup processing.
- Do not collect customer information outside WooCommerce except where a justified later feature documents its necessity with retention and access controls. No telemetry, third-party CDN, analytics pixels, remote fonts or mandatory API keys.
- Include a WordPress privacy-policy helper note for local files and commerce integration; no claim that installation makes a shop compliant. The merchant manages taxes, legal text, rights, digital-content withdrawal/consent requirements, and payment provider privacy.
- Keep diagnostic exports minimal with explicit opt-in; exclude book text, storage paths, credentials and customer records. Provide meaningful status and retry without revealing private content.
- Provide guidance for encrypted backups where appropriate, restore test, retention and deliberate erasure. Deletion must consider past buyers and avoid breaking purchases silently.
- Release review: inspect uploaded and derived file separation, public links and purchase permissions, access tests and dependency licenses. Establish private vulnerability reporting before public release; do not solicit unpublished manuscripts or customer data.

## Reading settings

The standalone sample reader stores a reader's chosen size and colors in that browser's local storage once the reader changes them, and the reading place of a book only while the reader has ticked the checkbox for it. Unticking removes the place. The website receives none of this and sets no cookie for it.

## Privacy text and data export

- Under **Settings → Privacy**, in the policy guide, PubliLeaf suggests a text about book files, reading settings, the download consent, preorders, messages about books and account deletion. The site owner decides what of it applies; it is no legal advice.
- The consent to a download before the withdrawal period ends is kept with the order as proof, with its text and time (orders from before 1.3.0: without the text, and with the time only from the classic checkout). It is part of WooCommerce's export of a buyer's personal data. Anonymising an order keeps it.
- Where a product marks copies, the order holds a random code that is written into the buyer's EPUB and comic files. It names no person. Where a product is also set to show the buyer's name, the billing name is drawn or written on the owner page of the copy (never in hidden notes); it is not stored anywhere else by PubliLeaf, and the buyer is told on the product page, in the cart and at checkout. The code is part of the same export and stays with the order, also when it is anonymised. Only people who may see orders can look up which order a code belongs to.
- PubliLeaf emails the accounts involved when a book is saved for approval, goes online or is sent back. The emails hold the book title, names of the people involved and, when a book is sent back, the reason, and leave through the website's own email. The last reason is kept with the book until it is saved for approval again or published.
- The history of a book notes the number of the account, the time and what was done, for a file also the first 12 characters of its fingerprint, at most 100 entries, and goes with the book. For the 200 books deleted last one note each stays in the database, also when the plugin is removed: the name and number of the book, the time and the number of the account. PubliLeaf has no button to remove such a note. A network that deletes an account from a website where PubliLeaf is not active makes no note. Names of accounts are not stored, so a deleted account appears as “Deleted account”. Reasons for sending a book back are not part of it.
- Deleting an account keeps its books, their private files and what was published, also when WordPress is told to delete the account's content. If the content is given to another account, the books go with it. In a WordPress network, deleting an account from the whole network deletes its book entries on every website the account still belongs to; the private files stay on the server, and buyers of such a book can no longer download it. Books of an account that was removed from a website earlier stay.

## Readers who ask for a message about a book

- Only if the site owner offers **Notify me** for a book. The legal basis is the consent of the reader, who is told before giving it that it can be withdrawn at any time. Without the address the message could not be sent.
- Stored in a table of its own (`publileaf_reservations`): email address, book, language, the text the reader agreed to, and the times of the request, the confirmation and the message.
- An address that is not confirmed is deleted after 7 days, a confirmed one 30 days after the message and in any case after 24 months. Readers can delete it at once through the link in every email. Deleting the book deletes its addresses. WordPress' tools for personal data export and erase them.
- Against abuse, a second table (`publileaf_limits`) counts how often the form is sent, under a keyed checksum of the visitor's and the reader's address. A counter runs for a day at most and is removed by the next daily clean-up, so after about two days at the latest while the scheduled tasks of WordPress run. The legal basis is the legitimate interest in preventing abuse.
- **While PubliLeaf is deactivated or after it was removed, nothing is deleted on time, and the WordPress tools do not find these addresses.** Before you remove PubliLeaf for good, or delete a website of a network, drop both tables. They carry the table prefix of the website.

## Links to review copies and gifts

- Stored in a table of its own (`publileaf_copy_links`) once the first link was made: the book, the kind, the owner's own note, a checksum of the link, a random code, the number of downloads of each file, and the times. No address of the recipient and no visitor address. The note can name a person if the owner writes a name into it.
- The entry stays until the owner deletes it, because the code in a copy leads back to the link only through it. Deleting the book deletes its links. Removing PubliLeaf keeps the table; the links do not work without PubliLeaf.
- EPUB and comic files carry the code and no name.

## Preorders

- The order keeps the text the buyer agreed to with its time, and for each preordered book the promised day and the time of delivery. If the download consent is switched on and the buyer gave it before the first download, its text and time are kept too. Both texts are part of WooCommerce's export of a buyer's personal data.
- The email on the day the book comes out goes to the billing address and leaves through the website's own email.

## Deletion and logs (S07 review)

Reviewed on 2026-12-22 against the plugin code.

**Deleting a book** removes the draft and its details, its private folder (originals of every edition, samples, covers, marked images), its public approvals and an unsold shop product made for it. It is permanent and needs a confirmation. A book with an order or a download permission is kept; it can be taken offline.

**What remains:** a note with the name of the book, the time and the account that deleted it, backups of the website until they are removed, copies already held in visitors' or proxies' caches, pages and templates that named the book (they show nothing), and old cancelled orders and abandoned checkouts with the product name.

**Deactivating or uninstalling** PubliLeaf keeps drafts, the notes of deleted books and private files, and the addresses of readers who asked for a message (see above).

**Logs:** apart from the history of a book and the notes of deleted books, PubliLeaf writes no log of its own. When the database refuses a query, WordPress writes this query to the PHP log. PubliLeaf switches that off where a query holds the address of a reader who asked for a message, or the note on a link to a review copy or gift. The WooCommerce log gets two kinds of entries, with the source `publileaf`: when delivering a preorder ends with an error, the ID of the order and the text of the error, and when a delivery run was stopped at an order, only its ID. A missing file is not logged, only reported by email. The error text can come from WooCommerce, the database or another plugin, so it may name file paths or other details. WooCommerce deletes old entries by itself after the time set under **WooCommerce → Status → Logs**. Error messages shown to users carry no file paths, file contents or buyer data. The `wp publileaf` commands print their result to the terminal of the person running them; the inspection commands include titles and author names from the inspected file. Web server logs, kept by the host, contain page addresses with book numbers, and the links to review copies, gifts, confirmation and unsubscribing as they were opened. Keep these logs only as long as you need them. Taking a book off the website does not end links to its copies; end them under **Review copies and gifts**.
