# Product experience and design system

PubliLeaf is an authoring workflow within WordPress, not a second CMS. The primary author is a non-technical creator who already has a finished book. The interface should feel calm, warm, confident and efficient. Native WordPress behavior takes priority over decorative UI.

## Required companion specifications

- [Admin navigation, behavior and help](ADMIN_SPEC.md)
- [Five-step publishing assistant](WIZARD_SPEC.md)
- [Blocks, snippets, templates and shared renderer](EMBEDS.md)
- [Machine-readable template contract](embed-contract.json)
- [Localization](LOCALIZATION.md) and [German UI copy](UX_COPY.csv)
- [UX acceptance tests](UX_QA.md)

The original wizard prototype is historical. The new workbench supersedes it for implementation decisions. All prototypes use fictional data only; they do not implement storage, import, rendering, publishing or commerce.

## Modes

Easy Mode (standard for new users): a few task-oriented pages, default recommendations, one book wizard, easy block/snippet builder and a small set of approved template choices. Advanced Mode: same book and snippet data and validation, with directly editable fields, sample selection, version management and additional presentation options. Preference per user and per site, changeable from every primary PubliLeaf page. The mode cannot elevate privileges, bypass publication review or expose technical secrets. See ADMIN_SPEC.md.

## Visual system

- Identity: deep green #244C42; ink #172C27; cream #F7F6F1; sage #DBE9DF; accent ochre #B07D36. Use identity palette selectively (plugin brand and previews) and WordPress current admin color scheme for ordinary inputs/actions. Do not globally restyle WordPress.
- Use platform system fonts; 15-16 px body text on plugin views, line height around 1.5; headings sized hierarchically. Native labels, visible headings and clear controls. Do not use light grey or color alone for meaning. Color tokens must pass tested contrast; accent ochre is not automatically suitable as small text on cream.
- Spacing scale 4 / 8 / 12 / 16 / 24 / 32 px; content areas max-width approximately 1120 px desktop; wizard text/form area approx. 640-760 px. Avoid excessive empty space or dashboard card walls.
- Visible primary action per task. Secondary neutral actions and clear destructive action separation. Prefer labels that name results: "Leseprobe erstellen", "Buch veröffentlichen", not ambiguous "OK". Controls should be sized comfortably (44px ideal for touch where possible, WCAG 2.2 minimum target criteria with applicable exceptions).
- Status labels with text and optionally a familiar icon: draft, preparing, review needed, published, error, archived; independent sample/sales states. No cosmetic badges; no claims of success before confirmation.
- The book cover is the central visual, preserved without distortion. Show a quiet book placeholder when unavailable and a replacement action. No external images/fonts or stock covers in the plugin runtime.
- Use WordPress's stable components for inputs, notices, buttons, dialogs, toggles, help and accessible icons; no bespoke widget when native one works. Native settings forms and semantic HTML where simpler.
- Responsive layout at 320 CSS px through desktop; cover and status align on large screens, stack on smaller ones. Navigation remains reachable without a mouse. No horizontal scrolling of wizard/reader; table may have a meaningful responsive list alternative. Use logical CSS properties for RTL.

## Public reading UX

Reflowable: readable line lengths, adjustable text size, navigation, text selection and logical headings. Fixed layout: fit and zoom, page controls, preserve aspect ratio, retain available alt text. Always explicitly mark the sample and show actual extent. Return to book page; no popups, forced sign-in or autoplay. An optional modal for quick sample only if focus moves, remains contained while modal is open, Escape/close works and focus restores; otherwise link to an isomorphic dedicated reader page.

Public design is separate from admin. Default inherits theme colors and type; style presets only affect the scoped PubliLeaf component, not the whole site. Define frontend views and color/spacing behavior in EMBEDS.md. No advertising or upgrade messages.
