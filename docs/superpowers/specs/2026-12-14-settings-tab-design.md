# Settings tab

Status: draft for review (2026-12-14). Ships in 2.3.0.

## Why

The module has 35 settings in Administration → Config → ClaimRev Connect,
mixed in with every other OpenEMR setting. Each gets one line of text, and
several need a format nobody can guess (`1,2,3,4,5` for sweep days, exact
classification names for ERA auto-post). Settings also depend on each other
in ways the Globals page can't show. Auto-bill does nothing without an
Automation User. The sweep queues checks that never go out unless Send
eligibility is on. Support calls come from exactly these gaps.

## What

A **Settings** tab in the module's navbar, between Setup and Connectivity.
Setup stays "is it connected and healthy"; Settings is "how should it
behave".

- The same folding sections as Setup (`<details>`, status badge, remembered
  open state), one per area.
- Each section opens with a short paragraph: what the feature does, when to
  turn it on, what it needs.
- Proper controls instead of typed codes: weekday checkboxes, user pickers,
  classification checkboxes, number fields with limits.
- Live hints under a setting that turn the current values into plain words
  (examples below).
- Warnings when settings contradict each other, shown at the top of the
  section and on save.
- One **Save** button per section. Saving one section never touches another.

### Storage: the same Globals

Settings reads and writes the existing `globals` rows (`gl_name`,
`gl_index = 0`). Nothing moves:

- Administration → Config keeps working, and both pages always show the
  same values.
- Existing sites need no migration, and older module versions still read
  the same rows after a downgrade.
- Each Globals description is shortened to one line ending "More under
  ClaimRev Connect → Settings."

### Access

- **View:** anyone who can open the module (`acct/bill`), read-only.
- **Save:** `admin/super`, the same right core requires to edit Globals.
  Anyone else sees the controls disabled, with "Ask an administrator to
  change these."
- Each saved change is written to the OpenEMR audit log (`EventAuditLogger`):
  setting, old value, new value, user. The Globals page doesn't do this; for
  settings that send claims and post money, it should.

## Sections

Each line is: setting, control, and (indented) the explanation or live hint.
Defaults are the current ones unless marked **new**.

### 1. Claims & auto-billing

> Claims you generate in Billing Manager, or that auto-billing generates,
> are uploaded to ClaimRev by a background service. Auto-billing also
> generates the claims: mark an encounter Ready to bill (encounter page or
> fee sheet) and it's billed and sent without anyone opening Billing Manager.

| Setting | Control | Notes |
|---|---|---|
| Auto Send Claim Files | switch | "Off: claim files wait in the X12 Tracker until someone sends them." |
| Enable Auto-bill | switch | |
| Automation User | user picker (active users) | "Claims and ERA postings made automatically are recorded under this user. Required for auto-billing and ERA auto-post." Shared with section 2; editing it in either place changes both. |
| Auto-bill interval | number, minutes, min 5 | Live hint: "Ready encounters are billed within about N minutes, or straight away with Send now on the dashboard." Default stays 60. |
| Not-flagged warning | number, days, min 1 | "Encounters with charges but no Ready flag after N days are listed on the dashboard." |

Warnings: auto-bill on but no Automation User ("auto-billing is not
running"); auto-bill on but Auto Send off ("claims are generated but not
uploaded").

### 2. ERAs & auto-post

> ClaimRev classifies each ERA (paid, partially paid, denied, …). ERA
> auto-post posts the ones in the classes you tick, and holds the rest on
> the dashboard for a person to review.

| Setting | Control | Notes |
|---|---|---|
| Enable ERA Auto-post | switch | |
| Automation User | (same picker as section 1) | |
| Classifications to auto-post | checkboxes: Paid, Partially paid, Patient responsibility, Capitation, Partially denied, Denied, Pending | Stored as today's comma list. A stored value that isn't one of these stays as an extra ticked box, so saving never drops it. Denied gets a note: "Posts the denial and its adjustments with no review." |
| Interval | number, minutes, min 5 | |
| Pages per run | number, 1–20 | "Up to N × 50 ERAs per run." |
| First-run lookback | number, days, 1–365 | "Only used the first time; later runs continue where the last stopped." |

Warning: auto-post on but no Automation User.

### 3. Eligibility

> Eligibility checks go to ClaimRev from the patient's eligibility card
> (Check now), the Appointments page, and the sweep, which checks upcoming
> appointments automatically.

| Setting | Control | Notes |
|---|---|---|
| Send eligibility | switch | "Required: without it, queued checks never leave OpenEMR. Check now works either way." |
| Eligibility card on the patient dashboard | switch | |
| Calendar indicators | switch | "Colours appointments by eligibility. Can slow the calendar on very busy schedules." |
| Use facility for eligibility | switch | "Sends the facility as the requester instead of the provider." Links to Payer NPI overrides (see open question 1). |
| Results stay good for | number, days, 1–365, **default 30** | Live hint: "A result from Dec 1 counts as current until Dec 31." |
| Eligibility sweep | switch | |
| Sweep on | weekday checkboxes Mon–Sun, **default Mon–Fri** | Stored as today's `1,2,3,4,5`. Live hint from `background_services.next_run`: "Next sweep: Tue Dec 15 around 16:33. It checks appointments in the next 7 days that have no result or one older than 30 days." |
| Look ahead | number, days, 1–30 | |
| Service type codes | text, comma list, codes validated | |
| Benefit code filter | text, comma list | "Only changes what the card shows; ClaimRev still returns everything." |

Warnings: sweep on but Send eligibility off; sweep on with no days ticked.

### 4. Notifications & housekeeping

| Setting | Control | Notes |
|---|---|---|
| ClaimRev notifications | switch | |
| Recipients | multi-select of active users | Stored as today's `admin;biller1`. Unknown usernames are flagged, not silently dropped. |
| Service watchdog | switch | "Restarts a ClaimRev background service stuck for 10 minutes. Leave on." |
| Menu item | switch, default on | "Reload OpenEMR to see the change." |
| Test mode | switch | "Adds simulated ERAs to Payment Advice for demos and training. Never on a live site." Shown with a warning badge when on. |

### Not on this page

- **Connection** (environment, sign-in keys, X12 partner name, legacy Client
  ID and Client Secret): stays on Setup, which already handles switching
  environments safely. Settings shows one line: "Connection is on Setup."
- **Advanced overrides** (portal, API, OAuth and ZITADEL URLs): Globals only,
  so a clinic can't break its connection by accident.

## Behaviour details

- **Saving** validates the whole section on the server. Nothing is written
  if any field fails; the errors show beside the fields, and the values the
  user typed stay in place.
- **Per-user values.** Most of these settings are currently allowed as
  per-user overrides (User Settings), which makes no sense for a background
  service and means one user can see different values. The automation
  settings are already global-only. Proposal: make every module setting
  global-only, the same way (open question 2).
- **Saved but not yet used:** core loads Globals per request, so a change
  takes effect on the next background run. Only the menu item needs a
  reload.

## Build

- `SettingsSchema` (pure PHP): the sections, each field's key, control,
  limits and default, `validate(array $input): array{values, errors}` and
  `warnings(array $values): list<string>`. Unit-tested in full.
- `SettingsStore`: reads the current values; writes changed ones inside one
  transaction, with an audit log entry for each.
- `public/settings.php`: renders the schema, ACL checks, CSRF, and
  per-section save. No logic of its own beyond the live hints' data (next
  sweep run, user list).
- `GlobalConfig`: shorter descriptions, and `user_setting => false` if
  open question 2 is agreed.
- Works on OpenEMR 7.0.2 through 8.5: plain forms, `<details>`, no new JS
  libraries.

## Open questions

1. **Payer NPI overrides:** move them from Setup to Settings → Eligibility?
   They're a setting, not setup. Recommendation: move them, and leave a link
   on Setup.
2. **Global-only:** make all module settings global-only (no per-user
   override)? Recommendation: yes. A site that set per-user values today
   would see the global value instead; the upgrade note should say so.
3. **Auto-bill interval default:** keep 60 minutes, or lower it to 15? With
   Send now on the dashboard, 60 is fine for most sites. A lower default
   only adds cheap runs that find nothing to bill.
