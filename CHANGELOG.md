# 2.3.0
**Auto-billing.** Mark an encounter **Ready to bill** from the encounter page or from the fee sheet opened either from it — the panel shows on the fee sheet whether it is opened from the encounter's form menu (`load_form.php`) or its form list (`view_form.php`), not only the fee sheet reached directly from the encounter. **Save & mark ready** saves the fee sheet and marks it in one click, and is blocked by core's own save validation and checksum-conflict checks exactly as plain Save is. A new background service (`ClaimRev_Auto_Bill`, every 5 minutes) generates the 837P through core's own claim generation and the existing uploader sends it. Off by default (`Enable Auto-bill`).
- If the billing lines change after an encounter is marked Ready, the claim is held (`Changed since Ready`) until someone marks it again.
- **Secondary and tertiary claims queue automatically.** Once the primary (or secondary) ERA posts and core re-opens the claim for the next payer level, the row goes back out on the next run. A crossover (the payer forwarded the claim to the next payer) is recorded as `Forwarded` and is never billed again — core's batch poster now posts crossover ERAs (CLP02 19/20/21) instead of skipping them, same as the single-row poster.
- **Automation User** setting: the OpenEMR user automatic billing and ERA posting are recorded under (billing lines, ERA posting sessions, pnotes). Both services stay off until it is set, and it can only be set globally — there is no per-user override, so every site admin sees the same automation identity.
- **ERA auto-post.** ERAs post automatically when their ClaimRev ERA classification is in `ERA Classifications to Auto-post` (default: Paid, PartiallyPaid, PatientResponsibility, Capitation). Everything else — reversals, pended claims, an unsupported claim status, out-of-order payer levels, unmatched ERAs — is held for review, along with anything auto-post's own posting attempt failed on. Off by default (`Enable ERA Auto-post`); a new background service (`ClaimRev_Auto_Post`, every 5 minutes) does the posting. Auto-post honors **Test Mode**: it never marks an advice worked on ClaimRev while Test Mode is on.
- Held ERAs are listed from the dashboard (grouped by why they're held) with a **Dismiss** action that marks the advice worked on ClaimRev and drops the row.
- Dashboard cards for auto-billing (waiting, changed, skipped, error, interrupted, sent by payer level, forwarded, rejected, not flagged in the last 12 months) and ERA auto-post (posted today/this week, held by reason, denials to work). Each card degrades to a small warning instead of a fatal if its query fails — most likely right after an upgrade, before the module's SQL upgrade has been run.
- **Payer-specific NPI for eligibility.** A new **Payer NPI Overrides** card on the Setup page sets, per insurance company, which NPI its eligibility checks send: the provider NPI, the facility NPI, or a custom NPI entered there. It applies to every eligibility check for that payer (appointment, sweep, card and real-time); claims are unchanged. The override applies to the Eligibility product only — Coverage Discovery, Demographics and MBI Finder requests always keep the default NPI. A check already queued before a rule is saved or changed keeps the NPI it was built with. Payers without a rule keep today's NPI (the facility NPI, or the provider NPI when `Use Facility for Eligibility` is off). A Provider or Facility rule falls back to the other NPI when the chosen one is blank. A custom NPI must be 10 digits with a valid NPI check digit; one that is not is logged and the default NPI is sent, so a bad entry never blocks a payer's checks. Changing rules requires `acct/bill`.

### Fixed
- OpenEMR 8.0.0.x: the automation user's run-as session now falls back correctly where that version's session handling differs from later releases.
- Module asset URLs (including the calendar eligibility stylesheet) now include the site's webroot, so they resolve correctly on an OpenEMR served under a sub-path (e.g. `/openemr`).
- The Payment Advice page's manual Post controls now include crossover ERAs (CLP02 19/20/21); they previously silently dropped them even though batch posting already supported them.
- Posting manually now clears a held ERA exception row the same way auto-post does, instead of leaving a stale hold behind after the advice is posted by hand.
- Claim events and patient statements now record the authenticated user through `ModuleSession` rather than reading it directly, so they credit the right user during an automation run (and everywhere else).
- OpenEMR 7.0.2: several module queries (ZITADEL key storage, background-service setup, and the new dashboard) called core's `querySingleRow`/`sqlStatementThrowException` without a parameter list, which 7.0.2 requires. They now pass one.

### Upgrade notes
- Three new tables (`mod_claimrev_ready_to_bill`, `mod_claimrev_era_exceptions`, `mod_claimrev_automation_state`) and two background services (`ClaimRev_Auto_Bill`, `ClaimRev_Auto_Post`) are created on upgrade.
- A fourth new table, `mod_claimrev_eligibility_npi`, holds the payer NPI overrides. Until the upgrade has run (Setup → Run Upgrade), eligibility checks keep sending the default NPI and the Setup card shows a notice.
- Auto-bill generates 837P (professional) claims only. An encounter with a saved UB04 is skipped with "Institutional (837I), bill manually".
- `Auto Send Claim Files` must also be on for generated claims to upload; otherwise they sit in the queue.
- Core's own `Automatically SFTP Claims To X12 Partner` (Administration → Globals → Billing) must be on too — without it, core writes the claim file but never queues it for upload, so auto-bill stops with a notice (at most one per day) rather than silently stranding files.
- A ClaimRev X12 partner record must exist (created by the module's setup, named by `oe_claimrev_x12_partner_name`); auto-bill stops with a notice if it can't find one.
- Minimum OpenEMR version is 7.0.2. On 7.x and 8.0.0.x, an auto-bill run triggered from a browser (not cron) records billing under the logged-in user rather than the Automation User.

# 2.2.1
**The eligibility card now shows the patient's primary care provider.**
- Quick Info, on both the Eligibility and Coverage Discovery tabs, adds Primary Care Provider, PCP NPI, PCP Address and PCP Phone directly below Coverage Status. Each line appears only when the payer returned that value, so responses without a PCP look exactly as before.
- The PCP is not a top-level field in the ClaimRev response. It comes from the parsed 271: the related entities with entity code `P3` under the subscriber's benefits, or the dependent's when the patient is a dependent. The NPI is used only when its qualifier is `XX`, and the phone is the `TE` contact. Payers often repeat the PCP under several benefits; it is shown once per NPI (or per name when there is no NPI). The top-level name-only `relatedEntities` list is ignored.
- Nine-digit zips display as `74103-1234` and ten-digit phone numbers as `(918) 555-0100`.
- The lookup lives in `PrimaryCareProvider` with its own unit tests; the template only prints the result.

**Fix — the Claims tab lost each claim's ClaimRev id and patient control number.**
- Expanding a claim with errors showed "Failed to load errors". `ClaimSearchResult` typed `objectId` as an integer, but ClaimRev claim ids are MongoDB hex strings (`6ad7b1ab5238759b1876ddbf`), so every id parsed to null and the page asked `GetClaimErrors` for an empty claim id. The same empty id hid the claim editor link and broke the Worked toggle. `objectId` is now a string.
- The module read the patient control number from a `patientControlNumber` field that the claim-search API does not return. CLM01 (`pid-encounter`) comes back as `patientAccountNumber`. As a result the Claims tab could never match a claim to its OpenEMR encounter: the OE Status column stayed empty, and the existing **Requeue for billing** and **Mark rejected** buttons never appeared. The same read broke Reconciliation matching, the claim-tracking sync and the per-claim status sync. All of them now go through `ClaimSearchResult::patientControlNumberOf()`, which reads `patientAccountNumber` (still preferring `patientControlNumber` if a response ever carries it).
- A claim rejected by the payer (277CA) showed no errors. The search result's `errorCount` covers only ClaimRev's own edit errors and stays 0 for a payer rejection, and the Claims tab only loaded errors when that count was above zero. It now also loads them when the payer rejected the claim, and shows each payer error's status code (e.g. `Payer code: A7-562-85`), with the code's category as a tooltip.
- A voided claim showed the same green paper-plane icon as a claim sent to the payer. It now shows a grey minus-circle.

**Fix — ERA posting: a reversed claim could be billed to the patient, and check totals were multiplied.**
- **A reversal left the encounter closed.** Posting a payment sets `form_encounter.last_level_closed` to the paying insurance level, and posting a reversal (claim status 22) did the same. After a reversal with no repayment the encounter was still marked insurance-done with the full charge outstanding, and OpenEMR treats a balance after insurance closes as the patient's, so patient statements could bill the whole charge. A reversal now closes the level only while a payment still stands for it (it counts the ERA payments and reversals posted for that encounter and level); otherwise the level re-opens and the claim goes back to Billed. A correction (reversal plus repayment) stays closed whichever half is posted first. A reversal also no longer queues secondary billing.
- **Every claim's payment session carried the whole check total.** Each payment advice posts to its own `ar_session`, but `pay_total` was the 835's check amount (`totalActualProviderPaymentAmt`), so a check covering three claims was recorded three times in deposit and payment reports, and each session's total disagreed with its own lines. `pay_total` is now that claim's paid amount, which is also what core's ERA posting holds a session to. A reversal's session total is now negative; it was previously the unsigned check amount. The posting preview's Total Paid and the timeline's payment amount had the same mix-up and now show the claim's amount.
- Sessions already posted keep their old totals; they are not rewritten.
- **A denial was recorded again on every post.** A denial posts no payment session, so the already-posted check (which looks for the advice's session) never saw it, and each Post All added another denied claim version and timeline event. The denial's timeline entry now carries the advice's reference and the check looks for it, so a denial is recorded once and its row shows as posted. Denials recorded before this release carry no reference and can be recorded once more.

**Payment Advice tab — clearer batch posting.**
- "Batch Post All Paid" is renamed **Post All on This Page**, which is what it always did: it posts every unposted payment advice on the current page, denials included (posting a denial records the payer's adjustments against the encounter), and holds reversals and pended claims back for individual approval. A tooltip now says so.
- While any rows are ticked, only **Post Selected (n)** is shown; Post All on This Page returns when the selection is cleared. Previously both were visible, so the whole page could be posted in the middle of making a selection.

# 2.2.0
**ZITADEL sign-in, alongside Azure B2C.** ClaimRev is moving its identity provider to ZITADEL. This release lets a site sign in with a ZITADEL key file while every existing B2C site keeps working unchanged. Sites move over one at a time by loading a key, and can move back by removing it.

## What changed
- **New sign-in method.** A ZITADEL client application has no client secret. It is a service user with a downloadable JSON key file (`cr-...-key.json`). The module signs a short RS256 assertion with that key and exchanges it for an access token (JWT-bearer grant, RFC 7523) at `auth.claimrev.com`, or `auth-staging.claimrev.com` for environment S, asking for the ClaimRev API project as the token audience. API calls then carry `x-auth-tenant: zitadel`; without it the API validates every bearer token as B2C.
- **Key file on the Setup tab.** The new "ClaimRev Sign-In Key (ZITADEL)" card takes the key file (choose it or paste it) and stores it encrypted in a new `mod_claimrev_auth` table. It cannot be a Global setting: `globals.gl_value` is `varchar(255)` and an encrypted key is about 2 KB. Saving the key immediately signs in and calls the API, so a bad key, the wrong environment or a missing ClaimRev-side setup shows up straight away. The card shows the key id, service user and expiry, never the key, and has a Remove Key button.
- **A stored key takes precedence.** With a key the module uses ZITADEL. Without one it uses the Client ID / Client Secret from Globals exactly as before. The Client Secret is no longer required when a key is present.
- **Token caching.** The access token is cached (encrypted, in the same table) and renewed 10 minutes before it expires, instead of being requested on every page load and every background-service run. ClaimRev sets the token lifetime, and the module follows whatever `expires_in` says.
- **Wrong-environment detection.** A key file does not name its ZITADEL instance, but only the issuing instance accepts it. When sign-in fails, the module asks the other built-in instances for a token and says which environment the key belongs to, for example: "This key belongs to the ClaimRev Staging environment (S), but ClaimRev Environment is set to Production (P)...". This is the commonest setup mistake, a test-portal key on a production site or the reverse.
- **Connectivity tab.** It now shows the identity provider in use, and why sign-in or the account lookup failed. Previously a failure showed only "Token: No" and logged nothing.
- **Environment D** gains two overrides, ZITADEL Instance URL and ZITADEL API Project ID.

## Upgrading
1. Install 2.2.0 as usual (`composer update claimrevolution/oe-module-claimrev-connect`, or replace the module folder).
2. Module **Setup** tab -> **Run Upgrade**. This creates `mod_claimrev_auth`; saving a key also runs it. Until the table exists the module behaves exactly as 2.1.9.
3. Nothing else is needed for a site staying on B2C.

## Switching a site to ZITADEL
1. Create a client application for the account in the ClaimRev portal (production portal for P, test portal for S) and download its key file. It can be downloaded only once.
2. Give the client application its roles in the portal. Without them the API accepts the token but answers 403 "Service Account not properly setup".
3. **Administration -> Globals -> ClaimRev Connect**: check that ClaimRev Environment matches the portal the key came from (P or S).
4. Module **Setup** tab: load the key file and click **Save Key and Test Connection**. Success reads "ZITADEL key saved and the connection to ClaimRev was verified."
5. The **Connectivity** tab should show Identity Provider: ZITADEL, Token: Yes and the default account.

## Troubleshooting
- **"This key belongs to the ClaimRev ... environment"**: change ClaimRev Environment to the one named, or load a key from the other portal.
- **403 "Service Account not properly setup"**: the client application has no roles, or was not registered for permissions. Assign its roles in the portal.
- **Searches return a count but no rows**: this was a ClaimRev API bug for ZITADEL clients, fixed on the ClaimRev side. If it ever reappears, report it to ClaimRev support; the module is not at fault.
- **One slow page load now and then**: a page that has to fetch a new token waits for ZITADEL, typically well under a second and occasionally a few seconds when ZITADEL is cold. Other loads use the cached token.

## Tests
- 101 tests, 193 assertions (up from 66):
  - key-file parsing and validation, and that the signed assertion verifies against the key's public half
  - the exact token request
  - environment and override selection, and B2C sites staying configured as before
  - the key store: missing table before Run Upgrade, per-request memo, encryption round trips, rejecting a bad paste before touching the database
  - wrong-environment detection against mocked instances
- New test stubs for `CryptoGen`, `ServiceContainer::getCrypto()` and `QueryUtils::existsTable()`.

## Verified
- Against ClaimRev staging and production, with real keys, on OpenEMR 8.4.1, 8.3.0 and 7.0.2.

# 2.1.9
Packaging only — no functional change from 2.1.8. **Install this rather than 2.1.8.**
- Add `.gitattributes` so the release archive contains only the module. The download previously also carried the test suite, internal design notes, CI config and demo fixtures; none of it loads at runtime, but none of it belongs in what an administrator unpacks into `custom_modules/`. `helpdocs/` is still included — that one is user-facing.
- Why this is a separate release rather than a corrected 2.1.8: the fix landed one commit after the 2.1.8 tag, and moving a published tag does not work. Packagist locks a stable version's source reference on first sight, deliberately, so that `vendor/pkg:1.2.3` always resolves to the same code — re-tagging is refused and flagged. Their documented remedy is to publish a new version, so that is what this is. 2.1.8 remains installable and functionally identical; it simply ships a noisier archive.

# 2.1.8
Fix — the Claims and ERA tabs broke when the client ID / secret were not configured:
- `ModuleNotConfiguredException` extended `\RuntimeException` directly rather than `ClaimRevException`, so it fell outside every `catch (ClaimRevException)` fault boundary in the module. `ClaimRevApi::makeFromGlobals()` throws it for a missing client ID, which meant an unconfigured install fatalled instead of degrading. The Claims tab died on plain page load — `claims.php` calls `ClaimsPage::getClaimStatuses()` before emitting any HTML, and that method's own `catch (ClaimRevException)` never matched — and the ERA tab died on Submit, where the boundary in `era.php` was narrower still (`ClaimRevApiException` only, which also misses authentication failures from a wrong secret).
- Fix: `ModuleNotConfiguredException` now extends `ClaimRevException`, so the existing guards throughout the module cover the unconfigured case. This is the root fix; the rest is defense in depth.
- `claims.php` and `era.php` check `GlobalConfig::isConfigured()` up front, skip the API calls when credentials are missing, and render an explanatory banner pointing at Administration → Globals → ClaimRev Connect. The ERA banner also mentions Enable Test Mode, since that page can run on simulated data.
- Widen the search fault boundaries in `era.php` and `payment_advice.php` from `ClaimRevApiException` to `ClaimRevException` so authentication failures (a wrong or undecryptable secret) surface as the page's error alert rather than a fatal.
- Verified on the OpenEMR 8.3.0 test container with both credentials blank: both tabs render, ERA search returns cleanly, and test mode still produces mock ERA rows.

Testability — the module's first test suite, and a dependency-injection seam for `ClaimRevApi` (#24):
- The module shipped no tests, no `require-dev`, and no CI. `ClaimRevApi` already supported constructor injection, but no consumer used it: twelve classes called the static `ClaimRevApi::makeFromGlobals()` inline at eighteen call sites, so none of their logic could run without a live OpenEMR bootstrap, real global configuration, and a real OAuth token exchange.
- Add a PHPUnit 11 harness with hand-written stubs for the slice of OpenEMR core the module touches, and a GitHub Actions workflow running the suite on PHP 8.2 and 8.3. Tests drive a real Guzzle client over a `MockHandler`, so URL building, auth headers, and JSON encoding are genuinely exercised rather than mocked away. 17 tests, 37 assertions.
- Convert `ClaimSearch`, `EraSearch`, and `ReportDownload` to constructor-injected `ClaimRevApi`. Each keeps its existing static method as a thin wrapper that resolves the client from globals and delegates, so no call site changes. The remaining nine consumers need `QueryUtils`, `Bootstrap`, `GlobalConfig`, and the `OpenEMR\Billing\*` classes stubbed first and follow in a later release.
- Behaviour fix: `ClaimSearch::search()` documented "returns false on error" but caught nothing, so it could never return `false` and a failure propagated as an uncaught exception. It now catches `ModuleNotConfiguredException`, which makes the previously unreachable `($raw === false)` branches in `ClaimsPage` live. The catch is deliberately narrow rather than on the `ClaimRevException` base class: because that base extends `\RuntimeException`, catching it would have swallowed genuine outages into an empty result set and rendered "No results found" on the Claims tab — telling a biller their claim did not exist when ClaimRev was merely unreachable.
- `ReportDownload` no longer extends `BaseService`. It used nothing from the parent, whose constructor queries the database and calls `OEGlobalsBag::getKernel()` — the method absent on OpenEMR 8.0.x that caused the 2.1.7 outage — so an injection constructor could not safely call it.
- Packaging: declare `guzzlehttp/guzzle`, which `ClaimRevApi` imports but the manifest never required (it resolved only because OpenEMR core provides it), and raise the PHP floor from `>=7.1` to `>=8.2`, which `ClaimRevApi`'s `readonly class` has required since it landed. Both were latent defects that only surfaced when the module was installed standalone for testing.

Testability, part two — the rest of the seam (#24):
- `ClaimsPage`, `PaymentAdvicePage`, `ClaimTrackingService`, `ReconciliationService`, `NotificationPollService`, `ClaimUpload`, and `PaymentAdvicePostingService`'s ClaimRev notification step now take `ClaimRevApi` by constructor. Every entry point keeps its exact signature and, more importantly, its exact error contract. Three wrapper shapes were needed rather than one: several methods have no catch at all today and their wrappers must have none, several catch around client construction so construction has to stay inside the try, and one is a private helper whose caller owns the try (`ReconciliationService::lookupClaimRev`, called from inside `reconcile()`'s catch, which is what lets the reconciliation page still show OpenEMR data behind a warning banner when ClaimRev is unreachable). Applying a single template is what caused the regression fixed earlier in this release.
- `ClaimUpload` no longer extends `BaseService`. Its own constructor was dead code — every entry point is static and nothing ever instantiated the class — so applying the injection pattern would have run `BaseService::__construct` for the first time ever, querying the database and calling `OEGlobalsBag::getKernel()`, which does not exist on OpenEMR 8.0.x. Removing the inheritance is what makes the change safe, not a tidy-up.
- Coverage for eight previously untested pure helpers that needed no seam at all: `normalizeAdvice`, `parsePatientControlNumber`, `buildIdempotencyReference`, `getClaimStatusLabel`, `sumServiceAmounts`, `parsePcn`, `computeDiscrepancy`, and `htmlToPlainText`. `normalizeAdvice` is the shared normalisation point for both the live API path and the mock service, so one test covers both producers.
- Suite is now 61 tests, 108 assertions, green on PHP 8.2 and 8.3.
- Deliberately not converted, because injection would not make them meaningfully testable: `ConnectivityInfo`, whose constructor resolves `Bootstrap`/`GlobalConfig` before any API call, and `EligibilityTransfer`'s `sendWaitingEligibility()`/`sendImmediate()`, where the API call sits deep inside DB-write sequences and the class extends `BaseService`. `EligibilityTransfer::retryEligibility()` and `::sendEligibility()` already accept a `ClaimRevApi` parameter and needed no change. `PaymentAdvicePostingService`'s posting pipeline, its lock, and its idempotency guard are untouched: none of them call ClaimRev, so the refactor stayed away from the billing writes entirely.

Fix — the eligibility card on the patient dashboard now matches the cards around it (#19):
- The card's interior still used core's `expand_collapse_widget()`, which emits legacy table and `section-header` markup. Core stopped calling that helper on the demographics page some time ago — it now survives only in third-party modules — so our section rendered with a modern `card` shell wrapped around old-style contents and looked out of place next to Vitals, Labs and the rest.
- The section now mirrors core's `templates/patient/card/card_base.html.twig` directly: `card-body` / `card-title` / `card-text collapse`, with Bootstrap's own collapse attributes driving the toggle. That also drops a dependency on a core function we no longer want to rely on, which is one less thing to break across OpenEMR versions. The `\Throwable` fault boundary around the include is unchanged.
- The original report was that the injected card was missing its card class entirely; that part was fixed in 2023 (commit `685e8e3`, landed under three minutes after the issue was filed) but the issue was never closed. This finishes the job.

Known issues found while building the above, not yet fixed:
- `ClaimRevApi` never sets Guzzle's `http_errors`, so Guzzle throws on any 4xx/5xx before the code reaches its own status check. The `"ClaimRev API returned HTTP {code}"` branch is therefore unreachable, and `ClaimRevApiException` always carries `httpStatusCode = 0` and `responseBody = ''`. No caller reads those fields today, so the effect is latent; the status and body remain readable from the exception message.
- The ERA tab reports an outage as "No results found". `EraSearch::search()` swallows the failure before `public/era.php` can show the error message it already has written for exactly this case.
- `ClaimsPage::getClaimStatuses()` catches the `ClaimRevException` base class, so an outage silently yields an empty status dropdown on the Claims tab. Preserved verbatim rather than narrowed, since changing it alters what `public/claims.php` renders.
- `PaymentAdvicePage::getPaymentAdviceById()` has no catch at any layer, and `public/payment_advice_post.php` calls it without one either, so an outage during payment posting produces a PHP fatal rather than that endpoint's JSON error shape.
- `ClaimUpload` constructs `X12RemoteTracker`, which is OpenEMR core code extending `BaseService` — whose constructor calls `OEGlobalsBag::getKernel()`, absent on 8.0.x. If that reading is right, auto-send of claim files is already broken on 8.0.x independently of this module, and cannot be fixed from here. Worth confirming on the 8.0.x test container.
- `ClaimUpload` calls `file_get_contents()` unsuppressed on a claim file it then checks for `false`, so a missing file emits a PHP warning into the error log on a path the code already handles.
- The static entry-point wrappers are not directly covered by tests. Reaching one means calling `ClaimRevApi::makeFromGlobals()`, which resolves `KernelCompat`, `Bootstrap`, and `GlobalConfig` — a chain the test stubs do not yet fake. The instance methods behind each wrapper are covered; what is untested is the wrapper's own catch, most notably `ClaimsPage::getClaimStatuses()` returning an empty list on outage. Closing this needs a `Kernel` stub and `ServiceContainer::getCrypto()` support.

# 2.1.7
Fix — enabling the module blanked the Patient Portal / API panel on the patient dashboard (and fatalled other pages) on OpenEMR 8.0.x:
- 2.1.4 moved kernel resolution to `Compat\KernelCompat::resolve()` to avoid the direct `OEGlobalsBag::getInstance()->getKernel()` call that fatals on 8.0.x (core's `OEGlobalsBag` there has no `getKernel()`), but that migration only covered the `src/` service layer. Eleven call sites still called `getKernel()` directly: `templates/eligibility.php` and ten `public/*.php` entry points (`claims`, `claim_requeue`, `claim_status`, `claim_sync_status`, `eligibility_chat`, `era`, `EraDownload`, `payment_advice`, `payment_advice_post`, `reconciliation`). On 8.0.x these still threw "Call to undefined method OEGlobalsBag::getKernel()". The eligibility template renders inside the core demographics page via a `RenderEvent` listener (`Bootstrap::renderEligibilitySection`), so its fatal aborted the whole page render and the Patient Portal / API panel — emitted after it — vanished; disabling the module made the panel reappear. Reported by a client on 8.0.x.
- Fix: route all eleven remaining call sites through `KernelCompat::resolve()->getEventDispatcher()`, completing the 2.1.4 migration. Verified on the 8.0.0.3 test container (patient dashboard renders, Portal/API panel present, eligibility section loads).
- Defense in depth: wrap the eligibility-section `include` in `Bootstrap::renderEligibilitySection` in a `try/catch (\Throwable)` fault boundary. A render fault in the module's demographics panel now logs via `error_log` and degrades to an inline notice instead of blanking adjacent core panels — the same isolation rationale as the 2.1.5 calendar fix. (`\Throwable`, not `\Exception`, since an undefined-method fatal is an `Error`.)

# 2.1.6
Fix — appointments invisible in calendar week/day view when eligibility indicators are enabled:
- A second, independent defect in the calendar eligibility indicator (distinct from the 2.1.5 crash fix). The day/week calendar template treats an event's `eventViewClass` as a full replacement for the core CSS class (`$evtClass = $event['eventViewClass'] ?? $evtClass` in `views/day/ajax_template.html`), not an addition. The core class for an appointment is `event_appointment`, which in `ajax_calendar_sass.scss` supplies `z-index: 2` and `background-color: white`. `CalendarEligibilityIndicator::filterCalendarEvents` set `eventViewClass` to only the eligibility class (e.g. `event_elig_active`), so the appointment `<div>` lost `event_appointment` and dropped behind the calendar grid — appointments appeared to vanish in week and day view (month view uses a different template and was unaffected). Reported by a provider who traced it to the event div losing its z-index.
- Fix: `mergeEventViewClass` now preserves a base class — the existing `eventViewClass` if another listener set one, otherwise `event_appointment` — and appends the eligibility class to it, so the appointment keeps its stacking and fill while still getting the eligibility border.

# 2.1.5
Critical fix — installing the module could make all calendar appointments disappear:
- The calendar eligibility indicator (`CalendarEligibilityIndicator::filterCalendarEvents`, enabled by "Enable Calendar Eligibility Indicators") listens on OpenEMR's `CalendarUserGetEventsFilter`. Core dispatches that filter inside `postcalendar_userapi_pcGetEvents()` with no error handling, then returns whatever the listeners produce. The listener ran an unguarded `SELECT ... FROM mod_claimrev_eligibility` (referencing `payer_responsibility`, `last_checked`, `create_date`, `individual_json`, `status`). On an install whose `mod_claimrev_eligibility` schema was out of date (missing column) or otherwise unhappy, that query threw — and because core has no try/catch around the dispatch, the exception aborted the whole calendar event fetch, so **every appointment vanished from the calendar**. Disabling the module removed the listener and the appointments reappeared, which is why the symptom looked like the module was deleting appointments. It never touched appointment data.
- Fix: wrap the indicator logic in a fault boundary. A cosmetic color indicator must never be able to remove appointments, so `filterCalendarEvents` now delegates to `applyEligibilityIndicators` inside a `try/catch (\Throwable)`; on any failure it logs via `error_log` and returns the events unmodified. The calendar always renders; at worst the eligibility colors are missing.

# 2.1.4
Cross-version compatibility fix:
- Resolve the OpenEMR kernel via a new `Compat\KernelCompat::resolve()` helper instead of calling `OEGlobalsBag::getInstance()->getKernel()` directly. `getKernel()` only exists on core's flex/master line; the 8.0.x patch releases ship an `OEGlobalsBag` without it. Because the real class is present on 8.0.x, the `OEGlobalsBagShim` swap never activates there, so the direct call fatalled with "Call to undefined method OEGlobalsBag::getKernel()" during login bootstrap — taking the whole site to a 500. The helper reads the kernel from the `'kernel'` global (with a type guard), exactly as flex's `getKernel()` does internally, so the same binary works on 7.x, 8.0.x, and flex. Fixes the regression introduced in 2.1.3.

# 2.1.3
Cross-version compatibility and security hardening:
- Read stored credentials with `CryptoGen::decryptStandard` instead of `decryptFromDatabase`. The newer helper was added to OE core in the 8.x line but does not exist on OE 7.x; reverting to `decryptStandard` lets the same module binary work on both branches.
- Close findings from the external Aisle Analyzer security review of PR #11265: tighten IDOR and CSRF gaps on AJAX endpoints, refetch ERA and claim status server-side rather than trusting the browser to echo them back, and tighten property-access hardening on several response shapes.

Test mode coverage extended to every gated page:
- ERA tab and `EraDownload` short-circuit to mock data when test mode is enabled, gated by the global setting (the per-tab checkbox is removed).
- Payment Advice tab reads the test-mode global directly; per-tab checkbox removed.
- Reconciliation tab returns mock rows via `ReconciliationMockService`.
- Eligibility Chat returns mock AI answers in test mode.
- `claim_sync_status` and `claim_requeue` short-circuit cleanly without contacting the API.
- README's test-mode coverage row documents every gated page.

Maintenance:
- Rector/PHPStan cleanups across the module.
- Fix `STATUS_UPLOAD_ERROR` constant typo.
- Miscellaneous narrowing of array/object access patterns flagged by PHPStan.

# 2.1.2
Bug fixes:
- Send `serviceTypeCodes` as a JSON array (`List<string>`) instead of a comma-separated string. The ClaimRev API tightened request validation and started rejecting the old shape with HTTP 400, breaking Check Now eligibility requests. Empty configuration still asks for all benefits.
- Always emit `isRevenueToolsPayerId: false` on each payer in the eligibility request so the API can disambiguate ClaimRev-internal payer IDs from clearinghouse payer numbers.
- Make MBI Finder mutually exclusive with Eligibility (matches Coverage Discovery). Drop the `payers` array from the request when only non-eligibility products are selected, since the API ignores it for those products and the presence corrupts MBI Finder results. When MBI Finder is requested, copy the subscriber number to the top-level `subscriberId` field.
- Render Coverage Discovery results with the full Quick Info / Deductibles / Benefits / Medicare / Validations layout used by Eligibility. The API returns the same `SharpRevenueEligibilityResponse` shape for both products, but the old Coverage Discovery view only showed the flat top-level coverage fields and dropped the nested `mapped271` data.
- Allow Coverage Discovery, Demographics, and MBI Finder to run on a patient with no insurance on file. These products query the payer using patient demographics and don't need a payer row, but the form previously rendered nothing without insurance and the backend returned "No insurance data found for patient" if a check was somehow submitted. The form now shows a "No Insurance" tab that exposes those three products (without the Eligibility option), and `EligibilityObjectCreator::buildObject` falls back to a patient-data-only request in that case.
- Stop intermittently popping "Error communicating with server" on `Check Now`. The eligibility AJAX endpoint can sit through a Cloud Run cold start (~60s) plus a `retryLater` poll loop (~60s) on Coverage Discovery, which exceeded PHP's default 30 second `max_execution_time`; PHP killed the script mid-flight and the browser saw a non-JSON response. Bump `set_time_limit` to 180s on the eligibility and appointment Check Now endpoints, set explicit Guzzle `connect_timeout`/`timeout` (30s/60s) on the auth and main API clients so a stuck call can't burn the whole budget, and retry the OAuth token POST up to two extra times with brief backoff to absorb transient B2C hiccups.
- Add a "Reset" button next to "Check Now" on the patient's eligibility tab. Clicking it (after a confirm prompt) deletes every cached eligibility row for that patient across all payer responsibilities, so testers can re-run a check from a clean slate without poking the database directly.

# 2.1.1
Maintenance release: apply phpcbf style fixes, rector modernization, refresh PHPStan baseline, and refactor CSV downloads + migration helpers to avoid Semgrep XSS/SQLi false positives. No functional changes.

# 2.1.0
Adds patient balance, KPI dashboard, AR aging report, denial analytics, recoupment report, eligibility sweep with calendar indicators and appointment filters, payment-advice posting, claim status dashboard with timeline, reconciliation page, and OpenEMR 7.x compatibility shims.

# 1.0.12
Added new setup helpers to stop the sftp service from interfering with the file sending service of this module.
