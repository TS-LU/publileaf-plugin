# Content protection and watermarking

## Product policy

Protect original files and control what is made public. Use real limited derivatives and visible sample watermarking for every public preview by default and as a required first-release behavior. Do not claim that watermarks, viewer controls or download limits prevent all copying. Do not implement proprietary/encrypted DRM or require a paid subscription. Never modify the master file. Identify and reject protected input outside the supported profile. Rights owners must have authority to publish the file and its sample.

## Layered model

| Layer | Behavior | Release |
|---|---|---|
| Private master | Original and full-size nonpublic resources inaccessible to unauthenticated direct requests; one private immutable version per format | Alpha |
| Public bounded sample | Only selected chapters/pages and required derivative assets, visible “Leseprobe” in every approved public preview; no master in client or public cache | Alpha (per format) |
| Paid delivery | Native WooCommerce authorised downloads, chosen version/format and merchant limits/expiry; no direct master URL | Commerce beta |
| Optional personalised copy mark | Per-order pseudonymous identifier and optional generic visible attribution, generated locally after eligible payment; no personal info by default, master untouched | Before 1.0 if validated per format; defer unsupported profiles explicitly |
| Strong DRM | Third-party encrypted reader ecosystem/licensing | Out of scope in free core; optional external adapter only if future community chooses and fully explains cost and limitations |

## Sample watermark — required

Easy Mode: enabled on all public samples, style recommended (small but conspicuous “LESEPROBE”, localized default), no settings required. Show the watermark in actual private preview before publish. The creator may choose brand/author line (e.g. “Leseprobe · © [author]”) or supported positioning/preset in Advanced, but not remove visible sample labeling from a public sample. No personal data by default; no guessed copyright author. Never obscure important text, panels, accessibility labels or page numbers; respect contrast and avoid excessive diagonal overlays. Provide two tested placements (bottom margin and corner/low-opacity repeated mark) when safe; default bottom margin and visible sample UI label. Watermark text uses translatable default in UI, while custom mark is book content; choose a reasonable default based on publication/preview language, not current admin locale, and persist the approved string.

The pilot burns the sample label into newly generated image previews. It uses the primary language code declared in the edition. For editions without a language field, it uses the public PubliLeaf language or the WordPress site language. German, French, Luxembourgish and English sample labels are built in, and other language codes use the English label. A site or profile language change leaves existing image marks intact.

- Reflowable EPUB: visible “Leseprobe” heading/label and unobtrusive recurring mark within each rendered included section plus semantic status, not CSS-only content hiding. Maintain selectable text, reading order and accessible headings. A mark displayed with HTML does not permanently protect copied text.
- Fixed-layout EPUB, CBZ and raster PDF: composite the visible mark onto each selected preview image locally before publication; keep original image/master separate. Keep aspect ratio and readability. Provide visible reader label/alt text where appropriate. Apply to page artifacts, not just outer UI; if image rendering unavailable, don't publish an unmarked derivative as if protected.
- True PDF/EPUB sample download (later): generate distinct validated limited file; mark its included content/metadata appropriately. Do not ship the whole source with pages hidden by viewer.
- Edition or mark changes invalidate the old draft sample and require regeneration + review. Prior published version remains until deliberate update. Withdrawn derivatives and public caches handled per architecture. No third-party watermark service or hidden tracking.

## Optional order marking (social DRM, not encryption DRM)

If shipping a tested format-specific adapter, creator chooses protection policy per edition. Default paid file delivery uses native access controls and original unless explicit marking enabled. Easy UI says “Kaufexemplare individuell kennzeichnen (optional)” with short explanation. Advanced merchant sees supported formats and policy. Generate opaque random copy identifier mapped privately to eligible order/file version; avoid names, email, billing address, phone, IP or other customer details in the file by default. No external lookup/traceback endpoint. Explain to merchant/buyer what information is included and stored, with consent/notice and documented retention tied to store policy and applicable law; do not infer compliance. Restrict lookup to authorised merchant/administrator, no public exposure. Keep order metadata in native APIs. Personalization should be deliberate and transparent, not invisible tracking.

Candidate format policies:
- EPUB: add a clearly visible ownership/copy note in a separate accessible section or supported text mark; maintain EPUB validity and metadata structure, revalidate output. No rewriting unsupported layouts or arbitrary identifier hidden in book content. 
- PDF: generate clearly marked local buyer copy while preserving legibility and, where possible, semantic accessibility and original print dimensions. Validate exact layout and file integrity. Simple PDF passwords/print restrictions are not durable sharing controls; do not default to them or require buyer unlock credentials that reduce reader compatibility.
- CBZ: optional visible individual mark on each generated buyer page, original remains immutable; validate resulting archive and quality. 
- Generation after confirmed eligible order with idempotent jobs and safe staged output; duplicate event does not create multiple identifiers or duplicate files. Authorised download should wait for ready copy only if explicit marking policy applies. Buyer gets comprehensible “Dein Buch wird vorbereitet” with retry/support path. Never imply buyer has been delivered a protected copy if generation failed. No silently changed original; configurable documented merchant resolution/refund path. Protect copy files and mapping under same private storage/access rules; do not reuse across orders. Re-downloading receives same permitted copy/version.
- Retention of marked copies and identifier mapping explicit, never include direct PII by default. If retention expires, do not claim traceability forever. 
- Target after core sales proven; tests verify uniqueness across synthetic purchases, deterministic retry and delivery mapping, integrity, marks visible where expected, privacy and fallback. If any capability isn't ready show unsupported option as absent with explanation. 

### What is implemented

Per product, not per edition: a product holds a fixed set of files. EPUB (reflowable and fixed layout) and CBZ; PDF files are delivered unmarked and the sales form says so. The copy is made while the download is answered instead of in a queued job, because it only adds a page and notes and does not re-encode pictures, so there is no “being prepared” state: a failure shows an error with retry and contact advice. The code is random, stored with the order and kept as long as the order. Decided by the project author on 2026-12-23: a merchant may additionally, per product and off by default, show the buyer's billing name on the owner page. This is the one exception to “no personal info”; it is visible, announced before the order and limited to the name. No visible mark is burned into comic pages or fixed layout pictures. Details: [Download limits and copy mark](COMMERCE.md#download-limits-and-copy-mark).

## Other approaches and trade-offs

| Method | Value | Limits / decision |
|---|---|---|
| Native WooCommerce download permission | Restricts server delivery to eligible purchaser | Does not prevent redistribution after download; mandatory for sale |
| Generic visible sample watermark | Clear indication of preview and ownership | Screenshots/copy may remain possible; mandatory for sample |
| Buyer-specific social marking | Deterrence and private copy-level attribution | Optional, not irreversible and not proof of wrongdoing |
| PDF password/encryption | Restricts opening before password known | Shared credentials and reader compatibility; PDF copy/print flags depend on viewer enforcement; not mandatory or preferred |
| Browser-only no-selection/no-right-click | Weak nuisance only | Not security; interferes with accessibility and ordinary reading; do not implement |
| Readium LCP | Standards-based interoperable DRM for supported EPUB/PDF/audio ecosystems | EDRLab membership/certification fees; browser LCP limitations; out of free-core scope |
| Adobe/Wipro eBook platform proprietary DRM | Controlled reader ecosystem | External ecosystem, compatibility/cost/vendor dependency; no requirement |

Sources: [EDRLab LCP overview](https://www.edrlab.org/readium-lcp/), [pricing](https://www.edrlab.org/readium-lcp/pricing/), [Readium specifications](https://readium.org/lcp-specs/), [Adobe platform transition to Wipro](https://helpx.adobe.com/il_en/captivate/kb/eol-faq-adobe-digital-editions.html), [qpdf documentation](https://qpdf.readthedocs.io/en/latest/), [WooCommerce digital delivery](https://woocommerce.com/document/digital-downloadable-product-handling/), [WooCommerce NGINX storage guidance](https://developer.woocommerce.com/docs/code-snippets/using_nginx_server_to_protect_your_uploads_directory/). No provider membership/service or DRM keys included in repository. Store setup verification and backups use PRIVACY.md/COMMERCE.md.


## Fixed-layout export in the current development build

The private export creates a separate complete copy for the supported single-image fixed-layout EPUB and CBZ profiles. Every EPUB raster image and CBZ page gets the same translucent diagonal text, composited into the pixels at the original dimensions. All package paths and non-image resources are retained. The export requires permission to edit the draft and preserves existing public approvals. The editor initiates each private download. Sold copies are marked in another way, see above. See [operator instructions](FOUNDATION.md#download-a-full-watermarked-comic-copy).
