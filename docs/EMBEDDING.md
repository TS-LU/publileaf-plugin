# Embedding the publishing assistant

A plugin or theme can show the publishing assistant on a page of its own, outside wp-admin. The assistant is the four steps file, details, reading sample and publish. Accounts that manage a WooCommerce shop also get an optional fifth step, `sell`, once the book is online; `page_title()` then counts five steps for them.

Check for it before use, because older versions do not have it:

```php
if ( function_exists( 'PubliLeaf\\Assistant\\render' ) ) {
	// ...
}
```

## Calls

All calls take the same addresses:

```php
$args = array(
	'base_url'   => $page_url,  // The page that shows the assistant. It may have query arguments.
	'done_url'   => $list_url,  // Where "my books" leads. Defaults to base_url.
	'editor_url' => admin_url( 'admin.php?page=publileaf' ), // Optional, see below.
);
```

1. Before any output, call `PubliLeaf\Assistant\handle_request( $args )`. It handles the assistant's forms, redirects and stops. For any other request it returns. Call it before your own handling of POST requests.
2. Call `PubliLeaf\Assistant\enqueue_assets()` for the style sheet and the scripts. On a page that does not call `wp_head()` and `wp_footer()`, print them yourself:

   ```php
   // In <head>.
   PubliLeaf\Assistant\enqueue_assets();
   wp_print_styles( 'publileaf-assistant' );
   // Right before </body>. The script looks for the assistant as soon as it runs.
   wp_print_scripts( 'publileaf-assistant' );
   // For PDF files, see below. Prints nothing where the server renders them itself.
   wp_script_modules()->print_enqueued_script_modules();
   ```

   Where the site has WordPress's Heartbeat script, the assistant script loads it together with jQuery, so that a form stays usable after signing in again.

3. When `'' !== PubliLeaf\Assistant\requested_step()`, call `PubliLeaf\Assistant\render( $args )` where the assistant should appear.

Every step is its own page. `PubliLeaf\Assistant\page_title()` names the current screen, for example "Step 2 of 4: Details", and returns an empty string when the assistant is not shown. Put it into the `<title>` of your page.

With `editor_url`, the steps offer "More settings", a link to that address with the arguments `book` and `publileaf_view=advanced`. In the wp-admin library the second one makes the one-page editor the view this account opens with "Change" there. Name the wp-admin library as above, another editor of your own, or leave it out.

`base_url` and `done_url` must be addresses that `wp_safe_redirect()` allows, normally on the same host as the site.

## Ways in and out

All functions are in the namespace `PubliLeaf\Assistant`.

| Use | Call |
| --- | --- |
| Add a book | `step_url( $args['base_url'], 0, 'upload' )` |
| Continue a book | `step_url( $args['base_url'], $book_id, 'resume' )` |
| Your own list | `book_list( $page )` returns `books` and `pages`. Each book has `id`, `title`, `author`, `online`, `step`, `hint`, `next`, `ready`, `waiting`, `others` (the book belongs to another account) and `cover`. |
| Books that wait for the current user's approval | `waiting_count()` |

After publishing, "To my books" leads to `done_url` with the argument `publileaf_book` set to the book ID, so the page can offer a next step for that book. Check it with `PubliLeaf\Catalogue\editable_draft( $book_id )` before using it. "Later" and "Back to my books" lead to `done_url` without it.

## Permissions

The page decides who may open it. The assistant then checks its own capabilities and nonces:

| Capability | Effect |
| --- | --- |
| `edit_publileaf_books` | Open the assistant and work on own books. |
| `publileaf_publish_books` | "Publish now". Without it the button reads "Save for approval". |
| `edit_others_publileaf_books` | Work on books of other accounts. |

Require a login and send `nocache_headers()`.

## PDF files

The assistant accepts EPUB, CBZ and PDF files on every host. Where the server has no PDF tools, the author's browser prepares the page images for the cover and the reading sample (see [FORMATS.md](FORMATS.md)); for the sample the script fetches the stored PDF back and also draws small page pictures on the section cards. The page then needs the script module printed as in step 2 and JavaScript.

## Content security policy

The screens use no inline styles or scripts. They load their files from the site, post to `base_url` and show preview pictures from `wp-admin/admin-post.php`, so `default-src 'self'` is enough. PDF files work under it too: the module, PDF.js, its worker, fonts and character maps all come from the plugin folder, without `eval` or WebAssembly. Only the small page pictures on the sample cards need `img-src 'self' blob:`; without it the cards show page numbers. A policy that sets `script-src`, `worker-src`, `connect-src` or `font-src` on their own has to allow `'self'` in each.

## Colors and fonts

Set these custom properties on `.publileaf-assistant` or an element around it:

| Property | Default |
| --- | --- |
| `--publileaf-accent` | `#244c42` |
| `--publileaf-surface` | `#fff` |
| `--publileaf-text` | `#172c27` |
| `--publileaf-radius` | `10px` |
| `--publileaf-font` | system font |
| `--publileaf-font-heading` | same as `--publileaf-font` |
| `--publileaf-bottom` | `0px` |

On a phone the button that saves the reading sample stays at the bottom of the screen, with the note about a large sample above it. If the page has a bar of its own fixed there, set `--publileaf-bottom` to its height. Every ancestor of the assistant must leave `overflow` at `visible` (or `clip`), otherwise the button scrolls with the list.

Muted text, lines and tints are derived from them. The assistant is at most 860 px wide and adapts to the width it gets. Check that general rules of the page for `button`, `input` and `label` do not reach into it.
