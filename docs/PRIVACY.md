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

- Under **Settings → Privacy**, in the policy guide, PubliLeaf suggests a text about book files, reading settings, the download consent and account deletion. The site owner decides what of it applies; it is no legal advice.
- The consent to an immediate download is part of WooCommerce's export of a buyer's personal data, with the time where the classic checkout stored one. Anonymising an order keeps it.
- Where a product marks copies, the order holds a random code that is written into the buyer's EPUB and comic files. It names no person. Where a product is also set to show the buyer's name, the billing name is drawn or written on the owner page of the copy (never in hidden notes); it is not stored anywhere else by PubliLeaf, and the buyer is told on the product page, in the cart and at checkout. The code is part of the same export and stays with the order, also when it is anonymised. Only people who may see orders can look up which order a code belongs to.
- PubliLeaf emails the accounts involved when a book is saved for approval, goes online or is sent back. The emails hold the book title, names of the people involved and, when a book is sent back, the reason, and leave through the website's own email. The last reason is kept with the book until it is saved for approval again or published.
- Deleting an account keeps its books, their private files and what was published, also when WordPress is told to delete the account's content. If the content is given to another account, the books go with it. In a WordPress network, deleting an account from the whole network deletes its book entries on every website the account still belongs to; the private files stay on the server, and buyers of such a book can no longer download it. Books of an account that was removed from a website earlier stay.

## Deletion and logs (S07 review)

Reviewed on 2026-12-22 against the plugin code.

**Deleting a book** removes the draft and its details, its private folder (originals of every edition, samples, covers, marked images), its public approvals and an unsold shop product made for it. It is permanent and needs a confirmation. A book with an order or a download permission is kept; it can be taken offline.

**What remains:** backups of the website until they are removed, copies already held in visitors' or proxies' caches, pages and templates that named the book (they show nothing), and old cancelled orders and abandoned checkouts with the product name.

**Deactivating or uninstalling** PubliLeaf keeps drafts and private files.

**Logs:** PubliLeaf writes no log of its own and passes nothing to the PHP or WooCommerce log. Error messages shown to users carry no file paths, file contents or buyer data. The `wp publileaf` commands print their result to the terminal of the person running them; the inspection commands include titles and author names from the inspected file. Web server logs, kept by the host, contain page addresses with book numbers.
