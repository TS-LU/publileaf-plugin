# WordPress.org plugin directory

## Build the upload ZIP

```sh
PUBLILEAF_DIRECTORY_BUILD=1 bin/build.sh out
```

The only difference from the normal build is the missing `Update URI` header. The directory delivers updates itself and does not allow it. CI runs Plugin Check against this build.

## Directory page

`.wordpress-org/` holds the icon, the banner and the screenshots. They are not part of the ZIP. A release puts them into the `assets/` folder of the SVN repository, next to `trunk/` and `tags/`. The screenshot captions are the `== Screenshots ==` list in `readme.txt`. All books and names shown are invented.

## Releasing to the directory

The workflow `WordPress.org` does this in the public repository `TS-LU/publileaf-plugin`. It starts when a release is published on GitHub; pre-releases and drafts are left out.

1. It waits until the foundation and browser checks have passed for the tagged commit.
2. It builds the directory ZIP from the tag. The tag, the plugin version and `Stable tag` in `readme.txt` must agree.
3. `bin/wordpress-org.sh` puts the package into `trunk/` and `tags/<version>/` and the graphics into `assets/`, as one commit, and compares the published tag with the build.

If any step fails before the commit, nothing is transferred. An existing version is never changed and an older version is refused. The release on GitHub, with its ZIP, comes from another workflow and does not depend on this one. Without the password the workflow ends with a notice and transfers nothing.

### Set up once, after the approval

1. In the WordPress.org profile of `tslu`, under **Account & Security → SVN credentials**, generate the SVN password. It is shown only once. It is not the login password.
2. In the public repository, under **Settings → Environments**, create `wordpress-org`. Allow only the branch `main` and tags `v*`. Add the environment secret `WORDPRESS_ORG_PASSWORD`.
3. On the plugin's page on WordPress.org, under **Advanced View → Danger Zone**, turn on release confirmation. Only the plugins team can turn it off again. Each version then waits for a click on the link in an email. Without it, a transfer reaches all sites at once.

### Run it by hand

**Actions → WordPress.org → Run workflow** takes an existing tag. It only shows the changes unless **Only show the changes, transfer nothing** is cleared. Use it to repeat a failed transfer. If a check is missing for the tagged commit, first run that check by hand with the tag selected.

The tag must contain `bin/wordpress-org.sh`, so `v1.0.0` cannot be transferred this way.

The script is tested against a throwaway SVN repository: `tests/integration/wordpress-org.sh` (needs `subversion` and `rsync`).

## Points reviewers may ask about

- Book files are stored outside the web root, so they are handled with direct file functions rather than the media library.
- The optional PDF tools run with `proc_open` in a sandbox. PDF pages can also be prepared in the browser.
