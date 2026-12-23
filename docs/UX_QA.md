# UX and embed acceptance checklist

These are proposed release gates, not results. Use the existing A-series product acceptance tests plus U-series below. Run every relevant test on synthetic EPUBs and a disposable WordPress site. Document versions, actual commands, expected/observed result, screenshots when useful and any remaining gap.

| ID | Scenario | Pass criteria |
|---|---|---|
| U01 | New nontechnical German user opens PubliLeaf | Easy default, understandable empty state and one “Buch hinzufügen” action; no ads or forced tour |
| U02 | Admin preflight, with/without WooCommerce and missing storage | Scope-specific plain German status; catalogue unaffected by absent WooCommerce; unsafe storage blocks applicable actions; role-aware remediation |
| U03 | Switch Easy/Advanced during a saved draft, switch back | Same book, data, selection, progress, visibility; mode doesn't change privileges; user preference independent per account |
| U04 | Valid EPUB, no optional author/ISBN/cover | Import populates known metadata only; missing fields not fabricated; title editable; optional fields not blocking; not forced into global configuration |
| U05 | Complete each of five wizard stages | Meaningful progress, correct CTA, required field labeling, back/forward and review; no public publication until final action |
| U06 | Abandon at each save boundary and reload; connection failure & expired session | Last confirmed state resumes; truthful pending/failed save; no duplicate draft; values preserved where safe |
| U07 | Retry failed import/sample and edit in another tab | Clear action and safe recovery; typed statuses, no false success, stale edit detection, no duplicate entities |
| U08 | Recommended sample and manual range for text and comics; one-unit exception/no sample | Actual counts, eligible units only, no full preview by default; marking explained honestly; no misleading percentage |
| U09 | Review actual output and change details/sample then return | Review uses actual approved derivative; stale review cannot publish; visible scope and consequences; draft/live distinction |
| U10 | Catalogue-only, pending commerce, valid commerce, unauthorized publish | Only allowed sales options exposed; missing sale readiness resolves to draft/catalogue; confirmation accurate; success reflects actual status |
| U11 | Library search, filter and edit, archive, revision handling | Useful empty states; responsive list; no destructive row actions without confirmation; existing paid edition policy maintained |
| U12 | Keyboard-only complete wizard and snippet builder | Logical tab order, visible focus, native actionable controls, statuses and dialog escape/focus restore; no drag-only operations |
| U13 | Screen-reader walkthrough in German; error summary, labels, live updates and help | Meaningful semantic names, instructions and validation associations; progress/status announced once appropriately; no essential help in tooltip only |
| U14 | Resize 320 CSS px through desktop, zoom 200% and 400% where applicable | No lost controls or unwanted horizontal overflow in wizard; text wrapping; theme and admin color schemes; visible focus not obscured |
| U15 | Automated accessibility scan plus manual contrast/keyboard/reduced-motion | Target WCAG 2.2 AA in implemented flows; test normal text contrast ≥4.5:1 and applicable interactive/nontext criteria; record review, fix violations |
| U16 | Visual embed studio: select source, view, style then preview responsive | All current choices represented truthfully; correct conditional fields and fallback; fictional data explicitly demo |
| U17 | Copy generated shortcode, paste in Classic or Gutenberg shortcode block | Author requires no syntax knowledge; actual public output equals saved approved config; clipboard fallback usable |
| U18 | Gutenberg blocks select content, design, save/reopen, editor/front end | Attributes persisted; renderer shared; block styles and translations work; no stale hidden data |
| U19 | Create, save, duplicate, edit/review and archive reusable snippet | Stable reference ID, no silent changes without confirmation, all placements update as documented, inaccessible sources remain hidden |
| U20 | All 8 supported views x 5 styles (subject to release feature gates) | Suitable output for eligibility, desktop/mobile, tested classic and block theme; no overflow, cover distortion or broken interactions |
| U21 | Catalogue sorting/filtering/limits; multiple blocks/shortcodes, missing book/sample, Woo off | Bounded data, public eligibility, graceful empty states, no fake price, no duplicate IDs, no global CSS/JS interference |
| U22 | German localization coverage PHP/JS/admin/reader; alternate locale and future translation readiness | No untranslated visible high-priority German labels; consistent glossary; IDs unchanged; locale switch preserves draft; placeholders/plurals correct |
| U23 | Later FR, LB, EN packs enabled individually | Native reviewer confirms labels and flows, WordPress/JS locale behavior works, fallback documented, no claimed WP core language availability |
| U24 | Real usability trial (minimum 5 representative nontechnical authors) | Proposed gate: at least 4/5 complete valid EPUB upload, metadata, sample review, catalogue publication and embedding without spoken instruction, safely; all can resume saved draft; investigate any critical confusion before release |
| U25 | Performance and plugin quality check | No unrelated admin/front-end assets, no third-party calls, bounded requests/no spinner loops, documented performance measurements, WordPress Plugin Check and coding standards reviewed |

For U24 facilitator instruction: give a fictional EPUB and ask “Veröffentliche eine Leseprobe, zeige dein Buch auf einer Seite und finde es danach wieder.” Do not coach steps. Observe misclicks, hesitation, inability to find controls, unintended visibility, and error recovery. Ask participants to explain what is public and why, not just if they like the appearance. Record consent, avoid collecting personal data, and fix issues that block tasks. The numerical criterion is a design target, not a measured result.

## Tools and matrix

- PHP unit and WordPress integration tests, JS component/unit tests where relevant, end-to-end browser tests in disposable site using Playwright or equivalent free tooling. Use axe-core or equivalent as assistive automated checks; manual keyboard + screen-reader review still required.
- WordPress Plugin Check (PCP) via documented UI/CLI and coding standards tooling; development only. No required premium testing platform.
- Proposed desktop: Chromium and Firefox, Safari/WebKit where available; mobile representative iOS/Android; document actual tested OS/browser, versions and limitations. Themes: one current supported block theme and one classic theme, light/dark palettes, editor/admin color scheme. Test no WooCommerce and supported WooCommerce, HPOS matrix from product plan.
- Measure page/load/interaction behavior on an actual representative host and slow network; compare asset sizes before/after. Aim for fast local UI updates and progressive status, not fake speed claims. Avoid loading wizard or embed assets on unrelated screens.
- Blocker: loss of saved creator work, misleading public/paid status, inaccessible core workflow, private content disclosure, undocumented language failures or controls that promise unavailable functionality.

