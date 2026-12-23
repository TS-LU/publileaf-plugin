# Publishing assistant: detailed flow

## Pilot implementation

The assistant is available from **Add a book** and from each saved draft in the library. It has four steps: file, details, reading sample and publish. It lives in `src/Assistant`, renders for any base address and is embedded by wp-admin; a page of another plugin or theme can embed the same screens with `handle_request()`, `enqueue_assets()` and `render()`. Where the server cannot render PDFs, the screens also need a script module, so the host page has to print script modules as `wp_head()` and `wp_footer()` do.

A new book starts with the file; the draft takes its title from the file metadata or name, and a rejected file creates no draft. Each rendered upload form carries a token, so a resent request returns the same draft, and the file fingerprint finds an earlier upload after a reload. Reopening the draft resumes at the next incomplete step, based on the saved edition, details and sample decision. A form that no longer matches the draft publishes nothing.

The publish step shows what readers will see and has one tick each for the book page, the cover and the reading sample. Accounts with `publileaf_publish_books` publish with one button; others save the version for approval. A change of file, details or sample ends that request. **More settings** opens the same draft's one-page editor, which keeps the optional catalogue fields and the WooCommerce controls.

The pilot uses synchronous uploads and sample generation, with at most 12 sections or pages, never all. Section names and first words in the sample step, and the accessibility and usability trials, remain open. A request larger than the server's POST limit is rejected by WordPress before PubliLeaf sees it. The detailed flow below describes the release target. It predates the approved four-step design, which replaces its stages 4 and 5 with one publish step.

## Entry and completion

Start from “Buch hinzufügen” or “Entwurf fortsetzen”. Each new upload creates or attaches to exactly one authorized draft. On initial screen show a short explanation, progress tracker and optional “Hilfe”. No automatic publication. Existing public revisions remain live until replacements are explicitly approved.

| Stage | German heading | Primary action | Secondary actions |
|---|---|---|---|
| 1 | Buchdatei auswählen | Datei prüfen und übernehmen | Abbrechen (before upload); later Entwurf speichern |
| 2 | Buchdaten prüfen | Weiter zur Leseprobe | Zurück, Entwurf speichern |
| 3 | Leseprobe erstellen | Leseprobe erstellen / Weiter ohne Leseprobe | Zurück, Entwurf speichern |
| 4 | Buch und Leseprobe ansehen | Weiter zur Veröffentlichung | Ändern: Buchdaten / Leseprobe, zurück, Entwurf speichern |
| 5 | Veröffentlichen | Buch veröffentlichen / Buch und Shopprodukt veröffentlichen (as authorized) / Entwurf zur Freigabe speichern | Zurück, Entwurf speichern |

A final summary/confirmation lives within stage 5, not a surprise sixth mandatory stage. Actual success screen is distinct and contains relevant book/embedding/commerce actions.

## Step 1: import

Show “Wähle die fertige Datei deines Buchs.” The author selects local file through an accessible picker (drag-and-drop optional). Display effective max upload size and supported profile, summary of original staying private. On selection show filename, size, remove/replace action. Upload and determine whether supported. Display real upload progress where available, then named processing states; “Du kannst das Fenster schließen, sobald der Upload gespeichert ist.” Do not imply work is durable before upload confirmation.

Supported files in the phased wizard: EPUB, PDF and CBZ; show available formats and capability checks described in FORMATS.md. Private storage and validation are mandatory. Detect original metadata, eligible reading order type and cover. If title is missing, manual input next step; if author/ISBN/description absent, leave blank. If missing cover, offer upload/placeholder; no invented illustration. Check existing file fingerprint to identify already imported source; offer “Vorhandenen Entwurf öffnen” or explicit new edition rather than quietly duplicate. Invalid format / size / unsupported profile: retain prior draft and show correction. For re-import of live title, create a new draft edition; show existing edition remains public. Author cannot make arbitrary storage paths or server settings.

## Step 2: book details

Keep only essential fields visible initially, populated from valid metadata. Label input and state source (“Aus EPUB übernommen”, “Bearbeitet”, “Nicht vorhanden”); not noise in every row, use small grouped hint. “Überprüfe Titel und Cover – so sehen Leserinnen und Leser dein Buch.”

| Field | Easy | Advanced | Rules/default |
|---|---|---|---|
| Title | Visible required | Same | Nonblank, editable; show on public title, no fake placeholder values |
| Author(s) | Visible, optional | Multiple explicit contributors | Extract, edit; absent data remains absent; do not infer WordPress account name |
| Cover | Visible | Same + crop/display options | Use extracted cover if supported; replace with authorized image, alt text editable; maintain original aspect ratio |
| Description | Visible optional | Same | Extract if present; semantic sanitized allowed formatting; easy plain text; no fabricated content |
| Book type | Read-only detected | Same, show compatibility | Reflowable text versus supported fixed layout; user cannot force unsupported profile |
| Language | Visible if detected, optional | Editable valid tag | Prefer extracted publication language; UI language independent |
| ISBN / identifier | Under “Weitere Buchdaten” | Visible | Optional; validate supplied ISBN appropriately without requiring one; do not invent |
| Publisher, edition, date | Under “Weitere Buchdaten” | Visible | Optional; preserve precision/format, localized display |
| Categories / tags | Optional collapsed | Visible | Choose or create only with permission; no unknown taxonomy data |
| Cover alt text | Visible helper when cover exists | Same | Default meaningful alternative using title if appropriate, author can edit; avoid redundant alternative when adjacent identical text |
| Public listing URL | Not shown until available | Proposed slug with collision check | Public title page generated using theme; no arbitrary URL or template code |

No external metadata lookup. Store original imported metadata separately from editable public fields. On re-import show changes and preserve manually overridden values; allow author to choose imported replacement per field.

## Step 3: actual limited sample

Show recommendation in human terms, e.g. “Empfohlen: die ersten 2 Kapitel” or “Empfohlen: die ersten 6 Seiten”. The numeric counts are always computed from actual eligible units; no fictitious fixed percentages. Use existing default: ceil(10% of reading-order units), capped at 2 eligible reflowable sections or 12 fixed-layout/PDF/CBZ pages, never all. Respect non-content exclusions and explicit user review. For a one-unit reflowable book, require bounded excerpt or approved separately supplied excerpt; otherwise allow catalogue without sample. No sample is valid for catalogue/sale; public sample action absent. Clarify that page count depends on e-reader for reflowable content.

Easy options:
- “Empfohlene Leseprobe” preselected when eligible.
- “Selbst auswählen” opens list of chapters/sections or thumbnail pages with readable labels, content count and selected count, range controls where useful. Show exact included units in summary before generate.
- “Keine Leseprobe anbieten” (explicit; no generate). Preserve existing draft configuration if user returns.

Advanced options: start/end range or individually selected eligible units, source selection warnings, allowed marking text and an initial safe opacity/placement preset only if renderer supports; never provide a bypass of actual bounded sample. Keyboard alternatives to drag, visual thumb and textual label. Required visible marking “Leseprobe”; generic text, no buyer information; no disable switch for public samples. Explain: “Die Leseprobe enthält nur ausgewählte Inhalte. Sichtbare Hinweise können Kopieren nicht verhindern.”

On selection update summary but do not rebuild on every keystroke. “Leseprobe erstellen” triggers background task for approved selection; use immutable generated derivative, wait for real success before review. Running -> ready or actionable error. Allow regenerate/retry and retain prior valid draft when possible. On changing content selection, mark review stale and never publish old derivative as newly selected sample. If no eligible sample, explain and allow catalogue-only mode or supported export correction.

## Step 4: review

Review actual rendered draft listing and actual generated sample; do not show synthetic sample or full original as if public. Preview unavailable while generation pending. Include clear note “Nur für dich sichtbar – noch nicht veröffentlicht”. For published edition revision show current live version separately and prepared version. Tabs or buttons “Buchseite” / “Leseprobe”; desktop/mobile preview viewport, fit/zoom for fixed-layout and text size for reflowable. No need author to inspect technical manifest. Show actual included count, marking and visibility.
- Summary lines: cover, title, author, description; sample (included units and label / none); publication readiness.
- Each line optionally “Ändern” opens appropriate earlier form and returns here after relevant save/rebuild. Keep selection.
- “Weiter zur Veröffentlichung” only if appropriate validation and derivative readiness confirmed. No reliance on a cosmetic checkbox as sole access check.

## Step 5: publish intent

Show two clearly described outcomes:
1. “Buch präsentieren” (default): publish book page/catalogue, optional sample. No sale.
2. “Buch verkaufen” (only if WooCommerce compatible): request native virtual/downloadable draft product. Explain “Kauf, Bezahlung und Dateidownload laufen über deinen WooCommerce-Shop.”

When selecting sale: show price field (formatted in WooCommerce store currency), sales readiness in plain language, associated product if intentionally linked. Use merchant-configured tax and delivery settings; Advanced authorized merchant may choose applicable tax class, limit/expiry and existing product association. Unconfigured store, missing permission or storage fails commerce readiness; offer catalogue or draft and link merchant to native setup. Do not automatically install WooCommerce or configure payments. Price zero only via explicit supported free-order decision, no accidental price of zero. For multi-format editions show exactly the selected paid variants; select a verified sample source. Optional paid-copy marking only when enabled and supported (PROTECTION.md). Never assume a buyer can download until local test and actual configuration are validated.

Final review summary: visibility, title, sample includes, optional amount and currency, whether product will be created or linked, known warnings or blockers. Show exact labels and change links. For user without publish capability, primary “Zur Freigabe speichern”; never fake published. For intended public action ask clear final confirmation (“Dieses Buch und die ausgewählte Leseprobe werden öffentlich sichtbar. Möchtest du veröffentlichen?”). If sales also enabled, name both outcomes. No bulk unintended activity.

If catalogue publication succeeds but commerce draft fails, present accurate partial result and recovery; no false all-or-nothing success. Do not expose a buy button until native WooCommerce product and download readiness are confirmed. If failure before publication, existing live revision continues. Repeated click/upload/job must be idempotent.

## Completion screen

After authoritative success:
- “Dein Buch ist veröffentlicht.” (catalogue) / “Dein Buch und das Shopprodukt sind veröffentlicht.” (both)
- Actual buttons: “Buchseite öffnen”, “Buch einbinden”, “Zur Bücherübersicht”; conditional “Shopprodukt öffnen” with authorized path.
- “Buch einbinden” starts visual snippets builder with this book preselected. Never silently insert into pages. 
- If saved as draft / for review, state draft, next task and resume action; no public URL for private material.

## Flow state and transitions

Use explicit per-draft state and version token. Example conceptual states: draft_empty -> uploading -> stored -> inspecting -> details_ready -> sample_configured -> generating -> review_ready -> publication_requested -> published. Job errors are recoverable typed states, not lost workflow. A no-sample state can proceed from valid details to review. Reset later readiness on source/sample/editorial changes where relevant. Draft APIs must enforce ownership, status and parameter validation; UI does not replace backend checks. Save only confirmed states, not a client-side promise. Maintain separate commerce state, sample state, version state and public book visibility.

Back/forward: after successfully saved progress, allow explicitly revisiting earlier stages; preserve data; re-review affected steps. Lost connection, browser close, re-login, long tasks and concurrent editing all have tested recovery behavior. Do not require the creator to manually delete or restart a book to retry.
