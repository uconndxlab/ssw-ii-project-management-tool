---
name: TA Tracker
description: The Working Ledger — a calm, hairline-ruled enterprise interface for agreements, activities and the records around them.
colors:
  canvas: "#e2eef1"
  surface: "#ffffff"
  fill: "#f0f2f5"
  table-header: "#e1e6ed"
  hover: "#eef0f4"
  press: "#e3e7ed"
  line: "#d4dbe3"
  line-strong: "#cfd5dd"
  control-outline: "#8c959f"
  ink: "#000e2f"
  body: "#232a36"
  muted: "#5d6675"
  accent: "#116e88"
  accent-hover: "#01495e"
  accent-active: "#022f3d"
  accent-subtle: "#ecf3f5"
  accent-line: "#b8d4db"
  accent-ink: "#01495e"
  accent-press: "#d9e8ec"
  focus: "#0a9aa8"
  success: "#157347"
  success-subtle: "#e6f4ec"
  success-ink: "#0f5a36"
  progress: "#7fbf99"
  warning: "#b7791f"
  warning-subtle: "#fdf1d6"
  warning-ink: "#7a4a06"
  danger: "#c62d3a"
  danger-hover: "#a82430"
  danger-subtle: "#fbe8ea"
  danger-ink: "#8e1f2a"
  neutral-subtle: "#eceef2"
  neutral-ink: "#434b59"
typography:
  title:
    fontFamily: 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", "Noto Sans", "Liberation Sans", Arial, sans-serif'
    fontSize: "1.5rem"
    fontWeight: 600
    lineHeight: 1.2
    letterSpacing: "-0.01em"
  headline:
    fontSize: "1.125rem"
    fontWeight: 600
    lineHeight: 1.2
  card-title:
    fontSize: "1rem"
    fontWeight: 600
    lineHeight: 1.2
  body:
    fontFamily: 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", "Noto Sans", "Liberation Sans", Arial, sans-serif'
    fontSize: "0.875rem"
    fontWeight: 400
    lineHeight: 1.5
  label:
    fontSize: "0.875rem"
    fontWeight: 500
    lineHeight: 1.5
  small:
    fontSize: "0.8125rem"
    fontWeight: 400
    lineHeight: 1.5
  table-head:
    fontSize: "0.78125rem"
    fontWeight: 600
    lineHeight: 1.5
  chip:
    fontSize: "0.8125rem"
    fontWeight: 500
    lineHeight: 1.2
  tag:
    fontSize: "0.75rem"
    fontWeight: 500
    lineHeight: 1.2
  subsection:
    fontSize: "0.75rem"
    fontWeight: 600
    lineHeight: 1.3
    letterSpacing: "0.04em"
  metric:
    fontSize: "1.625rem"
    fontWeight: 600
    lineHeight: 1.2
  print-cover:
    fontFamily: '"DejaVu Sans Condensed", sans-serif'
    fontSize: "26pt"
    fontWeight: 600
    lineHeight: 1.2
  print-heading:
    fontFamily: '"DejaVu Sans Condensed", sans-serif'
    fontSize: "15pt"
    fontWeight: 600
    lineHeight: 1.15
  print-body:
    fontFamily: '"DejaVu Sans Condensed", sans-serif'
    fontSize: "11pt"
    fontWeight: 400
    lineHeight: 1.4
  print-table:
    fontFamily: '"DejaVu Sans Condensed", sans-serif'
    fontSize: "10pt"
    fontWeight: 400
    lineHeight: 1.2
  print-matrix:
    fontFamily: '"DejaVu Sans Condensed", sans-serif'
    fontSize: "8pt"
    fontWeight: 400
    lineHeight: 1.2
rounded:
  sm: "0.25rem"
  md: "0.375rem"
  lg: "0.5rem"
spacing:
  xs: "0.25rem"
  sm: "0.5rem"
  compact: "0.75rem"
  md: "1rem"
  section: "1.5rem"
components:
  button-primary:
    backgroundColor: "{colors.accent}"
    textColor: "{colors.surface}"
    rounded: "{rounded.md}"
    padding: "0.40625rem 0.875rem"
    height: "36px"
  button-primary-hover:
    backgroundColor: "{colors.accent-hover}"
    textColor: "{colors.surface}"
  button-primary-active:
    backgroundColor: "{colors.accent-active}"
    textColor: "{colors.surface}"
  button-outline:
    backgroundColor: "{colors.surface}"
    textColor: "{colors.ink}"
    rounded: "{rounded.md}"
    padding: "0.40625rem 0.875rem"
    height: "36px"
  button-outline-hover:
    backgroundColor: "{colors.hover}"
    textColor: "{colors.ink}"
  button-small:
    rounded: "{rounded.md}"
    padding: "0.328rem 0.625rem"
    height: "32px"
  input:
    backgroundColor: "{colors.surface}"
    textColor: "{colors.body}"
    rounded: "{rounded.md}"
    padding: "0.40625rem 0.75rem"
    height: "36px"
  section-card:
    backgroundColor: "{colors.surface}"
    textColor: "{colors.body}"
    rounded: "{rounded.lg}"
    padding: "{spacing.md}"
  chip-linked:
    backgroundColor: "{colors.surface}"
    textColor: "{colors.accent-ink}"
    rounded: "{rounded.sm}"
    padding: "0 0.5rem"
    height: "24px"
  chip-linked-hover:
    backgroundColor: "{colors.accent-subtle}"
    textColor: "{colors.accent-ink}"
  status-chip-success:
    backgroundColor: "{colors.success-subtle}"
    textColor: "{colors.success-ink}"
    rounded: "{rounded.sm}"
    padding: "0 0.5rem"
    height: "22px"
  status-chip-neutral:
    backgroundColor: "{colors.neutral-subtle}"
    textColor: "{colors.neutral-ink}"
    rounded: "{rounded.sm}"
    padding: "0 0.5rem"
    height: "22px"
  navigation:
    backgroundColor: "{colors.surface}"
    textColor: "{colors.body}"
    padding: "0.75rem"
  navigation-current:
    backgroundColor: "{colors.accent-subtle}"
    textColor: "{colors.accent-ink}"
  header-bar:
    backgroundColor: "{colors.surface}"
    textColor: "{colors.ink}"
    rounded: "{rounded.lg}"
    padding: "0.375rem 0.5rem 0.375rem 1rem"
---

# Design System: TA Tracker

## Overview

**Creative North Star: "The Working Ledger"**

A calm, orderly interface for working with agreements, activities, organizations and the records that connect them. Enterprise structure with minimal surfaces: the Innovations brand palette (navy ink, a steel-tinted canvas, one steel accent with a teal focus ring) over a cool neutral ramp, internal hairline dividers, a modest 4/6/8 radius scale and 14px system type. White working surfaces separate from the canvas through soft elevation; card titles stay white and buttons stay flat, without gloss or gradients.

The look was chosen for the Operate mode PRODUCT.md describes: scanability and consistency beat expression. Color is spent in two places only. The accent marks actions, the current place and focus; status (success, warning, danger, neutral) is the only other place color carries meaning, and it always comes with text.

**Key Characteristics:**
- Cool grey canvas, white working surfaces and white card titles; soft card elevation with stronger shadows for overlays.
- One steel accent for actions and selection, a teal focus ring; semantic color only for status.
- Linked record chips use deep-steel ink on white with a visible outline and no link icon; non-clickable categories use muted filled tags.
- Dense but calm tables: one-line cells, 48–56px rows, a visible "+N" instead of a wall of chips.
- 14px system type, tabular numerals in tables, 36px controls (32px small, 40px on touch).

This file replaces the earlier scan of the stock-Bootstrap implementation. Sources are `resources/css/app.css` (tokens and primitives), `resources/views/layouts/app.blade.php`, the shared Blade components, `app/Support/EntityBadge.php`, `resources/views/reports/pdf/shared-styles.blade.php` (the printed report), and `docs/form-conventions.md`. Bootstrap CSS is pinned to 5.3.2 in the layout and Bootstrap Icons to 1.11.3; the tokens are pushed through Bootstrap's variables, so stock components follow.

## Colors

The client-supplied Innovations palette over a cool, low-chroma neutral ramp, with a single steel accent. Primary and accent colors come from that palette; tertiary colors are reserved for future charts and reports. Frontmatter values are normative; Bootstrap's `--bs-*` variables and the `--app-*` properties in `app.css` carry them.

### Primary
- **Steel** (`accent`, #116E88): primary buttons, the current sidebar section's icon, selected radio-card borders and the active page in pagination. White text on it is 5.8:1.
- **Teal** (`focus`, #0A9AA8): the focus ring only. It is 3.4:1 on white, so never use it for text or as a fill behind white text.
- **Deep / Ink Steel** (`accent-hover` #01495E, `accent-active` #022F3D): hover and pressed states of accent buttons and links.
- **Steel Mist / Steel Ink** (`accent-subtle`, `accent-line`, `accent-ink`): the current sidebar section, hovered linked chips, the "+N" button and selected options.

### Secondary
- **Status Green** (`success`, `success-subtle`, `success-ink`): Active and completed. A darker green so white text on it clears 4.5:1.
- **Progress Green** (`progress`, #7FBF99): the "Progress made" step between neutral and on track. Only a status-bar block; the chip reuses success-subtle and success ink, so it never carries text on its own.
- **Attention Amber** (`warning`, `warning-subtle`, `warning-ink`): warnings, needs-review and unsaved changes.
- **Error Red** (`danger`, `danger-hover`, `danger-subtle`, `danger-ink`): validation errors, required markers, cancelled and destructive actions.

### Neutral
- **Canvas** (`canvas`): a 12% steel tint beneath elevated white working surfaces, so cards stand out. Muted text on it is 4.9:1.
- **Surface** (`surface`): cards, fields, the sidebar, drawers and menus.
- **Fill** (`fill`): disclosure headers, selected picker tokens, inset wells and disabled fields.
- **Table Header** (`table-header`): a darker cool grey band, distinct from the canvas; labels use the stronger neutral emphasis text.
- **Hover / Press** (`hover`, `press`): the one neutral hover for every row, menu item, option, sidebar link and neutral button, and the one pressed state. Steel outline buttons use Steel Mist on hover and `accent-press` when pressed. Steel Mist otherwise means selected or current, never hover.
- **Hairline** (`line`, `line-strong`): internal dividers and sidebar edges (`line`); picker-token and well edges (`line-strong`). Linked chips use the stronger control outline. Ordinary cards have transparent outer borders; semantic borders such as danger and selected rows remain visible.
- **Control Outline** (`control-outline`): field, select, checkbox and radio outlines, 3:1 on white.
- **Ink / Body / Muted** (`ink`, `body`, `muted`): headings and links, running text, and secondary text (5.8:1 on white, 5.2:1 on the canvas).
- **Neutral Chip** (`neutral-subtle`, `neutral-ink`): inactive status and non-clickable tags.

**The Status Bar Order.** Stacked status bars (an agreement's deliverable health) draw progress tone blocks in one fixed order: danger, warning, progress, success, neutral. Setup gaps (No assignees, No target) are configuration problems, not progress, so the bar splits into two labeled groups side by side (stacked on phones): **Progress** (the tones above) and **Setup** (solid amber for No assignees, the neutral grey for No target). Each group has a small muted label, its own bar sized by its share of deliverables, and its chips directly underneath. No assignees carries a filled warning icon, also in the Flagged list, so it keeps a flagged item's urgency without reading as slow progress. Neutral is the line-strong grey. Empty blocks draw nothing, and the status chips below the bar are its legend and text equivalent, in the same order. No hatching or texture. The palette passes the dataviz validator for colour-vision separation; the grey block's low contrast is covered by the chip labels.

**The One Accent Rule.** Steel means "act here" or "you are here". Never use it to decorate, and never use a second hue for record kinds; kind is shown by label and icon.

**The White-Surface Rule.** Controls sit on white surfaces only. The control outline passes 3:1 on white but not on the canvas, so a bare field on the page background is a bug.

## Typography

**Display and Body Font:** the Bootstrap system sans-serif stack, inherited throughout the app. No hosted or monospace family. The printed report is the one exception (see Printed Report).

**Character:** familiar and quiet. Weight, size and muted color make the hierarchy; there is no display face.

### Hierarchy
- **Title:** page headings (1.5rem, 600, -0.01em tracking). Dashboards use 1.75rem.
- **Headline / Card title:** `h2` and form section (`x-section-card`) titles in 1.125rem; other card titles in 1rem; toast and form-note titles in 1rem; all 600.
- **Body:** controls and content (0.875rem, 400, 1.5).
- **Label:** field labels (0.875rem, 500); required markers are appended in Error Red.
- **Small:** help, meta and descriptions (0.8125rem). Absolute, not em-based, so nested small text does not shrink twice.
- **Table head:** 0.78125rem, 600, neutral emphasis ink, sentence case.
- **Chip:** linked chips and picker tokens (0.8125rem, 500).
- **Tag:** tags and status chips (0.75rem, 500); count badges share the size at 600.
- **Subsection:** muted uppercase labels (0.75rem, 600, 0.04em tracking), reserved for form subsections, record-page sub-headings and entity-type tags.

**The Label Hierarchy Rule.** Keep ordinary labels in sentence case; reserve tracked uppercase for subsection titles and the entity-type tag. Tables use `font-variant-numeric: tabular-nums` so columns of dates and counts line up.

## Layout

Signed-in pages use a shell: on desktop a docked left sidebar beside the main content with no top bar; below 992px a sticky phone top bar (3.5rem) over the main content. The body is a flex column with a minimum height of `100dvh`. Page padding is 1.5rem on all sides; the spacing scale is 4, 8, 12, 16, 24 and 32px.

Desktop listing pages fit the viewport. Their title, filters and pagination remain visible while the table scrolls inside its card, with sticky column headings and both scroll axes available. This applies from 992px wide and 600px high; phones and shorter windows retain normal document scrolling so controls remain reachable. A record tab that holds one listing (an agreement's Activity and Reporting tabs) fits the viewport the same way, through `data-index-table`. Other record pages and forms retain their normal page flow.

Lists and record pages use the room beside the sidebar up to a maximum container width of 1680px. Create and edit forms use the shared centered form column (maximum 68rem). Section cards have 1rem body padding and 1.5rem spacing between them; field groups use 1rem.

Page headers wrap their title and action area with a 1rem gap; actions align with the top of the title, and long record names wrap. Below 768px, all index tables use `app-cards`: one card per row with name and menu on top, status, then labeled lines. Agreements and Activities collapse filters behind a "Filters" button that shows how many are active. Embedded data and report tables keep a horizontally scrollable wrapper. Home activity actions stack below their content on phones so long names do not push controls outside the page. Below 992px the sidebar becomes a slide-in menu opened from the phone top bar. Radio-card rows use two equal columns.

Drawers attach to the right edge at a maximum width of 52rem, filling narrower viewports. Their bodies scroll independently. The report builder is the only page with its own layout (see Report Builder).

## Elevation & Depth

Soft elevation, approved as option C in the layering study. White cards and white title strips sit above the cool grey canvas, separated by a small shadow rather than a visible outer outline. Hairlines divide content inside cards. Overlays use a stronger shadow so their depth remains distinct.

### Shadow Vocabulary
Every shadow is the brand navy at a low alpha, through one token (`--app-shadow-rgb: 0 14 47`).

- **Cards, sections, table containers:** `0 1px 3px rgb(0 14 47 / .10), 0 5px 12px rgb(0 14 47 / .05)` through `--app-card-shadow`. This is the default working surface treatment.
- **Buttons:** `0 1px 2px rgb(0 14 47 / .08)`, a soft flat lift. No gloss or gradients. Grouped, link, close and disabled buttons stay flat.
- **Compact header bar:** `0 4px 16px rgb(0 14 47 / .10)`.
- **Menus (row ⋯, +N, account), token picker option lists, popovers, the Recent panel and a peeking sidebar:** `0 8px 24px rgb(0 14 47 / .12), 0 2px 6px rgb(0 14 47 / .06)`.
- **Drawer:** `-0.5rem 0 1.5rem rgb(0 14 47 / .12)` over a 35% ink backdrop.
- **Focus ring:** a crisp 1px teal edge inside a soft teal glow, `0 0 0 1px #0a9aa8, 0 0 0 4px rgba(10,154,168,.3)`. Fields also turn their border steel. Controls inside a scrolling container (the sidebar, Recent) draw it inset, `inset 0 0 0 2px #0a9aa8`, so it is never clipped.

**The Elevation Rule.** Working surfaces use the shared soft card shadow. Overlays use the stronger popover or drawer shadow; do not stack extra shadows on nested ledger rows.

## Shapes

Three radii: 4px (`sm`) for chips, tags and menu items; 6px (`md`) for buttons, fields and the sidebar's controls; 8px (`lg`) for cards, menus, drawers' panels and the compact bar. The docked sidebar is square against the viewport edge. Borders are 1px; the one exception is the 2px guide rule under grouped ledger rows (staff by team, a candidate's certificates). Iconography is Bootstrap Icons and supports labels, never replaces them.

## Motion

Two durations and one curve, as tokens in `app.css`: `--app-duration-fast` (150ms) for hover, press, color and fades, and `--app-duration-move` (200ms) for things that move or enter (drawers, toasts, the confirm dialog, the sidebar width, Read more). Both use `--app-ease`, an ease-out curve (`cubic-bezier(0.16, 1, 0.3, 1)`). Sidebar hover-intent delays (120ms in, 250ms out) are behavior, not animation. Bootstrap's own component transitions are left as Bootstrap ships them. Reduced motion removes movement and keeps fades.

## Components

### Buttons

Two sizes: 36px (default) and 32px (small, for row and section actions), growing to 40px on touch (`pointer: coarse`). Buttons are 500 weight with the soft lift and a 0.15s color transition under Bootstrap's reduced-motion handling. Choose the variant from the button's job and level, never from the page's look:

| Variant | Class | Job | Rest → hover → pressed |
|---|---|---|---|
| Primary | `btn-primary` | The one commit action in a region: Save, Create, Log Activity, Confirm, Endorse, Award. | Steel fill → Deep Steel → Ink Steel |
| Secondary | `btn-outline-primary` | Page- and section-level actions that add or change something: header Edit and its "⋯" menu, Add…, Manage assignments, Apply to eligible candidates, Home's create actions. | White, steel border and text → Steel Mist → `accent-press` |
| Neutral | `btn-outline-secondary` | Navigation and utility (Cancel, View all, links to another page such as Manage Logging Fields, filters, Apply/Reset/Clear, Done), reversals (Withdraw, Return to coach) and every action inside a repeated row (row Edit, reorder, Duplicate). | White, control outline, ink → `hover` → `press` |
| Destructive | `btn-outline-danger` | Triggers that remove or delete. They always confirm. | White, red border, red ink → Danger Mist → danger border tint |
| Destructive commit | `btn-danger` | Only the button that commits a destructive confirmation or form (dialog Delete, Revoke award). | Red fill → darker red |
| Ghost | `btn-link`, `.app-row-actions-toggle` | Inline text actions and the row "⋯" toggle. | Text or icon → `hover` fill for icon toggles |

Every outline variant behaves the same: white at rest, its own tint on hover, a deeper tint when pressed, never a solid fill. Separate buttons in a row sit 4px apart; only a real `btn-group` joins them. Icons come from Bootstrap Icons, never Unicode arrows. Icon-only buttons take the variant of their job and keep an accessible name. Custom controls (ledger header actions, repeater icon buttons, "+N") use the same `hover`, `press` and focus tokens. `btn-secondary`, `btn-success` and other stock variants are not used. Log Activity is always the primary button, in the sidebar, the phone top bar and an agreement's record bar; it is an action, not a place, so it has no current-page look even on the Log Activity form. A disabled button says why next to it ("This agreement is inactive.").

### Page Headers and Breadcrumbs

Reuse `x-page-header` with its `badges`, `meta`, `controls` and `more` slots. Page headings use `.app-page-title`; the record's Active/Inactive status chip belongs in the header metadata and is not repeated in Summary. Record and form headers omit entity-type badges: the breadcrumb and record icon already establish the entity. Metadata is optional and its row disappears when empty.

Show-page headers add a muted 1.5rem record-kind icon beside the title, with no tile or fill behind it. User/profile headers use the people icon while retaining the meaningful access-profile label. Create/edit headers retain their title and action composition without a type badge. The optional `facts` slot carries useful working information: an agreement's Period (start – effective end, then "N days left", "Starts in N days" or "Ended N days ago", plus a muted "extended from" date, over a thin 4px track: elapsed time in accent-line, a 2px ink Today mark, the extension in steel mist, and the whole track grey once the period has ended) and principal investigators, user contact/supervisor details, and activity date, logger and family. Activity facts appear once in the labeled strip, without a duplicate subtitle; Internal only, Cancelled and Not yet complete remain in metadata. Person links retain their policy checks. A populated organization PO number and logging-field type use compact metadata labels; missing identifiers are omitted.

**The Useful Facts Rule.** Do not fill a header strip for symmetry. Created, updated, added and joined dates are bookkeeping metadata and stay out of the record display. Relationship counts already visible in the wider panel headings do not need repeating above the page. Projects, programs, states and teams can have no facts strip at all; keep useful business dates on agreements and activities.

**The Record Bar.** A show page with tabs puts its tabs and actions in one record bar under the header, not in the title row: a full-width white card (card shadow, 8px radius, 44px high) with the house underline tabs on the left (muted at rest, ink semibold with a 2px steel rule on the card's bottom edge when current) and small action buttons on the right after a hairline (the primary action, Edit, ⋯). Tabs carry no counts. When the header scrolls away the bar sticks 0.5rem below the top with a hairline border and a heavy shadow (`0 12px 32px rgb(0 14 47 / .2), 0 2px 8px rgb(0 14 47 / .12)`, heavier than menus because it sits over moving content), and the record icon and truncated title (at most 40% of the bar) grow in on the left over 150ms, pushing the tabs right once; the title is hidden from assistive technology because the h1 already names the record. No transition under reduced motion. The bar sits above page content and below open menus, the sidebar, drawers and the confirm dialog. The agreement page uses it today; pages without tabs will probably get an actions-only bar when they are redesigned.

Summary is a quick-facts column. Agreements use their own period instead of year-to-date figures and have no Summary card; organizations keep their YTD figures; other entities lead with their existing totals or completion/duration figures. Use 26px semibold tabular numerals and 13px labels; only actual year-to-date figures carry a steel-ink period label. Related-record disclosures in Summary start closed at every item count. Wider relationship and reporting sections can start open. This extends selected Hierarchy C across record pages without new metrics or entity hues.

Header actions are captured once and repeated in the compact bar. In the full header the form status sits under the buttons; in the compact bar it sits beside them. Icon-only buttons and Save (with its shortcut) get tooltips. A `more` slot adds an overflow menu. In the compact bar only Save keeps its label; on phones Save is an icon too.

Form headers are sticky. Once the full header scrolls out of view a compact bar slides in at the top of the form column without moving the page: back link to the parent crumb, title, status and actions. The bar is the same white surface and buttons as the full header, condensed, with a hairline and the bar shadow; it no longer inverts to dark. Form headers take `save-label`, `form-id` and `last-saved-at`.

Breadcrumbs show route hierarchy, independent of navigation history: resource index → record on show pages, resource index → Create on create pages, resource index → record → Edit where a show route exists. The current crumb exposes `aria-current="page"`. Crumb links are ink (`--app-ink`) and turn accent ink with an underline on hover; the current crumb stays muted. `RouteBreadcrumbs` supplies the hierarchy and the form Cancel target (the record or list page the user came from, else the parent crumb).

### Cards / Containers

White, 8px, with the shared soft shadow and a transparent outer border. Use `x-section-card` for form sections: a 1.125rem title (600), optional muted subtitle and 1rem body padding. Form section titles remain unbanded. Entity detail and Home card titles use the same white surface as the body, with a hairline below the title. Search result card titles follow this treatment too. Recent activity and the main card render in the requested `activityFirst` order. Index table cards clip overflow around their table and footer.

Record overviews (the agreement Overview first) put section headings on the page canvas, above a white card: the heading, its count badge, an optional restricted badge, and a right-aligned section link ("View deliverables →"). The card has no title bar, and overview sections are not collapsible. Two columns from 992px: the wide column holds what the record exists for (on agreements, the work: Deliverables, Candidates, Activity); the narrow column holds connections (About, Organizations, Staff, Coverage). Below 992px they stack. Columns keep their natural heights; nothing stretches to match the other column. Cards stay compact instead: one-line empty states, a fixed number of recent rows (5), and lists capped by the scroll threshold. Coverage chips are always shown in full. Content revealed in place ("Read more") grows over 200ms rather than snapping.

### Inputs / Fields

White 36px fields (32px small) with the control outline, 6px radius and 0.875rem text. Focus swaps the border to steel and adds the shared teal focus ring. Invalid fields use Error Red and associated feedback; disabled fields use the Fill color. Help and error text are linked to their field (`aria-describedby`, `aria-invalid`, `aria-required`), a set of radios is a fieldset with a legend, and token pickers are named comboboxes with arrow-key and Enter selection and a live "added" or "removed" announcement. Pickers share the 36px minimum height of the fields beside them.

Reuse `x-form-field` for labels, required markers, one-line help and inline errors. Use switches inside Options subsections and radio cards for choices with consequences. Selected radio cards use a steel border and the steel mist fill. The radio hangs inside the card's left padding, with the label and description aligned after it. Checked checkboxes, radios and switches are steel.

Lists a person builds up inside a form are repeaters. A main list sits in a Fill well with a hairline border and 8px radius, holds white hairline rows, and ends in a full-width white "Add" button with a dashed control outline that turns steel on hover and focus. A nested list, including `x-inline-string-list` (32rem maximum), drops the well and uses a plain left-aligned "+ Add" text button. Row buttons are 28px ghost icons. In a plain string list the remove × stays muted and turns red only on hover; its accessible name includes the item.

### Chips, Tags and Status

Four distinct things, each with one treatment:
- **Linked chip** (`a.app-chip`): a related record the user can open. White, 1px control outline, steel ink, at least 24px high, 4px radius, no link icon. Hover goes to steel mist with an underline. Selected picker tokens retain their neutral fill and remove button.
- **Plain text** (`.app-plain`): a related record the user cannot open. Never a chip, so a chip always means clickable. Access follows `isLinkable()` (the `view` policy), exactly as before.
- **Tag** (`.app-tag`): a non-clickable label (role, flag, record kind). Tinted, no border.
- **Status chip** (`.app-status`): tinted fill, dark ink and text, no dot. Tones: success, progress, neutral, warning, danger. `x-status-badge` takes `active` and an optional `tone`. Deliverable statuses use these chips everywhere, through `AgreementOverview::statusChip()`. Meaning never rests on color alone.

Counts use one style: the neutral count badge (`.app-count`), a small grey pill with tabular figures, beside a section or panel heading. A count of zero shows no pill; the empty sentence already says so. Tabs, links and "Show all" carry no numbers. A count is the total, including records the viewer cannot open; when some are restricted, a lock badge follows it (`x-restricted-count`: lock icon and "N restricted", with a "You don't have access to N …" tooltip). Restricted always means the viewer cannot open them. Use the lock, never an eye-slash, and never name restricted records. In tables a related-record cell shows the first record as a linked chip and a visible "+N" button (`x-table-badge-list`); the button opens a menu listing every record, each a deep link or plain text. Primary agreement chips in activity tables show their full name on one line on desktop (wrapping on phones) so similarly named agreements remain distinguishable without tall rows. `EntityBadge` returns these class strings, so there are no per-kind hues.

### Navigation

A docked, full-height white sidebar with a hairline on its right edge; there is no desktop top bar. Below 992px a slim light top bar carries only the menu button, the brand and Log Activity.

The sidebar has three zones. **Actions** at the top: the brand mark (a navy square reading "II" for Innovate Impact) and name with a pin button, a search field (a "/" hint; pressing "/" focuses it) and the accent Log Activity button. **Destinations** in the middle: links come from `AppNav::railGroups()`, which reuses the role rules in `primaryLinks()` and `adminSections()`: Work, then Reference Data, Agreement Setup, Activity Setup, Certification Setup and People for admins. Every group is always listed. Each link is a Bootstrap Icon plus a 14px label. The section that owns the current route gets the steel mist fill, semibold steel-ink text and `aria-current` (`page` on the index, `true` on child pages). The owning section follows the breadcrumb root, so certificate enrollment pages, reached from an agreement, highlight Agreements. Collapsed to icons, the current section is a solid steel tile with a white icon instead. Links sit 2px apart so a hover never touches the current section; they fade hover and press fills over the fast duration (150ms) and draw the inset focus ring. **Personal** at the bottom: Recent, then an account row (initials avatar, name, access profile) whose menu opens upward with Profile and Log out. An open Recent button turns solid steel, distinct from the tinted current section.

The sidebar is pinned open (15rem, docked, the page makes room) or unpinned (4.25rem icons, the page does not move). Unpinned, it peeks open over the page on pointer hover (120ms in, 250ms out), keyboard focus, the search shortcut, or while the Recent panel or account menu is showing, with the popover shadow; Escape dismisses a peek. Unpinning with the mouse collapses at once and only peeks again after the pointer leaves and re-enters. The pin choice is remembered per user in `localStorage`, and new users start pinned at 1200px and wider. Below 992px the same markup is a Bootstrap offcanvas menu; links are at least 44px high.

Recent is a floating 8px panel beside the sidebar, sized to its content, listing up to 30 records opened in the last seven days with a labeled search, a Clear action that confirms through the shared dialog, and empty, no-match and load-error states. It closes on Escape or an outside click and returns focus to its button. Entries are stored per user in `recent_records` and rechecked with the `view` policy each time the panel opens.

A "Skip to content" link is the first keyboard stop. The sidebar navigation has a landmark name, the pin is a toggle button with `aria-pressed`, collapsed links keep their labels as accessible names, and toast dismiss buttons are named "Dismiss notification". Bootstrap, Bootstrap Icons and htmx retain their pinned CDN versions with SRI hashes.

### Tables and Relationship Ledgers

Index tables use the darker Table Header fill in sentence case (0.78125rem, 600, neutral emphasis ink), 1px row dividers, a hover tint, and one-line cells with names clamped to two lines. Rows are 48–56px. Record names, people and other links share one style: ink, 500 weight, a grey underline at rest, steel on hover (`.app-link`). Sort links retain visible carets at rest. Row actions are a single three-dots menu (View, Edit, Duplicate, then Delete in red after a divider), not a strip of icon buttons. Destructive actions still confirm. Deliverable charts read accent, success, muted text and grid colors from the same CSS tokens; expected pace retains its dashed line so meaning does not rely on color alone. The overview activity chart is compact (56px plot): one accent hue, bars at most 16px wide, every period labelled (thinned past 12), a muted caption above, a 2px ink Today line with the rest of the period as one flat fill tint, a white popover tooltip on hover or focus, and a visually hidden table as its text equivalent.

When a row has a permitted record-view link, stretch that native anchor across the row with `.app-row-link`; this also applies to embedded recent activities. Related links, chips and menu controls sit above the target and retain their own actions. Keyboard focus outlines the row without adding a second tab stop. Native modified-click and open-in-new-tab behavior remain available. Keep any two-line text clamp inside `.app-row-link-label` so it does not clip the stretched target. Records without a view link, and administrative lists without a record-view page, do not gain a row target.

Table stacking is explicit: row targets use layer 1, secondary links and dropdown wrappers use 2, the opaque sticky header uses 6, and open dropdown wrappers use 7 so a menu that flips upward stays clickable. Apply dropdown layers to every table, including lists without stretched links. Do not isolate the table body into its own stacking context: fixed dropdown menus must remain usable beyond a short table's edge.

A table being replaced by htmx is dimmed (`is-loading`) and marked `aria-busy`, and the polite live region (`#app-live`) announces the new result summary. Every sortable column shows outline up/down carets at rest; the active direction uses one filled caret and exposes `aria-sort`. Pagination arrows and the current page are named. An agreement's embedded activity table drops the Agreement column, since the page already names it, and shows Organizations instead.

Activities and Agreements tables place a non-sortable My role column immediately before row actions, including embedded activity tables.
Like other related-record cells, show the first non-clickable `.app-tag` label, then the house +N menu listing every reason with a one-line explanation, in personal, supervision/review, privilege, then system order.
The first tag's explanation is also its hover title; scope names identify program or project privileges without additional colors or icons.

Every listing has a pagination footer, including empty and single-page results. It combines a Show selector (10, 25, 50 or 100 rows, default 25), the current result range and page navigation when needed. Page-size changes return to page 1 and preserve search, filters and sorting. The chosen size stays in the URL, survives htmx swaps and filter clearing, and is bounded on the server. Activity Families uses this same pagination rather than loading every record.

The shared table scroll frame adds a subtle dark shadow at each edge where rows or columns remain hidden. Top shadows sit below sticky headings; bottom shadows stop above pagination. Cues disappear at the corresponding scroll boundary or when all content fits, and recalculate after resize and htmx replacement. On desktop the opaque header sticks as one unit, with separate cell borders so its divider stays attached. Disable overscroll bounce inside the desktop table. The scroll-region focus border is drawn by the stationary frame below the header, above the shadow; individual sort links retain their own focus indicators. On phones and short windows, the frame includes the non-sticky header. Neither overlay intercepts pointer input. Use soft inset shadows from `--app-scroll-shadow-color`, without gradients or a permanent rim.

Relationship ledgers use one flat record row across name-only, description, person, organization, contact and staff-group variants. Wrapping title links lead; role tags and actions sit alongside; email, PO, KFS and source agreements follow as compact metadata. Narrow ledgers stack metadata; wide ledgers can use two columns. No nested row cards or bulleted metadata. Permission-restricted titles remain plain text; contact email and phone remain actionable.

**The Row Signifier Rule.** A row that opens one record has an underlined name stretched across the row, a light trailing chevron (`bi-chevron-right`) and a full-row hover fill; tags and inner links sit above the stretched link. A row that opens nothing is plain body text with no chevron and no hover. A row with several destinations (a candidate and their certificates) keeps separate underlined links and has no row chevron (`multi-link`). The arrow (`bi-arrow-right`) is only for section links such as "View all activity →".

Relationship panels are contained white boxes: a 1px hairline border, an inner header separated from the rows by a hairline (no grey band), the heading with its count badge and restricted badge, and the disclosure chevron on the right. Only the chevron rotates.

The full disclosure header is a button with a hover fill, visible focus and a rotating chevron. All Summary disclosures start closed, including single-record lists; wider Relationships disclosures start open unless explicitly closed. A collapsed preview is one comma-separated line of record names, clipped with a CSS ellipsis at the available width. Do not append a "+N" suffix: the heading already carries the total count. Preview text is hidden from assistive technology so long lists do not inflate button names; expanded rows expose the full records. Empty groups show a muted count and explanation without a disclosure button. Group navigation and add/edit controls sit outside the button.

Ledger header actions use the approved icon-button pattern: a 44×44px bordered eye or plus action immediately left of the disclosure chevron. View and Add remain native links outside the disclosure button, with explicit accessible names, hover/focus tooltips and an accent focus outline. Reserve preview space so text cannot run underneath actions. Empty groups can retain a permitted Add action without a chevron; groups without an action gain no placeholder. The shared header supports the existing View and Add slots without nesting controls.

Long lists use the selected Scrolling B: a styled 8px native scrollbar, a visible range caption (for example, "1–3 of 9 · more below"), and a dark bottom-edge cue while records remain below. The scroll region gets a keyboard stop, a name and an associated caption only when it overflows. The caption is not a live region, so it does not announce every scroll event. Short lists have no extra keyboard stop or visible caption. Nested panels count only their own rendered items; record counts are measured from the displayed rows, not inferred from server totals.

Long relation lists on a record overview never send the user off the page (no drawer, modal, "Related" tab or link to a filtered list). Up to 6 rows show in full. Past 6 the list scrolls inside its card with Scrolling B. Past 10 a labelled filter field ("Filter organizations") appears above the list: it hides non-matching rows, highlights the match in the name, swaps the caption to "N of M match", says "No organizations match "x"." when nothing does, clears on Escape, and announces the match count politely. The thresholds live in one place so they can be tuned.

Staff on a record overview is grouped by team: a small muted team heading (linked) with its count, then compact member rows (name, PI tag, chevron) indented 1rem under a 2px `--app-line` guide rule with no dividers between them, a hairline between groups, and "Added directly" last. A person in two teams appears under each; the section count is unique people. The filter hides groups with no matches.

### Form Actions and Drawers

Confirmations use one shared HTML dialog (form buttons with `data-confirm`, htmx controls with `data-confirm-title`), styled as a flat white 8px surface with the popover shadow and a 35% ink backdrop. A small semantic icon accompanies the sentence-case title; the full record name and a plain consequence follow. Delete/remove actions use danger, duplicate actions use the accent. Cancel receives initial focus; Escape and the close button cancel, and focus returns to the visible trigger. Confirm resumes the original form once, retaining CSRF and method fields. Certificate-form changes use the same asynchronous confirmation without saving the form. The body scrolls in short windows while the action footer remains reachable. A restrained 200ms entrance is disabled for reduced motion. Use `textContent` and escaped data attributes for names; never interpolate record names into inline JavaScript.

Form actions live in the page header, not in a bottom bar: a status line (idle, unsaved, saving, saved, error through text and icon, announced politely once), Cancel and the primary Save/Create button. Save calls `requestSubmit()`, so Enter inside token pickers keeps its own behavior. Ctrl/⌘ + S saves, and a `beforeunload` guard protects unsaved edits.

Ordinary same-tab links and Cancel on a dirty form first use the shared confirmation, with the exit icon, record name, Keep editing and Discard changes. Keep editing receives focus and preserves values; confirming resumes the original link without a second native prompt. New-tab/modified links, downloads, same-document anchors and local UI controls pass through. Saving retains its original validation and submission flow. Refresh, tab close and browser-driven navigation retain the browser-owned `beforeunload` safeguard; its appearance is not customizable. Restored pages reset the navigation bypass so retained unsaved values remain protected.

Drawers behave as modals: the rest of the page is inert while one is open, Escape closes it, and focus returns to the control that opened it. They are a white panel with 1.25rem padding, hairline header and footer, a 35% ink backdrop and the drawer shadow, sliding in over 0.2s. Reduced motion removes the panel slide while retaining the backdrop fade. The document reserves scrollbar space while overlays lock scrolling, preventing a sideways page shift. The one non-modal drawer is the report builder's docked editor.

Bootstrap modals hold short, self-contained forms that do not deserve a page (New report, Report settings) and the activity action log. A form modal is centered, uses the ordinary field components, and puts the primary button first and a neutral Cancel after it in the footer. Cancel, × and Escape only close the modal: they never leave the page, delete a record or show a toast. Create a record on the confirming action ("Start building"), not when the modal opens, so closing leaves nothing to clean up. Confirmations never use a Bootstrap modal; they use the shared dialog above.

### Report Builder

The agreement report builder is a full-window workspace: people arrange sections and see the real pages while they edit. Its layout is an exception for this page only.

**The Builder Exception Rule.** Hiding the sidebar, replacing the page header with a toolbar, and docking an editor beside the content belong to the report builder alone. Every other page keeps the shell, `x-page-header` and modal drawers.

From 992px the page fills the window, the sidebar is hidden (the saved pin is untouched), and three columns sit under the toolbar on the canvas, 0.75rem apart: the section list (300px), the page preview (the remaining width) and the editor (32rem, only while open). The toolbar, list and editor are white 8px cards with the card shadow; the preview has no card because the paper is the surface. Each column scrolls by itself. Below 992px the columns stack and the editor is a normal modal drawer. Below 768px the page and zoom controls and the toolbar's save status are hidden, and Export PDF shows only its icon.

- **Toolbar** (56px): on the left, the back arrow, then the 1rem report title and a neutral Draft status chip over one 0.75rem state line. It starts with a button that opens the export check and shows only icons and counts: amber dot for unsaved sections, red octagon for errors, amber triangle for warnings, or a green check when there are none. The words are its label and tooltip. A bell and count show sections with changes you haven't viewed or refreshed. After it, muted: "2 exports, last Dec 3 · Edited Dec 9" (the year only for past years; hidden below 1200px); page number and zoom in the middle; Report settings, Duplicate and the primary Export PDF on the right. The middle controls are ghosts: no border at rest, a Fill hover and the focus ring. 1px hairlines separate groups. Icon-only buttons have tooltips.
- **Section list:** each row has a number, a name (500) and a muted type line. Hover tints the row and reveals the drag grip and the "⋯" menu without changing its height. Two states stay distinct: the section being edited has a Steel Mist fill and steel-ink name; the sections currently on screen share a 1px accent-line outline while the other names dim to muted. Only color changes, never weight, so names do not rewrap. A row shows up to three marks: amber dot for unsaved, bell for updated or refresh icon for outdated, and the warning or error icon. When someone else changes the list or settings, one Refresh bar sits under the Sections header. Alt + Up/Down reorders from the keyboard.
- **Adding sections:** Add section is a secondary button fixed under the list. Resting on the gap between two rows reveals a dashed steel line with a round plus that inserts there.
- **Unpinned list:** the list collapses to a slim rail with one 2px grey tick per section and a longer 3px steel tick for those on screen. A tick shows one mark: the issue first, then the change, then unsaved. A refresh icon on top means the list changed. Hover or keyboard focus slides the full list over the canvas with the popover shadow, like the app sidebar.
- **Preview:** white, square-cornered letter pages with the card shadow, portrait or landscape per section, at the same page breaks as the PDF. Muted section labels and Edit sit in a gutter to the left of the page, so nothing on the paper is app chrome. A section's status sits under its label as small white 6px boxes with a hairline and ink text: errors, warnings, Outdated, Updated, Added, Removed and Unsaved. The action is a separate icon button: chevron opens the field, refresh loads the new version, check marks it viewed. Only a section that can't print gets a card, in place of its page. The section being edited has a 2px steel outline, 4px off the page. The preview's top and bottom edges fade over 20px where more pages are hidden; this mask is the only gradient-like edge in the app.
- **Editor:** a docked, non-modal card with previous/next buttons and a section picker in its header. Outdated, updated and conflict notices sit in a strip above the fields. Fields sit in collapsible groups titled in the subsection style, separated by hairlines, with 1.25rem between fields. Choice labels are 400 weight so they read below their 500-weight field label. A checklist is a hairline 8px box with an "All …" row on Fill, a scrolling list and an "N of M" count beside the label. What a checklist saves and how defaults reset are under Selections and defaults in `docs/form-conventions.md`.
- **Saving:** changes inside a section are saved by hand, with Save and Discard changes in the editor and Save all in the toolbar. The preview always shows unsaved edits, marked with an amber dot and words. Adding, reordering and removing sections save at once. Report settings has its own Save. Activity changes redraw the pages by themselves. Another person's edits wait for Refresh, which keeps your unsaved edits on top. Messages never name people. Export opens a check dialog that lists what to fix and what can be ignored. Export uses the newest versions and says first when the PDF will differ from your pages.

### Printed Report

The PDF and the builder's preview share one stylesheet, `resources/views/reports/pdf/shared-styles.blade.php`, so they match. It is the one place that uses an inline `<style>` block and literal hex values: the PDF renderer (mPDF) does not read the app's CSS variables. Use the token values above.

- **Page:** US letter with margins of 14mm top and sides and 18mm bottom. The footer is one 8pt line under a hairline.
- **Type:** DejaVu Sans Condensed, the renderer's own font, sized in points: cover title 26pt, banner title 20pt, section heading 15pt, group heading 12pt, body 11pt, tables 10pt with 9pt headings, month matrices 8pt, dense certification matrices 7pt.
- **Color:** ink text, muted secondary text and steel used sparingly: the short 48px rule on the cover, the 2px rule under the banner and the summary bar's fill. Table headings are bold steel ink on Steel Mist, rows are divided by light hairlines, and total, group and activity family rows use Fill. No shadows, rounded corners or zebra striping.
- **Openings:** a report that starts with a title page opens on the cover. Any other report opens with a banner holding only the title and reporting period. No small label sits above either title.
- **Breaks:** rows and detail cards never split across pages, table headings repeat, and a section that runs on is titled "(continued)".

### Notes, Toasts, Dropdowns and Pagination

Notes (Bootstrap `.alert`, used for inline guidance inside cards such as an enrollment's Next step) are a tinted panel with a 1px outline in the tone's subtle border color and a filled tone icon on the first line (info circle for primary, info and secondary; check, triangle and cross for success, warning and danger). They share the outline and icon with toasts and form notes; only the surface differs (tint inside white cards, white on the canvas). Empty states are a muted sentence, never an alert. Page-level notes that sit on the canvas (a form's preface, a record page's read-only warning) use `x-form-note` instead, with `tone="warning"` when needed.

Flash messages are toasts (`x-toasts`, `resources/js/toasts.js`), floating top right (below the phone top bar). A toast is a white 8px panel with the popover shadow, a 1px outline in the tone's subtle border color (no side stripe), a filled tone icon, ink text with an optional 1rem semibold title, and a close button named "Dismiss notification". Success messages use the specific outcome as the title, with no trailing period ("Team created"); a body appears only for a real next step (`success_detail`, e.g. "Review the copy and save any changes."). "Success!" is the fallback when a success toast has no specific title, including when it displays an authentication status message as its body. Warning and error toasts default to "Warning" and "Error" above the message. Info toasts stay untitled. In the report builder, toasts sit bottom left beside the section list, and above the editor's buttons below 992px. Info toasts there may have a title, and one with a button stays until closed. Toasts and form notes (`x-form-note`) share the `.app-callout` anatomy; `.app-toast` adds the popover shadow, close button and timer, `.app-form-note` the section-card shadow. Success and info close after a timeout shown as a 2px tone hairline, inset from every edge and aligned with the content, that shrinks near the bottom; it pauses on hover, keyboard focus and while the tab is hidden. Warnings, errors and toasts containing a link stay until closed; Escape closes a focused toast. When one leaves, the others slide into its place over 200ms; reduced motion skips the slide. Errors use `role="alert"`; other toasts are announced through the polite `#app-live` region, shortly after page load so screen readers do not skip them. The default timeout (6s) is the stack's `data-toast-timeout`; `window.appToast(message, { tone, title, timeout })` can override it per toast, and `timeout: 0` keeps a toast open. Validation errors stay inline beside their fields and in the form summary, not in toasts. Guest pages render their own inline notes.

Dropdowns follow the semantic subtle colors and the 8px menu radius. The current page in a menu (Profile in the account menu) uses Steel Mist, steel ink and a steel icon, like the current sidebar section; hover stays the neutral fill. Bootstrap 5.3 hard-codes its own blue inside some component variables, so `app.css` restates them once: section tabs (`nav-pills`) are underline tabs with no fill, so they read on the canvas or a card: muted text at rest, a grey 2px rule on hover, ink semibold with a 2px steel rule when current, sitting on a 1px divider, progress bars fill with Steel, list-group selection uses Steel Mist, and the close button focuses with the teal ring. Token pickers show focus on their whole field. Accordion, range and table-primary are unused and left unthemed. Pagination uses ink text, a hairline border and a steel current page. Empty table states (`x-table-empty`) are a message centered in the results area, not a row: no divider, no hover, and on desktop listings they fill the space between the headings and the footer. With no search or filter they keep a muted sentence and, where permitted, the accent create button; when a search or filter hid everything they say "No {records} match your search or filters." with a neutral Clear filters button and no create button.

## Do's and Don'ts

### Do:
- **Do** reuse the shared page header, form shell, section card and field components.
- **Do** use outlined linked chips in tables and wrapping title links in ledgers; restricted records remain plain text.
- **Do** use status chips (tint and text) for state, and nothing else for color.
- **Do** keep help and metadata subordinate with small muted text.
- **Do** put row actions in the three-dots menu and keep Delete last, in red, behind a confirm.
- **Do** keep controls on white surfaces so the 3:1 outline holds.
- **Do** preserve visible focus rings and the shared save-status announcement.
- **Do** show counts as the neutral count badge beside a heading, with the lock badge for restricted records.

### Don't:
- **Don't** add a second accent hue, per-record-kind colors, gradients or gloss.
- **Don't** add heavy borders or stronger overlay shadows to ordinary cards; use the shared soft elevation.
- **Don't** put Active switches, filters or form controls in the page header.
- **Don't** mix header-style cards with section-card form sections on the same form.
- **Don't** add in-card submit/cancel controls to forms; the header owns them.
- **Don't** introduce a per-page form shell, inline `<style>` blocks or off-palette hex values; add to `app.css` using the tokens. The printed report's shared stylesheet is the only exception.
- **Don't** copy the report builder's layout (hidden sidebar, toolbar, docked editor) to other pages.
- **Don't** replace ordinary sentence-case labels with tracked uppercase styling, and don't put a small label (eyebrow) above a heading, on screen or in the printed report.
- **Don't** give cards, rows, callouts, alerts or form sections a colored or ruled left edge. The only side rule is the staff-group guide rule.
- **Don't** use Unicode glyphs (✓, ›, →) or emoji as icons; use Bootstrap Icons. `›` as a text separator in type paths is fine.
- **Don't** use hatching, stripes or other texture on surfaces or status.
- **Don't** put counts on tabs, links or "Show all"; don't show a status as anything but a status chip.
