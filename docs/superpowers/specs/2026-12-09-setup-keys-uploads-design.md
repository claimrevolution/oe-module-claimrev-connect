# Easier setup: per-environment keys, setup checklist, uploads without core's SFTP queue

**Status:** design agreed 2026-12-09. Ships in 2.3.0 (`release/2.3.0`). Three parts, built in this
order: (1) uploads, (2) per-environment keys, (3) setup checklist. The checklist reports on the
other two.

---

## Part 1: Uploads without core's tracker or the SFTP mock

### Problem

- Core only records a new claim file in `x12_remote_tracker` when the core global
  `auto_sftp_claims_to_x12_partner` is on. Saving Globals also switches core's `X12_SFTP`
  background service to match that global (`interface/super/edit_globals.php:145-146`).
- With the global on, core's `X12_SFTP` and our `ClaimRev_Send` both work the same `waiting` rows.
  Core's service tries to SFTP to the ClaimRev partner, which has no SFTP login, and marks the row
  `parameter-error` / `login-error`. Our sender only reads `waiting` rows, so the claim never went
  out. Core never changes, moves or deletes the file (`X12RemoteTracker::sftpSendWaitingFiles`
  only reads it).
- The current workaround rewrites core's `X12_SFTP` row to point at `SFTP_Mock_Service.php` (an
  empty function). That edits core data and breaks if core or an admin resets it.

### Decisions

| Question | Decision |
|---|---|
| Where the list of files to upload comes from | **Core's `claims` table**: batch filenames (`claims.process_file`) on claims billed to the ClaimRev X12 partner. Not `x12_remote_tracker`. |
| Where upload state lives | New module table `mod_claimrev_uploads`. |
| Core's `auto_sftp_claims_to_x12_partner` | **Optional.** Works on or off. |
| `SFTP_Mock_Service.php` and the X12_SFTP `require_once` edit | **Removed.** On upgrade, core's `X12_SFTP` row is pointed back at `/library/billing_sftp_service.php` if the module had changed it. |
| Core's tracker rows | Kept accurate. After we upload a file, any core tracker row for it is set to `success` (or to our error). |

### Table `mod_claimrev_uploads`

| Column | Purpose |
|---|---|
| `id` | PK |
| `x12_filename` | Unique key |
| `status` | `waiting`, `in-progress`, `success`, `claim-file-error`, `upload-error`, `login-error` (the same names `ClaimUpload` uses today) |
| `messages` | Last error text |
| `attempts` | Upload attempts |
| `first_seen_at`, `updated_at`, `uploaded_at` | Timestamps |

### Each `ClaimRev_Send` run (`ClaimUpload::sendWaitingFiles`)

1. **Discover.** Insert a `waiting` row (`INSERT IGNORE`) for each distinct non-empty
   `claims.process_file` where `claims.x12_partner_id` is the ClaimRev partner, `claims.status = 2`
   (billed), and `claims.process_time` is within the last 30 days, and no `mod_claimrev_uploads` row
   exists yet. The 30-day bound keeps the query cheap and stops old history being re-sent.
2. **Upload.** For each `waiting` row, oldest first, find the file in the partner's
   `x12_sftp_local_dir`, then `OE_SITE_DIR/documents/edi/` (the same lookup as today). Then follow
   today's state flow:
   - `in-progress`
   - upload with `ClaimRevApi::uploadClaimFile`
   - `success` with `uploaded_at`, or `upload-error`, or `claim-file-error` when the file can't be read
   - `login-error` for every waiting row when authentication fails
3. **Mirror to core's tracker.** If `x12_remote_tracker` has a row with that `x12_filename`, set
   its status and messages to ours. This is guarded: a failure here is logged and never fails the
   upload.
4. **Retry.** `upload-error` and `login-error` rows go back to `waiting` on the next run, up to 5
   attempts. After that they stay in error until a person retries them.
5. Version-check gating stays as today, and so does the `oe_claimrev_config_auto_send_claim_files`
   switch (`Billing_Claimrev_Service.php`).

### Upgrade (one-time, idempotent, in `ClaimRevModuleSetup::runMigrations` after table.sql)

- Seed `mod_claimrev_uploads` from `x12_remote_tracker` rows for the ClaimRev partner:
  - `success` rows become `success`, so they are never re-sent.
  - `waiting` / `in-progress` rows become `waiting`.
  - Error rows (`parameter-error`, `login-error`, `upload-error`, `claim-file-error`, `chdir-error`)
    become `waiting` **only** if they are under 7 days old. Those are the ones the race broke.
    Older error rows become `upload-error` with attempts = 5, so they show on the tracker page for
    a person to retry.
- Point core's `X12_SFTP` row back at `/library/billing_sftp_service.php` if it currently points at
  the module's mock.
- Delete `src/SFTP_Mock_Service.php` only after the row is pointed back. If the row still points
  there, core's runner would `require_once` a missing file.

### Other code that used the tracker

- `src/X12TrackerPage.php` and `public/x12Tracker.php`: list `mod_claimrev_uploads`.
- `public/x12_retry.php`: resets a `mod_claimrev_uploads` row to `waiting` with `attempts = 0`.
- `src/AutoBillFacts::generatedFile`: drops the tracker-row requirement. A claim counts as
  generated when its file exists.
- `src/AutoBillService::configProblem`: no longer requires `auto_sftp_claims_to_x12_partner`. A
  missing ClaimRev partner is still a config problem.
- `ClaimRevModuleSetup`: remove `deactivateSftpService`, `reactivateSftpService` and
  `couldSftpServiceCauseIssues`. `ensureCoreSftpEnabled` stops turning the global on and
  activating `X12_SFTP`. Remove the Setup page's "SFTP Background Service" card. Update
  `ModuleManagerListener` if it calls any of these.
- `CoreClaimGenerator`: unchanged.

### Side effect

With core's SFTP global off, Billing Manager's "Generate X12" offers the batch file as a browser
download (core's normal behavior for non-SFTP partners). This is harmless and goes in the release
notes.

### As built (2.3.0)

Where the build adds to or differs from the design above:

- **Mock file kept for one release.** `src/SFTP_Mock_Service.php` stays as a no-op (marked "remove in
  2.4"), because a site can deploy the new files before the upgrade repoints `X12_SFTP`. Removing the
  module (`ModuleManagerListener::unregister`) also repoints the row.
- **The send run prepares its own table.** If `mod_claimrev_uploads` is missing, `ClaimRev_Send` runs
  `runMigrations()` itself, and it retries the seed until it has run. Discovery waits for the seed
  (`AutomationState` key `uploads_seeded`), and the seed waits for the ClaimRev partner to be found, so
  history is never re-sent because the partner name was wrong for a while.
- **Untracked files at upgrade are parked, not sent.** Files billed in the last 30 days with no tracker row
  (core's SFTP global was off, so the module never sent them; they may have been uploaded by hand) are
  seeded as `upload-error` with attempts = 5 and a message saying why. A person retries them.
- **Sign-in failures don't use up attempts.** `attempts` counts upload attempts only. `login-error` rows go
  back to `waiting` every run until sign-in works.
- **File not written yet.** Core marks claims billed before it writes the batch, so a missing or
  incomplete file stays `waiting` (with a note) for 60 minutes before it becomes `claim-file-error`.
  Complete means the file ends with an `IEA*<n>*<9 digits>` segment (optionally followed by `~` and
  whitespace) **and** has as many `ISA*` as `IEA*` segment starts. An incomplete copy in the partner's
  local directory does not stop the edi directory being tried.
- The mirror to `x12_remote_tracker` is limited to rows for the ClaimRev partner.
- Discovery reads only `claims.status = 2` (billed). A status 7 (denied) row stores the denial reason in
  `process_file`, not a batch filename.

#### Review fixes: duplicate-safety

**The ClaimRev fact the design rests on** (confirmed with the ClaimProcessingSystem code, 2026-12-09).
`POST /api/InputFile/v1` is asynchronous: it stores the file, queues it for processing and answers
`{isError: false, "Edi Files uploaded"}`, so the reply only means "received", never "processed". The only
`isError` replies are "did not start with ISA" and "Error uploading files"; a 403 means the account can't
send files. Processing later checks the content hash (`ClaimRev.Business/Inbound/FileHandlingLogic.cs`,
around line 1270) and marks an identical file as an error, "Duplicate file found", without processing it.
That check is permanent and global: byte-identical content seen before, from any account, is a duplicate.

So re-sending an **identical** file is harmless: it still gets a success reply, and if the first copy
landed, the re-send is dropped. Every automatic retry below relies on that. A file whose **content
changed** (core appended a second batch under the same name) is not deduplicated, so it is never re-sent
automatically.

One limit: re-sending can't recover a file ClaimRev received but failed to process ("Error Parsing
File"). The re-send is dropped as a duplicate. That file has to be reprocessed on the ClaimRev side
(`InputFile/v1/ProcessFile`), not retried from OpenEMR.

- **One send run at a time.** `ClaimUpload::run()` takes the MySQL named lock `openemr.claimrev_send`
  (`NamedLock`, `GET_LOCK(…, 0)`), returns at once if another run holds it, and releases it in `finally`.
- **Atomic row claim.** Each row is claimed with `UPDATE … SET status = 'in-progress', claim_token = ?,
  attempts = attempts + 1, updated_at = NOW() WHERE id = ? AND status = 'waiting'`, then read back; the
  file is uploaded only when the row is `in-progress` with this run's random token. Affected-row counts
  are not used: `QueryUtils::affectedRows()` exists only from OpenEMR 8.4. At most 25 files per run.
- **New columns** `claim_token`, `uploaded_bytes`, `uploaded_sha256`: in table.sql's `CREATE` for new
  installs. `runMigrations()` has no add-column directive (`#IfNotRow`, `#IfNotTable`,
  `#IfNotColumnType` only), so `ClaimUploadMigration::ensureColumns()` adds missing ones after an
  `information_schema.columns` check, on Run Upgrade and at the start of every send run.
- **Interrupted runs.** Under the lock, rows `in-progress` with `updated_at` older than 15 minutes go back
  to `waiting` ("Previous upload attempt was interrupted"), or to `upload-error` when they have no
  attempts left, so a run that crashes on one file can't loop forever.
- **Retry with backoff.** `upload-error` rows go back to `waiting` only once
  `TIMESTAMPDIFF(MINUTE, updated_at, NOW()) >= 5 * 2^(attempts - 1)` (5, 10, 20, 40 minutes), up to 5
  attempts. `login-error` rows still go back every run and don't count attempts. A failure where ClaimRev
  may have received the file (an unreadable reply after HTTP 200, a 5xx, a transport error, anything
  unexpected) is recorded as "Upload may have reached ClaimRev; resending is safe (ClaimRev ignores
  identical files)", with the detail, and takes the same retry path. Only a definite answer (an
  `isError` reply, or a 4xx) reads "Could not upload file: …".
- **Retry button guard.** `x12_retry.php` reads the row first and refuses `success` ("already sent"),
  `in-progress` and `waiting`; `resetForRetry` is itself guarded to `upload-error`, `login-error`,
  `claim-file-error` and `changed-after-upload`.
- **Appended batches.** Each success stores `uploaded_bytes` and `uploaded_sha256` of exactly what was
  sent. Every run checks `success` rows uploaded in the last 24 hours (rows seeded from core's tracker
  have no hash and are skipped): if the file on disk no longer matches (size first, then hash), the row
  becomes `changed-after-upload` with a message that Retry sends the whole file, ClaimRev processes it
  as new, and claims already sent may be submitted twice. It is never sent automatically; the X12
  Tracker page shows Retry for it with that warning in the confirm prompt. A missing file is not a
  change.
- **Discovery window and cost.** `AutomationState` `uploads_last_discovery` (database clock) is a
  high-water mark: the window is `process_time >= LEAST(NOW() - INTERVAL 30 DAY, last_discovery -
  INTERVAL 1 DAY)`, so after a long outage it widens to cover the gap; the first run after the seed
  uses 30 days. The mark never advances when the ClaimRev partner isn't found. The scan of core's
  unindexed `claims` table now runs at most every 5 minutes, unless `uploads_discover_now` is set:
  `AutoBillService` calls `ClaimUpload::requestDiscovery()` after it generates a file, so auto-billed
  claims still go out on the next run. Waiting rows are uploaded every minute regardless.
- **Seed bound.** Tracker `waiting` / `in-progress` rows become `waiting` only when under 7 days old,
  the same bound as error rows. Older ones are parked as `upload-error` with attempts = 5 ("Queued
  before the 2.3.0 upgrade and older than 7 days — retry if it was never sent"), so a large backlog is
  never bulk-sent.
- **Repoint only when safe.** The upgrade points `X12_SFTP` back at core's file only when the ClaimRev
  partner's `x12_sftp_host` and `x12_sftp_login` are both empty; otherwise core's real service would
  also SFTP every file to ClaimRev. First it sets the partner's `waiting` tracker rows to `in-progress`
  so core's service never picks them up (the seed still treats them as unsent). When blocked (SFTP
  credentials, or the partner isn't found) the no-op mock stays in place, a warning is logged, and
  `AutomationState` `uploads_repoint_blocked` holds the reason (`''` once repointed) for the Part 3
  checklist. It is retried on the next Run Upgrade. Removing the module repoints unconditionally
  (`restoreCoreSftpService`).
- **Core tracker rows on discovery.** After discovery inserts rows, core's `waiting` tracker rows for the
  partner whose file is now `waiting` in `mod_claimrev_uploads` are set to `in-progress` (guarded: a
  failure is logged, never fails discovery).

#### Review fixes: follow-up (release/2.3.0)

- **Named locks are scoped per database.** MySQL's `GET_LOCK`/`RELEASE_LOCK` namespace is server-wide,
  not per-database, so two sites sharing a MySQL server would otherwise contend for the exact same lock
  name and silently block each other's run. `NamedLock::acquire`/`release` now wrap every name in
  `CONCAT('claimrev.', SHA1(CONCAT(DATABASE(), '/', ?)))` (49 characters, under MySQL's 64-character
  limit), so a name is automatically scoped to the connection's current database. `acquire()` also takes
  an optional wait-timeout (seconds; default 0, try-once) and logs a warning when `GET_LOCK` returns
  `NULL` (an error) rather than `0` (busy) — those are different conditions worth distinguishing in the
  log. `PaymentAdvicePostingService::post()`'s per-advice lock (`claimrev_post_<paymentAdviceId>`) now
  goes through the same `NamedLock` helper instead of its own inline `GET_LOCK(…, 5)` /
  `RELEASE_LOCK(…)`, so it is scoped the same way.
- **Retry does not send changed content.** Each claim attempt (first try or retry) records the sha256 and
  size of the bytes it is about to send in new columns `attempt_bytes` / `attempt_sha256`, at claim time
  (same `UPDATE` that sets `status = 'in-progress'`). Before a retry sends, the current file is compared
  against the *previous* attempt's recorded hash; if it differs (core appended to the file between
  attempts), the row is marked `changed-after-upload` with the same message the success-path check uses,
  instead of being sent — sending the whole file now could resubmit claims already sent under the
  appended content.
- **Cheaper change-check.** `uploaded_mtime` (filesystem mtime at the time of upload) is now recorded
  alongside `uploaded_bytes`/`uploaded_sha256`. `flagChangedFiles()` compares size first (a mismatch is
  always a change, no hash needed), then mtime: when both size and mtime still match what was recorded,
  the file is assumed unchanged without reading it at all. The file is actually hashed only when the size
  matches but the mtime does not — core only appends when two claims land on the same batch filename in
  the same second, which always changes the mtime, so this is rare. The changed-file check now runs on
  the same 5-minute cadence as discovery (previously every run), and its window is 2 hours, not 24 —
  long enough to catch a same-second append, not long enough to re-hash a day of old files for nothing.
- **Discovery and the changed-file check are fault-isolated.** `ClaimUploadMigration::prepare()`'s column
  check and `ClaimUpload`'s discovery step are each wrapped in their own try/catch that logs a warning and
  continues, separately from the changed-file check's own try/catch. A failure in any one of the three
  does not stop the other two, and none of them stop already-queued waiting rows from uploading.
- **Discovery window capped at 90 days.** The high-water-mark widening (for a long `ClaimRev_Send`
  outage) is still `LEAST(NOW() - INTERVAL 90 DAY, last_discovery - INTERVAL 1 DAY)` — raised from 30 to
  90 — so a very long outage still doesn't scan a full year of `claims`. Within that window, a file whose
  claim's `process_time` is more than 7 days old when first discovered is inserted parked
  (`upload-error`, attempts = 5, "Found more than 7 days after it was billed — retry if it was never
  sent") instead of `waiting`, the same bound the upgrade seed already uses — the wider window exists to
  not miss a file after an outage, not to bulk auto-send an old backlog without a person looking first.
- **`ensureColumns()` survives a concurrent ALTER.** Two PHP workers can both see a column missing and
  both `ALTER TABLE … ADD COLUMN` at once; MySQL lets one through and fails the other with error 1060
  ("Duplicate column name"). That failure is now swallowed (it means the column exists, not that the
  check failed), and the present-columns set is re-queried from `information_schema` before continuing
  the loop, so a worker that lost one race doesn't also retry, and fail, on a column the other worker
  already won.
- **More transitions mirror to core's tracker.** The `changed-after-upload` transition
  (`flagChangedFiles`) and the stuck-row → `upload-error` transition (`resetInterrupted`, once a row is
  out of attempts) now call the same guarded `mirrorToCoreTracker` helper every other status change uses,
  so core's `x12_remote_tracker` / Billing Manager view doesn't fall out of step with these two paths.

---

## Part 2: One ZITADEL key per environment

### Decisions

| Question | Decision |
|---|---|
| Keys stored | **One per environment**: `P` (Production), `S` (Staging), `D` (Custom). |
| Which key is used | The one for the active environment. The active environment is still the `oe_claimrev_config_environment` global. |
| Saving a key | The environment choice defaults to **Detect automatically**: a sign-in is tried against each built-in environment (P, S), and the key is stored where it works. The user can also pick the environment, and must for D. |
| Key that works nowhere | Not saved, with a clear message. |
| Switching | A **Use this environment** button per environment on Setup sets the global. |
| Active environment with no key | Falls back to Client ID / Secret from Globals, as today without a key, and the card says so. |

### Table `mod_claimrev_auth_keys`

| Column | Purpose |
|---|---|
| `environment` | PK: `P`, `S` or `D` |
| `zitadel_key` | Encrypted key JSON (CryptoGen, as today) |
| `zitadel_key_id`, `zitadel_user_id`, `zitadel_key_expires` | As today |
| `access_token`, `access_token_expires_at` | That environment's cached token, encrypted as today |
| `updated_at` | Timestamp |

### Migration

On first use (`ZitadelKeyStore`, lazily), if `mod_claimrev_auth_keys` is empty and
`mod_claimrev_auth` row 1 has a key, copy the key and token into the row for the current
environment global (default `P`), then clear `mod_claimrev_auth`'s key columns (as built: the old row is kept for rollback and a marker makes the copy one-time; see As built below). There is no
network call. `mod_claimrev_auth` stays in place, so older code paths don't fail.

### API

`ZitadelKeyStore` methods take an environment. Each defaults to the active environment, so existing
callers keep working: `hasKey`, `getKeyInfo`, `getKeyFile`, `saveKeyFile`, `removeKey`,
`getCachedToken`, `saveToken`. Add `listKeys(): array<env, info|null>`.
`ZitadelEnvironmentCheck::findEnvironment` is reused for detection and is changed to try every
built-in instance, including the current one. `GlobalConfig::usesZitadel()` checks for a key in the
active environment. Switching sets the global through core's globals table, the same way the module
already writes globals (check existing code; `ensureCoreSftpEnabled` does it with an `UPDATE
globals`). It also updates the in-request `$GLOBALS`.

### Setup card

A table with one row per environment:
- environment name
- key id and expiry, or "No key"
- "Active" badge
- **Use this environment**
- **Remove** (with a confirm prompt, using `attr_js`)

Under the table, a key upload form: textarea or file, an environment select (Detect automatically /
Production / Staging / Custom (D)), and Save. On save, the connection is verified as today
(`getDefaultAccount`) for that environment.

### As built (2.3.0)

Where the build adds to or differs from the design above:

- **Classes.** `ClaimRevEnvironment` holds the codes (`P`, `S`, `D`), the active environment (the
  global through `OEGlobalsBag`; anything unset or unknown counts as `P`) and `switchTo()`.
  `ZitadelKeyEnrollment` (with `ZitadelKeyEnrollmentResult`) does the save-with-detection.
  `GlobalConfig::zitadelInstanceFor($env)` gives any environment's ZITADEL authority and project
  (D from its overrides) without changing the active one.
- **Switching** upserts core's `globals` row (`INSERT … (gl_name, 0, ?) ON DUPLICATE KEY UPDATE`),
  because the row exists only once someone has saved the Globals page, then sets `$GLOBALS` and
  `OEGlobalsBag::set()` (the 7.x shim has `set()` too) and clears `ZitadelKeyStore`'s per-request memo.
  Tokens are cached per environment, so switching never reuses the other environment's token.
- **Explicit environment.** A chosen environment is probed before saving. If its instance refuses the
  key, the key is **not** saved (the built-ins are then probed so the message can say where it works).
  If its instance can't be reached (network error or 5xx), the key is saved and the message says it
  wasn't checked first. Detect automatically with no instance accepting the key and at least one
  unreachable is reported as "could not be reached", not "works nowhere". D must be chosen; choosing it
  without the D ZITADEL overrides is refused with a message.
- **Detection** (`ZitadelEnvironmentCheck::detect()`) probes P then S and stops at the first that issues
  a token; `probe()` reports accepted / rejected / unreachable (network error, 5xx, 408 or 429 count as
  unreachable). Probes use `connect_timeout` 5 s and `timeout` 8 s. `findEnvironment()` no longer skips
  the current environment by default, but takes an environment to skip: when a chosen environment
  refuses a key, only the other built-in one is asked where it works. `mismatchHint()` stays for the
  Connectivity tab: when the active environment's key fails to sign in and works on the other built-in
  instance (most likely a migrated key that was on the wrong environment), it says to remove it and load
  it again with Detect automatically. It never re-probes the active environment, and returns nothing
  when the active environment is D.
- **Verification after saving.** The end-to-end check (`getDefaultAccount`, a token plus an
  authenticated API call) runs only when the key was saved for the **active** environment. A key saved
  for another environment gets only the token probe that chose or confirmed its environment, and the
  message says the module is using another environment.
- **Switch guards.** **Use this environment** shows only on rows that have a key (and never on the
  active row), with a confirm prompt naming the target environment. The handler also checks
  `ClaimRevEnvironment::switchBlocker()` before writing the global, so a hand-made POST cannot strand
  sign-in either: an environment with no key is refused unless the Client ID and Client Secret globals
  are set (the message says those credentials must belong to that environment, since they are shared by
  every environment without a key), and D is refused until its API Server URL override plus the
  overrides for its kind of sign-in are set (ZITADEL Instance URL and Project ID with a key; OAuth
  Authority URL and Scope without one). It checks configuration only, not that sign-in works.
- **Migration** runs inside `ZitadelKeyStore` on the first lookup of a request, once the new table
  exists, and only while the AutomationState marker `zitadel_keys_migrated` is absent. If the new table
  already has rows, the marker is set to `''` and the old key is left alone. Otherwise, if
  `mod_claimrev_auth` row 1 has a key, `INSERT IGNORE … SELECT` copies key and token to the active
  environment's row, the copy is read back, and only then is the marker set to that environment's code.
  If the copy fails, that request keeps signing in from the old row and the next request tries again.
  With nothing to copy, the marker is not set. Once the marker is set, nothing reads the old row again:
  removing every key later never re-imports it, and the old row's cached token is never used.
- **Old row kept for rollback.** The copy does **not** clear `mod_claimrev_auth`, so rolling the module
  back to 2.2 still signs in with the key it had. Tradeoffs: (1) when **Remove** deletes the key of the
  environment the marker names, the old row's key and token are cleared too, so a removed key cannot
  come back through a rollback; (2) replacing that environment's key (for example after rotating it)
  leaves the old row with the previous key, so a rollback signs in with that one until it is replaced
  there too; (3) a key loaded into the old row while rolled back is not imported on the next upgrade
  (the marker is already set); load it on the Setup tab instead.
- **Before Run Upgrade** (no `mod_claimrev_auth_keys`), the old row serves as the active environment's
  key for reads, token caching and Remove, and other environments have no key. Saving a key runs
  `runMigrations()` first when the new table is missing, then migrates the old key and saves into the
  new table. A request that settled on the old table and then finds the old row empty (another request
  moved or removed the key meanwhile) forgets its table choice and reads once more.
- **Environment codes** are compared after `strtoupper(trim())` in `ClaimRevEnvironment`,
  `ZitadelKeyStore` and `GlobalConfig::getEnvironment()` (and so its URL lookup); `P`, `S` and `D`
  behave exactly as before.
- **Remove** deletes the environment's row (and the old row as above). Remove only shows where there is
  a key. The Connectivity tab adds an Environment line.

---

## Part 3: Setup checklist

A **Setup checklist** card at the top of the Setup page. Each item is pass, warn or fail, with a
short explanation and a fix (link or button). Each check is built by a pure function over gathered
facts, so it can be unit tested. Gathering the facts is guarded: a failing check shows "couldn't
check", never a broken page.

| Check | Pass | Warn / fail and fix |
|---|---|---|
| Sign-in | Active environment signs in (cached result: on-demand "Test connection" button, not on every page load) | Fail: link to the keys card |
| Environment has a key | Key for active env, or Client ID/Secret set | Fail: load a key |
| ClaimRev X12 partner | Exists (`ClaimRevModuleSetup::doesPartnerExists`) | Fail: the existing Create partner form |
| Partner has no SFTP credentials | `x12_sftp_host` and `x12_sftp_login` empty on the ClaimRev partner | Warn: "Core would also SFTP files to this partner and ClaimRev would receive them twice — clear the SFTP fields". Also warn when `AutomationState` `uploads_repoint_blocked` is non-empty (show the reason; fix: clear the fields, then Run Upgrade) |
| Payers routed to ClaimRev | N active insurance companies use the ClaimRev partner as default | Warn when 0, or show "N of M" (info). Fix: link to core's insurance company admin |
| Auto Send Claim Files | On | Warn: link to Globals |
| Background services | `ClaimRev_Send`, `ClaimRev_Receive`, `ClaimRev_Elig_Send_Receive` active (plus Auto_Bill / Auto_Post when enabled) | Warn: existing reset button |
| Database up to date | All module tables exist | Fail: Run Upgrade button |
| Automation User | Set and active, when auto-bill or auto-post is on | Fail: link to Globals |
| Uploads | No `mod_claimrev_uploads` rows in error | Warn: link to the X12 tracker page |

The "Test connection" result is stored in `mod_claimrev_automation_state` with a timestamp and shown
as "last checked …".

### As built (2.3.0)

Where the build adds to or differs from the design above:

- **Classes.** `SetupChecklist` holds one pure static check per row, over a facts array and a links
  array; each returns `{key, status, title, detail, fix}` with status `pass`, `warn`, `fail`, `info` or
  `unknown`, and fix `{label, href}` (a link) or `{label, action}` (a POST button name on `setup.php`,
  CSRF-protected) or null. `SetupChecklistFacts::gather()` runs the reads, each fact in its own
  try/catch: a fact that throws is logged as a warning and left out, and every check that needs it
  shows **Couldn't check** (`unknown`). Gathering never writes and never calls ClaimRev. The page wraps
  the whole card in one more guard. Summary: "N of M checks passing", where M leaves out `info` rows.
- **Sign-in.** `SetupConnectionCheck` runs only on **Test connection** (card header button, or the row's
  fix): `ClaimRevApi::makeFromGlobals()->getDefaultAccount()`, stored as JSON `{ok, environment, at,
  message}` under AutomationState `setup_last_connection_test` (PHP clock, message on one line, at most
  300 characters). Never tested, or last tested on another environment (after switching), is `unknown`
  with the Test connection button; a failed test is `fail` with a link to the keys card.
- **Environment has a key.** Pass for a key in the active environment (`ZitadelKeyStore::hasKey()`), or
  for Client ID + Secret (`GlobalConfig::hasClientCredentials()`) when no other environment has a key.
  With Client ID + Secret and a key stored only for another environment, it warns and names it (Use this
  environment). Neither is `fail`, and names any other environment that has a key.
- **ClaimRev X12 partner** uses `ClaimRevModuleSetup::partnerId()` (> 0), the lookup behind
  `doesPartnerExists()` (the partner card below it) and `AutoBillFacts::claimRevPartnerId()` (Part 4);
  the fix links to that card (`#claimrev-partner`).
- **Partner SFTP credentials.** Fail when `uploads_repoint_blocked` is non-empty (shows the reason; fix
  links to core's X12 Partners page while the credentials are still set, else **Run Upgrade**). Warn when
  the partner (`AutoBillFacts::claimRevPartnerId()`) has an `x12_sftp_host` or `x12_sftp_login`. `info`
  when the partner isn't found. Core's `auto_sftp_claims_to_x12_partner` is optional (Part 1), so there is
  no check for it.
- **Payers routed.** Active `insurance_companies` (`inactive = 0`) whose `x12_default_partner_id` is the
  ClaimRev partner, against all active ones. Warn at 0 (or when there are no active insurance companies);
  otherwise `info` "N of M". Fix: core's insurance company list,
  `controller.php?practice_settings&insurance_company&action=list` (present on v7_0_2 and HEAD), webroot
  prefixed like every core link here (`SetupChecklist::links()`).
- **Background services.** `ClaimRev_Send`, `ClaimRev_Receive`, `ClaimRev_Elig_Send_Receive`, plus
  `ClaimRev_Auto_Bill` / `ClaimRev_Auto_Post` when their feature is on, must have a row with `active = 1`.
  Missing rows: **Set Defaults**. A row switched off: **Turn them on**, a new action
  (`ClaimRevModuleSetup::activateServices()`, ClaimRev_ names only) because Set Defaults deliberately
  keeps an admin's off toggle.
- **Database up to date.** The table list is parsed at runtime from table.sql's `CREATE TABLE` lines
  (`SetupChecklist::tablesFromSql()`), so it can't drift; columns are `ClaimUploadMigration::ADDED_COLUMNS`
  checked in `information_schema` (skipped when the uploads table itself is missing). Fail: **Run Upgrade**.
- **Automation User.** `info` when Auto-bill and ERA auto-post are both off; otherwise pass when
  `AutomationUser::resolve()` finds the user, fail with "not set" or "not an active user" and a Globals
  link.
- **Uploads.** Warn when `mod_claimrev_uploads` has rows in `upload-error`, `login-error`,
  `claim-file-error` or `changed-after-upload` (counts per status), or `waiting` rows whose
  `COALESCE(updated_at, first_seen_at)` is more than 30 minutes old on the database clock. Fix: the X12
  Tracker page. Before Run Upgrade the table is missing, so this row shows Couldn't check and the
  database row says Run Upgrade.
- The keys card and the partner card got ids (`claimrev-keys`, `claimrev-partner`) for the fix links.

---

## Part 4: Network check

### Problem

A customer loaded a ZITADEL key and OpenEMR couldn't get a token. Their server's outbound firewall
only allowed listed hosts; once ClaimRev's hosts were allowlisted it worked. The module only said the
token request failed, so support assumed something was badly broken. The module has to tell "this
server can't reach ClaimRev" apart from "it reached ClaimRev and ClaimRev rejected the key".

### Design (as built, 2.3.0)

- **`NetworkCheck`** (pure classification plus an injected Guzzle client, DNS resolver and `getenv`,
  so every path is unit tested with a `MockHandler`).
  - **Targets.** `targetsFor($config, $env, $usesKey)`: the sign-in authority the environment uses
    (ZITADEL `zitadelInstanceFor`/`getZitadelAuthority()` when it has a key, else the B2C token URL's
    host) and the API server (`getApiServer()`). `allTargets()`: both sign-in kinds and the API for
    every built-in environment (P, S), one entry per host with the environments that use it. A URL
    that isn't configured (Custom (D) without its overrides) is left out.
  - **Per host, stopping at the first failure:** (a) DNS, `gethostbynamel()` (IPv6 via
    `dns_get_record(DNS_AAAA)` when there is no A record), the addresses recorded; no address is
    `dns_failed`, and an address no public host has (0.0.0.0, 127.0.0.0/8, ::1, RFC 1918 / IPv6 ULA,
    link-local) is `dns_filtered` (a DNS filter's sinkhole; no request is made); neither applies
    behind a proxy (`HTTPS_PROXY`/`ALL_PROXY` set), where the proxy resolves names and the request is
    tried anyway. (b) One `GET` with `connect_timeout` 5, `timeout` 8,
    `http_errors` false, no redirects, to a harmless URL: the authority's
    `/.well-known/openid-configuration` (for B2C the policy's
    `.../v2.0/.well-known/openid-configuration`, never the token endpoint), the API's base URL. No key,
    secret, token or Authorization header is ever sent. A sign-in host is `reachable` only when it
    serves its own discovery document; the API host on any HTTP answer except a denial or a block
    page (see "Review fixes" below for `intercepted`). The status code is recorded either way.
  - **Classification** of a transport failure by cURL errno from `getHandlerContext()['errno']`
    (or the `cURL error N` in the message when a handler gave no context) and its error text; the
    table is under "Review fixes" below. Without an errno, only a `ConnectException` is classified
    from its text.
  - **Result** per host: host, port, purpose (`zitadel`/`b2c`/`api`), environments, URL, status, IPs,
    HTTP status, errno, error text (one line, at most 200 characters; for `intercepted` the status,
    content type and HTML title), and for `blocked` a `reason` code. `describe()` rebuilds the
    plain-English message and fix from those facts, e.g. "This server can't connect to
    auth.claimrev.com on port 443 (connection timed out). Its outbound firewall is probably blocking
    it." / "Allow outbound HTTPS (443) from this server to the hosts listed below. Allowlist by
    hostname; the IP addresses can change."
  - **`diagnosis(results)`**: one paragraph for an error message: a sentence per unreachable host
    ("Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall."), then each
    distinct fix once (the blocked fix names the hosts); or, when every host answered, "This server
    reached …, so the network is not blocking ClaimRev; the problem is in the request itself (the key
    or the Client ID / Secret) or on ClaimRev's side."
  - **Known failures.** `run(..., $knownFailures)` reuses exceptions from requests that just failed:
    a target whose host a failure's request was for is not asked again (a transport failure is
    classified as is; an HTTP error response means reachable unless it is a denial or block page). So a blocked host costs one timeout,
    not two, while a person waits. `checkEnvironmentAfter()` and `diagnoseFailure()` wrap this for a
    failed sign-in or API call; `diagnoseFailure()` only runs for failures the network could explain
    (`worthChecking()`: `ClaimRevAuthenticationException`, `ClaimRevApiException` or a Guzzle exception
    in the chain, not missing settings or a bad key file), stores the run, and never throws.
  - **Proxy.** `HTTPS_PROXY`, `HTTP_PROXY`, `ALL_PROXY`, `NO_PROXY` and their lowercase forms as PHP
    sees them (`$_SERVER` first, then `getenv`, as Guzzle reads them), everything up to the last `@`
    masked to `***@` (so a password with an unencoded `/` or `@` never shows); a lowercase variable
    with its uppercase twin's value (Windows `getenv` is case-insensitive) is listed once. Under a
    web SAPI `HTTP_PROXY`/`http_proxy` are not read at all: a request's `Proxy:` header arrives as
    `HTTP_PROXY` (httpoxy), Guzzle ignores it there, and it never applies to HTTPS.
  - **Stored** as JSON `{scope, at, results, proxy}` under AutomationState `setup_last_network_check`
    (scope is the environment code or `all`). Messages aren't stored. `mod_claimrev_automation_state.value`
    is widened from `VARCHAR(255)` to `TEXT` by table.sql (`#IfNotColumnType ... TEXT`), which the
    existing 300-character connection-test message also needed.
- **Key save.** `ZitadelEnvironmentCheck::probe()` keeps its transport failures (`failures()`).
  `ZitadelKeyEnrollment` takes an optional `NetworkCheck`; for `UNREACHABLE` (Detect found no instance
  it could reach; only the unreachable environments' ZITADEL hosts are checked) and
  `SAVED_UNVERIFIED` (the chosen instance didn't answer, e.g. a 503, which the check then shows as
  reachable) the result carries `network`, the diagnosis. Accepted and rejected keys run no check.
  The setup.php save handler appends it to the message, and when the post-save
  `getDefaultAccount()` fails it runs `diagnoseFailure()` for the active environment.
- **Test connection.** `SetupConnectionCheck::run()` takes a diagnose callback, called only on
  failure (one that throws is ignored), and stores its text as `network` (older stored results read
  as ''). setup.php passes `diagnoseFailure()` for the active environment and how it signs in.
- **Setup checklist: Network** (second row). From the stored run, judged on the hosts the active
  environment uses (`resultsFor()`), so an all-environments run counts: pass when all reachable
  (lists the hosts and the proxy), fail with `diagnosis()` plus the reachable hosts, unknown when never
  run or the last run didn't cover the active environment. Its fix, and a card-header button, is
  **Check network** (POST `checkNetwork` + CSRF), which checks the active environment's hosts and
  stores the run. Gathering the checklist still never makes a request. A failed Sign-in row also
  shows the `network` text.
- **Connectivity tab** (`public/debug-info.php`, acct/bill): a Network card with **Check network**
  (active environment) and **Check all environments** (POST + CSRF), a table per host
  (`ConnectivityInfo::networkRows()`: host, used for, environments, result badge, IPs, HTTP status,
  message and fix) and the proxy variables; with no POST it shows the last stored run. Everything is
  escaped with `text()`/`attr()`. The Client Connection card signs in on load (interactive timeouts),
  except as described under "Skipped sign-in" below.
- **README "Network requirements"**: the hosts per environment and sign-in kind from `URL_CONFIGS`,
  portal hosts are browser-only, allowlist by hostname, HTTPS inspection and proxy notes.

### Review fixes (release/2.3.0)

The customer's firewall allowlisted **by hostname**: it let the TCP connection through and reset it
once it saw the TLS SNI. The first version called that a TLS problem, and Test connection took about
100 seconds to say anything. These fixes are what it does now.

**Classification** (`classify()`, `statusFor()`; the `reason` drives the message):

| cURL errno | Error text | Status | Reason / message |
| --- | --- | --- | --- |
| 5 | | `dns_failed` | can't look up the proxy server |
| 6 | | `dns_failed` | DNS lookup failed |
| 7 | through a configured proxy and not naming the target host, or "to proxy" | `blocked` | `proxy_unreachable`: can't connect to the proxy server |
| 7 | "Network is unreachable" | `blocked` | `net_unreachable` |
| 7 | "refused" / "no route" | `blocked` | `refused` / `no_route` |
| 28 | "Operation timed out after N ms with 0 bytes received" | `blocked` | `no_response`: connected but got no response — a firewall or proxy may be holding the connection |
| 28 | other ("Connection timed out after …") | `blocked` | `timeout`: connection timed out |
| 56 | "from proxy after CONNECT" (proxy 403/407) | `blocked` | `proxy_refused`: the proxy refused this host; fix "ask your proxy administrator to allow these hosts" |
| 35 | certificate, alert, "wrong version number" | `tls_failed` | HTTPS inspection or an outdated CA bundle |
| 35, 52, 55, 56 | reset by peer, `SSL_ERROR_SYSCALL`, unexpected eof, connection was reset, failed to receive handshake, connection closed | `blocked` | `handshake_cut`: the connection was cut off during the secure handshake — typically a firewall that filters by hostname; the fix adds that a hostname filter must allow these exact (SNI) names |
| 35 (other text), 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91 | | `tls_failed` | |
| anything else (52 "Empty reply", 56 other) | | `error` | |

The no-errno fallback strips Guzzle 7's trailing ` for <url>` after cURL's `(see …)` pointer. Runs
stored before `reason` existed get one inferred from errno and text when read.

**`intercepted`** ("answered, but not by ClaimRev — a web filter or proxy may be blocking it"; fix:
ask whoever manages the web filter or proxy to allow the hosts and exempt them from HTTPS
inspection). A sign-in host (ZITADEL or B2C) is `reachable` only on HTTP 200 with a JSON body whose
`issuer` host is the target host (both real discovery documents qualify: ZITADEL's issuer is
`https://auth.claimrev.com`, B2C's `https://<tenant>.b2clogin.com/<guid>/v2.0/`); anything else,
including a redirect, is `intercepted`. The API host is `intercepted` on 403, 407 or 451, or an HTML
body (first 64 KB) with typical block-page markers (FortiGuard, Zscaler, "Web Page Blocked", …);
any other code stays `reachable` (`api.claimrev.com/` answers 401, `testapi.claimrev.com/` 301). A
known failure's response (a token POST) gets the API rule, since it isn't a discovery document. Both
fail the checklist's Network row; the Connectivity tab labels them "Intercepted" and "DNS filtered".

**Timeouts.**

- `ClaimRevApi::requestToken` no longer retries a `ConnectException` with errno 6, 7 or 28 (it fails
  the same way every time) nor a 4xx (the same refusal). TLS resets and other transport errors, 5xx
  and 429 are still retried twice with the 200/400 ms backoff, the Cloud Run wake-up case the retry
  was written for.
- `makeFromGlobals(true)` (`httpOptions(true)`) is for interactive callers: a 5-second connect timeout
  for the token request and the API client (the 60-second response timeout stays; a cold start
  delays the answer, not the connect). Used by Test connection, the key save's verification and the
  Connectivity tab. Background services keep 30 seconds.
- With the sign-in host blackholed, Test connection is now one 5-second token connect plus the
  network check's API probe (the sign-in host is not asked again), about 10 seconds, down from about
  100.

**Skipped sign-in.**

- `ZitadelKeyEnrollmentResult::$networkBlocked` is `NetworkCheck::signInBlocked()` of the
  enrollment's run, and the run is stored (`NetworkCheck::save()`), so the checklist's Network row
  reflects a key save. For `SAVED_UNVERIFIED` with the sign-in host unreachable, setup.php skips the
  post-save `getDefaultAccount()` and the second diagnosis and shows the stored diagnosis once.
  Otherwise the enrollment's own network note is not shown next to the post-save diagnosis (no
  duplicate).
- Connectivity tab: `ConnectivityInfo::signInSkipReason()` (pure). Never signs in on the Check
  network POST; skips, showing "skipped: sign-in host unreachable (see Network)", while a stored run
  under 10 minutes old (PHP clock) found the active environment's sign-in host (for how it signs in)
  not reachable; an all-environments run counts.

**Stored results before Run Upgrade.** `AutomationState::set()` checks the `value` column's
`COLUMN_TYPE` once per request (information_schema, memoized; unknown counts as fine so the write
reports the real problem) for a value over 255 characters, and throws "… Click Run Upgrade …" while
it is still `varchar`, which setup.php's save handlers already turn into their Run Upgrade message
(the Connectivity tab's Check network now says so too). New `staleColumns` fact: the Database row
fails with Run Upgrade while it is not `text`. `#IfNotColumnType` now skips a missing table or
column (nothing to alter; every table table.sql creates has the right type in its CREATE TABLE).

**Also:** `SetupConnectionCheck` says "Sign-in was refused:" only when the exception chain holds a
`RequestException` with a response, else "Sign-in failed:". `partnerId()` orders by id.
`backgroundServiceDefinitions()` includes `ClaimRev_Elig_Sweep` (table.sql's values; a test holds
every table.sql service to a definition). Checklist links to core and module pages call
`top.restoreSession()`.

### Also fixed alongside

- **Set Defaults on 7.0.2 / 8.0.x.** `BackgroundServiceRegistry` exists only from 8.1.0 (absent at
  `v7_0_2` and `v8_0_0`). `createBackGroundServices()` now uses it when `class_exists()`, else runs its
  upsert directly: `INSERT ... ON DUPLICATE KEY UPDATE` title, function, require_once,
  execute_interval, sort_order, never `active` (`name` is `background_services`' primary key on every
  version). The definitions are one list (`backgroundServiceDefinitions()`). The Set Defaults handler
  catches and shows an error.
- **One partner lookup.** `ClaimRevModuleSetup::partnerName()` (X12 Partner Name, `ClaimRev` when
  empty) and `partnerId()`; `doesPartnerExists()` and `AutoBillFacts::claimRevPartnerId()` both use
  it, so the Setup card can no longer say "no partner" (it matched the raw, possibly empty, global)
  while auto-bill found one. The checklist reads the partner id once and derives `partnerExists`
  from it.

---

## Cross-cutting

- Support OpenEMR 7.0.2–8.5. Check every core API against the `v7_0_2` tag. `querySingleRow` and
  `sqlStatementThrowException` need a binds array.
- Every new query on a new table is guarded where it runs inside core pages, so that files deployed
  before the SQL upgrade never break a page.
- CHANGELOG 2.3.0 entries for all three parts, plus upgrade notes: uploads no longer need core's
  SFTP setting, the mock is removed, the Billing Manager download appears when core's setting is
  off, and keys are now per environment with the existing key migrated.
- Tests: unit tests for discovery SQL, the upload state flow, migration seeding, the key store per
  environment and migration, detection, and every checklist check. Add steps to the integration
  checklist in plan Task 23: core SFTP global on and off both deliver exactly once; an upgrade from
  tracker-based uploads re-sends only recent broken files; switching environments signs in to the
  right one.

---

## Part 5: Run URL for sites without cron

**Status:** design agreed 2026-12-10. Ships in 2.3.0.

### Problem

OpenEMR runs background services only while a user is logged in (the browser's `background_service/$run`
poll), unless the site has a cron job. Many practices can't add cron. When everyone logs out, claims,
auto-bill and ERA auto-post stop until someone logs in again.

### Decisions

| Question | Decision |
|---|---|
| Mechanism | A **run URL**: `public/run.php`. A POST runs the ClaimRev background services that are due. Nothing else. |
| Who calls it | ClaimRev's pinger (a ClaimProcessingSystem change) for sites reachable from the internet, or any external pinger (cron-job.org and similar). |
| Default | **Off.** Turned on from Setup, which generates the secret. |
| Secret | 32 random bytes, base64url. Stored **encrypted** (CryptoGen), not hashed, because HMAC verification needs it. Shown once; **Regenerate** replaces it. |
| Auth | `X-ClaimRev-Timestamp` + `X-ClaimRev-Signature` (HMAC, below), or `Authorization: Bearer <secret>`. **Never a query-string key**: it would land in web server and proxy logs. |
| HTTPS required | **HTTPS only** (decided 2026-12-10, replacing "warn when not HTTPS"). `run.php` answers a request that didn't arrive over HTTPS with 403 and an empty body before reading any auth header. Setup refuses Turn on / Regenerate secret / Register unless the Setup page itself is served over HTTPS ("The run URL needs this site to be served over HTTPS with a trusted certificate. Set up HTTPS first, or use cron."), and the URL it shows always starts with `https://`. HTTPS is decided by `RunEndpoint::isHttps()` (see "Review fixes" below: the web server's `HTTPS` / `REQUEST_SCHEME`, or `X-Forwarded-Proto` / `X-Forwarded-Ssl` from a loopback or private peer only). |
| Registration with ClaimRev | The module calls `POST /api/OpenEmrRunner/v1/Register` `{runUrl, secret, moduleVersion, siteLabel}` with its account token. Unregister is `DELETE /api/OpenEmrRunner/v1/Register?runUrl=`, status is `GET /api/OpenEmrRunner/v1/Status?runUrl=`. These are being built server-side. Until they exist, Setup shows the URL and key for an external pinger. |

### HMAC

`signature = lowercase hex HMAC-SHA256(secret, timestamp + "\n" + "POST" + "\n" + path)`, where `path` is
the request path including any query string (`?site=…`). The timestamp is unix seconds, accepted within
±300 s. Checked with `hash_equals`.

### Endpoint behaviour (`public/run.php`)

- POST only. Runs without a login, like core's cron script (`$ignoreAuth`). Reads no patient or user
  data.
- The only inputs are the auth headers and an optional `site`, accepted only if it names an existing site
  directory.
- **Responses:** 202 accepted and running · 429 within 60 s of the last run · 403 not HTTPS (empty body), or bad or missing auth ·
  503 disabled or not set up (empty body, `X-ClaimRev-Run: disabled`) · 405 not POST. The body is empty or a single word, and errors
  go to the server log only.
- **Failed-auth throttle:** after 10 failures from one address in 10 minutes, that address's further failures are refused
  without being counted or recorded for 15 minutes. A caller with the secret is never refused.
- **Runs only `ClaimRev_*` services that are due**, through core's background-service runner where it
  exists (8.1+ `BackgroundServiceRunner`), otherwise by calling each service function under the same
  locks. Each run is bounded (25 files, 5 ERA pages), so it fits a web request. `ignore_user_abort(true)`,
  and `set_time_limit` raised to 120 s.
- Records the last call (time, source address, result) in `mod_claimrev_automation_state`.

### Setup page

A **Run URL** card:
- Enable / Disable.
- The URL (with webroot, and `?site=` on multi-site).
- The secret, shown once after generating or regenerating.
- A **Register with ClaimRev** button and its status (from the Status API).
- Last call (time and address).
- HTTPS required: when the Setup page isn't served over HTTPS, a warning, and Turn on / Regenerate / Register are refused.

### Checklist and dashboard

- New checklist row **Background services are running**:
  - pass when `ClaimRev_Send` ran within 10 minutes;
  - warn otherwise, with the fix: set up cron (the exact line for this OpenEMR version) or the run URL.
- A dashboard banner when `ClaimRev_Send` hasn't run for 30 minutes: "Claims haven't been sent since …".

### Testing

- Unit tests: the HMAC matches ClaimRev's test vector (secret `test-secret`, timestamp `1765400000`,
  path `/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php`; the expected hex
  comes from the server PR), the timestamp window, bearer auth, the rate limit, the auth throttle, site
  validation, and that only due `ClaimRev_*` services run.
- Live: a curl with a correct and a wrong signature; a pinger keeps claims flowing with everyone logged
  out.

### As built (2.3.0)

- **Files.** `public/run.php` (thin shell) over `RunEndpoint` (pure decisions; injected state, service
  runner and clock). `RunEndpointState` is the storage interface; `RunUrlStore` implements it.
  `RunUrlSignature` (secret, HMAC, bearer), `RunUrl` (URL building and ClaimRev's URL rules),
  `RunUrlServiceRunner` (due services), `RunUrlSelfCheck` (certificate self-check),
  `RunUrlRegistration` (register flow and Status fault boundary), `BackgroundRunStatus` (last
  `ClaimRev_Send` start, dashboard banner, cron line). `ClaimRevApi` gained `registerRunner()`,
  `unregisterRunner()` and `runnerStatus()`.
- **Secret and HMAC key.** 32 random bytes as base64url text without padding (43 characters). The
  HMAC key and the bearer value are that **text**, used as a raw string, not the decoded bytes; the
  stored (encrypted), shown, registered and verified forms are all the same text. Agreed test vector:
  `hash_hmac('sha256', "1765400000\nPOST\n/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php", 'test-secret')`
  = `718a90af5cece0f0bbb8888238dc812ea7e2e41c44feb0f440819db29eda1de8` (`RunUrlSignatureTest`).
  The timestamp is hashed exactly as sent (digits only, at most 12). The path is `REQUEST_URI` as the
  web server received it, or the registered run URL's path and query (see "Review fixes").
  When both signature headers and `Authorization` are present, the signature decides.
- **Storage.** `mod_claimrev_automation_state` keys `run_url_enabled`, `run_url_secret`
  (CryptoGen `encryptStandard`), `run_url_last_run` (unix seconds, the rate limit),
  `run_url_last_call` (JSON `{at, address, result}`), `run_url_registration` (JSON `{runUrl, at}`) and
  one `run_url_fail_<first 48 hex of sha256(address)>` row per failing address (JSON
  `{n, since, until}`), pruned an hour after its last change. No new table: a handful of keys, nothing
  to create before the feature works, and the existing state table is already guarded. Turn off
  deletes the secret and the registration record.
- **Order of checks in run.php.** Before OpenEMR loads (no database): HTTPS, then POST, then the query
  string (any key other than `site` is 403, so a secret in the URL is never used), then `site` (core's
  character rule, at most 64 characters, a directory under `sites/` holding `sqlconf.php`). `$_GET` is
  then replaced with just the site (`default` when absent, so core never picks a site from the Host
  header) and `$_POST` emptied; `$ignoreAuth = 1` and `$sessionAllowWrite = true`, as core's cron
  entry does. After: on/off (503), then auth, then the rate limit, then 202 and the services. Superseded
  in part by "Review fixes" below (auth before the block, 202, auth-header shape in the precheck).
- **Throttle address.** Superseded: counters are keyed on `REMOTE_ADDR` only (see "Review fixes").
  The displayed address is still `REMOTE_ADDR` plus `X-Forwarded-For` in brackets, as core's
  `collectIpAddresses()` builds `ip_string`, capped at 100 characters. The window is fixed: it starts
  at the first failure, and the 10th failure inside it blocks for 15 minutes.
- **Running services.** `RunUrlServiceRunner` selects `background_services` rows named `ClaimRev\_%`,
  active, interval > 0 and `NOW() > next_run`, keeps only names the module defines, and runs them one
  at a time in this process. On 8.1+ each goes through core's `BackgroundServiceRunner::run($name)`,
  which runs a named service inline under its lease (run-all-due is avoided: on 8.4+ it spawns a PHP
  process per service). On 7.0.2 / 8.0 it copies core's claim (`UPDATE ... SET running = 1,
  next_run = NOW() + INTERVAL ? MINUTE WHERE name = ? AND running < 1 AND NOW() > next_run`, run only
  when a row changed via `generic_sql_affected_rows()`, then `running = 0`, also from a shutdown
  handler), calling the function and file from the module's own definitions, not the row. No new
  service starts after 90 s; `set_time_limit(120)` and `ignore_user_abort(true)`.
- **Setup card.** Turn on (secret shown once in that response only, never in the session),
  Regenerate (re-registers when a registration is recorded), Turn off (unregisters, 404 ignored, then
  deletes the secret). URL = `site_addr_oath` host with the scheme forced to `https://` + webroot +
  module path + `?site=` when the site isn't `default`. Register: `RunUrl::problems()` (https, no
  user:pass@, no IP literal, no single-label / `.local` / `.internal` host), then the self-check (POST
  with no auth, verify on, connect 5 s, total 10 s; any HTTP answer passes; `NetworkCheck::classify()`
  TLS_FAILED blocks with the agreed certificate message; anything else registers anyway with a note
  that ClaimRev's status is the authority), then POST Register `{runUrl, secret, moduleVersion,
  siteLabel}` (siteLabel = the `openemr_name` global, plus the site id on multi-site). 404 shows
  "ClaimRev hasn't enabled this yet — use an external pinger with the URL and secret."; `isError` shows
  the server's message. Status is called only while the run URL is on and a registration is recorded,
  with a 5 s timeout, inside a fault boundary ("status unavailable"; 404 = not enabled yet); a paused
  registration shows `lastError` and Re-register. The card also shows the last call and
  external-pinger instructions.
- **Checklist and dashboard.** "Last ran" is `next_run - INTERVAL execute_interval MINUTE` (every
  runner sets `next_run = NOW() + interval` when it starts a service), compared with `NOW()` on the
  database clock; a start before 2018 is the seeded value, "never ran". The checklist row
  **Background services are running** (after Background services) passes within 10 minutes, else
  warns with the cron line for this OpenEMR (`bin/console background:services run --site=<site>` when
  `BackgroundServicesCommand` exists, else `library/ajax/execute_background_services.php <site>`) and
  links to the card. The dashboard banner shows at 30 minutes, fault-bounded.
- **Not done / open.** The Status call can wait on a token request when no token is cached (now at
  most once per 90 s, see "Review fixes"). ClaimRev's `OpenEmrRunner` API was not available to test
  against. (The self-check no longer counts as a failed call: it is a GET.)

#### Review fixes: security review (release/2.3.0)

- **Answer before running: 202.** Once auth and the rate limit pass, run.php answers **202 with an
  empty body** and detaches before any service starts: `fastcgi_finish_request()` (PHP-FPM), else
  `litespeed_finish_request()`, else (mod_php) `Content-Length: 0` + `Connection: close` + flush,
  with a 25 s budget for starting services instead of 90 s because the caller may still be attached.
  `ignore_user_abort(true)` keeps the run going. 202 means "accepted and running", never "ran": the
  outcome is recorded as the last call (`ran`, `ran-with-errors` when any service reports `error`,
  or `error` when the run threw) and shown on the Setup card and the checklist row. 204 and 500 are
  no longer used.
- **Disabled is distinguishable.** When the run URL is off or has no usable secret (and when the
  module itself is not enabled, so its classes don't load), run.php answers 503 with an empty body
  and `X-ClaimRev-Run: disabled`. ClaimRev pauses a registration only on a 503 carrying that header;
  a bare 503 (a proxy or maintenance page, or run.php's own "unavailable" when the database is down)
  just backs off. No other answer carries the header.
- **HTTPS behind TLS-terminating proxies.** `RunEndpoint::isHttps($server)`, used by run.php, the
  Setup gating and the self-check message: (1) `HTTPS` set and not `off`, or `REQUEST_SCHEME=https`;
  (2) otherwise, only when `REMOTE_ADDR` is loopback or private (127/8, ::1, 10/8, 172.16/12,
  192.168/16, 100.64/10, fc00::/7, fe80::/10, and IPv4-mapped forms; checked by hand, not with
  filter flags, which miss 100.64/10), the first comma-separated value of `X-Forwarded-Proto` is
  `https` (any case) or `X-Forwarded-Ssl` is `on`; (3) otherwise not HTTPS. A public peer's
  forwarded headers are its own and are ignored. Cloudflare → nginx needs nginx to forward
  `X-Forwarded-Proto`; PHP directly behind Cloudflare (public `REMOTE_ADDR`) needs `HTTPS=on`.
- **Throttle semantics.** Auth is checked before the failed-auth block. A valid signature or bearer
  always proceeds, from any address, blocked or not. The block only short-circuits failing calls:
  403, no writes, no log. Counters are keyed on `REMOTE_ADDR` only (`X-Forwarded-For` is the
  caller's to choose), so behind a proxy all callers share one counter, which costs nothing because
  the secret still works. No new counter row is written while more than 500 exist (old ones are
  pruned first).
- **Cheap pre-bootstrap rejection.** `precheck()` (no database, no OpenEMR) also refuses, with 403,
  a call that has neither both signature headers nor `Authorization: Bearer`; a timestamp that isn't
  `^\d{1,12}$` or is more than 300 s from `time()`; a signature that isn't 64 hex; a bearer token
  that isn't `^[A-Za-z0-9_-]{43}$` (base64url of 32 bytes without padding, exactly what
  `RunUrlSignature::generateSecret()` produces). Order: HTTPS, method, query, site, auth shape.
- **No audit noise.** Everything run.php writes (failed-auth counters and their prune `DELETE`, the
  last call, the last refused call, `run_url_last_run`, the last signed timestamp) and the Status
  cache use `noLog` (`AutomationState::set/delete(..., bool $noLog)`, passed to
  `QueryUtils::sqlStatementThrowException($statement, $binds, $noLog)`, the third argument on both
  7.0.2 and 8.5). Reads are SELECTs, which core's audit logger skips unless query logging is on.
  Setup's own changes (turn on, regenerate, turn off, registration) stay audited. Refused calls are
  recorded under `run_url_last_denied` (`{at, address}`); `run_url_last_call` is authorized calls
  only. The card shows both.
- **Grace window.** Turn on refuses when already on (no silent rotation). Regenerate copies the old
  encrypted secret to `run_url_prev_secret` (`{secret, until}`, `until` = now + 600 s) and either
  secret is accepted until then, then re-registers; if re-registering fails the grace secret stays
  and the error shows. Turn off deletes both.
- **Path matching.** The HMAC is accepted when it matches either `REQUEST_URI` or the path and query
  of the registered `runUrl` (both are site-controlled). ClaimRev signs `Uri.PathAndQuery` of the
  registered URL verbatim, so a proxy that rewrites the path no longer breaks signatures.
- **Monotonic timestamps.** The last accepted `X-ClaimRev-Timestamp` is stored
  (`run_url_last_signed`); a signed call must carry a strictly newer one, or it is refused and
  counted as a failure (a replay). Rate-limited signed calls still advance it. Bearer calls are
  unaffected.
- **Smaller fixes.** run.php empties `$_COOKIE` and `$_FILES` before loading OpenEMR, removes any
  `Set-Cookie` and destroys the session it was given. The self-check is a GET (precheck answers 405,
  nothing written); an empty 403 to it means PHP doesn't see HTTPS ("PHP on this server doesn't see
  requests as HTTPS …"), and registration stops. ClaimRev's Status is cached 90 s
  (`run_url_status_cache`, not when unavailable); **Refresh status** asks again. setup.php sends
  `Cache-Control: no-store`. Functions and closures taking the secret carry `#[\SensitiveParameter]`,
  and registration paths log messages, never exception objects. `RunUrl::problems()` also rejects
  `.localhost`, `.lan`, `.home.arpa` and `.corp`.
