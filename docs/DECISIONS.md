# Architecture decisions

| ID | Decision | Rationale |
|---|---|---|
| ADR-01 | WordPress core plugin; optional WooCommerce adapter | Useful without commerce; reuse established store functionality |
| ADR-02 | Finished DRM-free EPUB 3 as input | Narrow, useful starting scope; do not build a manuscript editor |
| ADR-03 | Separate limited derivative, immutable master | Genuine sample and predictable revision workflow |
| ADR-04 | Local-first, no fees or advertisements | Independence and simple deployment |
| ADR-05 | GPL-2.0-or-later | Align with recommended WordPress plugin distribution practice, subject to dependency review |
| ADR-06 | Explicit review before publication | Prevent unintended publication, preserve creator control |
| ADR-07 | English technical docs, translatable UI | German first private pilot; FR/LB/EN next |
| ADR-08 | No custom checkout or order data | Reduce maintenance and preserve WooCommerce behavior |
| ADR-09 | Compatibility declared only after tests | Avoid overstating unsupported formats or environments |

| ADR-10 | Easy and Advanced modes over shared state | Fewer decisions for creators; no permission bypass |
| ADR-11 | Visual snippet studio and shared render contract | Gutenberg and shortcode users choose multiple views/styles without code |
| ADR-12 | EPUB 3, PDF and CBZ format adapters | Core creator needs incl. comics; gated host PDF capability, no paid dependency |
| ADR-13 | Mandatory visible mark on public samples, optional local social marking on purchase | Transparent deterrence without commercial DRM or altered originals |
| ADR-14 | Author and language packs documented | Project author Tom Schockmel; WordPress-standard localization with German first |
| ADR-15 | Security first at every milestone | Validate access, file boundaries and dependency/release integrity before enabling features |
| ADR-16 (2026-12-21) | Draft-only book type with a scoped WordPress admin library in the first Avarello slice | Native post storage provides stable IDs while the plugin controls access and exposes only the finished draft flow. The format wizard can build on these draft IDs. |
| ADR-17 (2026-12-21) | Separate filesystem diagnostics from host HTTP verification | PHP can check the configured directory and known roots. Verification of proxies, aliases and serving rules requires the target environment. |
| ADR-18 (2026-12-21) | Introduce EPUB inspection through a read-only WP-CLI command first | Test package structure and both pilot profiles with actual WordPress/PHP before adding any upload or storage endpoint. |
| ADR-19 (2026-12-22) | Book pages are a query-variable route over the approved listing record, rendered by a plugin template inside the block or classic theme | The book type stays private and draft-only, so no core route can expose drafts. Themes cannot override the page through the template hierarchy; the `publileaf_book_page_base` filter only changes the address segment. |
| ADR-20 (2026-12-22) | Accept and discard the styling of reflowable EPUB books; build text samples from an element allowlist without attributes | Common exports were rejected as a whole. Samples never contain source CSS, fonts, links or media, so discarding keeps the public boundary. Fixed layout stays strict because CSS can change what a page shows. |
| ADR-21 (2026-12-24) | A language variant is a book of its own, grouped with the others, and sold by one virtual variation of a standard variable product | Files, samples, covers, days and proofs keep working per book; other kinds of variants can join the same product later. A new file needs a new variation, because a product's files never change. How a shop shows languages stays with the shop or LinguaCart. |

When decisions change, add a dated entry with reason, trade-offs and impact.
