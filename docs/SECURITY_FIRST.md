# Security-first engineering and release gates

Security is a first-class acceptance requirement, not a final-stage add-on. PubliLeaf handles unpublished creative works, public previews, file uploads, and paid downloads. Loss of unpublished work or disclosure to parties without permission is a critical failure. Build and verify the core boundaries before enabling file handling, public preview or commerce. No release on the basis of UI checks alone.

## Trust boundaries and controls

| Asset / boundary | Risk | Required preventive control |
|---|---|---|
| Original EPUB/PDF/CBZ, draft editions, generated buyer copies and backups | Unauthorized access, accidentally public uploads | Private storage outside webroot preferred; independent host verification; file ownership and non-public responses; no public attachment URLs; no original in public viewer, cache, metadata/log/API |
| Uploaded publications and content | Untrusted archive, complex parser input, resource exhaustion or active content | Allowlisted formats and inspected content, size/entry/page/pixel/time budgets, constrained local processors, no remote fetch/script execution; use reviewed libraries; clean incomplete staging; fail safe |
| Public sample | Disclosure of omitted pages or resources, public cache incorrectly shares drafts | Real selected derivative built separately; verify output manifest and permitted selected content, mandatory watermark; only published revision resolver; no draft endpoint in public cache |
| Book/snippet/admin API | Unauthorised changes to another user's draft, publication, storage, product | Scope every read/write to capability plus object, ownership and status. Separate display mode from authorization; explicit permission callbacks, server-side state and validation; native anti-CSRF checks |
| Embeds, reader and metadata | Untrusted values presented as executable markup or unsafe links | Typed allowlisted attrs and formats, escaped output by context, constrained semantic markup, local safe asset references, correct response content types; no arbitrary custom code |
| Jobs and purchases | Duplicate processing/payment entitlement assignment, unexpected revision or incomplete marked copy | Authorized state transitions, idempotency, bounded queue, version checks, native WooCommerce entitlements, accurate status/retry; no duplicate checkout implementation |
| Private copy IDs and logs | Leaking customer details or sensitive metadata | No PII by default in copy; limited authorised mapping and retention; redact diagnostics; safe export; no third-party telemetry |
| Plugin updates/dependencies | Compromised or unlicensed components | Minimize and pin dependencies, review sources/licenses, documented reproducible release artifact and audit; no runtime remote code or untrusted updates |

## Implementation constraints

1. Require WordPress capabilities per operation and per-object authorization under actual site/multisite context. Nonces protect requests against unintended submission, not a replacement for authorization. REST routes use explicit permission callbacks; public routes resolve only public metadata and approved derivatives. Any inaccessible or unpublished item returns a neutral response, not existence or path details. No anonymous state-changing routes.
2. Validate requests server-side; sanitize acceptable content; escape output for HTML, attribute, URL and JavaScript context using WordPress APIs; use parameterized database operations and typed schema. Reject malformed or unsupported states. Do not copy entire file/meta/API objects into client state. Don't register publicly readable meta for private source references.
3. Enforce format-specific validation and resource limits before and during processing. Parse all documents/archives as untrusted. Review parser/security options, externally referenced content disabled, local processing only. Isolate processing with least privilege, limited temporary storage and bounded time/resources; keep binaries updated and use validated argument interfaces rather than interpolated command strings. Do not expose host paths or command output to unprivileged views.
4. Store originals, draft artifacts and buyer copies separately from approved public artifacts. Preflight test actual external HTTP protection and host/cache configuration on authorized local/staging sites; protect all served domains, proxies and storage variants. A protected storage claim must be demonstrated, not assumed from a directory name or Apache-only rule. Fail closed if unable to prove readiness. Guide admin rather than changing server config automatically.
5. Native WooCommerce checkout, entitlement, order status and file delivery APIs; test policy with pending/cancelled/refunded orders and expired download permissions. Keep order access and file metadata private, no sensitive order/account info in block/snippet output. Validate existing product linkage and version assignments; preserve existing sales data.
6. Only approved local assets. No analytics, profiling, CDN, tracking pixels, sharing files with third-party processors or mandatory SaaS. Publish a privacy note and data-retention options. Don't introduce secret tokens or personal data into documentation/fixtures/backups. 
7. Admin controls must prevent accidental exposure: draft first, explicit review, publication readiness, confirmation and correct partial-result reporting. Release operations preserve old published version until replacement passes all checks. Clearly separate archive/unpublish from permanent removal.

## Release process

- Every new version updates `README.md` and `CHANGELOG.md` in the pull request that raises the version number. Check the changelog against the pull requests merged since the previous version.
- Each implementation milestone begins with review of relevant trust boundaries, tests for normal and denied cases in a disposable local environment and a documented design/architecture decision for new risky dependencies.
- Use WordPress coding standards, PHP unit/integration and browser tests, official [Plugin Check](https://wordpress.org/plugins/plugin-check/), dependency auditing (Composer/npm where used), and manual security-oriented code review. Pin reviewed versions and CI actions; keep credentials limited, no privileged secrets for untrusted PRs. Audit licenses and inventory third-party files. Use GitHub security tools when available for the actual repo/plan; use free local alternatives where private-repo features are unavailable. Do not require paid security scanning.
- Review actual production build, ZIP contents and public/read access. Verify updates/migrations, safe cleanup, recovery/restore, supported hosting and version matrix. Testing occurs on authorised disposable/local/staging instances; never operate on unrelated sites.
- No unresolved critical/high findings that affect confidentiality, authorization, file integrity or purchasing; other findings triaged with written decision. Fix privacy/security regressions before adding optional UX features. A passing automated tool alone is not sufficient.
- Before public release: enable and verify private vulnerability reporting or document private maintainer contact, support policy and coordinated fixes in SECURITY.md. Publish only validated release artifacts and version notes; maintain update support and security advisories. Do not claim formal certification.

## Security acceptance

| ID | Check | Pass |
|---|---|---|
| S01 | Threat model and storage preflight on target hosting | Private originals/copies not accessible through public delivery; unsafe host blocks applicable action |
| S02 | Role/object access for author, publisher, merchant and admin | Authorized operations only, deny inappropriate book/product/preview access with no disclosure |
| S03 | Input, format and resource validation review | Unsupported input safely rejected and existing state preserved; no external resource fetching |
| S04 | Public rendering & sample isolation | Only approved derivatives and metadata; no masters, omitted files, drafts, order details or private paths in public surface |
| S05 | Commerce and revision lifecycle | Entitlement, correct edition, protected downloads, recoverable jobs, repeat operations safe |
| S06 | Dependency, code, plugin-directory and license review | Reviewed pinned dependencies; relevant checks passed and findings resolved/triaged; no paid runtime dependency |
| S07 | Backup, update, error, logging and deletion review | No confidential records in diagnostics; usable recovery, explicit destructive actions, retention predictable |
| S08 | Release approval and reporting | Actual test evidence, scope/known limitations documented, private report channel checked, no severe unresolved risk |

Sources: [WordPress plugin common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/), [nonces](https://developer.wordpress.org/apis/security/nonces/), [capabilities](https://developer.wordpress.org/plugins/security/checking-user-capabilities/), [custom REST endpoint permissions](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/), [OWASP file upload guidance](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html), [WooCommerce protected download handling](https://woocommerce.com/document/digital-downloadable-product-handling/), [NGINX storage](https://developer.woocommerce.com/docs/code-snippets/using_nginx_server_to_protect_your_uploads_directory/), [GitHub dependency review availability](https://docs.github.com/en/code-security/concepts/supply-chain-security/dependency-review).

## Checks on uploaded books

The check of styles and markup in uploaded books is a second layer of protection, not a guarantee. Reading programs differ from each other and from the check. Residual risk, accepted: a creator who crafts a file on purpose could make a buyer's reader contact a remote server, so that the creator learns when and from where the book is read. The known way is a reader that treats a page as HTML. Only accounts with the right to create books can upload, and the website itself never renders the original file. See [EPUB.md](EPUB.md).

## Optional uploads storage (1.8.0)

The sole webroot exception is the selected dedicated child `wp_upload_dir()['basedir']/publileaf-storage-<random>`; existing selected `publileaf-storage` paths remain supported. It requires local deny files, strict permissions, explicit confirmation and a complete successful HTTP protection check, including the configured uploads URL. Unlike outside-webroot storage, an inconclusive probe cannot be overridden by confirmation or config constants. Missing guards, an exposed result or an incomplete initial check close reads and writes. Scheduled maintenance repeats completed checks daily and incomplete follow-ups hourly, retaining the completed result during a retry and displaying an administrator notice. The folder also includes an index file. Other webroot paths and symlink candidates remain rejected. Hosting aliases and caches still require independent host verification; no server changes are made by the plugin. S01 regression cases cover exposed, silent, protected and subsequently unprotected storage.


## Reader index and PDF batches (1.8.0)

Public indexes bind separately stored image bytes to dimensions and SHA-256 fingerprints. Approval writes every asset before changing the public pointer. Missing or changed index/image data is rebuilt only from the original snapshot after checking its approval fingerprint; recovery stays unavailable if that original is missing or fails validation. Legacy conversion preserves the approval fingerprint, locks index/transient writes and serves the original if the lock is busy. Withdrawal remains authoritative and removes derived indexes as well as images. Batch upload requests require object access, a book-bound nonce and the selected PDF edition. Checked length-prefixed frames stay under private storage, editor-specific preparation names, account/disk allowances and the existing working-file cleanup. Final assembly rejects conflicting or missing frames and re-encodes and watermarks each selected image. Regression evidence: `sample-index.php`, `wordpress-org-http.sh` and `tests/browser/pdf-upload.cjs`; release status remains subject to S01–S08.

## Staged CBZ sample generation (1.8.0 review follow-up)

S02/S03: the staged AJAX action requires `Catalogue\EDIT_BOOKS`, editable-book access and a book-bound nonce before storage access. Canonical integer selections and edition fingerprints are validated server-side; filenames are derived only from checked numeric positions and SHA-256 digests. Private source integrity is checked on each stage and completion retry. Archive/image limits remain active alongside a proactive wall-clock budget and a 25-page cap. Pending descriptors are bounded metadata; individual marked JPEGs and final snapshots retain disk/account checks, symlink rejection and atomic writes.

S04/S07: every stage and cleanup takes the edition lock, keeps the prior preview until final assembly and preserves explicit public approval. Pending work is discarded on selection/file changes, sample withdrawal and book deletion. Completion retries verify the private snapshot fingerprint instead of generating pages twice. Synthetic integration and browser cases cover authorization, stale editions, lock conflicts, resumability, deadline yielding, separate approval and cleanup; the large-comic regression exercises the real AJAX endpoint rather than assembling batches outside the publisher path.
