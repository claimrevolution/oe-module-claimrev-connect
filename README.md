# ClaimRev Connect for OpenEMR

Connects OpenEMR to the [Claim Revolution, LLC](https://www.claimrev.com)
clearinghouse and adds revenue-cycle dashboards on top of the data the
clearinghouse returns. Claim and ERA exchange runs over the ClaimRev REST
API; eligibility, reconciliation, denial analytics, AR aging, and a claim
status dashboard run on the local copy of that data plus OpenEMR's billing
tables.

---

## Features

### Billing flow

| Page                              | What it does                                                                                                              |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| `public/x12Tracker.php`           | Tracks claim files sent to ClaimRev (`mod_claimrev_uploads`: status, attempts, retry).                                    |
| `public/era.php`                  | Lists ERA / 835 files received from ClaimRev with download.                                                               |
| `public/payment_advice.php`       | ERA-driven payment advice search + posting to OpenEMR's `ar_session` / `ar_activity`. Single-row + batch post supported.  |
| `public/claims.php`               | Claim search against the ClaimRev portal with detail expansion, sort, CSV export, requeue, mark-worked, and editor links. |
| `public/claim_status.php`         | Work queue: claims needing attention, with timeline of every status event we've seen.                                     |
| `public/reconciliation.php`       | Side-by-side OpenEMR claim status vs ClaimRev status with discrepancy classification.                                     |

### Eligibility

| Page                              | What it does                                                                                                              |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| `public/appointments.php`         | Upcoming appointments with their primary-insurance eligibility status and "check now" / queue actions.                    |
| Eligibility card on patient chart | Per-product (Eligibility / Coverage Discovery / Demographics / MBI Finder) results with AI chat over the saved response.  |
| Calendar indicators               | Color codes events on the OpenEMR calendar by eligibility status — green / red / yellow / grey. Off by default.           |
| Eligibility sweep                 | Background service that proactively queues eligibility checks for the next N days of appointments on configured weekdays. |

### Reporting / dashboards

| Page                              | What it does                                                                                                              |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| `public/aging_report.php`         | AR aging by payer with current / 30 / 60 / 90 / 120 / 120+ buckets and CSV export.                                        |
| `public/denial_analytics.php`     | Denial rollups by reason code, by payer, by month with date filters.                                                      |
| `public/recoupment_report.php`    | Identifies negative ERA adjustments (recoupments / takebacks).                                                             |
| `public/patient_balance.php`      | Patient-responsibility queue: encounters with outstanding balance after insurance closed, with statement tracking.        |
| Dashboard KPIs                    | `DashboardService` exposes claim throughput, AR, denial, collection, and patient-AR metrics for the home tile.            |

---

## Configuration

All settings live under **Admin → Globals → ClaimRev Connect**. Names are
the `oe_claimrev_*` keys defined in `src/GlobalConfig.php`.

### Required to function

| Setting                                       | Notes                                                                                              |
| --------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| `oe_claimrev_config_environment`              | `P` for production (default), `D` for a custom identity provider (Entra ID External, Zitadel, …). |
| `oe_claimrev_config_clientid`                 | OAuth client ID. Available in the ClaimRev Portal under **Client Connect**.                        |
| `oe_claimrev_config_clientsecret`             | OAuth client secret. Encrypted at rest. Contact ClaimRev support for this value.                   |

Without these three set, `GlobalConfig::isConfigured()` returns false and
the module skips event registration entirely (no menu item, no eligibility
events, no posting endpoints) — pages that try to load show
`ModuleNotConfiguredException`.

### Optional

| Setting                                          | What it does                                                                                                                |
| ------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------- |
| `oe_claimrev_x12_partner_name`                   | X12 partner record name. Default `ClaimRev`. Used by `ClaimRevModuleSetup::createPartnerRecord`.                            |
| `oe_claimrev_config_service_type_codes`          | Comma-separated 270 service-type codes. Empty asks for all benefits.                                                        |
| `oe_claimrev_benefit_code_filter`                | Comma-separated benefit codes (1, 6, A, B, C, …). Filters the eligibility detail view locally; not sent to ClaimRev.        |
| `oe_claimrev_config_auto_send_claim_files`       | Auto-send X12 claim files. When off, files queue but are sent manually.                                                     |
| `oe_claimrev_config_add_menu_button`             | Add the module's top-nav menu item (re-login required).                                                                     |
| `oe_claimrev_config_add_eligibility_card`        | Add the eligibility card to the patient dashboard.                                                                          |
| `oe_claimrev_config_use_facility_for_eligibility`| Use the facility (rather than the appointment provider) as the 270 information receiver.                                    |
| `oe_claimrev_enable_rte`                         | Real-time eligibility — kick off a check when an appointment is created.                                                    |
| `oe_claimrev_eligibility_results_age`            | Days before a stored eligibility result is considered stale. Used by the sweep + calendar indicators.                       |
| `oe_claimrev_send_eligibility`                   | Master switch for the background eligibility send service.                                                                  |
| `oe_claimrev_enable_watchdog`                    | Auto-resets ClaimRev background services that stay in `running=1` for >10 minutes (PHP crash, OOM kill). Default on.        |
| `oe_claimrev_enable_notifications`               | Poll ClaimRev for portal notifications and deliver them as OpenEMR pnotes. Default on.                                      |
| `oe_claimrev_notification_recipient`             | Semicolon-separated OpenEMR usernames to receive notifications. Default `admin`.                                            |
| `oe_claimrev_enable_test_mode`                   | Switches every test-mode-capable page (Payment Advice, ERA, Reconciliation, Eligibility) to mock data generated from local billing rows. ERA Download returns a 0-byte placeholder; Reconciliation row actions short-circuit to fake-success. |
| `oe_claimrev_enable_sweep`                       | Master switch for the eligibility sweep background service.                                                                 |
| `oe_claimrev_sweep_days`                         | Comma-separated day-of-week numbers (`0` = Sunday … `6` = Saturday). Default `1,4` (Mon + Thu).                             |
| `oe_claimrev_sweep_lookahead`                    | Days ahead to sweep. Default `7`.                                                                                            |
| `oe_claimrev_enable_calendar_indicators`         | Color-code OpenEMR calendar events by eligibility status. May impact calendar performance on busy schedules.                |
| `oe_claimrev_automation_user`                    | OpenEMR user automatic billing and ERA posting are recorded under. Required for auto-bill and auto-post; global-only, no per-user override. |
| `oe_claimrev_enable_auto_bill`                   | Generate 837P claims automatically for encounters marked Ready to bill.                                                     |
| `oe_claimrev_auto_bill_interval`                 | Minutes between auto-bill runs (default 60, minimum 5).                                                                     |
| `oe_claimrev_auto_bill_unflagged_days`           | Days before a coded, unbilled, unflagged encounter is listed on the dashboard (default 3).                                  |
| `oe_claimrev_enable_auto_post`                   | Post ERAs automatically by ClaimRev ERA classification.                                                                     |
| `oe_claimrev_auto_post_interval`                 | Minutes between auto-post runs (default 60, minimum 5).                                                                     |
| `oe_claimrev_auto_post_classifications`          | Comma-separated classifications that auto-post (default Paid,PartiallyPaid,PatientResponsibility,Capitation).              |
| `oe_claimrev_auto_post_max_pages`                | Pages of 50 ERAs read per run (default 5).                                                                                  |
| `oe_claimrev_auto_post_lookback_days`             | How far back the first auto-post run starts (default 30).                                                                   |

### Identity-provider overrides

Auto-configured for production. Only override when pointing at a custom
identity provider:

`oe_claimrev_config_portal_url`, `oe_claimrev_config_dev_api_url`,
`oe_claimrev_config_dev_scope`, `oe_claimrev_config_dev_authority`.

### Network requirements

The OpenEMR server itself (PHP, including its background services) must
be able to make outbound HTTPS connections (port 443) to the ClaimRev
hosts for its environment. If its outbound firewall only allows listed
hosts, add these:

| Environment | Sign-in with a ZITADEL key | Sign-in with Client ID / Secret | API |
| --- | --- | --- | --- |
| Production (P) | `auth.claimrev.com` | `portalclaimrev.b2clogin.com` | `api.claimrev.com` |
| Staging (S) | `auth-staging.claimrev.com` | `stagingclaimrevcom.b2clogin.com` | `testapi.claimrev.com` |

A site needs its environment's API host and the sign-in host for the way
it signs in (a site switching from Client ID / Secret to a ZITADEL key
needs both while it switches). Custom (D) uses the hosts in its URL
overrides. The values come from `GlobalConfig::URL_CONFIGS`.

- **Allowlist by hostname, not IP address.** The addresses behind these
  names are cloud-hosted and change without notice.
- The portal hosts (`portal.claimrev.com`, `testportal.claimrev.com`) are
  only opened by users' browsers (claim editor links); the server never
  connects to them.
- **A firewall that filters by hostname** (it lets the connection start,
  reads the TLS SNI name and then resets anything not on its list) must
  allow exactly the names in the table above: they are the SNI names the
  server sends. If one is missing, Check network reports that host as
  blocked: "the connection was cut off during the secure handshake".
- **Web filters and proxies** must allow the same names. A filter that
  answers with its own block page or a proxy that refuses the host (HTTP
  403 / 407 / 451) is reported as "answered, but not by ClaimRev"; a DNS
  filter that resolves the names to a sinkhole address (0.0.0.0, a private
  or loopback address) as "resolves to a blocked/sinkhole address".
- A proxy or firewall that inspects HTTPS (re-signs certificates) breaks
  sign-in unless the server trusts its CA; exempt the hosts above from
  inspection, or keep the server's CA bundle current.
- Behind a proxy, set `HTTPS_PROXY` (and `NO_PROXY` for local hosts) in
  the web server's and cron's environment; the module's HTTP client uses
  them. `HTTP_PROXY` is never used for these HTTPS hosts (and is ignored
  under a web server).

**Check network** (Setup checklist, and the Connectivity tab, which can
also check every environment) tests each host: a DNS lookup, then one
plain HTTPS request to a harmless URL (the sign-in service's OpenID
discovery document, the API's base URL). It never sends a key, secret or
token. Each host is reported as reachable, DNS lookup failed, DNS
filtered (a sinkhole address), blocked (connection refused, timed out, cut
off during the TLS handshake by a hostname filter, or refused by the
proxy), intercepted (something other than ClaimRev answered: a web
filter's block page or a proxy's denial), TLS failed (HTTPS inspection or
an outdated CA bundle) or error, with the IP addresses it resolved to and
the proxy variables PHP sees (credentials masked). A sign-in host counts as
reachable only when it serves its own OpenID discovery document. When saving a key or **Test connection** fails, the module runs
the same check and the error names the host it couldn't reach, or says
the network is not what is blocking ClaimRev. These on-screen sign-ins wait
at most 5 seconds to connect and don't retry a host that can't be reached,
so a blocked server gets its answer in seconds; while the last check shows
the sign-in host blocked, the Connectivity tab skips its sign-in for 10
minutes.

---

## Background services

Registered in `background_services` by `table.sql` and re-enabled on
module enable via `ModuleManagerListener::enable`. Each one has a
`@phpstan-ignore openemr.noGlobalNsFunctions` shim that delegates to
a namespaced service class so the cron table can address it by name.

| Service                       | Function                          | Cadence    | Delegate                              |
| ----------------------------- | --------------------------------- | ---------- | ------------------------------------- |
| `ClaimRev_Send`               | `start_X12_Claimrev_send_files`   | 1 minute   | `ClaimUpload::sendWaitingFiles`       |
| `ClaimRev_Receive`            | `start_X12_Claimrev_get_reports`  | 240 minutes | `ReportDownload::getWaitingFiles`    |
| `ClaimRev_Elig_Send_Receive`  | `start_send_eligibility`          | 1 minute   | `EligibilityTransfer::sendWaitingEligibility` |
| `ClaimRev_Notifications`      | `start_claimrev_notifications`    | 60 minutes | `NotificationPollService::run`        |
| `ClaimRev_Watchdog`           | `start_claimrev_watchdog`         | 20 minutes | `ClaimRevModuleSetup::resetStuckServices` |
| `ClaimRev_Elig_Sweep`         | `start_eligibility_sweep`         | 1440 minutes (daily) | `EligibilitySweepService::run` |
| `ClaimRev_Auto_Bill`          | `start_claimrev_auto_bill`        | 5 minutes  | `AutoBillService::run`                |
| `ClaimRev_Auto_Post`          | `start_claimrev_auto_post`        | 5 minutes  | `AutoPostService::run`                |

The watchdog only resets services other than itself; otherwise a watchdog
run that exceeds 10 minutes would clear its own running flag mid-execution.

### Sites without cron

OpenEMR runs background services only while someone is logged in (the
browser polls them), unless cron runs them. When everyone logs out, claims,
auto-bill and ERA auto-post stop until someone logs in again. The Setup
checklist's **Background services are running** row warns when
`ClaimRev_Send` hasn't started for 10 minutes, and the dashboard warns after
30.

**Best: a cron job**, as the web server user (`apache`, `www-data`, ...),
every minute (`ClaimRev_Send` runs every minute). Replace the path and site:

```
# OpenEMR 8.1 and later (has bin/console background:services)
* * * * * php /var/www/localhost/htdocs/openemr/bin/console background:services run --site=default

# OpenEMR 7.0.x and 8.0.x
* * * * * php /var/www/localhost/htdocs/openemr/library/ajax/execute_background_services.php default
```

Setup → **Background services: cron, or the run URL** shows the exact line
for the installed version and site, plus the Docker version, ready to copy.
`background:services` exists in the 8.1.0 and 8.4.1+ tags (and the 8.1.x
test tags in between). In the official Docker image, add it to the **host's**
crontab and run it inside the container as `apache`:

```
* * * * * docker exec -u apache <container> php /var/www/localhost/htdocs/openemr/bin/console background:services run --site=default
```

**If cron isn't possible: the run URL.** Setup → **Background services: cron,
or the run URL** → **Turn on and generate a secret**. The secret (32 random bytes,
base64url) is shown once and stored encrypted; **Regenerate secret** replaces
it (the old one keeps working for 10 minutes, so pingers can catch up),
**Turn off** deletes it. Off by default.

- `POST <webroot>/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php`
  (plus `?site=<id>` on a multi-site install) runs the `ClaimRev_*` services
  that are due, and nothing else. It needs no OpenEMR login and reads no
  patient or user data.
- **Register with ClaimRev** has ClaimRev call it every few minutes. ClaimRev
  needs `https://` on a public host name (not an IP address, a single name,
  or `.local` / `.internal` / `.localhost` / `.lan` / `.home.arpa` / `.corp`)
  and a publicly trusted certificate; Setup checks both first, with a GET to
  its own run URL with certificate checking on (which also catches PHP not
  seeing the request as HTTPS, below), and then shows ClaimRev's status for
  the registration (last call, last answer, failures in a row, paused and
  why; refreshed every 90 seconds, or with **Refresh status**).
- **Or use any external pinger** (cron-job.org and similar) with the secret in
  a header, never in the URL (a query-string key is refused, because it would
  land in web server and proxy logs):

  ```
  curl -fsS -X POST -H "Authorization: Bearer <secret>" https://emr.example.com/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php
  ```

  or sign each call: `X-ClaimRev-Timestamp: <unix seconds>` and
  `X-ClaimRev-Signature: <lowercase hex HMAC-SHA256(secret, timestamp + "\n" + "POST" + "\n" + path)>`,
  where `path` is the request path with its query string and the key is the
  secret's base64url text (not its decoded bytes). The timestamp must be within
  300 seconds and newer than the last signed call's (a replayed request is
  refused). `path` may be the path the web server received or the path and
  query of the registered run URL: ClaimRev signs `Uri.PathAndQuery` of the
  registered URL verbatim, so a proxy that rewrites the path still works.
  Some Apache setups strip `Authorization` before PHP; the signed headers
  always get through.
- **HTTPS only.** A call that didn't arrive over HTTPS gets `403` with an
  empty body before any auth header is read, and Setup refuses to generate a
  secret or register unless the Setup page itself is served over HTTPS; the
  URL it shows always starts with `https://`. A request counts as HTTPS when
  the web server says so (`HTTPS` set and not `off`, or
  `REQUEST_SCHEME=https`), or when it comes from a reverse proxy on a
  loopback or private address (127/8, ::1, 10/8, 172.16/12, 192.168/16,
  100.64/10, fc00::/7, fe80::/10) with `X-Forwarded-Proto: https` (first
  value) or `X-Forwarded-Ssl: on`. Those headers are ignored from a public
  address. Behind Cloudflare:
  - **Flexible** (Cloudflare → nginx over plain HTTP → PHP): nginx must
    forward the scheme Cloudflare saw:
    `proxy_set_header X-Forwarded-Proto $http_x_forwarded_proto;`
  - **Full / Full (strict)**: the origin terminates TLS itself, so the web
    server sets `HTTPS` and nothing else is needed.
  - **PHP directly behind Cloudflare** (no local proxy, so `REMOTE_ADDR` is a
    public Cloudflare address): set `HTTPS=on` in the web server
    (nginx + PHP-FPM: `fastcgi_param HTTPS on;`; Apache:
    `SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on`, with the origin
    reachable only through Cloudflare).
  - **GCP HTTPS load balancers** (and PHP directly behind Cloudflare) connect
    from public addresses, so `X-Forwarded-Proto` is ignored there. Set
    `HTTPS=on` in the web server instead, e.g. Apache
    `SetEnvIf X-Forwarded-Proto https HTTPS=on` scoped to the load balancer,
    or nginx `fastcgi_param HTTPS on;`.

  If PHP doesn't see HTTPS, every call is refused, and **Register with
  ClaimRev** says "PHP on this server doesn't see requests as HTTPS".
- Answers: `202` accepted and running (empty body; the run happens after the
  answer is sent, and its outcome shows on the card as the last call: `ran`,
  `ran with errors`, or `failed`), `429` called again within 60 seconds,
  `403` not HTTPS, wrong, malformed or missing secret, or a replayed
  signature, `503` off or not set up (empty body and the header
  `X-ClaimRev-Run: disabled`, which tells ClaimRev to pause; a 503 without
  it, e.g. from a proxy, only makes it back off), `405` not a POST.
  Malformed auth headers are refused before OpenEMR loads.
- **Failed calls.** After 10 failed calls from one address (`REMOTE_ADDR`) in
  10 minutes, further failed calls from it are refused for 15 minutes
  without being counted or recorded. A call with the right secret always
  runs, from any address. The card shows the last call and, separately, the
  last refused call (time and address). None of this bookkeeping is written
  to OpenEMR's audit log.
- Services run one at a time under core's own lock (core's runner on 8.1+,
  core's `running` flag claim on 7.0.x / 8.0.x), so cron, the browser poll and
  the run URL never run the same service twice. Each call stops starting new
  services after 90 seconds (25 seconds under mod_php, where the caller may
  still be connected).

---

## Database tables

All created by `table.sql`. Migrations run once on enable via
`ClaimRevModuleSetup::runMigrations`, which understands the standard
OpenEMR `#IfNotRow / #IfNotColumnType / #IfNotTable / #EndIf` directives.

| Table                                | Purpose                                                                              |
| ------------------------------------ | ------------------------------------------------------------------------------------ |
| `mod_claimrev_eligibility`           | One row per (patient, payer responsibility, request) eligibility check + JSON result. |
| `mod_claimrev_notifications`         | Tracks which portal notifications have already been delivered as pnotes.             |
| `mod_claimrev_claims`                | Per-claim mirror of ClaimRev status (object id, status name/id, ERA classification, paid amount, ar_session_id, last sync). |
| `mod_claimrev_claim_events`          | Append-only event log per claim (submitted, rejected, accepted, denied, status_check_276, era_received, payment_posted, requeued, corrected, manual_note, claimrev_sync). |
| `mod_claimrev_patient_statements`    | Statement history for the patient balance queue (date, method, amount, status, notes). |
| `mod_claimrev_auth_keys`             | One row per ClaimRev environment (`P`, `S`, `D`): that environment's encrypted ZITADEL service-user key file and its cached access token. A key for the active environment (`oe_claimrev_config_environment`) switches the module from B2C client credentials to ZITADEL; an environment without one uses the Client ID / Secret. Managed on the Setup page, which also switches the active environment. |
| `mod_claimrev_auth`                  | Up to 2.2, the single ZITADEL key and token. Its key is copied once to `mod_claimrev_auth_keys` (for the environment active at the time) on first use; the row keeps its key so a rollback to 2.2 still signs in, and is cleared when that key is removed on the Setup tab. |
| `mod_claimrev_ready_to_bill`         | One row per encounter marked Ready to bill: state (waiting/held_changed/skipped/error/generating/sent/forwarded/rejected), billing-line fingerprint, sent-by-level timestamps, last file name. |
| `mod_claimrev_era_exceptions`        | ERAs auto-post held for a person to review: reason, classification, amount, attempts (for retried post errors). |
| `mod_claimrev_automation_state`      | Key/value store for the auto-bill and auto-post background services: last-run times, the auto-post day cursor, fetch-failure counts. |
| `mod_claimrev_uploads`               | One row per claim batch file sent to ClaimRev: status (waiting/in-progress/success/claim-file-error/upload-error/login-error/changed-after-upload), last message, upload attempts, first seen / uploaded times, the claiming run's token, and the size and SHA-256 of what was sent. Files are found on core's `claims` table (billed to the ClaimRev X12 partner), so core's `x12_remote_tracker` and its SFTP setting aren't needed. Shown on the X12 Tracker page. |
| `mod_claimrev_eligibility_npi`       | Per-payer NPI override for eligibility requests (one row per insurance company): source provider/facility/custom, the custom NPI, who changed it and when. Managed on the Setup page. |

---

## Development

### Code conventions

This module follows the OpenEMR developer conventions documented in the
top-level `CLAUDE.md`. In particular:

- Every PHP file starts with `declare(strict_types=1)`.
- Superglobal access goes through `ModuleInput` (which routes through
  `filter_input` so the `openemr.forbiddenRequestGlobals` PHPStan rule
  passes).
- Mixed cells from `QueryUtils::fetchRecords` are narrowed with
  `TypeCoerce::asString / asInt / asFloat / asBool / asNullableInt`
  rather than bare casts (`(int) $mixed` is rejected at PHPStan level
  10).
- `catch (\Throwable)` and `catch (\Exception)` are forbidden by
  `openemr.forbiddenCatchType`. Use
  `catch (\RuntimeException | \LogicException)` instead. `ClaimRevException`
  extends `RuntimeException` so this still catches our own throws.
- Database calls go through `QueryUtils`; legacy `sqlStatement` /
  `sqlInsert` / `sqlQuery` / `sqlStatementNoLog` are blocked by
  `openemr.deprecatedSqlFunction`.
- Error reporting uses the PSR-3 logger via `ServiceContainer::getLogger`,
  not `error_log()`.

### Tests

Pure helpers have isolated test coverage in
`tests/Tests/Isolated/Modules/ClaimRevConnector/`:

```
TypeCoerceTest                  asString / asInt / asFloat / asBool / asNullableInt
ValueMappingTest                mapPayerResponsibility (case-insensitive primary/secondary/tertiary → p/s/t)
AgingReportServiceTest          toCsv with RFC 4180 escape
ClaimTrackingServiceTest        parsePcn (mirrors PaymentAdvicePostingService)
PaymentAdvicePostingServiceTest buildIdempotencyReference, parsePatientControlNumber, getClaimStatusLabel, sumServiceAmounts
ReconciliationServiceTest       computeDiscrepancy classifier
```

Run them from the repo root:

```bash
composer phpunit-isolated -- --filter ClaimRevConnector
```

DB-bound and API-bound code paths (the `reconcile()` / `searchClaims()` /
`post()` entry points) need a real OpenEMR install; they are exercised
by manual QA through the UI.

### Static analysis

`composer phpstan` runs at level 10. Custom rules in `tests/PHPStan/Rules/`
enforce the conventions above. Avoid adding new baseline entries — fix
the underlying type error.

`composer rector-check` keeps the module on modern PHP idioms; run
`composer rector-fix` to apply suggestions.

### Branches and version support

There is **one maintained line**, `main`. A single build covers OpenEMR 7.x
and 8.x: the `src/Compat/` shim layer activates per host, and `CsrfHelper`
detects the 7.x versus 8.x `CsrfUtils::collectCsrfToken` signature at
runtime, so the same binary works on both.

Older cores are supported by **pinning a release**, not by a branch:

```bash
composer require claimrevolution/oe-module-claimrev-connect:2.1.7
```

Every tag stays on Packagist, so a pin costs nothing to maintain — unlike a
parallel branch, which has to be kept in sync by hand and drifts the moment
someone forgets.

Which version to pin is documented in the compatibility matrix in the
[OpenEMR manual](https://docs.claimrev.com/doku.php?id=openemr_manual). The
short version: **use the latest release on any OpenEMR 8.x**, because
v2.1.6 and earlier fatal on the 8.0.x patch line.

---

## Troubleshooting

### `ModuleNotConfiguredException` on every module page

The required globals (`oe_claimrev_config_clientid`,
`oe_claimrev_config_clientsecret`, `oe_claimrev_config_environment`)
aren't set. Go to **Admin → Globals → ClaimRev Connect**, fill the
three values, save. Re-login (the module's menu item only renders
after a fresh login).

### Background services stuck in `running=1`

The watchdog should reset stuck services every 20 minutes. To reset
manually:

```sql
UPDATE background_services
SET running = 0
WHERE running = 1
  AND name LIKE '%ClaimRev%'
  AND name != 'ClaimRev_Watchdog';
```

The watchdog excludes itself for the reason noted above.

### Wrong module version for the OpenEMR version

There is no separate build per core — one release covers 7.x and 8.x — but
the version still matters. On the OpenEMR **8.0.x** patch line, v2.1.6 and
earlier fatal with `Call to undefined method OEGlobalsBag::getKernel()`,
because 8.0.x ships an `OEGlobalsBag` without that method while the
flex/master line has it. The visible symptoms are blank module pages, or
the **Patient Portal / API** panel vanishing from the patient dashboard.

Upgrading to v2.1.7 or later resolves it. See the compatibility matrix in
the [OpenEMR manual](https://docs.claimrev.com/doku.php?id=openemr_manual).

### "Already posted" warnings on a payment advice that wasn't

`PaymentAdvicePostingService::isAlreadyPosted` keys off the
`ar_session.reference` value, which uses a fixed
`ClaimRev-{paymentAdviceId}` prefix
(`PaymentAdvicePostingService::REFERENCE_PREFIX`). If the prefix or the
paymentAdviceId changes between runs, the dedup check stops matching
and the same advice can post twice. The shape is regression-tested
in `PaymentAdvicePostingServiceTest::testReferencePrefixHasExpectedShape`.

---

## License

GPL v3 — see [`LICENSE`](LICENSE) and the
[OpenEMR project license](https://github.com/openemr/openemr/blob/master/LICENSE).

## Contributing

Open an issue or send a pull request against
[claimrevolution/openemr_fork](https://github.com/claimrevolution/openemr_fork)
or the upstream module path
[`interface/modules/custom_modules/oe-module-claimrev-connect`](https://github.com/openemr/openemr/tree/master/interface/modules/custom_modules/oe-module-claimrev-connect)
in the main OpenEMR repo.
