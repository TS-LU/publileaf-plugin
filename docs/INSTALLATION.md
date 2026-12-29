# PubliLeaf installation guide

For the person who runs the WordPress site. Applies to version `1.8.0`.

> Install PubliLeaf on a test site first and back up the database and files beforehand.

## 1. Requirements

| | Minimum |
|---|---|
| WordPress | 7.2 |
| PHP | 8.3 with the ZIP, DOM and GD (with FreeType) extensions, and the `chmod()` function available. Some hosting plans switch it off; uploads and approvals then fail. |
| Server access | You can edit `wp-config.php` and create a directory outside the web root. |
| Upload limit | As large as your largest book file; at most 128 MB is used. |

CI tests WordPress 7.2, PHP 8.3, MariaDB 10.11.14 and WooCommerce 11.4.1 on every change. On 2026-12-22 the main paths (private storage, reading samples, covers, sales and protected downloads) also passed on these combinations:

| Web server | PHP | Database |
|---|---|---|
| Apache | 8.3, 8.4, 8.5, 8.6 | MariaDB 10.11 |
| Nginx with PHP-FPM | 8.3 | MariaDB 10.11 |
| Caching Nginx reverse proxy in front of Apache | 8.3 | MariaDB 10.11 |
| Apache | 8.3 | MySQL 8.4 |

PDF processing was not part of these runs, and hosting plans differ. Still do the checks in sections 3 and 8. The workflow "Hosting checks", started by hand before a release, repeats the runs, with a WordPress network and a full disk as well; developers can use `tests/integration/hosts.sh`.

Optional:

- **PDF files:** nothing extra; the pages are prepared in the author's browser (with JavaScript). For the server to do it itself: a Linux server with Poppler (`pdfinfo`, `pdftoppm`), Bubblewrap (`/usr/bin/bwrap`), `/usr/bin/prlimit` and permission for PHP to start processes (`proc_open`). Many shared hosting plans do not allow this.
- **Sales:** WooCommerce 11.4.1 or newer.

## 2. Install the plugin

1. From the latest [release](https://github.com/TS-LU/publileaf-plugin/releases), download `publileaf-<version>.zip` and `SHA256SUMS`. Every version has this installable ZIP; the source archives GitHub adds to a release are not the plugin package.
2. Put both files in one folder.
3. Check the file:

   ```bash
   sha256sum -c SHA256SUMS
   ```

4. In WordPress: **Plugins → Add Plugin → Upload Plugin**, choose `publileaf-<version>.zip`, install and activate it.

In a multisite, activate PubliLeaf on each site separately.

You can also build the ZIP yourself with `bin/build.sh` (needs Bash, Info-ZIP, GNU gettext and WP-CLI 2.12.0).

## 3. Set up private storage

The original files of your books must never be reachable over the web. Without this step nobody can upload a book file.

**Without a command line:** open **PubliLeaf → Setup** and choose **Create the folder**. PubliLeaf creates the folder it names there, outside the website and readable only by the account that runs PHP, and tries it through the addresses of the website. Then confirm that neither this website nor another domain shows it. PubliLeaf cannot know which folders other domains on the same account serve, so look at that before you confirm. Websites that run under the same system account can read the folder. Include it in your backups, and in a container put it on a permanent volume. That is all; skip to the [upload limits](#upload-limits). The path is kept in the database (`publileaf_storage_folder`). If the host does not allow WordPress to create a folder there, or something else already lies there, PubliLeaf says so and changes nothing. Then use the steps below.

**Alternative in WordPress uploads:** choose **Protected folder in WordPress uploads** in the same form. This creates only `publileaf-storage` under `wp_upload_dir()`'s base directory, with `.htaccess` and `web.config` deny rules. This option stays disabled unless a complete HTTP protection check succeeds; an unreachable or inconclusive result does not suffice. Nginx and hosts that ignore those files need an equivalent deny rule from the hosting provider. Check every domain and cache that can serve uploads. In a network this uses the main site’s uploads root, matching the network-wide storage configuration; check protection for every site. The WordPress upload parent is created only on explicit selection in Setup. Existing files are never moved. Removing the guard files closes this storage option.

**With a command line**, or to choose the place yourself. These lines in `wp-config.php` always come before the folder that PubliLeaf created:

1. Create a dedicated directory outside WordPress, `wp-content`, the uploads folder and the web root. It must belong to the user that runs PHP, and every WordPress installation needs a folder of its own. The Setup screen suggests a name that differs for each installation. Replace path and user with your values:

   ```bash
   sudo install -d -m 0700 -o www-data -g www-data /var/lib/publileaf-private
   ```

2. Add the path to `wp-config.php`, above the line `/* That's all, stop editing! */`:

   ```php
   define( 'PUBLILEAF_PRIVATE_DIR', '/var/lib/publileaf-private' );
   ```

3. Open **PubliLeaf → Setup**. It lists these steps with your own paths. Under **Private storage** you should now see: “The folder is set up. One check remains that only you can make: no web address may open it.”
4. Check HTTP access yourself. Opening **Setup** already tries test files through the addresses of your website and warns if one can be opened, but it cannot try other domains, aliases or redirects. Review the web server configuration: no alias, second website or proxy may point to the directory or a folder above it. As a cross-check, put harmless test files into it and into a subfolder, named like book files (for example `test.epub`, `test.pdf` and `test.jpg`), open the likely addresses in a browser without logging in, and delete the files afterwards. A server may refuse one kind of file and hand out another.
5. Only when none of them can be retrieved, confirm it with a second line. The value must be the real path without symbolic links and without a trailing slash (`realpath`):

   ```php
   define( 'PUBLILEAF_VERIFIED_DIR', '/var/lib/publileaf-private' );
   ```

6. Under **Private storage** the setup page now shows **Ready**.

Repeat the check when the web server configuration changes. If your host restricts PHP paths (`open_basedir`), the directory must be allowed there.

### Upload limits

Set `upload_max_filesize` and `post_max_size` in PHP to at least the size of your largest book file. Check the web server limit too (`client_max_body_size` in nginx). For large books set both PHP values to 128M or more.

**Time and disk space for large books:** a PHP time limit of 30 seconds is enough for upload, sample and publishing. A marked copy of a large book needs longer; PubliLeaf raises the limit to 300 seconds for it, which the host has to allow, and the web server and PHP should allow at least 300 seconds too: in nginx `fastcgi_read_timeout`, in PHP-FPM `request_terminate_timeout`. With a 60-second limit nginx answers 504 and PHP-FPM ends the request with 502; the draft, sample and cover stay intact. Keep the page open until the download starts. If a copy did not arrive, the book says so. Temporary files that a stopped export left behind (about 330 MiB for a large book) are removed with the next export of the same book. Keep disk space free for such a copy: about 250 MiB for a book of 116 MiB, and up to about 1.2 GiB for the largest ones.

## 4. PDF processing on the server (optional)

1. Install Poppler and Bubblewrap with the server’s package manager.
2. Add to `wp-config.php`:

   ```php
   define( 'PUBLILEAF_PDF_TOOLS_DIR', '/usr/bin' );
   ```

3. **PubliLeaf → Setup** must show **Ready** under **PDF books**.

If it does not, the server usually forbids the Bubblewrap sandbox (user namespaces) or PHP may not start processes. PDF pages are then prepared in the author's browser. PubliLeaf does not change system settings itself.

## 5. User accounts

- **Authors:** role **PubliLeaf creator**. They edit their own drafts and cannot publish anything unless you [allow it](MANUAL_ADMIN.md#let-an-author-publish).
- **Settings, and approval of all books:** an administrator account.

## 6. Language

- PubliLeaf follows the WordPress language. English is built in. A regional or formal variant, such as German (Austria) or French (Canada), uses the nearest translation.
- German: there is one translation. It addresses people with “du”, also under “Deutsch (Sie)”.
- French: install the French language pack in WordPress.
- Luxembourgish: set **PubliLeaf language** in the user profile, and set **Public PubliLeaf language** under **Settings → General** to “Lëtzebuergesch”.

## 7. Selling with WooCommerce (optional)

PubliLeaf declares compatibility with WooCommerce High-Performance Order Storage and with the cart and checkout blocks.

To ask buyers for consent to the immediate download, turn on **Settings → General → PubliLeaf download consent**. See [Consent to the immediate download](COMMERCE.md#consent-to-the-immediate-download).

1. Install and set up WooCommerce (currency, taxes, payment methods, legal texts).
2. Under **WooCommerce → Settings → Products → Downloadable products**, choose **Force downloads** as the file download method.
3. In the same area, enable **approved download directories** and add your private directory as a rule.
4. Make a test purchase before the first real sale.

If products mark their copies, each download writes a marked copy into the private directory and removes it afterwards, so keep free space there for several copies of your largest book. A large book needs longer [time limits](#upload-limits). If copies also show the buyer’s name, say so in your privacy policy. See [Download limits and copy mark](COMMERCE.md#download-limits-and-copy-mark).

Check the legal duties for selling digital content (for example the right of withdrawal) yourself.

## 8. Check after installation

- [ ] **PubliLeaf → Setup** shows the private storage as ready and no warning about the folder being open on the web.
- [ ] An invented test book can be uploaded.
- [ ] The approved reading sample is readable in a private browser window.
- [ ] After withdrawing it, it is no longer reachable.
- [ ] Your cache does not serve an outdated version of the book page.

## 9. Update, back up, restore, remove

### Update

PubliLeaf does not update itself.

1. [Back up](#back-up) first.
2. Under **Plugins → Add Plugin → Upload Plugin**, upload the new ZIP and confirm that it replaces the installed version.
3. Open **PubliLeaf → Setup** and one published reading sample. If Setup asks whether another website uses the private folder, confirm it once that none does; until then no book files are removed.
4. Shop products that an earlier version created keep their texts. Check their titles and descriptions for square brackets, which WordPress can read as a shortcode, and replace them with round ones.

**Once, when the private directory already holds books:** an administrator confirms under **PubliLeaf → Setup** that no other website, such as a test copy, uses it. Until then PubliLeaf removes no book files; everything else keeps working. A book that was approved for the catalogue before this update asks for a new approval, or a ticked box, when you create a new shop product or publish a draft product for it.

Drafts, approvals, products and purchase permissions stay. To go back, upload the previous ZIP the same way.

### Back up

Take these together, at the same time:

- the database,
- the private directory, keeping owner and permissions,
- `wp-content/uploads`,
- `wp-config.php`.

Also keep the ZIP files of the PubliLeaf and WooCommerce versions you run. A backup holds unpublished books, so protect it like the private directory. For example:

```bash
wp db export publileaf-database.sql
tar -C /var/lib/publileaf-private -cpzf publileaf-private.tar.gz .
tar -C /path/to/wordpress/wp-content -cpzf publileaf-uploads.tar.gz uploads
```

### Restore or move

1. Install WordPress and the same plugin versions.
2. Import the database, then unpack the private directory and the uploads. The private directory and its subdirectories belong to the PHP user with mode `0700`. With other permissions PubliLeaf serves no covers, samples or downloads and accepts no files. Already approved catalogue texts and book pages stay visible.
3. Set `PUBLILEAF_PRIVATE_DIR`, repeat the HTTP check from [section 3](#3-set-up-private-storage), then set `PUBLILEAF_VERIFIED_DIR`. If PubliLeaf created the folder itself and it lies at the same path again, neither line is needed, but repeat the HTTP check: the confirmation comes with the database and says nothing about the new server.
   Before the first upload at the new place, PubliLeaf tries the directory from the web once more. If a web address opens it, uploads stay closed. If that check cannot finish, uploads work, the upload screen asks you to check the directory yourself, and PubliLeaf tries again an hour later. The check counts only when this installation answers at the website address, so it cannot finish while the address still leads to the old server. On hosts that put every release of the website into a new folder, the place counts as new each time, so the check runs again before the first upload after a release. It does not notice a new server made from a disk image of the old one, or a web server configuration that changes while the files stay where they are.
   A book and its folder share a mark. If the database is older than the folder, a new book can get the number of a book that the database no longer knows. PubliLeaf then leaves that folder alone and says that it cannot match the files. Look into `site-<site>-book-<number>`: if the files belong to this book, put its missing selected file back; if they belong to another book, move the folder out of the private directory and keep it.

   The private directory also notes the website address and database it belongs to (`publileaf-owner.json`). After a move to another address, database server or database name, books, samples and downloads keep working, but PubliLeaf changes and deletes nothing in the directory until an administrator opens **PubliLeaf → Setup** and chooses **Use the folder for this website**.

   A directory that already holds books when this note is introduced is not claimed by itself, because a copy of the website made earlier looks the same. Books can be added as before, but PubliLeaf removes no book files until an administrator confirms there once that no other website uses the directory.
4. If you sell books and the path of the private directory changed, relink the downloads. WooCommerce stores absolute file paths, so until then the affected products cannot be bought and their downloads are refused.
   - Add the new private directory under **WooCommerce → Settings → Products → Approved download directories**.
   - Open **PubliLeaf → Setup** and choose **Repair the downloads**. With [WP-CLI](https://wp-cli.org/) you can instead check with `wp publileaf relink-downloads --dry-run` and then run `wp publileaf relink-downloads`. Each file must match its recorded checksum, and earlier purchases keep their permissions.
5. Check one reading sample, one cover and one download.

CI restores a backup of a disposable site onto another path and checks samples, covers, sales and an earlier purchase. Web server rules and permissions differ per host, so try your own restore on a test site.

### Copy a website

A copy, for example a staging site, takes `wp-config.php` and the database with it. Give it a private directory of its own, never the one of the original: copy the content into a new directory, set both constants to it, and confirm under **PubliLeaf → Setup** that no other website uses it. If the copy keeps selling, approve the new directory in WooCommerce and relink the downloads as above. Until then the copy changes nothing in the directory of the original.

This does not hold for a copy that still runs an older version of PubliLeaf: it ignores which website the directory belongs to and can delete the files of the original. Give it a directory of its own before anything is done there.

### A buyer cannot download a book bought before the update

The update that keeps private book files private records which products may sell which book. It misses one case: a product that was put on sale in WooCommerce's own editor, for a book that has left the catalogue since. Its buyers get “File not found”.

1. Run `wp publileaf record-sale --list`. It shows every book product that may not sell, with its number of orders.
2. Check in the order history that the book was sold through the product in question, then run `wp publileaf record-sale <product-id> --dry-run`. It shows the book, the account entered as the product’s author and, for each file, its format, checksum, the date it was stored, whether it belongs to the current edition and whether it was approved in the catalogue (`approved_in_catalogue`). Compare these with what was sold. A shop account can change the author entry, so it proves nothing by itself. For a product that the update saw, what counts is whether the entry allowed the sale at the update: changing it later has no effect.
3. If both are right, run the same command without `--dry-run`.

This needs [WP-CLI](https://wp-cli.org/) on the server. The command refuses a product that neither the book's author nor someone who may edit every book created, unless it sells only files that a recorded product sells. It also refuses a product whose book or files changed since the update or since it had been recorded (`product_changed`), and one that was not there when the update recorded the sales (`made_after_update`). The second also happens to products sold with an earlier version you went back to. To see the files of such a product, run `wp publileaf record-sale <product-id> --made-after-update --dry-run`. Compare them with what was sold, and only then run the command with `--made-after-update` and without `--dry-run`. If such a product is refused as `creator_cannot_sell` although it was sold, make the book’s author, or someone who may edit every book, the product’s author with `wp post update <product-id> --post_author=<user-id>`, and run the command again. If PubliLeaf has no note that a file was approved in the catalogue, the command warns you: check that file with particular care. Withdrawing a book from the catalogue drops these notes, so for a withdrawn book the answer is always `false` and only your own comparison counts.

**Lost signing key.** The records are signed with a key in the option `publileaf_sale_key`. If every product that sold before is refused as `product_changed`, the key was lost: restore the option from a backup. The answer `signing_key_missing` means that the option is there but empty, so restore it as well. Until then no sale counts as recorded, and if this happens during the update, every request takes a short database lock to try again.

### Remove

**Before you deactivate PubliLeaf** on a website with a shop, deliver, refund or cancel open preorders, take the book products offline (set them to draft) and remove the private directory from **WooCommerce → Settings → Products → Approved download directories**. While PubliLeaf is off, WooCommerce goes on selling by itself: nothing checks any more whether a product may sell its book file, and downloads carry no copy mark.

Deactivating and deleting the plugin removes neither drafts nor book files. Drafts, templates and the notes of deleted books are in the database, files in the private directory. Single books can be deleted with their files under **My books** while the plugin is active. To delete everything, remove both yourself. First check whether buyers are still entitled to downloads.

## 10. Troubleshooting

| Message or problem | What to do |
|---|---|
| “There is no private folder yet …” | Choose **Create the folder** under **PubliLeaf → Setup**, or set `PUBLILEAF_PRIVATE_DIR` in `wp-config.php`. |
| “The folder named in wp-config.php was not found …” | Create the directory and use its full path; do not use a symbolic link. |
| “The folder is inside the website …” | Move the directory out of the web root and out of WordPress. |
| “The folder is not protected correctly …” | Correct owner and permissions (0700). |
| Stays at “… no web address may open it.” | A folder that PubliLeaf created still has to be confirmed under **Setup**. Otherwise `PUBLILEAF_VERIFIED_DIR` is missing or does not match the `realpath` exactly. |
| “The private folder belongs to another website …” | After a move, confirm under **PubliLeaf → Setup**. A copy of a website needs a directory of its own, see [Copy a website](#copy-a-website). If the message keeps coming back, the website address or `DB_HOST` differs between requests or on the command line, for example because `WP_HOME` is built from the request; set fixed values. |
| The warning that the folder can be opened stays although the web server is fixed | PubliLeaf takes it back by itself only after it could fetch a test file from the uploads folder through the website address. If the uploads are protected or served from another host, check the folder yourself and choose **I have checked it** under **PubliLeaf → Setup**. The button appears when no address opens the folder. There is no button where the server answers those addresses with something else, such as a password prompt, “too many requests”, a server error or nothing at all. Then move the private directory to a new path. |
| “Book files are removed only after …” | Confirm once under **PubliLeaf → Setup** that no other website uses the directory. |
| “Books cannot be uploaded yet …” or “… needs a private folder …” | Complete section 3. |
| “Warning: files in your private folder can be opened on the web …” | Move the folder out of everything the web server delivers, update `wp-config.php` and click **Check again**. Until then no new book files are accepted. |
| Upload stops or `upload_invalid` | If the file is larger than the limit, raise the [upload limits](#upload-limits). Otherwise check the PHP error log, the temporary directory and free disk space. |
| Creating a marked copy of a large book ends in a 502 or 504 page | Allow at least 300 seconds in the web server and PHP, see [upload limits](#upload-limits). |
| A buyer gets an error page instead of a marked book | The copy could not be made; the order has a note. Check free disk space and the PHP error log, then let the buyer download again. |
| Reading sample does not appear for visitors | The website itself must answer `/?publileaf_sample=ID` without logging in. Check firewall and cache rules that drop unknown query parameters. |

More error codes: [Plugin reference](PLUGIN.md#error-codes).

## “Notify me” behind a proxy

The form limits how often one visitor can send it, by the address of the connection (`REMOTE_ADDR`). Behind a proxy such as Cloudflare or a load balancer this can be the address of the proxy, and then all visitors share one limit. Before you offer the form, check which address the web server passes on. Best let the web server restore the visitor's address (for Apache `mod_remoteip`, for Nginx `real_ip`). Otherwise return it from the filter `publileaf_visitor_address`, and only from a header that the proxy sets itself and that cannot reach the server past the proxy.
