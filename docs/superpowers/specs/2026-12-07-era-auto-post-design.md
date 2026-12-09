# ERA auto-post (classification-driven, unattended)

**Status:** design agreed 2026-12-07. Part 2 of 2. Part 1 is `2026-12-07-auto-send-claims-design.md`.
Both ship in the same module version.

## Problem

Payment advices post to OpenEMR only when someone opens Payment Advice and posts them, one at a time
or with batch post. Providers want ERAs to post without anyone doing anything.

Most of the posting machinery already exists in `PaymentAdvicePostingService`:

- **No double posting:** a per-advice `GET_LOCK` plus `isAlreadyPosted()`, using the `ClaimRev-<id>`
  reference.
- **`preview()`** sets `requiresApproval` for reversals (CLP02 22), pended claims (5), and a secondary or
  tertiary arriving before the level below it.
- **`batchPost()`** posts CLP02 1–4 and defers 5 and 22.
- **Marking worked:** a successful post marks the advice worked on ClaimRev.

What's missing:

- Nothing runs it unattended.
- It decides what is a denial from CLP02 = 4 alone. That is rare: CLP02 is the payer position, and 4 is
  the uncommon explicit denial.
- `batchPost()` skips crossovers. It only posts CLP02 1–4, so 19, 20 and 21 are dropped.

## Decisions made

| Question | Decision |
|---|---|
| What decides "denied" | **ClaimRev's `eraClassification`**, not CLP02. `EraClassificationService` (ClaimProcessingSystem, `ClaimRev.Business/PayerReporting`) stamps it on every advice using the account's Denial Workbench rules, so each practice controls what counts as a denial. It arrives on `ClaimPaymentAggregation`, which is what `SearchPaymentInfo` returns. |
| What auto-posts | **A configurable list of classifications.** The default is `Paid, PartiallyPaid, PatientResponsibility, Capitation`. Denial types are opt-in. |
| What never auto-posts | Reversals, pended claims, out-of-order payer levels, advices with no matching claim, and an empty or `Unknown` classification. |
| Where denial follow-up lives | **ClaimRev's Denial Workbench.** The OE dashboard counts denials and links there. No second worklist in OE. |
| Crossovers | **Posted.** CLP02 19, 20 and 21 post as the matching level with the crossover flag, which feeds Part 1's secondary logic. |
| Who postings are recorded under | **A setting, `oe_claimrev_automation_user`**, shared with Part 1. |
| Default | **Off.** |

## Classifications

These are the values `EraClassificationService` produces with its default rules. An account's Denial
Workbench config can reorder the rules and name its own results, so the module treats the value as an
opaque string.

| Classification | Default rule (ClaimRev side) |
|---|---|
| `Denied` | CLP02 = 4 with $0 paid; or a CO adjustment with $0 paid; or $0 paid and $0 patient responsibility |
| `PartiallyDenied` | CLP02 = 4 or a CO adjustment, with some payment |
| `Pending` | OA group code |
| `PatientResponsibility` | PR group code, $0 paid by the payer |
| `PartiallyPaid` | PR group code, the payer paid some |
| `Paid` | CO contractual adjustment with payment; also the default |
| `Capitation` | a $0 encounter that was expected (BHT06 = RP) |
| `Unknown` | no payment info |

## Settings

Module globals:

- `oe_claimrev_enable_auto_post`: on/off, default off.
- `oe_claimrev_auto_post_interval`: minutes between runs, default 60.
- `oe_claimrev_auto_post_classifications`: comma-separated, default
  `Paid,PartiallyPaid,PatientResponsibility,Capitation`. Matching ignores case and trims whitespace.
  It's a text field because accounts can produce custom classification names. The settings page lists
  the standard values next to the field.
- `oe_claimrev_auto_post_max_pages`: pages of 50 read per run, default 5.
- `oe_claimrev_auto_post_lookback_days`: where the first run starts, default 30.
- `oe_claimrev_automation_user`: the OpenEMR user that automatic postings are recorded under
  (`ar_session` and `ar_activity`). It's shared with Part 1. See "Automation user" below.

**Automation user.** A dropdown of active users, built when globals load using core's array-type global
(a select). The practice picks a real person or creates a dedicated user such as *ClaimRev Auto*. If
the setting is empty, or the user is inactive or deleted, neither background service runs, and the
dashboard cards show *Automation user not set*. The run is not attributed to a fallback user.

## The background service

New background service `ClaimRev_Auto_Post` (5-minute tick, `start_claimrev_auto_post` in
`src/ClaimRev_Auto_Post_Service.php`), registered by `table.sql` (`#IfNotRow`) and by
`ClaimRevModuleSetup::createBackGroundServices()` with the same values, and switched on/off with the module
by `ModuleManagerListener`. It's a thin wrapper around a new `AutoPostService`.

**Each run:**

1. Take the named DB lock `openemr.claimrev_auto_post` (`GET_LOCK`, timeout 0). If another run holds it, exit.
2. **Read one received-date day at a time.** The cursor is a date (`Y-m-d`). Call `searchPaymentInfo`
   with `isWorked = false`, `receivedDateStart = receivedDateEnd = cursor day`, 50 per page. ClaimRev
   ignores `sortField` and always sorts by payer name, then received date. It also filters by whole
   days (`StartOfDay` / `EndOfDay`). So a day is the unit of work. Read all of that day's pages, up to
   the remaining page budget (`oe_claimrev_auto_post_max_pages`), **before posting anything**. Posting
   removes advices from the unworked list, so reading and posting in the same loop would shift the
   pages and skip advices.
3. **Work the pages one at a time.** For each page, sort each advice into post or hold (below), post,
   write the exception rows, then move to the next page.
4. **Advance the cursor.** A day is read in full only when the number of *unique* advices read reaches
   the response's `totalRecords`. With no total, a page shorter than 50 ends the day. All advices from
   one 835 tie on ClaimRev's sort, and Mongo's sort with `$skip` doesn't keep ties in a stable order,
   so pages can overlap or skip rows; a short last page with fewer unique advices than the total is
   therefore *not* complete. If the whole day was read and the day is **before yesterday**, move the
   cursor to the next day; keep reading days, through today, while page budget remains. The cursor
   never passes yesterday, so today and yesterday are re-read every run: ClaimRev filters by UTC day
   and ends a day at 23:59:59, so an advice received late in the local day can land on a day already
   read. If the day was not read in full (budget ran out, a short page under the total, a page of only
   repeats), the cursor stays and the next run re-reads that day; posted advices are gone from the
   unworked list, so it makes progress. With no cursor yet, start at today minus
   `oe_claimrev_auto_post_lookback_days`. The cursor is stored in `mod_claimrev_automation_state`.
5. **Re-check held advices by id.** Take up to 50 exception rows, oldest `last_seen_at` first, re-fetch
   each with `PaymentAdvicePage::fetchPaymentAdviceById` (with `receivedDateStart = 2000-01-01`:
   without a start date ClaimRev searches only from about 90 days back, the first of that month), and
   sort it again. Held advices sit behind the cursor, so they never block new ones. This catches
   advices that have cleared since they were held: the primary posted, so a secondary is no longer out
   of order; the practice added a classification to the list; or ClaimRev finished classifying an
   advice. Only an advice that comes back `isWorked` has its row cleared. One ClaimRev doesn't return
   is left held (logged once per run) and its `last_seen_at` is touched so it doesn't hold a recheck
   slot ahead of every other row.

**Sorting each advice into post or hold.** These checks run in order, and the first one that matches
   decides:
   1. `preview()` reports `alreadyPosted` → **clear**: delete any exception row and don't send it to
      `batchPost()`. OpenEMR already has it, so nothing that would hold it matters.
   2. The classification is empty or `Unknown` → hold, `unclassified`.
   3. CLP02 is 22 → hold, `reversal`. CLP02 is 5 → hold, `pended`.
   4. CLP02 is not one `batchPost()` posts (`isBatchPostable()`: 1–4, 19–21) → hold,
      `unsupported_status`, detail `CLP02 <code>` (or `CLP02 (none)`).
   5. `preview()` reports `requiresApproval`, for an out-of-order level → hold, with the approval reason.
   6. `preview()` reports it can't post: no matching encounter or claim → hold, `unmatched`, with the
      preview error.
   7. The classification is not in `oe_claimrev_auto_post_classifications` → hold,
      `classification_not_auto` (for example `Denied`).
   8. Otherwise → post.
The post group goes to `batchPost()`. Each held advice gets one exception row, written or updated (see
below). When an advice posts, its exception row is cleared. A `batchPost()` result whose message starts
with `Skipped` is recorded as an `unsupported_status` hold, not a `post_error`.

**Test Mode.** When the module's Test Mode (`oe_claimrev_enable_test_mode`) is on, the run passes
`skipMarkWorked = true` to `batchPost()`, exactly as the manual post endpoint does: advices post in
OpenEMR but stay unworked in ClaimRev.

`batchPost()` stays the only posting path, so manual batch post and auto-post can't drift apart. The
Part 1 secondary hook lives inside `post()` and fires from either path.

## Changes to `PaymentAdvicePostingService`

- **Crossovers:** `batchPost()` accepts CLP02 19, 20 and 21. They post as level 1, 2 and 3. After
  posting, the crossover flag goes to Part 1's `arSetupSecondary(..., 1)` call. `preview()`'s
  out-of-order check already covers 20 and 21.
- **Manual Payment Advice UI:** `public/payment_advice.php`'s Post controls (the row checkbox's
  `$isPostable` and the "Post All" button's JS filter) now also include 19, 20 and 21, kept in sync
  with `isBatchPostable()`. Before this they silently dropped crossovers from the manual posting
  screen even though `batchPost()` could already post them.
- **Classification on the preview:** the classification is read from the advice (`eraClassification`, top
  level of `ClaimPaymentAggregation`); `PaymentAdvicePage::normalizeAdvice()` already passes it to the
  Payment Advice page, so `preview()` is unchanged.

## Exceptions

New table `mod_claimrev_era_exceptions`:

| Column | Purpose |
|---|---|
| `payment_advice_id` | Unique key |
| `pid`, `encounter` | When they can be matched |
| `reason` | `unclassified`, `reversal`, `pended`, `unsupported_status`, `secondary_before_primary`, `tertiary_before_secondary`, `unmatched`, `classification_not_auto`, `post_error` |
| `detail` | Preview or error message |
| `era_classification`, `claim_status_code`, `amount` | Shown on the dashboard |
| `attempts` | For `post_error` only |
| `first_seen_at`, `last_seen_at` | |

A held advice is not marked worked, so every fetch returns it again. The row is updated, never
duplicated. The row is deleted when the advice posts (by auto-post or by hand: `post()` clears it after
a success or an "Already posted" result, ignoring a missing table before the upgrade), when the run
finds it already posted, or when someone dismisses it from the automation list (dashboard → held ERAs).
Dismissing marks the advice worked on ClaimRev, so it stops coming back. The manual post endpoint also
re-fetches by id with `receivedDateStart = 2000-01-01`, so advices older than ClaimRev's ~90-day default
can be posted.

## Errors

| Failure | Behavior |
|---|---|
| Run already in progress | The lock is held, so this run exits. |
| `searchPaymentInfo` fails, through an API error or auth | The run ends with nothing posted. The next run retries. One notification goes out if it fails 3 runs in a row. |
| `post()` returns a failure that isn't "Already posted" | Exception row `post_error` with the message, `attempts + 1`. Retried on later runs. At 3 attempts it stays held until someone acts on it. |
| "Already posted" | Not an error. Clear any exception row. |
| Marking the advice worked on ClaimRev fails | Unchanged. It's already best-effort, and the next fetch's `isAlreadyPosted()` check skips the advice. |
| Any unexpected `Throwable` (including the checks before the lock) | Logged, the run ends, and the lock is released if this run took it. New holds recorded before it are still sent in the summary. |

**Notification:** a run that creates new exception rows sends one summary through
`AutomationNotifier` (a patient-less `addPnote` message, title *ClaimRev*, `background_user`
`claimrev-automation`, to each user in the notification-recipient setting, authored by the Automation
User), capped at 50 lines plus "…and N more". Post errors out of retries are
not added to the run's `held` total each time their day is re-read.

## Dashboard: ERA auto-post card

Shown when `oe_claimrev_enable_auto_post` is on. It sits next to Part 1's Auto-billing card.

| Row | Source |
|---|---|
| Posted today / this week | `ar_session` rows with the `ClaimRev-` reference, created by the automation user |
| Held, grouped by reason | `mod_claimrev_era_exceptions` |
| Denials to work | Held exception rows with a classification of `Denied` or `PartiallyDenied` only. The link opens ClaimRev's Denial Workbench (`<portal>/denialworkbench`), which lists all denials — a denial that already posted is worked there, not counted or listed on this card. |

## Testing

**Unit tests:**
- Sorting into post or hold for every check in "Sorting each advice into post or hold", in order.
- Parsing the classification list: case, whitespace, empty values.
- Crossover CLP02 19, 20 and 21 map to levels 1–3 and set the crossover flag.
- Exception rows are updated on repeat sightings and deleted when an advice posts or is dismissed.

**Integration** (oe8 Docker, DEMO1 / TEST01 simulator):
1. A paid advice auto-posts and is marked worked.
2. A denied advice is held when `Denied` isn't on the list, and posts once it's added.
3. A reversal is held.
4. An unmatched advice is held.
5. A crossover advice (19) posts as the primary, is forwarded, and no secondary is sent (with Part 1).
6. A primary paid advice queues the secondary, and Part 1 sends it.
7. Manual Payment Advice posting still works and clears the exception row.

## Still open

- **One day with more held advices than the page budget.** If more than `max_pages × 50` advices
  received on one past day are all held, the cursor stops on that day and auto-post posts nothing
  newer until someone works those holds or raises `oe_claimrev_auto_post_max_pages`. This is unlikely.
  The dashboard shows the cursor date so it's visible if it happens.

## Server-side follow-ups (ClaimRev API)

Found while reviewing auto-post against ClaimProcessingSystem. The module works around both; fixing
them server-side makes paging exact.

**Status:** fixed in ClaimRev PBI #1961 (PR 674, merged to master as `8ffb17c08`, 2026-12-09); live
once that build is deployed to production. The same PBI stopped the duplicate-file check from treating
its own lookup errors as duplicates. None of it changes the module's contract, and the module's
safeguards (day completeness, re-reading yesterday) stay in place regardless.

- **Stable sort.** `SearchClaimPaymentsInfos` sorts only by `{PayerName, ReceivedDate}`. Every advice
  from one 835 ties, and Mongo's top-k sort with `$skip` doesn't guarantee a stable order for ties, so
  pages can overlap or omit rows. Add `_id` as a final sort key.
- **End of day.** `EndOfDay` is 23:59:59, which drops anything in the last second of the day. It should
  be `Date.AddDays(1).AddTicks(-1)`.
