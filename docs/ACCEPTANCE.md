# Acceptance and quality gates

Use synthetic files only. Run locally and in CI. Record actual environment versions, pass/fail and any coverage gaps. Proposed requirements below are not completed tests.

| ID | Verification | Expected |
|---|---|---|
| A1 | Install / activate / deactivate with supported PHP and WordPress, no WooCommerce | Catalogue usable, no errors, no forced external call; uninstall default preserves work |
| A2 | Host with missing dependency / unavailable secure storage / strict upload limit | Clear preflight status, safe failure, no originals public |
| A3 | Import valid synthetic reflowable book with cover | Correct metadata, draft only, original unchanged and private, bounded processing |
| A4 | Malformed / unsupported / over-limit input, retry/cancel | Safe error, no partial public output; recoverable job, no duplicates |
| A5 | Book roles, private preview, public API and permission review | Only authorized book editor may change drafts; publication requires permission; private data is not disclosed |
| A6 | Choose 2 of 6 text sections, regenerate | Preview contains selected text and needed assets only; no omitted section markers, source metadata or master link; navigation limited |
| A7 | Choose 2 of 6 fixed-layout pages | Correct order, readable image aspect ratio, mandatory visible sample mark; no omitted pages or resources |
| A8 | Missing cover, Unicode, right-to-left and short books | Visible editing tools; unsupported or too-short samples handled explicitly; no invented metadata |
| A9 | Publish/unpublish, replace and roll back edition; cache review | Explicit review needed; failure preserves old version; public derivatives withdrawn as expected |
| A10 | Browser/mobile/tablet, keyboard and screen-reader walkthrough | Accessible catalogue, viewer, navigation, wizard, meaningful empty/error states; no external tracking |
| A11 | Enable WC, create optional product, disable WC later | Virtual/downloadable draft product, correct association and ready checks; catalogue unaffected |
| A12 | Local checkout and delivery using test payment | Eligible buyer gets file; native emails and download history; original bytes unchanged |
| A13 | Pending, unpaid, invalid, expired or refunded purchase states | Respect WooCommerce configured entitlements; no unauthorized direct access; documented behavior |
| A14 | Edition revision with existing purchases, repeated job/order event | No accidental product duplication, preserve old access per policy; no silent revision reassignment |
| A15 | HPOS on/off and classic/block cart+checkout, supported versions | Native commerce compatibility tested before claiming it |
| A16 | Managed Apache/Nginx hosts / reverse-proxy storage and backup restore | Storage remains private, URLs work as intended; recover metadata and artifacts from backup |
| A17 | Code quality, dependency and distribution review | WordPress coding standards, unit/integration/E2E tests, license inventory, build reproducible, no private assets or misleading branding |
| A18 | Clean-install usability trial and release documentation | Nontechnical author imports, reviews, samples and publishes a text book and fixed-layout example; clearly documented limitations and safe recovery |

For each milestone, update a short report with commands, commit, evidence and known gaps. A test failure is a release blocker if it affects confidentiality, data integrity, authorized purchasing, or advertised core behavior.

## Format and protection acceptance

| ID | Verification | Expected |
|---|---|---|
| F1 | PDF capability present/absent, valid PDF with six pages | Detect actual host status, extract known metadata, selected pages visible with visible mark; no full source public; unavailable automatic generation explicitly explained |
| F2 | CBZ with six neutral images, natural order, cover override | Deterministic page order, exact selection, mark on each generated image, no omitted resources |
| F3 | Protected/unsupported file, incorrect metadata, or input exceeding limits | Actionable safe error, no protected-source transformation, no private-content disclosure |
| F4 | One book with EPUB and PDF/CBZ variants | Single book, explicit per-format immutable asset version and selected sample source; product publishes only chosen file variants |
| F5 | Public samples across all supported profiles | Mandatory visible sample mark in actual derivative and reader; text remains readable; image marks visibly composited; review scope exact; master unchanged |
| F6 | Optional per-buyer copy marking for implemented profiles | Unique opaque identifier, no direct personal info by default, legitimate native download, repeat events reuse copy; failure explicit and recoverable; unsupported format cannot claim marking |
| F7 | PDF/CBZ performance and fixture rendering, host readiness, dependency and license review | Measured limits, free local tooling, no paid dependency, predictable fail-safe; visual/accessible sample limits documented |
| F8 | Historical multi-format purchases, revision and cleanup | Current public sample/version correct; old entitlement follows deliberate policy; no unauthorized direct delivery or silent replacement |

Security acceptance: [SECURITY_FIRST.md](SECURITY_FIRST.md), S01–S08, applicable throughout development.

Additional UX acceptance: [UX_QA.md](UX_QA.md), U01–U25. These tests are release gates, not optional polish.


