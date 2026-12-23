# Product specification

## Problem and audience

Authors often finish a book in an external editor and export EPUB. Moving that file to an own website currently requires several manual tasks: enter metadata, upload covers, design a preview, create a product, configure payment and delivery, and repeat these steps whenever a revised file arrives. The work is especially awkward for comics and illustrated books.

PubliLeaf targets independent authors, comic creators, small presses, educators distributing reading material, and WordPress site maintainers. It is not a manuscript editor, marketplace, print-on-demand service, or payment provider.

## Product promise

A guided flow for an already finished supported digital book (EPUB, PDF or CBZ): import once, curate metadata, generate a deliberately limited sample, review, and publish. Authors can use the catalogue free of charge before deciding to sell. The preview must not contain the hidden rest of the publication.

## Core personas and tasks

- Creator: "I have an EPUB; show my readers a sample and optionally sell it." No technical configuration after installation, except a one-time host/store setup by a maintainer.
- Publisher: manage multiple titles, languages and revisions; change sample extent; audit draft versus published state; create a catalogue.
- Site administrator: establish private storage, check environment capabilities, choose commerce and download configuration, manage permissions, backups and updates.
- Reader: find a book, see cover and metadata, open a comfortable accessible reading sample, optionally purchase, download the correct edition.

## First stable release: must-have

- Book library with draft/published/archived state, title, author(s), cover, description, language, identifiers (ISBN optional), categories/tags, edition and optional publication date. Allow editorial overrides; never invent missing metadata. Support title without ISBN.
- Guided upload (DRM-free supported EPUB 3, PDF/CBZ; phased per FORMATS.md); preflight, progress, clear fix instructions, retry without duplicate books.
- Metadata and cover extraction, manual editing, optional cover upload; separate import record from editable public book.
- Automatic default sample proposal, adjustable scope, real limited preview; reflowable chapters/sections or fixed-layout sequential pages. Preview every sample privately before explicit publication.
- Required visible sample watermarking (customizable attribution, default localized "Leseprobe"), without altering the master. Every approved public sample must show the mark. See PROTECTION.md.
- Public book page, eight view options, five design presets, visual snippets builder, Gutenberg blocks/shortcodes, accessible reader and theme styling. Reader and catalogue require no WooCommerce.
- Optional WooCommerce integration: create or link one virtual/downloadable draft product; price and tax category controlled by merchant; review and publish through authorized workflow. Deliver via WooCommerce after purchase.
- New revisions create separate immutable source file versions; explicit update preview, listing and sales association. Keep previous valid published version while import is processing or fails.
- Easy Mode default and reversible Advanced Mode, one-time role-aware setup, progress/saved-state feedback, local help and actionable errors. German (de_DE) validated first private pilot; French, Luxembourgish and English in subsequent phase. Basic performance, diagnostics, importer, UX and commerce tests.

## Wizard

| Step | Interaction | System behavior |
|---|---|---|
| 1 Upload | Choose supported EPUB, PDF or CBZ, or replace an existing edition | Validate format/support, store master privately, schedule import; show progress and clear errors |
| 2 Book details | Review extracted fields and cover | Fill known values; preserve editorial overrides on repeated imports |
| 3 Sample | Accept suggested first eligible sections/pages or choose manually | Show exact included units, create only approved derivative; watermark preview; disallow full sample unless explicitly selecting full public content mode (not MVP) |
| 4 Review | Review actual generated reader and listing | Verify publication state, derivative integrity and safe storage |
| 5 Publish | Catalogue only or sell | Keep product in draft until approved; display meaningful readiness checklist; link existing product only by deliberate selection |

## Default behavior

Default sample: choose at most first 10% of reading-order units, rounded up, capped at 12 fixed-layout pages or 2 reflowable sections; same fixed-page limit for PDF/CBZ; do not include the entire book by default. Allow manual selection up to one unit less than the entire work. For a one-unit reflowable book, require bounded text excerpt functionality or manual sample selection via a separately uploaded supported excerpt; if neither can generate a partial sample, block publication of sample. Never assume page numbers equal chapters in reflowable EPUBs. Units with tiny counts require creator review; exact selection is shown before publishing.

The creator can present a title without any sample or price. Do not display a buy action if WooCommerce is absent, inactive or product is unavailable. An opt-in book demo must always be clearly marked.

## Not in first release

EPUB editing; author collaboration; arbitrary EPUB multimedia and scripting; encrypted/title-protected EPUB; native mobile apps; audiobook generation; subscription or external marketplace; sales analytics beyond existing store reports; external conversion; print-on-demand; strong commercial DRM. Optional per-buyer stamps may be implemented after validated core commerce; do not delay the core flow for unsupported profiles. Later features must not compromise scope or introduce a paid dependency.

## Success measures

In usability testing, a first-time creator with a valid supported EPUB completes the flow without editing code or WooCommerce internals. Representative book and comic prototypes both produce correct samples. No hidden or unreleased content is available through public sample routes; a completed local test order grants only the purchased download.
