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

New background service `ClaimRev_Auto_Post`, registered by `ClaimRevModuleSetup`. It's a thin wrapper
around a new `AutoPostService`.

**Each run:**

1. Take the named DB lock `claimrev_auto_post` (`GET_LOCK`, timeout 0). If another run holds it, exit.
2. **Read one received-date day at a time.** The cursor is a date (`Y-m-d`). Call `searchPaymentInfo`
   with `isWorked = false`, `receivedDateStart = receivedDateEnd = cursor day`, 50 per page. ClaimRev
   ignores `sortField` and always sorts by payer name, then received date. It also filters by whole
   days (`StartOfDay` / `EndOfDay`). So a day is the unit of work. Read all of that day's pages, up to
   the remaining page budget (`oe_claimrev_auto_post_max_pages`), **before posting anything**. Posting
   removes advices from the unworked list, so reading and posting in the same loop would shift the
   pages and skip advices.
3. **Work the pages one at a time.** For each page, sort each advice into post or hold (below), post,
   write the exception rows, then move to the next page.
4. **Advance the cursor.** If the whole day was read and the day is before today, move the cursor to
   the next day and continue while page budget remains. Today is never passed, so it's re-read every
   run. If the budget ran out mid-day, the cursor stays and the next run re-reads that day; posted
   advices are gone from the unworked list, so it makes progress. With no cursor yet, start at today
   minus `oe_claimrev_auto_post_lookback_days`. The cursor is stored in `mod_claimrev_automation_state`.
5. **Re-check held advices by id.** Take up to 50 exception rows, oldest `last_seen_at` first, re-fetch
   each with `PaymentAdvicePage::fetchPaymentAdviceById`, and sort it again. Held advices sit behind the
   cursor, so they never block new ones. This catches advices that have cleared since they were held:
   the primary posted, so a secondary is no longer out of order; the practice added a classification to
   the list; or ClaimRev finished classifying an advice.

**Sorting each advice into post or hold.** These checks run in order, and the first one that matches
   decides:
   1. The classification is empty or `Unknown` → hold, `unclassified`.
   2. CLP02 is 22 → hold, `reversal`. CLP02 is 5 → hold, `pended`.
   3. `preview()` reports `requiresApproval`, for an out-of-order level → hold, with the approval reason.
   4. `preview()` reports it can't post: no matching encounter or claim → hold, `unmatched`, with the
      preview error.
   5. The classification is not in `oe_claimrev_auto_post_classifications` → hold,
      `classification_not_auto` (for example `Denied`).
   6. Otherwise → post.
The post group goes to `batchPost()`. Each held advice gets one exception row, written or updated (see
below). When an advice posts, its exception row is cleared.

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
- **Classification on the preview:** `preview()` also returns `eraClassification`, read from the advice,
  so the Payment Advice page can show it and sorting into post or hold has a single source.

## Exceptions

New table `mod_claimrev_era_exceptions`:

| Column | Purpose |
|---|---|
| `payment_advice_id` | Unique key |
| `pid`, `encounter` | When they can be matched |
| `reason` | `unclassified`, `reversal`, `pended`, `secondary_before_primary`, `tertiary_before_secondary`, `unmatched`, `classification_not_auto`, `post_error` |
| `detail` | Preview or error message |
| `era_classification`, `claim_status_code`, `amount` | Shown on the dashboard |
| `attempts` | For `post_error` only |
| `first_seen_at`, `last_seen_at` | |

A held advice is not marked worked, so every fetch returns it again. The row is updated, never
duplicated. The row is deleted when the advice posts (by auto-post or by hand), or when someone
dismisses it from Payment Advice. Dismissing marks the advice worked on ClaimRev, so it stops coming
back.

## Errors

| Failure | Behavior |
|---|---|
| Run already in progress | The lock is held, so this run exits. |
| `searchPaymentInfo` fails, through an API error or auth | The run ends with nothing posted. The next run retries. One notification goes out if it fails 3 runs in a row. |
| `post()` returns a failure that isn't "Already posted" | Exception row `post_error` with the message, `attempts + 1`. Retried on later runs. At 3 attempts it stays held until someone acts on it. |
| "Already posted" | Not an error. Clear any exception row. |
| Marking the advice worked on ClaimRev fails | Unchanged. It's already best-effort, and the next fetch's `isAlreadyPosted()` check skips the advice. |
| Any unexpected `Throwable` | Logged, the run ends, and the lock is released. |

**Notification:** a run that creates new exception rows sends one summary through
`ClaimRev_Notification_Service`.

## Dashboard: ERA auto-post card

Shown when `oe_claimrev_enable_auto_post` is on. It sits next to Part 1's Auto-billing card.

| Row | Source |
|---|---|
| Posted today / this week | `ar_session` rows with the `ClaimRev-` reference, created by the automation user |
| Held, grouped by reason | `mod_claimrev_era_exceptions` |
| Denials to work | Exception rows with a classification of `Denied` or `PartiallyDenied`, plus posted advices with those classifications. Links to ClaimRev's Denial Workbench. |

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
  received on one day are all held, a run re-reads only held advices for that day and never advances.
  This is unlikely. The dashboard shows the cursor date so it's visible if it happens.
