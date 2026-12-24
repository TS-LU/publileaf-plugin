# Optional WooCommerce integration

## Boundary

WooCommerce is an optional dependency used for sales only. Native catalogue and samples work without it. Disable commerce UI gracefully if WooCommerce is unavailable or incompatible. No alternate checkout, card storage, payment integration, order table or tax engine in PubliLeaf.

Use WooCommerce product APIs and CRUD. A newly generated product is Simple, virtual and downloadable, in draft. Link to the public book listing and reader through supported hooks/blocks. Existing linked products are updated only on explicit approval; do not overwrite unrelated merchant-managed fields. Check permissions and capabilities for creation, editing and publication. Use store settings for price/currency/tax status, gateways, download limits/expiry and order status. Never assume tax or legal compliance; provide merchant setup guidance and suggest testing the store.

## Pilot workflow

The pilot adapter requires WooCommerce 11.4.1 or later. The book draft shows the sales section to users who can manage WooCommerce, edit products and access that draft. After approving the public catalogue entry, create the product draft (with its download limits and the optional copy mark), set its price in the native WooCommerce editor, then publish and link it from PubliLeaf. The assistant's optional fifth step does the same in one form: it creates or updates the same product, sets its regular price and, on **Put on sale**, publishes and links it. The price accepts a comma or a point before the decimals and refuses thousands separators, so that 1.250 is never guessed. The catalogue displays the native price and a shop link for the linked, available product.

The store must use **Force Downloads** and enable **Approved download directories** with a rule covering the verified private storage directory. PubliLeaf checks these prerequisites and leaves the WooCommerce settings as configured by the store operator. The file is the original edition stored outside the web root. An approved buyer uses WooCommerce's order and account download links. PubliLeaf verifies the path, file checksum and download ID before the native HTTP response. Existing valid purchases keep using Force Downloads for PubliLeaf products if the shop's global download method changes. New sales wait until the required method is restored. See the [WooCommerce download settings](https://woocommerce.com/document/digital-downloadable-product-handling/) and [approved directories](https://woocommerce.com/document/approved-download-directories/).

Each product includes the current immutable edition and optionally one previously imported version of each other format (EPUB, PDF or CBZ). Select additional files by date and fingerprint before creating the product draft. The catalogue and initial product summary identify the included formats. A purchase grants a native WooCommerce download permission for each selected file. Repeating the selection returns the existing product even if the primary format changed. Changing any included version creates a separate product and needs explicit publication and linking. Earlier purchases, including products created with an older PubliLeaf version, retain their original file IDs and bytes.

The automated integration suite uses WooCommerce 11.4.1 on a disposable shop. It submits guest orders through the Block Checkout Store API and the classic shortcode checkout endpoint with HPOS disabled and enabled. A synthetic offline payment verifies that downloads are denied while unpaid and that each granted file matches its source edition byte for byte after payment. PubliLeaf declares these two features, High-Performance Order Storage and the cart and checkout blocks, as compatible. The suite also checks the download links in the order email, the account download history, repeated order events and the catalogue with WooCommerce deactivated and reactivated. A separate check, `bash tests/browser/shop.sh <disposable site> <plugin zip> <WooCommerce zip>`, buys in Chrome through both checkouts with HPOS off and on, with the download consent switched on. It reads the order mail from a local Mailpit container and downloads from the account page. It needs Docker, Node with the `playwright` package and Chromium. It does not run on pull requests; the **Browser checks** workflow runs it with the other browser checks (`tests/browser/run.sh`), started by hand before a release or by a version tag. The same run switches on WooCommerce's order withdrawal form and submits a request for each order. WooCommerce 11.4.1 takes the request even when the buyer consented to the immediate download, mails buyer and shop and notes it on the order, but changes no download permission: the merchant decides, and a refund ends the access. Whether a consented order can still be withdrawn is a legal question for the shop. Verification against further WooCommerce releases remains planned.

## Delivery

Use WooCommerce-supported protected file delivery / download permissions, with an approved storage configuration that does not expose a directly downloadable master. Test on Apache and Nginx (including common managed panels and reverse proxies), with protected storage chosen and verified by a maintainer. A failed storage check blocks commerce for that edition. Do not use public Media Library URLs for original books. Guide store owner to the WooCommerce download handling settings. Test anonymous access denial, paid eligible download, pending/unpaid order denial, cancelled/refunded order behavior, order email link, expiry/limits and account page. Respect existing WooCommerce policy and merchant choices.

Maintain edition-to-file mapping including explicit format variants (EPUB/PDF/CBZ); do not mutate a previous purchasable version silently. Document whether buyers retain old files or receive new editions, and provide explicit migration policy per product. Preserve prior published asset until the applicable access policy and retention allow removal. Repeat processing and order events are idempotent. Verify HPOS enabled/disabled and block/shortcode cart/checkout compatibility; declare compatibility only after tests pass against the documented matrix.

## Download limits and copy mark

Neither encrypts the file or prevents copying. Both are set in the sales section of a book, when the product is created and later with **Save download settings** on a product.

**Limits.** A new book product allows 5 downloads per bought file for 365 days; 0 means no limit. They are WooCommerce's own product fields, so WooCommerce applies them when it grants access after payment: a change counts for orders paid afterwards. WooCommerce's order action **Regenerate download permissions** gives an order the product's current limits, and an order paid before this feature existed also the current mark setting. Products created before these fields existed stay without a limit until saved.

**Copy mark** (off unless ticked). When an order is paid, PubliLeaf settles for each book product in it whether its copies are marked, and gives an order with marked books a random code (`XXXX-XXXX-XXXX`, order meta `_publileaf_copy_code`; the decision is in `_publileaf_copy_products`). Switching the mark on or off later does not change orders whose decision is noted.

A marked EPUB or comic is made at each download from the stored file, which is never changed. The same order gets the same bytes again while the website's language and software stay the same, so an interrupted download can continue. The temporary copy lies in the private folder of the book and is removed when the request ends; if PHP is stopped before that, it is removed the next time someone works on the book, once it is a day old. Making the next copy of the same book also removes leftovers older than an hour. At most four copies of one bought file are on their way at once: a further request waits up to ten seconds and then gets the error page. Downloads of different buyers each hold their own copy, so the private folder needs free space for them.

**Requests sent together.** For marked and unmarked files of a book product alike, one request at a time checks and counts the limit; the next one does not wait for the transfer of the first.

WooCommerce does not count a request for a part of a file (a `Range` request) against a used up limit, so that an interrupted download can finish. Such a request can ask for the whole file, so the limit discourages repeated downloads but does not strictly prevent them.

| Format | Visible | In the file data |
|---|---|---|
| EPUB | A page at the end of the reading order with the code | `dc:identifier` `urn:publileaf:copy:CODE`, a comment in every text file and in the archive |
| CBZ | A picture with the code after the last page | The archive comment (a JSON comment keeps its fields) and a note behind the picture data of the pages, up to 32 MiB of pages |
| PDF | none | none: delivered unmarked |

**Name of the buyer** (a second box, off unless ticked, only together with the mark): the owner page also shows the billing name of the order, up to 60 characters. Only an order made through the shop's cart while the box was ticked gets the name; orders made by hand never do. That is personal data inside every copy: name it in the shop's privacy policy. Buyers are told on the product page and, because a shop link can skip that page, in cart and checkout. An anonymised order gets the page without a name.

No address, email address or order number is written into a file, and no name unless that box is ticked. The code is shown on the order screen, repeated in order emails, found by the order search (with high-performance order storage also through the choice **Copy code**, which is needed when the shop's full text index for orders is on) and part of the export of a buyer's personal data; the product page tells buyers before they order. Anyone who is willing to edit the file can remove the mark: the pages of a comic and the pictures of a fixed layout EPUB carry no visible mark.

If a copy cannot be made, the buyer gets an error page (HTTP 503) and no file, never the unmarked one, and the order gets a note once. Making a copy takes reading and writing the whole file for each download request; none is made for one that WooCommerce refuses as expired, used up, not paid or, where the shop requires it, not logged in. Downloads that the shop grants by hand on an order screen are not marked.

## Consent to the immediate download

**Settings → General → PubliLeaf download consent** is off by default. When on, a cart with a PubliLeaf product shows a required checkbox in the classic and the Block checkout. Carts without one stay unchanged. The classic checkout stores the time of consent in the order meta `_publileaf_digital_consent`; the Block checkout stores the WooCommerce field `publileaf/digital-consent`. Order emails that list order details repeat the consent, and the order screen shows it.

PubliLeaf does not provide a withdrawal form. WooCommerce 11.1 and later has an optional [order withdrawal feature](https://woocommerce.com/document/customer-order-withdrawal/) that records requests; it does not check eligibility or know about this consent, so the merchant compares the two. It adds no link by itself. The shop suite runs both checkouts with the consent and the withdrawal feature enabled.

Not covered: orders paid through the pay-for-order page, such as orders the merchant created by hand. The wording and the legal effect are the responsibility of the merchant and have not had a legal review.

## Future scope

An adapter interface permits other checkout plugins, but WooCommerce is first. Marking of PDF copies would need its own format-specific capability and acceptance gate; follow PROTECTION.md; no added personal identifiers by default, clear privacy notice, no cloud, no claims of irrevocable protection. Never block a legitimate order with optional post-purchase processing unless the merchant has an explicit supported policy and recovery path.

## What is kept

Every edition a draft has ever selected stays in private storage, so earlier purchases keep delivering exactly the files that were sold. PubliLeaf removes no edition on its own, also not when a new one replaces it, when a product is withdrawn or when the plugin is uninstalled.

Deleting a book under **My books** removes all its files. It is refused while the shop shows that the book was bought or may still be paid; an order that was cancelled or abandoned at checkout more than a week ago, without download access, does not count.

A single older edition can only be removed by hand on the server. Do that only when all of this is true: no product delivers the file any more, no order for such a product is still open (for example an unpaid bank transfer) or grants access to it, and it is not the edition the draft currently uses. Otherwise buyers get an error instead of their file, and a product that includes it can no longer be bought.

Working files that a stopped request left behind in a book's folder are removed after a day, the next time that book is saved or published. A file left from the very first upload of a new book stays in the storage root until someone removes it.
