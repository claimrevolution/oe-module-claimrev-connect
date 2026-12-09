# Auto-send claims (Ready-to-bill flag, primary and secondary)

**Status:** design agreed 2026-12-07. Part 1 of 2. Part 2 is ERA auto-posting, which gets its own spec.
Both ship in the same module version, with other items still to come.

## Problem

Providers want claims to leave OpenEMR without anyone doing anything after the visit is coded.

- The module already **uploads** 837 files on its own. `ClaimRev_Send` finds the batch files billed to
  the ClaimRev partner in core's `claims` table and sends them when `oe_claimrev_config_auto_send_claim_files`
  is on (`src/Billing_Claimrev_Service.php`, `src/ClaimUpload.php`), tracking each in
  `mod_claimrev_uploads`. (Updated 2026-12-09: since 2.3.0 uploads no longer use `x12_remote_tracker` or core's SFTP setting. See `2026-12-09-setup-keys-uploads-design.md`, Part 1.)
- **Generating** the 837 is still manual: someone has to filter, select and generate in Billing Manager.
- Core has no "this encounter is done and billable" signal. `billing.billed = 0` only means nobody has
  generated a claim yet. It does not mean the provider is finished.
- After a primary ERA posts, the module's posting already re-queues the secondary
  (`PaymentAdvicePostingService::postWithinLock`, `SLEOB::arSetupSecondary(..., 0)`). Two gaps remain:
  a **crossover** is queued as a normal secondary, which bills the secondary a second time, and nothing
  queues the **tertiary** after the secondary pays.

## Decisions made

| Question | Decision |
|---|---|
| What counts as "ready" | **A Ready-to-bill flag the module owns.** It is set by an explicit click. Core e-sign is **not** used. |
| Where the button goes | **The encounter screen and the fee sheet.** |
| Changes after flagging | **Hold until re-flagged.** A fingerprint of the billing lines is stored when the flag is set. If the lines differ at send time, the claim is held and shown as *Changed since Ready*. |
| Core OpenEMR changes | **None.** Only core events, core billing code and module tables are used. |
| How claims are built | **Core's `BillingProcessor`** with the same X12 task Billing Manager uses. The module writes no 837 code. |
| Secondaries | **In scope.** Queued after the primary ERA posts, with crossover detection. |
| Visibility | **An Auto-billing card on the module dashboard.** |
| Rejections | **Display only.** When the claim status sync (2026-10-20 spec) marks a sent claim denied, the flag row moves to `rejected` with the reason. Nothing is re-sent automatically: a person uses **Re-Open** in Billing Manager, fixes the claim and re-flags it. Core's denied status (`claims.status` 7) leaves `billing.billed = 1`, so re-flagging *without* Re-Open is skipped as *Claim is marked denied — re-open it in Billing Manager, then mark ready again*. Only a transient payer or system error could safely be retried unchanged (see "Later"). |
| Claim types | **837P only.** Core's 837I path needs UB04 data the fee sheet never captures (type of bill, revenue codes, admission and discharge fields), and its generator pulls in UI-side code (`interface/billing/ub04_dispose.php`). An encounter that would bill on a UB04 is skipped with the reason *institutional (837I), bill manually*. No customer bills institutional through the module today. |
| Default | **Off.** Each practice opts in. |
| One file per generate call | **Each call to core starts in a later second than the previous call ended.** Core names batch files `Y-m-d-His-batch.txt` and appends to them, and the uploader sends each filename once. Two calls in one second (the batch and a one-claim retry) would merge into one file that may already have been uploaded after the first call. |
| "Generate X-12 Based On Insurance Company" (`gen_x12_based_on_ins_co`) | **Supported.** Core then uses `GeneratorX12Direct`, whose files are named `Y-m-d-His-batch-p<partner id>.txt` and written to the partner's `x12_sftp_local_dir` when set. That is still unique per second, so the one-second rule above covers it and auto-bill does not refuse to run with it on. Verification looks for the file in both the edi directory and the partner directory. |

## Flag and fingerprint

New table `mod_claimrev_ready_to_bill` (in `table.sql`, with an upgrade path for existing installs):

| Column | Purpose |
|---|---|
| `pid`, `encounter` | Unique key. One row per encounter. |
| `marked_by`, `marked_at` | Who clicked Ready, and when. |
| `fingerprint` | SHA-256 of the encounter's active `billing` lines, normalized (see below). |
| `state` | `waiting`, `held_changed`, `skipped`, `error`, `generating`, `sent`, `forwarded`, `rejected` |
| `state_reason` | The skip reason or error message. |
| `attempts` | Generation attempts since the last flag. Reset when the encounter is re-flagged. |
| `sent_level_1_at`, `sent_level_2_at`, `sent_level_3_at` | When each payer level went out. |
| `last_x12_filename` | The file the most recent level was generated into. |
| `updated_at` | |

**Fingerprint input:** every `billing` row for the encounter with `activity = 1` whose code type
core puts on a claim (`code_types.ct_claim = 1 AND ct_active = 1`, the same filter core's `Claim`
class uses; this drops COPAY, TAX and clinical-only codes such as CVX or LOINC). For each row, take
code type, code, modifier, units (empty or 0 counted as 1, as `Claim` does), fee, justify, NDC info
and line provider. Sort the rows by those values, then hash. Row order and row ids must not change
the hash. A change to any of those fields must change it.

**Marking Ready** writes or overwrites the row: it records the current fingerprint, sets
`state = waiting`, and resets `attempts` and `state_reason`. Clearing the flag deletes the row. The
mark and clear endpoints need a logged-in user with billing ACL and a CSRF token (`CsrfHelper`).

## The buttons

**Encounter screen.** The encounter page (`interface/patient_file/encounter/forms.php`) fires
`EncounterFormsListRenderEvent::EVENT_SECTION_RENDER_PRE`; the listener echoes an empty host
`<div data-encounter="N">` that the module JS fills with a **Ready to bill** button showing the current
state: *Not marked*, *Ready — marked by X on date*, *Changed since Ready*, *Sent*. (`EncounterButtonEvent`
exists in core but is never dispatched.) No host is rendered for a group encounter, or in review mode
(`?review_id=`) when the reviewed encounter isn't the session's.

**Fee sheet.** The fee sheet fires no events of its own, but it calls `Header::setupHeader()`, which fires
`ScriptFilterEvent`. The fee sheet normally opens through `interface/patient_file/encounter/load_form.php`
(new) or `view_form.php` (existing) with `formname=fee_sheet`; its own form posts go to
`interface/forms/fee_sheet/new.php`. The listener adds the module JS on all three (and on the encounter
page), reading the script name from the event's context (falling back to `$_SERVER['SCRIPT_NAME']`). The
script:

- adds **Ready to bill** and **Save & mark ready** next to the fee sheet's **Save Current** button. *Save &
  mark ready* saves first, then marks, so the fingerprint is taken from the saved lines;
- shows the same state as the encounter button;
- finds the page elements with selectors kept in one place in the script. If the selectors don't match,
  it adds nothing and logs to the console. It must never break the fee sheet. The fee sheet is part of
  every supported-version check.

**Right encounter.** The panel always acts on the session encounter. The script URL carries it
(`ready-to-bill.js?encounter=N`; core appends its `&v=` cache buster after an existing `?`) and the script
sends it on every request; the endpoint answers 409 when it isn't the session's. The script is not added
when `load_form.php`/`view_form.php` is given an `?encounter=` other than the session's (core lets that
override the encounter the fee sheet edits), nor in encounter-page review mode for another encounter. The
endpoint's match check compares the encounter only, not the pid, since encounter ids are unique across
patients. The server also refuses `mark`/`clear` with a 409 while the row's state is `generating`, so a
batch run in progress can't be stomped on by the panel.

**Webroot.** `Header::createElement()` does not prefix the webroot, so module asset URLs are built at
runtime as webroot + `/interface/modules/custom_modules/<module folder>/…`; installs served under a path
such as `/openemr` load the panel too.

**Save then mark.** *Save & mark ready* adds a hidden `claimrev_mark_ready=<encounter>` field to the fee
sheet form and clicks **Save Current**, so core's `validate()` still runs; if it blocks, nothing is posted
and nothing is marked, and the field is removed again. On the reloaded `new.php` the listener adds
`mark_after_save=1` to the script URL only when the post had `bn_save_stay`, the field equals the session
encounter, and core's `$alertmsg` is empty (a checksum conflict sets it and skips the save). The script
marks on load only when that flag is present.

**Re-marking.** **Ready to bill** stays available on a *Sent* or *Forwarded* encounter behind a
confirmation, because re-marking a sent encounter resends it. It is hidden while a file is *generating*.
Buttons are disabled while a request is in flight; a refused action keeps the panel and shows the
server's message.

Both hooks are wrapped in a `Throwable` fault boundary (see the module-render-fault lesson from
v2.1.5 and v2.1.7).

## The background service

New background service `ClaimRev_Auto_Bill` (5-minute tick, `start_claimrev_auto_bill` in
`src/ClaimRev_Auto_Bill_Service.php`), registered by `table.sql` (`#IfNotRow`) and by
`ClaimRevModuleSetup::createBackGroundServices()` with the same values, and switched on/off with the module
by `ModuleManagerListener`. It is a thin wrapper around a new `AutoBillService`.

**Settings** (module globals):

- `oe_claimrev_enable_auto_bill`: on/off, default off.
- `oe_claimrev_auto_bill_interval`: minutes between runs, default 60.
- `oe_claimrev_auto_bill_unflagged_days`: days before a coded but unflagged encounter is listed on the
  dashboard, default 3.
- `oe_claimrev_automation_user`: the OpenEMR user the background run acts as, for billing log
  entries, claims history and anything core records against the current user. It's shared with Part 2,
  which defines it. If it's empty or inactive, the service doesn't run.

Auto-bill generates files. `oe_claimrev_config_auto_send_claim_files` still controls whether they are
uploaded. The dashboard's Auto-billing card warns (*Auto Send Claim Files is off — generated claims wait in
the queue*) when auto-bill is on and auto-send is off.

**Each run:**

1. Take the named DB lock `openemr.claimrev_auto_bill` (`GET_LOCK`, timeout 0). If another run holds it,
   exit. **Reap interrupted rows** straight away: holding the lock proves no run is live (MySQL frees
   `GET_LOCK` when a dead process's connection closes), so any row still `generating` was left by a run
   that died mid-generation. `ReadyToBillRepository::reapGenerating()` sets those rows to `error`,
   `attempts = 3`, reason *Claim generation was interrupted — check Billing Manager; if the claim was not
   sent, mark the encounter ready again*. This runs before the due re-check and the configuration check,
   so stuck rows are released even while the settings are broken.
   Re-check that the run is due once the lock is held (another process may have just finished one).
   Then check the configuration before touching any other row: the ClaimRev X12 partner must exist.
   Core's *Automatically SFTP Claims To X12 Partner* (`auto_sftp_claims_to_x12_partner`) is not needed
   (it was until 2.3.0, when uploads stopped using core's tracker). If the partner is missing, log a warning, send at most
   one notice a day (`mod_claimrev_automation_state` key `auto_bill_config_notice`), and stop. No other
   row changes, so nothing has to be re-flagged once the setting is fixed.
2. Select rows with `state IN ('waiting','error')` and `attempts < 3`, plus encounters that core has
   queued for a higher payer level (see Secondaries).
3. **Check each encounter** before generating. On failure, set `skipped` or `held_changed` with a
   reason and move on to the next one:
   - the fingerprint matches the current lines, otherwise `held_changed`;
   - the encounter has billable lines, and they are not already billed at this payer level;
   - a `sent` row with unbilled lines again goes out only when core queued it at a payer level above the
     highest level already sent (`sent_level_N_at`). The queued level is the latest `claims` version's
     `payer_type` when its status is 1 and the type is 1 to 3; any other `payer_type` (core writes -1 or 0
     when it re-queues without a payer) is not a queue at any level and counts as primary. At or below the
     highest sent level, someone used **Re-Open** in Billing Manager, which writes a status 1 version at the
     same payer type (or someone added charges after the claim went out). That row is skipped as *New or
     re-opened charges after the claim was sent — bill manually* instead of billing
     the same payer twice. Marking the encounter Ready again (state `waiting`) is an explicit request to
     send, so the rule applies to `sent` rows only. A Re-Open at a payer level *above* the highest sent
     (e.g. selecting secondary after only primary was sent) is not caught by this skip — it is the normal
     higher-level case above, and goes out automatically;
   - the payer at this level exists, and its `insurance_companies.x12_default_partner_id` is the
     ClaimRev partner (`oe_claimrev_x12_partner_name`);
   - the rendering provider, the billing facility, every distinct line-level rendering provider
     (`billing.provider_id`, non-zero, on non-diagnosis lines) and the supervising provider (when
     `form_encounter.supervisor_id` is set) have NPIs. With no billing facility on the encounter, the NPI
     comes from the facility core's `Claim` falls back to (`FacilityService::getPrimaryBillingLocation()`:
     highest `billing_location`, then highest id). The reason names each one: *provider*, *billing
     facility*, *line provider*, *supervising provider*;
   - the claim is professional (837P), otherwise skipped as *institutional (837I), bill manually*.
     Institutional means any `claims` version for the encounter has a saved UB04 form (`submitted_claim`)
     or any active billing line has `target = 'ub04'`.
4. Read the database clock (`SELECT NOW()`), mark the batch `generating` (reason *Claim generation in
   progress, or interrupted — check Billing Manager if this persists*; only rows still `waiting`, `error`
   or `sent`, so a Clear that raced in wins), re-select which batch rows are now `generating` and drop the
   rest, then pass the encounters to `BillingProcessor` as a single batch,
   which produces one 837 per run. Core marks the billing rows billed, updates `last_level_billed`, writes
   claims history (`claims.process_file`, where the uploader finds the file). Core's billing log is written
   (`onLogComplete`) and its messages (`bill_info`) are kept for error reasons.
5. **Verify each encounter**; never trust the return value or the absence of an exception. Core marks each
   claim billed and stamps `process_file` before it writes the batch, so a failure part-way leaves claims
   that look billed with no file. An encounter is *sent* only when all its billable lines are billed, a
   line was stamped with a file since the clock reading (`process_date >= since`, both on the MySQL
   clock), and that file exists on disk (edi directory or the partner's `x12_sftp_local_dir`). No
   tracker row is required. Then set `state = sent`, `sent_level_N_at`
   and `last_x12_filename`. See Errors for the other outcomes.
6. The module's uploader (`ClaimRev_Send`) finds the file on core's `claims` table and sends it.

Billing Manager keeps working. An encounter someone bills by hand fails the "not already billed at
this level" check and is skipped with the reason *billed manually* — unless the latest claims version is
denied (status 7), when the reason is the Re-Open hint above.

## Secondaries

`PaymentAdvicePostingService::postWithinLock` already calls `SLEOB::arSetupSecondary($pid, $encounter,
false, 0)` after a primary posts (not a reversal) when the patient has a secondary. Core picks the next
payer, sets `billing.billed = 0`, and writes a new claims version with status 1 at payer type 2. Change
that block to:

- **Generalize the level:** after level N posts (N = 1 or 2, not a reversal), queue level N + 1 when
  the patient has insurance at that level. That adds the tertiary.
- **Crossover:** the ERA shows the payer forwarded the claim, through CLP02 19, 20 or 21, or an
  NM1\*TT crossover carrier. Call `arSetupSecondary(..., 1)`. Core sets status 6 (forwarded) and no
  claim is generated. Set the flag row to `state = forwarded`.
- **Raise `last_level_billed` first:** `arSetupSecondary` queues
  `form_encounter.last_level_billed + 1`, not level N + 1 — and core only advances that column when a
  claim is actually billed (status 2), never on a crossover forward (status 6). Left alone, a
  crossover at level 1 would leave `last_level_billed` at 1, and when level 2's own ERA later posts,
  `arSetupSecondary` would re-queue level 2 again instead of level 3. Before calling
  `arSetupSecondary`, the module raises `last_level_billed` to the level that was just posted
  (`UPDATE form_encounter SET last_level_billed = ? WHERE pid = ? AND encounter = ? AND
  last_level_billed < ?`) — mirroring core's own crossover path in `sl_eob_process.php`, which sets
  `last_level_billed = $level_done` in the same spot.

**Known limit:** a tertiary queued by core after a *primary* crossover (status 6, `state =
forwarded`) is not picked up by the auto-bill run — `selectDue()` only rescans `sent` rows, not
`forwarded` ones, so a forwarded row is never re-sent even once core re-queues the next level. Bill
that tertiary manually from Billing Manager.

This lives in the posting service, so manual posting and Part 2's auto-posting both use it. The
auto-bill run picks up encounters queued for the secondary. The Ready flag and fingerprint from the
primary still apply. Core's X12 generator builds the COB loops (2320/2430) from `ar_activity`.


**Depends on Part 2:** `batchPost()` currently drops CLP02 19, 20 and 21. Until Part 2 lets them
through, crossover advices never reach this hook from batch posting. See
`2026-12-07-era-auto-post-design.md`.

## Errors

| Failure | Behavior |
|---|---|
| Run already in progress | The lock is held, so this run exits. |
| An encounter fails a check | `skipped` or `held_changed` with a reason. The rest of the batch continues. |
| Configuration problem (no ClaimRev X12 partner) | Checked before any row is touched. Warning logged, at most one notice a day, run ends. Rows keep their state. |
| An encounter still has unbilled lines after generation (core threw, or skipped it and said why in `bill_info`) | Retry the failed encounters one at a time in the same run, each verified against its own clock reading. Successful ones become `sent`. Failed ones become `error` with the exception message, or else the last few lines core reported, and `attempts + 1`. At 3 attempts the row stays `error` and is not retried until it is re-flagged. A batch of one is not retried. |
| An encounter is marked billed but no file was written for it (nothing stamped since the run started, or the file is not on disk) | `error` with *Marked billed but the claim file could not be confirmed — review in Billing Manager*, `attempts` set to 3. **Never retried**: generating again would bill it twice. |
| `BillingProcessor` throws but every encounter verifies | All `sent`. The exception is still logged. |
| Core calls `die()`, or the process is killed, mid-generation | The batch stays `generating` with *Claim generation in progress, or interrupted — check Billing Manager if this persists* until the next run takes the lock and reaps it to `error` (`attempts` = 3, *Claim generation was interrupted — check Billing Manager; if the claim was not sent, mark the encounter ready again*). Never retried automatically: core may already have billed it. Someone checks Billing Manager and, if it was not sent, re-flags (mark accepts `error` rows). |
| Upload fails | Handled by the uploader: `mod_claimrev_uploads` retries up to 5 attempts, then the X12 Tracker page's Retry (`x12_retry.php`). |
| Any unexpected `Throwable` in the service (including the checks before the lock) | Logged, the run ends, and the lock is released if this run took it. Rows keep their current state. |

**Notification:** a run that ends with new `error` or `held_changed` rows sends a single summary
through `AutomationNotifier`: a patient-less message (`addPnote`, pid 0, title *ClaimRev*,
`background_user` `claimrev-automation`) to each user in the notification-recipient setting (default
`admin`), authored by the Automation User, capped at 50 lines. It does not send one notice per claim.

## Dashboard: Auto-billing card

Counts that link to lists, all read from `mod_claimrev_ready_to_bill`, except *Not flagged*:

| State | Meaning |
|---|---|
| Waiting | Flagged. Goes out on the next run. |
| Changed since Ready | Fingerprint mismatch. Needs re-flagging. |
| Skipped | Shown with the reason: payer not routed to ClaimRev, no insurance, billed manually, claim marked denied (re-open first), new or re-opened charges after sending, missing NPI, institutional. |
| Error | Generation failed. Shows the message and attempt count. |
| Interrupted | Left in `generating` by a run that died mid-generation; the next run reaps it to *Error* with the interrupted reason. Check Billing Manager, then re-flag if it was not sent. |
| Sent (primary / secondary / tertiary) | Shows the date and file name. |
| Forwarded | Crossover. The primary payer handles the secondary. |
| Rejected | ClaimRev or the payer rejected it (from the claim status sync). Shows the reason. Re-Open it in Billing Manager, fix it, then re-flag. |
| Not flagged | Encounters with active billing lines, no flag row, not billed, and older than `oe_claimrev_auto_bill_unflagged_days`. |

The card shows only when `oe_claimrev_enable_auto_bill` is on.

## Testing

**Unit tests:**
- Fingerprint: the same hash regardless of row order, and a different hash for each field change.
- The check rules: each skip reason.
- Crossover detection from advice data.
- State transitions: mark, change, re-mark, send, error, and stopping at 3 attempts.
- Verification outcomes: not billed (retried), billed but no file (unrecoverable, never retried), sent.
- The re-open rule (sent level vs queued level) and the configuration check.

**Integration** (oe8 Docker, DEMO1 / TEST01 simulator):
1. Flag an encounter and run the service. Confirm the 837 reaches ClaimRev.
2. Edit the fee sheet. Confirm `held_changed` and that nothing is sent.
3. Re-flag and confirm it sends.
4. Post the simulated primary ERA. Confirm the secondary queues, generates with COB, and sends.
5. Use a crossover ERA. Confirm `forwarded` and that no secondary is sent.
6. Force a generation failure on one encounter in a batch. Confirm the others still send.

**Version check:** the fee-sheet button on every supported OE version.

## Known limits

- **Minimum OpenEMR 7.0.2.** Earlier versions are not supported.
- **Browser-triggered runs on 7.x / 8.0.0.x record billing under the logged-in user.** On those versions
  core's `SessionUtil` re-reads the stored session mid-billing, so the Automation User identity only
  survives in a CLI (cron) run, where the module persists it into the throwaway session. In a browser
  request it is deliberately not persisted (that would write it into the user's login). 8.1+ is
  unaffected.
- **`AccessDeniedHelper` is absent before 8.0.0.3.** On older versions a user who fails a module page's
  ACL check gets a fatal error instead of core's access-denied page: still denied (fails closed), just
  not pretty. Pre-existing, not specific to this feature.

## Still open

- **`BillingProcessor` call shape.** Confirm on 8.0.x through 8.5.x that it can be driven headless
  from a background service, with no session or request globals. If it can't, the fallback is
  calling the X12 generation task directly.
- **Billing Manager in the same second.** The one-second rule only covers the module's own calls. A person
  pressing *Generate X12* in the same second as a run would share a filename with it (core's naming, not
  ours). Rare; not handled.
- **Per-insurance generator in a background run.** `GeneratorX12Direct::completeToFile` writes and queues
  each file, then calls `CsrfUtils::collectCsrfToken()`, which used to throw when the session had no CSRF
  key (a cron-driven run). `AutomationUser::runAs()` now seeds a throwaway `csrf_private_key`
  (`random_bytes(32)`, core's own format) via `ModuleSession::runWithOverrides()` whenever the active
  session doesn't already have one, so that call succeeds instead of throwing. Confirm on oe8 with
  `gen_x12_based_on_ins_co` on (Task 23).

## Later

- **Auto-retry transient rejections.** Re-sending a claim without changing it only helps when the
  rejection was a payer or system outage, not a data problem: 277CA category E0, E1 or E2, or a
  ClaimRev system error. One automatic retry after a delay would be safe for those. Not in this
  version.
- **837I.** Revisit when a customer needs it. Decide between per-facility UB04 defaults and requiring a
  saved UB04 form before an encounter can be flagged Ready. The one customer who asked couldn't use
  OpenEMR for institutional billing anyway, because OE can't split claims. That limit is in core, not in
  this module.
