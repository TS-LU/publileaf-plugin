# PubliLeaf manual for administrators

Approve books, place them on pages and sell them. Applies to version `1.5.0`. Setup is described in the [installation guide](INSTALLATION.md).

## Set up PubliLeaf

Open **PubliLeaf → Setup** (administrators only). It says for each topic whether it is **Ready**, **Needs attention**, **Optional** or **Not checked**:

| Topic | What it tells you |
|---|---|
| Private storage | Whether your original files are stored privately. If not, it lists the steps with lines to copy and marks finished steps as **Done** |
| Server requirements | Missing PHP features and the largest file you can upload |
| PDF books | Whether this server prepares PDF pages itself or the author's browser does |
| Selling books | The WooCommerce download settings a sale depends on, with links to them |

No access to your server? Copy the text under **No access to your server?** and send it to your hosting provider. After a change, click **Check again**. PubliLeaf creates no folder and changes no server setting itself.

When you open **Setup**, PubliLeaf also puts a test file into the private folder and asks your website for it. If it can be opened, a warning names the address and no new book files are accepted until a later complete check no longer finds it, or, where PubliLeaf cannot decide that itself, an administrator confirms with **I have checked it** after checking the folder. PubliLeaf also tries the folder before the first upload at a new place. The all-clear needs a server that also hands out an ordinary public WordPress file; if yours does not, the check ends without a result. On a slow host that can happen too. It cannot try other domains, aliases or redirects, so your own check stays necessary.

Until storage is ready, the book list shows a hint with **Set up now**. You can hide it. Authors are asked to contact the person who manages the website. The Plugins screen also links to **Setup**. All details: [installation guide](INSTALLATION.md#3-set-up-private-storage).

If something does not work, **Setup** offers **Download support report** at the end of the page: versions and check results only, no book text, titles, passwords, buyer data or folder names. You decide whom to give it to.

## Approve books

There are three **independent** approvals. None implies another.

| Approval | What becomes public |
|---|---|
| Catalogue entry | Title, author credit, summary and optional book details |
| Cover | Only the cover image |
| Reading sample | Exactly the checked excerpt |

You get an email when an author saves a book for approval, and **PubliLeaf** shows above your books how many wait for your approval, and each of these books says who submitted it. A draft of another account that was not submitted for approval says whose it is; **Change** opens its details. Open a book with **Check**, or with **Change** if it is already online. **Change** opens the view you used last, the steps or the one-page editor; **Check** always opens the steps. The step “Publish” shows what readers will see. Tick what may become public and click **Publish now** (**Save changes** for a book that is online):

1. **Show the book page:** title, author credit, summary.
2. **Show the cover:** open the line below it to enter a short image description. A cover is only offered if the file contains one. To use another page as the cover of a comic or PDF, approve that page under **More settings**; publishing again keeps it.
3. **Allow the reading sample:** read it first with **Read the sample**.

The one-page editor (**More settings**) has a separate button for each approval. It sends no emails and a book approved only there keeps waiting; publish in the steps to answer the author.

**Not ready yet?** Open **Not ready yet? Send it back** below the ticks, write what should be changed and click **Send back**. The author gets your text by email and sees it with the book. Nothing is published, and what was online stays online.

Emails leave through your website like all WordPress emails. If none arrive, check how the website sends email.

Before each approval, make sure the rights to text and images are cleared.

### Let an author publish

You can allow a trusted author to approve and withdraw their **own** books, including the optional details and shop links. Give the account the capability `publileaf_publish_books`, with a role editor or with WP-CLI:

```
wp user add-cap <login> publileaf_publish_books
```

`wp user remove-cap <login> publileaf_publish_books` takes it back. The author still sees and changes only their own books. What is already public stays public until it is withdrawn.

### Book details

The ISBN is asked for in the publishing assistant with title and author, one per book. It can also be entered under **More settings → Public catalogue entry**, where you add series and volume, language and categories as well; then click **Approve catalogue entry**. All are optional. A volume number (1 to 9999) needs a series. Separate up to 8 categories with commas, each at most 60 characters. If the ISBN check digit, the volume number, the categories or a shop link are wrong, nothing is saved. The details appear on the book page and in the detail view. Approving again through the assistant keeps them.

In the same place you can enter up to six shops that sell the book, each with a name and a web address starting with `http://` or `https://`. Without a name, the host name is shown. Readers find them on the book page and on single book blocks, so you can sell without WooCommerce.

### Withdraw and change

- **Withdraw cover or sample:** in the step “Publish”, remove its tick and click **Save changes**. The one-page editor (**More settings**) has **Withdraw public cover** and **Withdraw public sample** as well.
- **Withdraw the catalogue entry:** in the step “Publish”, remove the tick at **Show the book page** and click **Save changes**, or use **Withdraw catalogue entry** under **More settings**.

Copies already stored by visitors cannot be recalled. If you use a cache, clear it. If private storage is not available, only the one-page editor can withdraw.

**Page caches:** PubliLeaf asks page caches not to store book pages and pages with its shortcodes or blocks. This does not cover books shown through widgets, synced patterns or theme templates, or overview pages, and it was not tested with a real cache plugin or CDN. Clear the cache after withdrawing or changing a book, and check the result while logged out.

After a new edition, the old approvals stay visible until you approve again. The shop also notes which file you had when you approved the catalogue entry, and the screens where you confirm it again say when the file has changed since then, or that there is no such note.

## Archive, take offline or delete

**Archive**, behind the **⋯** button of a book in **My books**, puts away a book that readers cannot see, without deleting anything. **Take offline**, offered when a book cannot be deleted, removes it from the website and from sale. That also ends its preorders; orders that are already paid stay, and their buyers still get the book on its day if the product has its file. If it has none yet, either show the book page again and put the file into the product, which stays off sale, or refund these orders in WooCommerce. Orders for a preorder that are not paid yet cannot be paid any more.

**Signing in:** whoever may approve books can put them online, so protect these accounts with a second step at sign-in, for example with the plugin Two Factor. **PubliLeaf → Setup** names accounts without one when that plugin is active.

**Storage per account:** the book files of one account may take 5 GB, earlier files of a book included; only deleting the book frees their space. On a WordPress network the limit counts for each website by itself. Change this under **Settings → General → PubliLeaf storage per account**; 0 means no limit. Accounts that may edit every book have none. PubliLeaf also refuses a file that would leave less than 256 MB free on the disk, where the host tells how much is free.

**History**, near the end of the one-page editor, shows who put a book online, took it offline, sent it back, archived it or chose another file, and when. **Deleted books**, at the end of **My books**, names the last 50 deleted books; it is shown to accounts that may edit every book.

Deleting a book needs access to the book, the publishing right if it is online, and shop rights if a shop product belongs to it. A product that is on sale has to be taken off sale first, and deletion is possible one hour later, so that a payment already under way keeps its download. An unsold PubliLeaf product is then deleted with the book. Any order, also a failed one, and any download permission protects the book; only cancelled orders and abandoned checkouts older than a week do not. Test orders count until you delete them in WooCommerce. A product you created yourself that delivers a file of the book blocks the deletion until you remove the file from it.

If your private folder already held books before this version, PubliLeaf removes no book files until someone who manages the website has confirmed under **PubliLeaf → Setup** that no other website, such as a test copy, uses the folder. See [After an update](#after-an-update-confirm-the-folder).

## Place books on pages

### With blocks

In the block editor, insert one of these blocks:

- **PubliLeaf Book:** one book
- **PubliLeaf Catalogue:** all approved books, 12 per page
- **PubliLeaf Reading Sample:** a link or an embedded reader
- **PubliLeaf Embed Template:** a saved template

For book and reading sample blocks you search the book by title; only approved titles are listed. For book, catalogue and sample blocks, set layout and style in the block settings. In the template block you only choose an active template; change its settings under **Embed templates**.

### With shortcodes

After publishing, **show it on a page** leads to the shortcodes with the number (`id`) filled in. The shortcode of a single book also stands under **More settings**, below **Public catalogue entry**.

```text
[publileaf_book id="42"]
[publileaf_catalogue]
[publileaf_cover id="42"]
[publileaf_sample id="42"]
```

All options: [Plugin reference](PLUGIN.md#shortcodes).

If nothing appears, the matching approval is missing.

### Book pages

Every approved book also has its own page, without any setup, in the spacing and title style of the theme’s pages. With the **Website style**, books appear as cards and the sample and shop links as buttons, built from the colors of the theme. Open it with **View the book on the website** after publishing, or under **Public catalogue entry**. Catalogue and book cards link to it. Withdrawing the catalogue entry removes the page.

### Templates for several pages

Under **PubliLeaf → Embed templates**:

1. Choose the type (book, catalogue or reading sample), name, book, layout and style.
2. **Save template draft** and check the preview.
3. **Activate saved draft**.
4. Copy the shortcode `[publileaf_snippet id="…"]` or use the **PubliLeaf Embed Template** block.

Later changes apply only after activating again, and then on **all** pages using the template. **Archive template** hides it everywhere. **Duplicate as draft** creates a copy.

### What visitors can do

**On a phone** the book grid of the catalogue shows two books side by side, unless the page asks for one column.

**Search the catalogue.** As soon as more than one book is approved, the catalogue has a search field, filters for language, series and category (each only if a book has it) and sorting by newest, title or series and volume. The search looks at the approved public fields: title, author, summary, series, categories and ISBN. It covers the 2,000 newest entries. The shortcode `[publileaf_catalogue filters="no"]` hides the form; the block and embed templates always show it. Known limitation in this version: several catalogues on one page share the address values for search and pages. Next to a catalogue with `filters="no"`, **next page** below the unfiltered list loses the search of the other one. Use one catalogue per page where that matters.

Filters depend on the book details, so fill in language, series and categories where they help readers.

**Read samples.** **Read the sample** opens the reader over the page; Escape, the close button, a click beside it and the browser’s Back button close it (Forward opens it again), and without JavaScript the link leads to the reader page. The reader uses the colors and fonts of the website; a reading color chosen by the reader wins. The full sample reader has text size or zoom, four color settings and an optional remembered place, all kept in the visitor's browser. The embedded reader inside a page has none of these.

## Tell readers when a book is out

Readers can leave their email address on the page of a book and get one message when it is out. This works without a shop and before the book has a file; only the catalogue entry has to be approved.

**Before you offer it for the first time**

- Read the text readers agree to under **Settings → General → PubliLeaf: text below “Notify me”**, and have it checked. Mention the form in your privacy policy.
- If your website is behind a proxy such as Cloudflare, check which visitor address reaches it, see the [installation guide](INSTALLATION.md#notify-me-behind-a-proxy).
- Make sure that your website can send email.

**Offer the form:** on the book, under **More settings → Message when the book is out**, tick **Offer “Notify me” on the book page**. Enter the day if you know it. The shortcode `[publileaf_notify id="42"]` puts the form on another page. The form hides itself once the book can be bought.

Every reader first gets an email with a link to confirm the address. Only confirmed addresses count.

**Send the message:** **PubliLeaf → Notifications** shows how many people wait for each book. Open a book, read the message and send it. Nothing is sent by itself, and a message that was sent cannot be taken back. Large numbers go out in portions. The form is switched off with the message.

**Who sees the addresses:** only administrators and accounts with the capability `publileaf_read_reservations`. Authors see the numbers. Use the addresses only for this message.

**How long they are kept:** unconfirmed addresses 7 days, confirmed ones 30 days after the message and 24 months at the most. Readers can delete theirs at any time through the link in every email, and you can with **Tools → Erase Personal Data**. While PubliLeaf is deactivated or after it was removed, nothing is deleted on time, see [Privacy](PRIVACY.md#readers-who-ask-for-a-message-about-a-book).

## Give away review copies and gifts

**PubliLeaf → Review copies and gifts** makes a link that gives one person a copy of a book, without a shop and also before the book is public.

1. Choose the book, then **Review copy** or **Gift**, and how long the link works: 7, 30 or 90 days.
2. If you like, add a note that helps you to find the link again. Only accounts that manage the book see it.
3. Choose **Make link** and copy it. **It is shown only this once.**
4. Send it yourself, to one person. Whoever has the link can download the book, 5 times for each file.

EPUB and comic files get a page that names them as a review copy or a gift, with a code. The same code stands in the list, so you can see which link a passed-on copy came from. PDF files are sent without a mark.

**End link** stops further downloads. Copies that were downloaded already stay with the person. Withdrawing or archiving the book does not end its links. Keep an entry as long as you want to know where a code came from; **Delete entry** removes it.

## Sell with WooCommerce

**Consent to the immediate download (optional):** under **Settings → General → PubliLeaf download consent** you can require buyers to agree that the download starts at once and that they lose their right of withdrawal when it does. It is off by default. Have the wording checked before you sell. Details: [Consent to the immediate download](COMMERCE.md#consent-to-the-immediate-download).

Requirements: see the [installation guide](INSTALLATION.md#7-selling-with-woocommerce-optional). The catalogue entry must be approved.

**In the assistant:** once a book is online, the assistant has a fifth step **Sell** for accounts that manage the shop. Type the price, open **Download limits and copy mark** if you want to change them, and choose **Put on sale**. **Save, not on sale yet** prepares the product as a draft. 0 makes the book free. The same step changes the price later. To take the book off sale, use **Open in WooCommerce** and set the product to draft. If you upload a new file for a book that is on sale, the step says so: put the new file on sale, then take the earlier product off sale.

**In the editor** the same is done in single steps:

1. On the book, go to **WooCommerce book sale**.
2. The current edition is included. If available, add one earlier file in each other format (for example the PDF next to the EPUB).
3. Choose **Downloads per bought book file** (5 unless changed) and **Days a download stays available** (365). 0 means no limit. Tick **Mark purchased copies individually (optional)** if each EPUB and comic a buyer downloads should carry a code of their order.
4. **Create WooCommerce draft**. If the request stops on the way, use the same button again: it completes that product instead of adding a second one. If a file was not there when you approved the catalogue entry, PubliLeaf says so: check it and approve the entry again, or tick **Sell it although a file was not checked.** A new product draft with a file that nobody checked stays a draft, also when you publish it in WooCommerce. A product that no longer matches the book file it was made for stays a draft too: move it to the trash and make a new one.
5. **Edit price and download settings in WooCommerce** to set the price, and save.
6. Back in PubliLeaf: **Publish and link WooCommerce product**.

**Save download settings** on a product changes its limits and its mark later. This counts for orders paid from then on; earlier orders keep what they got.

The catalogue then shows formats, price and **View in shop**.

**Sell a new edition:** create a new product and link it. Earlier purchases keep their files. Do not delete files in private storage while downloads are still owed.

**Copy mark:** a marked EPUB or comic has one extra page at the end with the code and carries it in the file data. It names nobody unless you also tick the box for the buyer's name, which you then have to mention in your privacy policy. The order screen shows the code, and the order search finds the order by it, so a passed-on copy can be traced to its order. PDF files are delivered unmarked. The mark discourages passing a book on but can be removed by someone who edits the file. Without the mark, the original file is delivered. Details: [Download limits and copy mark](COMMERCE.md#download-limits-and-copy-mark).

**A buyer from before the update cannot download:** whoever has access to the server can list and record the missed sale, see the [installation guide](INSTALLATION.md#a-buyer-cannot-download-a-book-bought-before-the-update).

**Forwarded download links:** switch on **WooCommerce → Settings → Products → Downloadable products → Downloads require login**, so that a link only works for a signed-in buyer. It is off by default. Buyers then need an account.

**Products must come from PubliLeaf.** A book file is sold and delivered only through a product that PubliLeaf created for that book, or a copy of it made in the shop. A product set up or imported by hand that names a book file in the private folder cannot be bought; delete it and create it again with PubliLeaf. A product you already sell with files of its own keeps delivering them, see [Take over products you already sell](#take-over-products-you-already-sell). WordPress exports contain neither books nor embed templates, so move a site with a database and file backup.

**Good to know:**

- Buyers see on their order, in their account and in the email how to get the book onto their device.
- Before you deactivate PubliLeaf, take the book products offline (the plugins screen says when some are still on sale or preorders are open) and remove the folder approval in WooCommerce, see [Remove](INSTALLATION.md#remove). While PubliLeaf is off, a book that is still on sale is sold without its checks and delivered without a copy mark.
- After going back to an earlier version and updating again, run `wp publileaf record-sale --list` to find book products that may not sell.
- The product and order screens of WooCommerce show the path or name of a book file to shop managers.
- New products show round brackets where a book's title or summary has square ones. Products created earlier keep their texts.

### Sell a book in several languages

One shop product with one variation per language. This needs the right to manage the shop.

1. Open the book in **My books** and go to **Variants of this book**. Choose its language and save it.
2. Add the other languages: **Add variant** makes a new book for a language, **Add as variant** takes a book you have already. Upload the file, approve the catalogue entry and set the sample of each variant as for any book.
3. Under **Shop product with variations**, choose your product and **Use and connect**, or **Create a new product**. PubliLeaf connects each variant to the variation in its language where that is clear, and tells you where it is not. Then choose the variation yourself, or **Create variation** with a price.
4. Put each variant on sale on its own book, as described above. Until then its variation cannot be bought.

When you upload a corrected file and put it on sale, PubliLeaf makes a new variation and switches the earlier one off. Who bought it keeps the download. Leave a replaced variation switched off: switched on again by hand, the shop offers two files of one language. A SKU or GTIN you enter for the new variation before it goes on sale stays; otherwise it takes the one of the variation before.

A product that you sold already stays valid for its buyers when it gets variations. With LinguaCart, convert it there into editions; this needs a LinguaCart version newer than 0.1.0. LinguaCart does not turn editions back into one product once one of them was ordered. Without an order it does: a product that had no file when it was converted then waits for its file again, and the price from before the conversion applies.

### Format and language

The product may have more attributes than the language, for example **Format** with E-Book and Print. PubliLeaf connects the variations that are **Virtual**; printed ones stay yours. Create such variations in WooCommerce and then **Use and connect** the product: **Create variation** works only where the language is the one thing they differ in. A variation needs a price and must be enabled, or the shop hides it. One e-book variation delivers all the files of its book, EPUB and PDF together. A converted or new variation that should sell a file must be ticked **Virtual** and have no files of its own.

To show a printed edition before it is out, tick **Not published yet** in the variation (or under **General** of a simple product) and enter the day if you know it. It works only for products that are neither virtual nor downloadable. It is not a preorder: nobody can buy it until the day, or until you remove the tick.

### Prepare a product before the book is finished

You can set up the shop product while you still work on the book:

1. On the book, under **More settings**, go to **Product before the book is finished**, enter the price and choose **Create product without a file**. Picture, texts and categories are set in WooCommerce. Nobody can buy the product as long as it has no file, also when it is published.
2. Later upload the book file and approve the catalogue entry.
3. Choose **Put the file into the product**, or put the book on sale in the assistant, which uses the waiting product. This works once. Afterwards the files of the product cannot be changed.

If the shop already has a product for the book and that product has no file, connect it with the book and choose **Take over product**. Name, price, categories and address stay. If the product was ordered before, PubliLeaf asks first, because orders that are already paid do not get the book by themselves. **Give product back** undoes this as long as the product has no file.

**Before you deactivate PubliLeaf**, deliver, refund or cancel open preorders, also those not paid yet, and give back the taken-over products that still have no file. While it is deactivated, whoever pays for a preorder can download the file at once. When PubliLeaf is active again, it finds these orders within about an hour and delivers them on their day. Orders placed while it was deactivated are not found. Check them yourself in WooCommerce.

### Preorders

With a preorder, buyers pay at once and get the book by themselves on the day it comes out. Preorders are off until you set them up.

**Set up once**, under **PubliLeaf → Preorders**:

1. Publish your terms and conditions and choose the page under **WooCommerce → Settings → Advanced**.
2. Enter the **Text of the box buyers have to tick** and, if you like, a sentence that stands below the price and the day, for example how a preorder can be cancelled. Have both checked for your shop. PubliLeaf does not decide whether they meet your legal duties.
3. Choose **Only people who manage this shop, for a test**, set your payment provider to its test mode, and order a book yourself. Then choose **Everybody**. Everybody who manages the shop can change this switch. Which books are offered, and for which day, is up to those who may also publish books.

**For each book:**

1. The book needs an approved catalogue entry and a published product of PubliLeaf with a price. The file can follow later, see above.
2. Under **PubliLeaf → Preorders**, tick the books, enter the day and choose **Set day**. The same day is used by the form **Notify me**.
3. Tick them again and choose **Offer ticked books for preorder**. The column **Preorder** says for each book whether it can be preordered or what is missing.

**Several copies and books:** one order can hold several preordered books and language editions, each with its own quantity (from 1.6.0). To sell only one copy of a book per order, tick **Sold individually** in its product.

**Mixed orders:** buyers can order preordered books together with other items (from 1.6.0). Files that are available open after payment, preordered books on their day. The order stays in “processing” until the last preordered book is delivered. If you refund a preordered book before its day, it no longer holds the order up. When nothing else does, the order is completed and WooCommerce sends its usual email (from 1.6.1).

**Until the day** the book page and the shop show the day, and the download stays locked, also when the file is there already or somebody completes the order by hand. **Paid and waiting** shows how many orders wait for each book.

**On the day** PubliLeaf opens the download within about an hour, sends each buyer an email with the link and completes the order once all its books are out. An email that cannot be sent is tried again for about two days; then you get a list of these orders. An order with cash on delivery stays on hold until you mark it as paid. Put the file into the product before that day. If it is missing, the administration address of the website gets one email, and the books are delivered as soon as the file is there. If the book has its file, but the website was moved, the email says so; then [relink the downloads](INSTALLATION.md#restore-or-move).

**If something changes:**

- **The day moves:** set the new day. Orders that are already paid show it too and are delivered on it, but it does not change what you promised these buyers. PubliLeaf does not write to them. If the book comes out later, tell them the new day and that they can cancel and get their money back.
- **You take no more preorders:** a published book that has its file is then on normal sale at once, and its preorders are delivered. If it should wait for its day, first set its product to draft in WooCommerce, or take the book offline.
- **You withdraw the catalogue entry, archive the book or take it offline:** nobody can preorder it any more. Whoever paid still gets it on its day, so refund these orders if the book does not come out.
- **You want to delete the product:** WooCommerce does not let you as long as an order waits for it. If the product is gone all the same, **PubliLeaf → Preorders** lists its orders.
- **Somebody cancels:** cancel or refund the order in WooCommerce. A refunded book is not delivered.

You find the email under **WooCommerce → Settings → Emails → Preordered book is out (PubliLeaf)**. Leave it switched on: it is written for buyers without an account. If you switch it off, WooCommerce’s email about the completed order goes out instead (from 1.6.2), but only once the whole order is completed.

Preorders need the scheduled tasks of WordPress. If your website has few visitors, ask your host to call `wp-cron.php` regularly. The express buttons of payment providers do not offer them. Details: [Preorders](COMMERCE.md#preorders).

### Take over products you already sell

**PubliLeaf → Import from shop** lists the shop products that have no book yet. It is shown to accounts that may manage the shop and add books. Tick the products that are books and select **Import the ticked products**.

- Each becomes a private draft with the title, the description and the ISBN of the product. Add the author yourself.
- EPUB, CBZ and PDF sale files that lie in the uploads folder of this website are copied into the private folder, so that you can make a reading sample. Files elsewhere are named after the import; upload them in the book if you need them.
- If the book file has no cover, the product picture is offered as cover. Approve it like any cover.
- If exactly one of your books has the same title, the product is connected with it and no new book is made.

Nothing is imported while PubliLeaf takes no new files, and an import that was cut off is completed when you run it again. Connecting a book whose page is already public needs the right to publish, because the price appears there at once.

The product itself does not change: price, sale files and orders stay as they are, and nothing becomes public until you approve it. An approved book page then shows the price of the published product and leads to it. PubliLeaf does not mark the copies sold through such a product and does not limit its downloads. **Disconnect product** on the book screen removes the link.

## Accounts and language

- New author: create a user with the role **PubliLeaf creator**.
- Public views in Luxembourgish: **Settings → General → Public PubliLeaf language**.

## After a move: check the folder

Before the first upload at a new place, PubliLeaf tries whether a web address opens the private folder. If one does, uploads are closed and the screen leads to the setup. If the check has no result, uploading works and a note asks you to check the folder yourself; confirm it on the setup screen once you have. After you set up a server from a disk image or change the web server configuration, open **PubliLeaf → Setup** and check the folder yourself.

## After an update: confirm the folder

The one-time confirmation is described under [Delete](#archive-take-offline-or-delete) and in the [installation guide](INSTALLATION.md#update). Uploads, samples, sales and downloads keep working without it.

What the checks on book files do not cover:

- Only someone who may publish books can put a book product on sale, also in WooCommerce itself and also again after it was a draft. For a shop manager without that right it stays a draft. A product already scheduled goes on sale as planned.
- Before you put a product back on sale in WooCommerce, or let another plugin publish products, open the book in PubliLeaf and check the file yourself.
- Some products that were sold with an earlier version are held back when you put them on sale again, until the file has been checked: open the book, check the file and approve the catalogue entry again.
- A damaged earlier edition can usually be repaired by uploading the same file again. Where that is refused, upload the book as a new edition.
- If the “another website” message keeps coming back, the website address or database host differs between requests; set fixed values (see the [installation guide](INSTALLATION.md#3-set-up-private-storage)).

## Regularly

- [Back up](INSTALLATION.md#back-up) the database, the private directory, the uploads and `wp-config.php`, and try a restore on a test site.
- After server changes, repeat the HTTP check and look at **PubliLeaf → Setup**.
- Do not report security problems publicly; see [SECURITY.md](../SECURITY.md).
