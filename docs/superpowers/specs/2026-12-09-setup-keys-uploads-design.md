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
- **File not written yet.** Core marks claims billed before it writes the batch, so a missing file, or one
  with no `IEA` segment yet, stays `waiting` (with a note) for 60 minutes before it becomes
  `claim-file-error`.
- The mirror to `x12_remote_tracker` is limited to rows for the ClaimRev partner.
- The discovery query scans core's `claims` table, which has no index on `process_time` or
  `x12_partner_id`. It runs once a minute. Watch it on large sites.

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
environment global (default `P`), then clear `mod_claimrev_auth`'s key columns. There is no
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
| Partner has no SFTP credentials | `x12_sftp_host` and `x12_sftp_login` empty on the ClaimRev partner | Warn: "Core would also SFTP files to this partner and ClaimRev would receive them twice — clear the SFTP fields" |
| Payers routed to ClaimRev | N active insurance companies use the ClaimRev partner as default | Warn when 0, or show "N of M" (info). Fix: link to core's insurance company admin |
| Auto Send Claim Files | On | Warn: link to Globals |
| Background services | `ClaimRev_Send`, `ClaimRev_Receive`, `ClaimRev_Elig_Send_Receive` active (plus Auto_Bill / Auto_Post when enabled) | Warn: existing reset button |
| Database up to date | All module tables exist | Fail: Run Upgrade button |
| Automation User | Set and active, when auto-bill or auto-post is on | Fail: link to Globals |
| Uploads | No `mod_claimrev_uploads` rows in error | Warn: link to the X12 tracker page |

The "Test connection" result is stored in `mod_claimrev_automation_state` with a timestamp and shown
as "last checked …".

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
