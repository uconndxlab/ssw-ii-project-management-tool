# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Three primary groups, all signed-in staff of the Innovate Impact / UConn SSW II program. The README and `AccessProfile` enum identify the roles.

- **Staff and consultants** log activities against agreements, and view the projects, programs, teams, agreements, and records they are assigned to. An "Input User" profile limits some people to Home, Profile, and activity logging only.
- **Supervisors and project leads** review supervisees' work and progress against agreements.
- **Admins and enhanced viewers** view or edit records in an assigned project, program, or system-wide scope, and maintain reference data, certificates, tools, logging fields, and users.

Users learn the app **self-serve**: new users must understand it from the interface alone, so the first screen and each page have to explain themselves.

## Product Purpose

An administrative tool for tracking and reporting staff activity to fulfill agreements between organizations across states, programs, and projects. Success means the four jobs below are fast and trustworthy, and a user can tell where they are and how records connect.

1. Fast, accurate activity logging (the most frequent task).
2. Proving agreements are fulfilled: deliverables, time tracking, funding sources, and reports.
3. Tracking certification: certificates, tools, requirements, and who has met them.
4. Understanding how organizations, states, projects, programs, teams, agreements, and people relate.

## Operating Context

Desktop-first office work in long sessions with many records. Users move between connected records and return to earlier work, so orientation and return navigation matter. Forms are long and some record shapes are complex (agreements with deliverables of different shapes, certificates, certification tools).

## Capabilities and Constraints

- Entities: agreements (with deliverables, attachments, KFS funding accounts, memberships), activities and activity types, logging fields, organizations and contacts, states, projects, programs, teams, users, certificates and certification tools, reports.
- Navigation and visibility are role-dependent. `AppNav` is the single source for primary and admin destinations and must remain the one permission map.
- Stack: Laravel on PHP 8.4, Blade, Bootstrap 5.3, htmx, Vite. Existing server-rendered tables use htmx with pushed URLs, so filtered and sorted views stay shareable.
- Accessibility benchmark used by the design audit: WCAG 2.2 AA.
- Recent records are stored per user in the database (`recent_records`), so history follows a user across devices.
- Undecided: how much staff use phones (the shell and form header have phone layouts, but the app is designed desktop-first).

## Main Records

- **Agreement** is the central record and connects to almost everything else.
- **Activity** is the other main record. Logged work counts toward an agreement's deliverables and toward certificates.
- **Certifications** are assigned to candidates on an agreement.
- Who can see or change a record is covered in `docs/access-rules.md`.

## Vocabulary

- Agreement targets are **deliverables**, not contracts. "Contracted" is only the report column heading for a deliverable's target.
- Label time as **observed** or **allotted** hours, not "logged hours". Observed hours are the hours logged on an activity, so describing them that way is correct.
- Progress reads "6 of 10 completions", never "completions completed".

## Counting Rules

- Cancelled sessions never count as completed or as progress. "Include cancelled activities" only affects listings.
- A joint deliverable is user-based: each assigned person adds their own contact to the shared total, so three people on one session count as 3. This is correct; never change it to count once.
- The Custom Deliverable Table's own rules are in the docblock of `app/Support/Reports/Modules/CustomDeliverableModule.php`. Read them before touching its numbers.
- Write a new counting decision in the docblock of the code that applies it, not in a commit message.
- For a wrong count, reproduce the exact numbers before naming a cause.

## Brand Commitments

Product name: TA Tracker (organization: Innovate Impact, UConn SSW II); the app mark reads "II". On 2026-10-28 the client supplied the palette used across Innovations: primary Navy #000E2F, Slate #4E4C59 and Mist #E8EBEF; accents #022F3D, #01495E, #116E88, #0A9AA8, #1A6C70 and #F0565A; tertiary colors for graphs and visualizations (#EC1751 excluded). The brightest blue (#0A9AA8) is the best liked. Each Impact program also has its own colors, which the app does not use. No logo or voice commitments are confirmed.

## Evidence on Hand

Live app with seeded demo data (`DemoSeeder`). `docs/design-audit.md` lists current findings; `docs/form-conventions.md` records form rules; `docs/sidebar-navigation-design.md` records the sidebar design and where the build differs from it. There are no user research notes, analytics, or testimonials; do not invent any.

## Product Principles

1. **Orient first.** At any page a user can answer where they are, what this record is, and what to do next.
2. **Logging is the hot path.** Recording an activity should stay one action away and never be buried by reference or admin features.
3. **Show relationships, don't dump them.** Summarize connected records and let people follow them, rather than showing every field and chip at once.
4. **One pattern per page type.** Lists, record pages, and forms each follow a single template so learned behavior transfers across entities.
5. **Permissions shape the interface.** Each role sees only what it can use, with no dead ends.

## Accessibility & Inclusion

Target WCAG 2.2 AA. Keyboard-only and screen-reader use are in scope; icon-only controls need accessible names and meaning must not rely on color alone.
