# Roadmap

All versions are proposed, not released. Applicable R-series customer-feedback checks in MARKET_QA.md and S-series security gates in SECURITY_FIRST.md bind every milestone. A milestone is complete only when corresponding acceptance tests pass. Plan and preserve stable IDs/interfaces from day one; prefer small working vertical slices over implementing all screens with placeholders.

| Milestone | Scope | Gate |
|---|---|---|
| 0.1.0-alpha (German private pilot) | Plugin foundation, catalogue, storage preflight, German Easy Mode, resumable wizard, metadata/cover import, reflowable private visibly marked sample, role-aware state and validation | A1-A5; U01-U09 for available private review/draft scope; U12-U15 for private reader; U22; F5 (reflowable); no unrestricted originals |
| 0.2.0-alpha | Fixed-layout EPUB, scoped local PDF and CBZ adapters, visible-marked samples, catalogue and accessible reader, version replacement; visual embed studio, shared block/shortcode renderer and supported views/styles | A6-A10, U11-U21, F1-F3/F5/F7, document unsupported host capabilities; inline reader gated |
| 0.3.0-beta | Optional WooCommerce draft/publish and native purchase/delivery, multi-format variants, HPOS, local checkout tests, sales wizard branch | A11-A15, U10, F4/F8; no real payments |
| 0.4.0-rc | Optional buyer marks for validated profiles (otherwise explicitly deferred), host/browser matrix, German usability tests, backup/restore, licensing and release packaging | All applicable A/U/F gates, U24 usability trial; F6 only if marking advertised; review |
| 0.5.0-rc language expansion | French, Luxembourgish and English language packs; native review, locale availability/fallback, translator contribution guide | U23 and locale matrix; no global language changes |
| 1.0.0 | Stable open-source public release if scope and release gates met; privacy and name clearance | Approved release and full relevant acceptance |

Later (prioritize by feedback): correctly rebuilt downloadable EPUB/PDF sample files; EPUB 2, CBR/CB7; audio previews/MP3/M4B; more advanced order marking; OPDS / metadata export; bulk import; other commerce adapters; optional local accessibility checks, richer fixed-layout support, manual accessible carousel and further community languages.

For the private pilot, administrator installs only required free components; no unfinished control or advertised mode. No one should need to use tabbed Advanced settings to complete the ordinary German workflow.
