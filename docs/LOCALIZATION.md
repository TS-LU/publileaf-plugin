# Localization strategy

## Release language plan

- First working/private pilot: German (de_DE) is the fully translated, reviewed and tested author/admin and public-reader UI. Docs and source identifiers may stay English. English source messages are standard WordPress fallback, but do not claim a tested English translation until QA. Prefer informal, consistent “du” in German.
- Subsequent phase, before broad public promotion: retain German; add French (fr_FR), Luxembourgish (lb_LU) and a reviewed English UI (en_US; en_GB later as needed). Add languages without changing behavior or machine IDs. Other translations welcome through documented contribution workflow.
- Private distribution can include reviewed compiled translations locally; upon WordPress.org listing, support project translation/language packs when available. Do not need a third-party translation service.

The pilot ZIP includes German and a French translation for review. Where the WordPress French pack is installed, creators can choose French in their WordPress profile while leaving the site language intact. Public labels follow the current WordPress locale. English uses the source strings. The automated test checks the packaged PHP and editor translations, English fallback, a German-to-French profile switch on the same saved draft, and the public reader in both German and French. The Chrome editor smoke test passed in German, French and English. French still requires fluent-speaker review and the full accessibility and workflow acceptance checks.

## Luxembourgish pilot

The pilot ZIP includes a Luxembourgish (`lb_LU`) catalog for review. The WordPress 7.2 language list tested with this build did not offer a core pack for this locale. The project uses the [WordPress locale identifier](https://make.wordpress.org/polyglots/teams/page/4/) and follows the [Luxembourgish glossary](https://translate.wordpress.org/locale/lb/default/glossary/) for terminology review.

- Set **PubliLeaf language** to **Lëtzebuergesch** in your WordPress profile for your PubliLeaf admin screens and Gutenberg controls on the current site.
- Set **Public PubliLeaf language** to **Lëtzebuergesch** in **Settings → General** for the public catalogue controls and sample reader on that site.
- Select **Use WordPress language** in either setting to return that interface to its WordPress locale. The two preferences are independent. Site, WordPress admin, WooCommerce and other plugin strings continue to use their existing locales. Publication titles, descriptions, sample text and approved image files remain unchanged.

The locale override applies only to the PubliLeaf text domain and editor script. Missing catalog entries use the English source. A locale without a catalog of its own, such as `de_AT`, `de_DE_formal` or `fr_CA`, uses the shipped catalog of the same language; a language pack for exactly that locale still wins. The standalone reader and localized controls on embedded samples and catalogue navigation identify their language in the rendered HTML. Language coverage is technical until a fluent-speaker review and the full accessibility and workflow checks pass.

The WordPress integration suite verifies the packaged PHP and editor catalogs, a private draft retaining its title after a locale change, and the standalone reader and inline embed using the public preference. The Chrome smoke test saves both settings through their WordPress forms and verifies the Luxembourgish block picker, preview and save/reopen flow.

## Implementation contract

- Text domain `publileaf` matches plugin slug. All PHP strings internationalized with appropriate WordPress context/plural/escaping functions; do not concatenate sentence fragments. JavaScript uses `@wordpress/i18n` and registered script translations; load local JSON translations with `wp_set_script_translations()` using a supported version and build workflow. Use named/positional placeholders and translator notes where needed.
- Generate POT from sources (PHP/JS/block metadata). Keep maintained PO catalogs and package compiled translations including editor JSON. Use WordPress-standard WP-CLI i18n commands and appropriate packaging; pin tool versions and verify with tests. Keep locale overrides scoped to PubliLeaf.
- Admin UI follows per-user WordPress locale when supported; public UI follows current page/site locale and platform localization. Locale affects labels only, not source content, stored slugs, view/style IDs, shortcode attrs, statuses, paths, or capabilities. User's book language is distinct from interface language. Preserve original title, author and description; no automatic translation of creative content. Optional compatibility with multilingual sites is a separate integration test, not a required paid plugin.
- Use locale-aware dates, decimals, plurals and currency display; WooCommerce owns actual price/currency formatting. Use language-appropriate punctuation and allow long German/French UI text to wrap. Test missing translations, switching locale mid-draft and persistence, public multilingual page rendering, keyboard and screen-reader labels in each supported language. Support RTL structurally even before an RTL language is offered.
- Translation QA includes human review by fluent speakers, syntax/placeholders, completeness, glossary and functional screenshot checks. Do not advertise languages before full high-priority flows are reviewed. No translation or localization APIs required at runtime.
- German, French, Luxembourgish and English glossary seeds: “Leseprobe” / “Extrait de lecture” / “Liesprouf” / “Reading sample”; “Entwurf” / “Brouillon” / “Entworf” (review with native translator) / “Draft”; “Veröffentlichen” / “Publier” / “Verëffentlechen” / “Publish”. Treat future language seeds as proposed until native review. German copy inventory: UX_COPY.csv.

## Updating translations

1. Use WP-CLI 2.12.0 and GNU gettext. Generate a temporary template with `wp i18n make-pot . /tmp/publileaf.pot --exclude=tests,dist,docs`.
2. Update the PO from the template with `msgmerge --update --no-fuzzy-matching languages/publileaf-fr_FR.po /tmp/publileaf.pot`. Keep the JavaScript source references because the packager uses them to generate WordPress JSON. Preserve placeholders and context. For a new locale, initialize a separate PO with its locale header and plural rule.
3. Compile the ZIP with `bin/build.sh` and test the draft, editor and public rendering in a disposable WordPress. Commit the PO changes and share the scenarios that were reviewed.

## Evidence

[WordPress internationalization handbook](https://developer.wordpress.org/plugins/internationalization/), [internationalize a plugin](https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/), [get_user_locale](https://developer.wordpress.org/reference/functions/get_user_locale/), [JavaScript i18n](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-i18n/), [wp_set_script_translations](https://developer.wordpress.org/reference/functions/wp_set_script_translations/).

## WordPress.org packaging (1.8.0)

`PUBLILEAF_DIRECTORY_BUILD=1` omits all bundled language files; the directory installation uses WordPress.org language packs. Normal GitHub ZIPs retain PO, compiled MO and editor JSON. The new review-related UI copy is present in German, French and Luxembourgish catalogues and in `UX_COPY.csv`; fluent-speaker review remains part of language acceptance.
