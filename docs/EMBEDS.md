# Blocks, snippets and template system

## Product goal

Authors should place a book, catalogue or reading-sample button on any WordPress page without code. Embed configuration is not PHP/JS snippets and must never execute arbitrary code. Blocks are the preferred insertion path for Gutenberg. Shortcodes cover classic editors and builders that support them. The visual “Einbinden” workspace lets users configure, preview, save and copy snippets without learning syntax.

## Implemented editor blocks

The development build includes `publileaf/book`, `publileaf/catalog`, `publileaf/sample` and `publileaf/snippet` with dynamic server rendering. The book and sample pickers search approved catalogue titles. Book and catalogue blocks offer the three views per type and all five style presets below. The inspector can hide descriptions and reading-sample links. Grid and shelf layouts can limit the maximum column count. The sample block offers a link or an inline reader and the same surrounding style presets. Each block reuses the public shortcode renderers. The catalogue shows 12 titles per page. Catalogue filters remain planned. See [the editor and browser-test instructions](FOUNDATION.md#use-native-gutenberg-blocks).


## View model

Separate content source (what is displayed), view (structure), design preset (appearance), and optional visibility settings. Keep the combinations in a versioned registry shared by admin, Gutenberg and server frontend. Each combination must be previewable before use.

| Type / view ID | German display name | Content & best use | Main behavior |
|---|---|---|---|
| book / card | Buchkarte | One cover, title, author, optional excerpt, price/sample actions | Portrait arrangement, suitable in columns |
| book / feature | Buch im Fokus | One cover plus title, description and clear actions | Horizontal editorial feature desktop; stacks on mobile |
| book / detail | Buchdetails | One complete public book summary | Description, metadata when available, actions; no duplicate site H1 |
| catalog / grid | Bücherregal | Multiple published titles with cover and title | Responsive cards, optional columns 1-4; default auto |
| catalog / list | Bücherliste | Multiple titles in compact rows | Small covers, title/author, optional price & action |
| catalog / shelf | Titelbild-Galerie | Image-led selection, notably comics | Keep visible accessible title and link, no cover cropping by default |
| sample / button | Leseprobe (Schaltfläche) | One public sample | Accessible link/button to dedicated reader, no action if sample absent |
| sample / inline | Leseprobe (eingebettet) | One approved sample | Initial small reader with controls and expansion/full-reader link; load selected content only |

First stable release: all views above, but inline reader only after the standalone reader is proven; if implementation scope must be reduced temporarily, leave inline out of alpha UI rather than simulate. No mandatory carousel; defer accessible manual carousel, sliders, complex filters and author-specific landing-page patterns to later. No autoplay, rotating content or artificial urgency.

## Appearance presets, independently of view

| Stable style ID | Localized title | Appearance |
|---|---|---|
| theme | Website-Stil | Default. Inherit theme fonts, text/link colors, borders and spacing where possible; minimal scoped defaults |
| classic | Klassisch | Warm cream, leaf green accents, subtle border, restrained serif headings using system serif; suitable literature and autobiography |
| modern | Modern | Clean paper/white or inherited surface, sans-serif, generous but compact spacing, simple border |
| editorial | Magazin | Editorial emphasis, cover/title prominent, muted accent, emphasis on readable description |
| visual | Illustrativ | Strong cover emphasis, soft dark/inherited contrast surface with high-contrast text, generous image area; comics/illustrations |

All support book/card, book/feature, book/detail, catalog/grid, catalog/list, catalog/shelf. Reader content itself prioritizes accessibility and faithful layout, with theme/default appearance; the surrounding button or frame supports presets. Presets are token sets, not separate duplicated templates, and no style changes the content eligibility or price. Use local CSS and scoped classnames. No external fonts/images, no arbitrary injected CSS in a visual builder, no changing global theme settings. Provide normal WordPress block supports for allowed color, spacing, typography, and alignment; respect theme restrictions. Frontend tokens map to platform presets where available; safe fallback. A dark site theme overrides generic background where needed; test every preset in both light and dark contexts. Do not rely on fixed CSS widths or color alone.

The sample reader takes its colors and fonts from the theme's global styles. A theme that keeps them elsewhere can set them with the `publileaf_reader_look` filter (`paper`, `ink`, `text`, `heading`, `title`, `accent`). PubliLeaf carries no additions for particular themes; a theme brings its own:

| What | How |
| --- | --- |
| Look of book cards, search fields and the sample over the page | `wp_add_inline_style( 'publileaf-appearance', $css )` on `init` with a priority above 10, so it follows PubliLeaf's own styles, also in the block editor |
| Colors and fonts of the sample reader | the `publileaf_reader_look` filter; a child theme overrides its parent at a later priority |
| Further rules and font files of the sample reader | the `publileaf_reader_styles` action, which runs inside a `<style>` element: print CSS only |

The reader's content policy allows exactly the styles written into its head, and images and fonts from the website's own address. It ignores `style` attributes and loads no style sheets or fonts from elsewhere.

## User flow: visual snippet studio

Reach from "Einbinden" in admin, completion screen, or a book row. Wizard-like 3-stage configuration in Easy Mode, no page builder required.

1. Choose content: Einzelnes Buch, Bücherregal, Leseprobe. For book/sample select one accessible published title (draft preview allowed only to authorized users and conspicuously labeled as private). On workflow entry preselect the current book. Catalogue default all visible published books; optional category/language filters when supported and existing categories; choose specific books in Advanced. Search and select by cover/title, not IDs.
2. Choose layout: relevant visual tiles with thumbnail, name and short description. Then select style tile with real or clearly marked fictional preview. Live preview recomputed using shared view configuration, supports Desktop (wide), Tablet (medium), Mobil (narrow); example data if no published books, without creating real records. In Easy only basic switches: description, price (if commerce available), sample button (when available). Always keep a usable book link/title. Preview must explain why a toggle cannot have visible effect (e.g. no available price). Advanced adds more options.
3. Use embed: preview summary, then “Shortcode kopieren” or “Vorlage speichern”. Explain in one sentence: “Füge den Shortcode in einen Shortcode-Block oder ein Shortcode-Feld deiner Seite ein.” If clipboard fails, focus/select read-only text for manual copy and truthful status. Offer Gutenberg instructions using named blocks; editor not open? provide "Seite bearbeiten" only after explicit page selection and permission; do not silently insert/update a real page. A stored snippet has optional name and permanent ID. After saving, the displayed shortcode references that snippet. No forced save for a one-off direct shortcode. Never publish inaccessible data because an editor previewed it.

Advanced builder: source selection and sort/limit (allowlisted), columns/spacing/alignment, preset overrides using validated structured fields, title/description length preset, display toggles, visible values summary, reset styling. No custom PHP/JS/HTML, no raw CSS editor, no arbitrary query/expression input. Theme developers may use documented extension hooks and scoped CSS subject to compatibility. Use singleton component logic, not different controllers per view.

## Saved snippets

The pilot stores administrator-managed templates in the private `publileaf_snippet` post type. A versioned record holds the editable draft and its last activated configuration separately. The administrator saves a draft, reviews its preview, then explicitly activates it. Previously placed blocks and shortcodes use the activated record until the next activation. A duplicate receives a new ID and starts as a draft. Archiving clears active output and preserves the draft for later reactivation. Concurrent changes reject a stale revision. Placement always checks current source approvals, including after a withdrawal.

The Gutenberg picker lists active templates by name and type for page and post editors. The library is under **PubliLeaf → Embed templates**. It supports the existing book, catalogue and reading sample layouts, presets and display controls. The workspace currently previews saved changes. The device-size preview controls, catalogue filters and advanced builder features remain planned.

- Store named, reusable instances separately (e.g. private custom post type or documented table): identifier, name, shared config schema version, source, view, style, settings, owner/capability, revision, created/updated. Avoid public listing of snippets and private preview data; only a published/active embed configuration resolves public output.
- Library rows: name, type, view/style, status, last edited, copy shortcode, edit, duplicate (new ID), archive. Preview changes privately then explicit “Änderungen übernehmen” when used on live pages, explain that all placements referencing this ID will update. Inline blocks/shortcodes have independent configuration; stored snippet edits update only instances using its reference. No arbitrary page content rewrite. Archive/disable with explanation that existing placements will no longer render; offer duplicate/replacement guidance. Permanent deletion separate.
- Keep a compatibility alias/migration for old view and style IDs. Avoid ID reuse. Version schema and preserve existing configuration across upgrades. If a deprecated template is unsupported, map to documented safe default; show warning to admin, never expose hidden content.
- Direct shortcode portable if book IDs remapped when migrating sites: document export/import limits; snippets and content IDs require migration mapping. Public API does not expose private configuration or author-only source data.

## Shortcode contract

The development build accepts the following book, catalogue and sample attributes. `publileaf_catalogue` remains an alias with the same options. The default layouts are `card`, `grid` and `button`, and the default style is `theme`. In grid and shelf layouts, use `columns="auto"` or `1`–`4` to cap the responsive column count. Descriptions and approved sample links show by default. To hide them, use `show_description="no"` or `show_sample="no"`. The previous `[publileaf_sample id="42"]` continues to link to the approved standalone reader.

```text
[publileaf_book id="42" view="card" style="classic"]
[publileaf_book id="42" view="feature" style="editorial" show_description="yes"]
[publileaf_catalog view="grid" style="theme" columns="auto"]
[publileaf_catalog view="shelf" style="visual" columns="3" show_description="no"]
[publileaf_sample book="42" view="button" style="theme"]
[publileaf_sample book="42" view="inline" style="classic"]
[publileaf_snippet id="123"]
```

Planned additions use the following IDs and attributes.

```text
[publileaf_catalog view="list" style="modern" category="fiction" sort="title_asc"]
```

All attributes are typed and allowlisted, accepted ranges clamped/validated centrally; unsupported combinations normalize to documented defaults or fail safely with admin-visible guidance. Never allow arbitrary IDs to bypass publication/ownership checks. In frontend, no unpublished/draft/archived/restricted source may render, even through a valid saved snippet or block preview. Unknown/missing public book or sample: render no private details, a neutral empty state when contextual (e.g. catalogue) or no component/action (single unavailable sample). Only authorized editor receives specific diagnosis. Deleted snippet reference renders neutral empty or no output; no technical IDs/errors for visitors. Don't allow raw HTML attributes, arbitrary queries, file paths or URLs, unsafe markup or customer/order info. Theme content and selected book descriptions sanitized/escaped as appropriate. Return markup from shortcode handlers rather than echoing it.

## Planned Gutenberg blocks

Register on server and client using block.json and stable namespace:
- `publileaf/book`: single book; choose title, view and design.
- `publileaf/catalog`: catalogue; visual source, layout and style selection, filters and display control.
- `publileaf/sample`: public sample or approved inline reader.
- `publileaf/snippet`: reference saved snippet (select by name, not ID; inspector shows read-only summary and edit link).

Declare attribute types, translations, supports, examples and editor asset dependencies. Dynamic public render via common PHP renderer; editor preview uses the same validated config and eligible data via authorized API, preferably fast client-side visual representation with shared markup contract or server-render fallback when appropriate. For private editor data use permissions and do not cache/share it publicly. Preview is not publication. Block styles/variations can offer “Klassische Buchkarte”, “Buch im Fokus”, “Bücherregal” using fixed registry IDs; not multiple independent data implementations.

Patterns (preconfigured editable compositions, no hardcoded real book IDs):
- “Buchvorstellung”: heading + feature block + sample button.
- “Bücherregal”: heading + catalogue grid.
- “Comic-Vorschau”: heading + visual gallery or featured book + sample button.
Use a placeholder that prompts selection; patterns never instantiate fictional data in public. Gutenberg editor actions are native and scoped; classic/page builders use shortcode field without paid integration. Do not claim compatibility with every third-party builder until verified.

## Shared rendering contract

Canonical config version in embed-contract.json. Normalize both shortcode string attrs and Gutenberg typed attributes into one config. Resolve active snippet reference -> validate -> query public catalogue or eligible single book -> build public view model -> render template + shared CSS. Admin preview uses separate authorized path; if necessary select synthetic view model with explicit demo label. Never use public query to fetch master files or draft sample. No customer data. Query limit default 6, max 24; explicit link to catalogue for more when needed; no unbounded queries. Query visibility and commerce price/status checked at render time. Only public cover/metadata/approved sample endpoints. 
- Keep view content and template semantics independent of visual skin. Accessible headings: use contextual heading level (in a catalogue h2 right after the page title and h3 when the page text has an h2 above the first catalogue or snippet, h2 detail), title always link when appropriate, description optionally hide; never produce nested duplicate interactive elements or multiple conflicting H1s. Do not use a whole card clickable if it contains independent buttons.
- Currency and format use WooCommerce native display when enabled, no duplicate tax math; never show fake price or purchase button for unsupported commerce.
- Only valid public sample yields sample action. Dedicated viewer by default (keyboard and accessible reading controls); inline option after support tested. No master link in HTML, JS state or preloaded assets. The sample over the page needs WordPress's inline script; where a content security policy blocks inline scripts, the link opens the reader as its own page.
- Multiple embeddings on one page: scoped unique IDs, no global event collisions, assets loaded once when used; don't inject styles into unrelated pages. Defer images below fold and inline reader content until appropriate; reserve image dimensions to prevent layout shift; respect reduced motion. Plain links and book metadata remain meaningful even if enhancement JS unavailable.
- Cache public view model/render only with explicit invalidation on book/sample/visibility/product change, no cross-site/private cache. Dynamic rendering not a promise that every caching plugin instantly purges HTML; document integrations and test withdrawal with supported caches.

## Readiness and validation

Use UX_QA.md gates: all supported view/style combinations, mobile width and keyboard, Gutenberg save/reopen, classic shortcode output, saved snippet lifecycle, theme and commerce fallbacks, multiple instances and unpublished source visibility. A visually appealing demo is not evidence of working plugin code.
