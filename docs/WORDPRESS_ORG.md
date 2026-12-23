# WordPress.org plugin directory

## Build the upload ZIP

```sh
PUBLILEAF_DIRECTORY_BUILD=1 bin/build.sh out
```

The only difference from the normal build is the missing `Update URI` header. The directory delivers updates itself and does not allow it. CI runs Plugin Check against this build.

## Directory page

`.wordpress-org/` holds the icon, the banner and the screenshots. They are not part of the ZIP. After approval they go into the `assets/` folder of the SVN repository, next to `trunk/` and `tags/`. The screenshot captions are the `== Screenshots ==` list in `readme.txt`. All books and names shown are invented.

## Releasing to the directory

1. The unpacked directory ZIP goes into `trunk/` and is copied to `tags/<version>/`.
2. `Stable tag` in `readme.txt` names that version.
3. Commit with the WordPress.org SVN password. A commit is published at once.

## Points reviewers may ask about

- Book files are stored outside the web root, so they are handled with direct file functions rather than the media library.
- The optional PDF tools run with `proc_open` in a sandbox. PDF pages can also be prepared in the browser.
