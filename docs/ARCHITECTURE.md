# Architecture and data model

One WordPress plugin, modular internally. All functionality resides in the plugin, not the theme. Load the commerce integration only if WooCommerce is active and supported. No remote service or separate frontend framework is required.

## Suggested layout (future source)

```
publileaf.php
src/
  Bootstrap/         activation, dependency checks, migrations
  Admin/             menus, wizard, permissions, notices
  Catalogue/        book records, metadata, revisions, listings
  Import/           format adapters, inspection and capability/profile validation
  Storage/          private master and generated artifact lifecycle
  Preview/          selection, marked derivative construction, renderer
  Embeds/           shared configuration, views, style presets, public renderer
  Jobs/             scheduled processing, retries, status, cleanup
  Commerce/
    WooCommerce/    product sync and delivery integration
  Http/             routes and authorized asset responses
  Support/          diagnostics, accessibility, translation helpers
blocks/              book, catalog, sample and saved snippet
assets/              locally bundled styles and scripts
languages/           translation templates
tests/               unit, integration, end-to-end fixtures
```

Prefix PHP namespace `PubliLeaf\\`, options/actions `publileaf_`, text domain and package slug `publileaf`. Use a small Composer autoloader if helpful; no runtime installation commands, remote package pulls or Java requirement by default. Verify exact support bounds when implementation starts. Proposed floor PHP 8.3, stable WordPress and last two supported release lines, WooCommerce versions supported by the tested WordPress/PHP matrix. Include ext-zip, ext-dom/libxml, and image processing capability in environment checks. Do not advertise a higher minimum or tested range until confirmed.

## Data

- Book: a custom post type, with public metadata; registered metadata types and access checks. Author(s) and identifiers explicit, no inference from site users.
- Edition: immutable revision identifier, book id, one or more immutable format assets (storage ref, format, checksum, supported profile, extracted metadata), publication state and timestamps. Explicit sample source and permitted sale variants. References only; no source path serialized publicly.
- Sample: version id, edition ref, approved selection, artifact manifest, marking configuration, job fingerprint, state. Public listing references a published sample only. Public resource IDs cannot resolve arbitrary source paths.
- Snippet: stable identifier, validated config schema, view and style, active revision and owner; public source eligibility evaluated at render time.
- User presentation preference: per-user/per-site Easy or Advanced; no authorization change; saved draft stage and revision managed server-side.
- Optional product association: WooCommerce product id, edition/download mapping, explicit sync policy. Product is not the book or canonical metadata record.
- Processing jobs: identifier, operation, progress, bounded diagnostic and retry state, idempotency key and lock. Prefer the WordPress Action Scheduler library (version/license reviewed and compatible with installed instances); fallback to documented WordPress scheduler if needed. No separate daemon assumed. Explain cron delays on low-traffic sites.

Use custom tables only for lifecycle records when needed for atomic versioned operations; document schema and migrations, retain standard post type for public catalogue. Migration must be repeatable, reversible or recoverable through backups; no destructive migration on activation.

## Lifecycle

Upload -> staged -> inspected -> metadata reviewed -> sample requested -> sample ready -> explicit review -> published.

All errors stop the transition. A replacement edition remains draft until the author confirms. Existing published editions remain intact. Publish/rollback switches a version reference atomically; cleanup only unreferenced artifacts, subject to retention and purchase rights. Do not schedule indefinite jobs during deactivation; preserve content and order links. Uninstall retains data by default; separate, deliberate, documented deletion after backup and dependency check.

## Integration contracts

Storage has explicit methods for private originals, staging, derivative manifests and controlled reads. PreviewBuilder accepts a validated edition and approved selection and returns immutable derivative reference or typed error. Catalogue handles publication and public listing read model. Commerce adapter accepts only ready editions + authorized mapping and must surface validation errors without mutating unrelated products. Use native WordPress REST routes with per-operation permissions; no anonymous writes.

## Resilience and performance

Bound upload, processing, memory and generated artifacts by configurable hard ceilings (see EPUB.md). Work in short, resumable jobs. Cache only immutable public assets and validated metadata. Never place master or private previews in public caches; invalidate sample links or caches on withdrawal. Deliver health notices for storage, permissions, jobs and format limitations.
