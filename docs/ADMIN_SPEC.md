# Admin specification

## Information architecture

One top-level PubliLeaf menu. Render within WordPress admin; do not hide other plugins or replace wp-admin. Use role-aware pages and a small consistent header with current book/status if relevant, a per-user Easy / Advanced preference, and context-sensitive help.

| Page | German label / route slug | Easy | Advanced / permission |
|---|---|---|---|
| Library / home | Meine Bücher / publileaf | Primary landing; resume latest draft, add a book, list own accessible books | Search, sort, filter, pagination, list view, multi-edition overview |
| New book wizard | Buch hinzufügen / publileaf-new | Four steps | Wizard stays available; advanced direct editing after import |
| Edit book | Buch bearbeiten / publileaf-book | Readable summary and “Bearbeiten” links to steps | Tabs Details, Leseprobe, Verkauf (if supported), Versionen; same rules |
| Snippets | Einbinden / publileaf-embeds | Saved snippets plus visual builder | All layout and appearance controls, reusable presets and placement details |
| Help | Hilfe / publileaf-help | Short task-based guide and troubleshoot | Local docs and sanitized diagnostics link |
| Settings | Einstellungen / publileaf-settings | Only if capability permits: setup status and basic defaults | Settings, storage, compatibility, retention, publishing permissions; admin only |

No separate analytics or commerce dashboard initially. Link authorized users to native WooCommerce reports and order pages. Avoid empty hero banners, promotions, donation nags, tracking or forced notification emails. No automatic redirect on plugin activation; on first intentional visit, show a dismissible onboarding card in plugin scope, never nag elsewhere.

## One-time setup (administrator)

Keep host readiness outside everyday author workflow. On author view show only problem/solution in plain language and “Administrator kontaktieren”. On administrator view provide a checklist:

1. Required server and WordPress capabilities; supported versions and extensions; effective upload limits.
2. Private storage configured and independently verified; if not, do not enable upload, publication or delivery of originals as appropriate.
3. Default visible sample marking and sample extent (mandatory marking). Safe settings are preset; no technical decisions for the author.
4. Optional commerce detection and readiness. WooCommerce not installed/inactive is not an error for catalogue use. If store is chosen, check relevant download settings, authorised safe storage and indicate status of store/payment configuration; avoid pretending that detection equals a successful checkout.
5. Done: open library and add first book; remind admin to test with a synthetic book and local/test transaction.

For each check display Ready / Needs attention / Not applicable / Not checked. The administrator sees a short reason, recommended action, and a “Prüfung wiederholen” button. Host settings requiring server access are explicitly marked. Do not offer hidden automated changes to WordPress settings, payment credentials, permissions or production web server. The plugin cannot infer legal compliance.

## Library screen

Empty state: “Dein erstes Buch ist nur wenige Schritte entfernt.” Show “Buch hinzufügen” and one sentence on supported book files. Avoid fake books inserted into actual content. Offer an explicitly fictional, local demo only if isolated and removed automatically from library when done; no real published demo.

Non-empty: heading “Meine Bücher”, primary “Buch hinzufügen”, search title/author, filter state (Alle, Entwurf, In Vorbereitung, Veröffentlicht, Archiviert), optional sales filter when WC active. Default sort last edited descending, list pagination server-side. Accessible table or compact responsive list. Each row cover, title/authors, state, sample state, last updated; primary row action “Weiter bearbeiten” for draft or “Bearbeiten” for published, contextual action “Leseprobe ansehen”. Keep technical IDs in Advanced only. No accidental publication from a row action. Archive with explicit consequence and undo when applicable; permanent deletion separate with impact summary. Do not erase historical purchased editions just because the catalogue entry is archived.

Suggested empty/filter messages: “Keine Bücher gefunden. Suche ändern” and “Noch keine Leseprobe erstellt”. Show no WooCommerce column if inactive. If a previously linked product exists and WC was deactivated, show nonblocking note “Verkauf derzeit nicht verfügbar”; public catalogue remains intact.

## Roles and mode separation

Use capabilities plus per-book ownership/authorization, not role names as truth. Provide default mapping for admin and an author/publisher role only after review. Consider existing WordPress editors and shop managers explicitly in capability tests.

- Author/editor: create/read/edit own or assigned drafts, create and review private samples. Cannot change global config, manage another author's books, publish without publish capability, or alter store settings/orders.
- Publisher (permission): approve/version/publish assigned or accessible books; does not automatically manage shop.
- Merchant (Woo capability): create/link/edit related products according to ownership/permissions; only authorized publication if both required capability sets.
- Admin: configure PubliLeaf and storage; cannot skip safety checks just by switching mode.
- Easy vs Advanced is UI only. Persist a versioned per-user preference; switching preserves edits, active draft, selected sample, snippet config and stage. Advanced changes are shown in Easy summary when relevant; never silently revert. Every restriction enforced server-side.

## Interaction conventions

- One primary button per current task, secondary Back / Save draft / Cancel. Save on step transition and at deliberate boundaries; debounced autosave of editable metadata on a confirmed draft where supported. Announce “Entwurf gespeichert” only after successful save. Show timestamp and unsaved state; never silently ignore failures.
- Resumable wizard state stored server-side per draft with current milestone, last successful selection and revision/concurrency token. Refresh, back, session expiry, tab crash and return tomorrow cannot destroy the last saved work. Warn on leaving with unsaved edits; no beforeunload prompts after successful save. Upon stale concurrent revision show “Dieses Buch wurde in einem anderen Fenster bearbeitet” and offer reload/review or save separately; do not silently overwrite.
- Back allowed to completed stages. When changing source file, sample options, or sale intent invalidates later stage, show what must be rechecked. Do not re-run heavy processing until needed; maintain previous published revision. Preserve edits on validation errors and restore focus.
- Progress: determinate upload bytes if genuinely measurable; named stages (“Datei wird gelesen”, “Buchdaten werden übernommen”, “Leseprobe wird erstellt”) when no accurate percentage. No fake percentage or countdown. For long work allow leave/return and provide useful status. Retry only failed stage with idempotent jobs; avoid duplicate book/product. Cancel staged processing only with clear impact.
- Buttons cannot claim success or navigation until authoritative result. Mark temporarily disabled controls with reason/readiness near action, not tooltip-only. Keep published versus draft versions obvious.
- For optional sections use clear “Überspringen” or “Kein Verkauf / Ohne Leseprobe”. Required checks cannot be skipped.
- Focus: after a stage advance place focus on new heading or first meaningful control; after an error on error summary with links to fields, then individual fields. Use status announcements sparingly; do not reannounce entire screen on progress polling. Modal only for concise confirmation or preview if necessary.
- Reusable components: page header; breadcrumb/back; status chip with text; cover card; form field label/help/error; progress stepper; action bar; confirmation summary; accessible file selector with optional drag/drop (not sole input); state panel; design selection tiles; preview viewport switch; help drawer/disclosure.

## Help and microcopy

Three levels of help:
1. Inline helper below fields for essential meaning and consequences. Visible all the time, translated and linked to input. Never hide critical rights, file limits, public/private meaning or payment details.
2. Short supplementary tooltip for an icon or unfamiliar label; keyboard focus + hover, Escape dismissal, no interactive content, never sole means of understanding. A text-labelled help button/disclosure works by touch and keyboard. Use accessible names for icon-only buttons. Do not add a question mark to every field.
3. Local context guide “Was ist das?”/“So funktioniert's” with 2-4 sentences, example, or specific troubleshooting link. Avoid external network dependency; include task steps and definitions. Documentation may link externally as optional user action.

Use everyday German, consistent informal “du”, nonjudgmental wording, short active sentences. Don't blame users or make promises “100% sicher”. Error format: what happened + whether existing draft/source is safe + next action. Technical diagnostics available separately for authorized maintainers; never show file paths, sensitive details or raw exception trace to authors.

| Event | Author-facing example |
|---|---|
| Wrong file format | “Diese Datei wird nicht unterstützt. Wähle eine passende EPUB-, PDF- oder CBZ-Datei aus.” |
| Unsupported publication | “Dieses Buch verwendet Funktionen, die PubliLeaf noch nicht anzeigen kann. Dein Entwurf wurde nicht veröffentlicht.” Provide supported profile link. |
| Storage blocked | “Bücher können noch nicht sicher gespeichert werden. Bitte lass die Einrichtung von einer administrierenden Person prüfen.” |
| Background job paused | “Die Verarbeitung wartet noch. Dein Entwurf bleibt gespeichert. Du kannst später weiterarbeiten.” |
| Sample failure | “Die Leseprobe konnte nicht erstellt werden. Dein Original bleibt unverändert. Versuche es noch einmal oder veröffentliche zunächst ohne Leseprobe.” |
| Connection interrupted | “Die letzten Änderungen wurden noch nicht gespeichert. Prüfe deine Verbindung und speichere erneut.” |
| Missing payment readiness | “Die Verkaufsfunktion ist noch nicht bereit. Du kannst dein Buch trotzdem präsentieren.” |
| Published | “Dein Buch ist jetzt sichtbar.” Show actual actions “Buchseite öffnen”, “Buch einbinden”, optionally “Shopprodukt öffnen”. |

The copy inventory is in UX_COPY.csv. Add new strings there when a flow changes; actual implementation uses WordPress translation utilities, not CSV as runtime dictionary.

## Technical UI implementation

Keep PHP settings native and use locally bundled, scoped scripts/styles only on PubliLeaf pages. For complex wizard and visual builder, prefer small WordPress-provided component/element/i18n and API-fetch packages; no duplicated React runtime or large third-party page-builder dependency. Use stable documented APIs for the minimum supported WordPress version, build with WordPress scripts if suitable. No global CSS, global keyboard handlers, or admin bar hijacking. Keep page-level HTML semantics; validation is authoritative on server, not just JavaScript.

Use stable mode/step/action identifiers independent of labels. Separate UI from application services and shared config validation. Provide consistent response state and accessible messages. Make authentication expiration recoverable by saving server-confirmed drafts; no indefinite page spinners. Tests in UX_QA.md apply to all screens including Gutenberg inspector.
