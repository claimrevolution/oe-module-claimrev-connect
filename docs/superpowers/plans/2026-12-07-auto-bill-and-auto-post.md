# Auto-bill and ERA Auto-post Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Claims for encounters a user marks "Ready to bill" are generated and sent to ClaimRev with nobody in Billing Manager, and ERAs post to OpenEMR automatically according to ClaimRev's ERA classification. Both ship in module version 2.3.0.

**Architecture:** Two new background services (`ClaimRev_Auto_Bill`, `ClaimRev_Auto_Post`) are thin global-function wrappers around namespaced services. Each service runs under a configured automation user (the session's `authUserID` is swapped for the run), takes a MySQL named lock, and drives **core** code: `BillingProcessor` with the X12 task for claims, and the module's existing `PaymentAdvicePostingService::preview()` / `batchPost()` for ERAs. All decisions (what to send, what to post) live in small pure classes that are unit tested; the SQL/core-facing classes are thin and covered by the integration checklist. No core OpenEMR file changes.

**Tech Stack:** PHP 8.2, OpenEMR module APIs (events, globals, background services), PHPUnit 11 with the module's hand-written core stubs (`tests/Stubs`), MySQL, vanilla JS (no build step).

**Specs:**
- `docs/superpowers/specs/2026-12-07-auto-send-claims-design.md` (Part 1)
- `docs/superpowers/specs/2026-12-07-era-auto-post-design.md` (Part 2)

---

## Conventions for every task

- Run tests from the repo root: `vendor/bin/phpunit` (all) or `vendor/bin/phpunit --filter <TestClass>`.
- Every new PHP file starts with the module's standard header block and `declare(strict_types=1);`, namespace `OpenEMR\Modules\ClaimRevConnector` (tests: `OpenEMR\Modules\ClaimRevConnector\Tests\Unit`). Copy the header from `src/EligibilitySweepService.php` and change the description line.
- Tests that touch the stubs call `\ClaimRevStubState::reset();` in `setUp()`. `QueryUtils` stub calls return queued values from `\ClaimRevStubState::$queryResults` in call order and record every query in `\ClaimRevStubState::$queries`.
- Use `TypeCoerce::asString/asInt/asFloat/asBool` for every value read from arrays, DB rows or globals (the codebase runs PHPStan at a strict level).
- Commit after every task with the message shown, ending with:
  `Co-Authored-By: Claude Opus 5.5 (1M context) <noreply@anthropic.com>`

## File map

**Created (src/)**

| File | Responsibility |
|---|---|
| `ModuleSession.php` | Read/write the OpenEMR session on 7.x and 8.x (SessionWrapperFactory or `$_SESSION`) |
| `NamedLock.php` | `GET_LOCK` / `RELEASE_LOCK` helper |
| `AutomationState.php` | Key/value rows in `mod_claimrev_automation_state` (last-run times, ERA cursor, failure counter) |
| `AutomationUser.php` | Resolve the configured automation user, list users for the setting, run a callable as that user |
| `AutomationNotifier.php` | One summary pnote per run to the notification recipients |
| `BillingFingerprint.php` | Normalize and hash an encounter's active billing lines |
| `ReadyToBillState.php` | State name constants |
| `ReadyToBillRepository.php` | All SQL on `mod_claimrev_ready_to_bill` |
| `ReadyToBillView.php` | Turn a flag row into a status + label for the UI (pure) |
| `ReadyToBillUi.php` | Event listeners: add the JS to the fee sheet / encounter page, render the encounter panel host |
| `AutoBillCheck.php` | Pure decision: generate / skip / hold / nothing, for one encounter |
| `AutoBillFacts.php` | SQL + core lookups that build the facts `AutoBillCheck` needs |
| `ClaimGenerator.php` | Interface: generate an 837 for a list of claims |
| `CoreClaimGenerator.php` | `ClaimGenerator` backed by core `BillingProcessor` |
| `AutoBillService.php` | The auto-bill run |
| `ClaimRev_Auto_Bill_Service.php` | Global function `start_claimrev_auto_bill()` for background_services |
| `CrossoverDetector.php` | Pure: crossover detection, payer level, next level to queue |
| `AutoPostClassifier.php` | Pure: post or hold, and why |
| `EraExceptionRepository.php` | All SQL on `mod_claimrev_era_exceptions` |
| `AutoPostService.php` | The auto-post run (day cursor, pages, recheck) |
| `ClaimRev_Auto_Post_Service.php` | Global function `start_claimrev_auto_post()` |
| `AutomationDashboardService.php` | Counts for the two dashboard cards and the automation page |

**Created (other)**

| File | Responsibility |
|---|---|
| `public/ready_to_bill.php` | JSON endpoint: state / mark / clear for the session's encounter |
| `public/assets/js/ready-to-bill.js` | The Ready-to-bill panel on the encounter page and the fee sheet |
| `public/automation.php` | Lists behind the dashboard cards (flags by state, held ERAs) |
| `public/automation_action.php` | JSON endpoint: clear a flag, dismiss a held ERA |
| `tests/Unit/*Test.php` | One test class per pure/stub-testable class (named in each task) |

**Modified**

| File | Change |
|---|---|
| `table.sql` | Three tables, two background service rows |
| `src/GlobalConfig.php` | Nine settings, automation-user dropdown |
| `src/Bootstrap.php` | Register Ready-to-bill listeners; version 2.3.0 |
| `src/PaymentAdvicePostingService.php` | Crossover + tertiary queuing; batch-post 19/20/21 |
| `src/ClaimStatusSyncService.php` | Mark the flag row `rejected` |
| `public/index.php` | Two dashboard cards |
| `CHANGELOG.md`, `README.md` | Release notes, settings table |
| `docs/superpowers/specs/2026-12-07-era-auto-post-design.md` | Two small corrections (Task 24) |

---

## Task 0: Release branch and verification spikes

The design rests on three facts that can only be checked on a running OpenEMR. Check them first; if one fails, stop and report before building on it.

**Files:** none committed except the branch.

- [ ] **Step 1: Create the release branch**

```bash
git checkout main && git pull
git checkout -b release/2.3.0
```

- [ ] **Step 2: Find the local OpenEMR container**

```bash
docker ps --format '{{.Names}}  {{.Image}}'
```
Expected: one OpenEMR container (the local install mounts `C:\github\openemr_fork`). Use its name as `<oe>` below.

- [ ] **Step 3: Spike — can `BillingProcessor` generate an 837 from a CLI/background context?**

Pick a test encounter with unbilled lines whose primary insurer routes to the ClaimRev partner (Billing Manager shows it). Note its `pid`, `encounter`, partner id and payer id. Write this file **in the scratchpad, not the repo**, copy it into the container and run it. `btn-validate` = validate only: it prints the 837 and does **not** mark anything billed.

```php
<?php
// spike-billing.php — run: php spike-billing.php <pid> <encounter> <partnerId> <payerId>
$_GET['site'] = 'default';
$ignoreAuth = true;
require_once '/var/www/localhost/htdocs/openemr/interface/globals.php';
[$_, $pid, $enc, $partner, $payer] = $argv;
$post = [
    'bn_x12' => '1',
    'btn-validate' => '1',
    'claims' => ["$pid-$enc" => ['bill' => '1', 'partner' => $partner, 'payer' => 'p' . $payer]],
];
ob_start();
$logger = (new \OpenEMR\Billing\BillingProcessor\BillingProcessor($post))->execute();
$out = ob_get_clean();
echo (str_contains($out, 'ISA*') ? "OK: 837 generated\n" : "NO 837 IN OUTPUT\n");
print_r($logger->bill_info());
```

```bash
docker cp <scratchpad>/spike-billing.php <oe>:/tmp/spike-billing.php
docker exec <oe> php /tmp/spike-billing.php 1 5 2 3
```
Expected: `OK: 837 generated` and no fatal error. If it fails on the session (`getActiveSession`, `SessionUtil`), record the exact error: Task 9's `CoreClaimGenerator` must then start a session before calling core, and that becomes the first step of Task 9.

- [x] **Step 4: Spike — does `SearchPaymentInfo` page with `pageIndex`?**

> **Answered (2026-12-07, from the ClaimRev server source):** yes. The server derives `Skip = PageIndex * PageSize`, so `pageIndex` pages; no `skip` property is needed. Caveat found at the same time: it sorts only by `{PayerName, ReceivedDate}`, so advices from one 835 tie and pages can overlap or omit rows. Task 18 therefore treats a day as complete only when the unique advices read reach `totalRecords` (see the spec's "Advance the cursor" and "Server-side follow-ups").

On the module's Payment Advice page, search a date range with more than 50 results, open the browser dev tools Network tab, and compare the results of page 1 and page 2 (the page's own pager sends `pageIndex`). Expected: different advices on each page. If page 2 repeats page 1, ClaimRev expects `skip` instead; record it, and in Task 18 set `$model->pagingSearch` so the request carries `skip = pageIndex * 50` (add a `public int $skip = 0;` property to `PagingSearchModel`).

- [ ] **Step 5: Spike — the advice payload carries `eraClassification` and `paymentInfo.crossoverCarrier`**

In the same Network tab, open one `SearchPaymentInfo` response. Expected: each result has a top-level `eraClassification` string and `paymentInfo.crossoverCarrier` (object or null). If the classification is missing, stop: Part 2 depends on it.

- [ ] **Step 6: Record the results**

Write the three outcomes (pass/fail + any error text) at the top of the PR description draft you'll use in Task 25. Nothing to commit.

---

## Task 1: Schema

**Files:**
- Modify: `table.sql` (append at the end)

- [ ] **Step 1: Append the tables and background services to `table.sql`**

```sql

-- Auto-bill: Ready-to-bill flags (one row per encounter)
#IfNotTable mod_claimrev_ready_to_bill
CREATE TABLE `mod_claimrev_ready_to_bill` (
    `id` INT(11) PRIMARY KEY AUTO_INCREMENT NOT NULL,
    `pid` BIGINT(20) NOT NULL,
    `encounter` BIGINT(20) NOT NULL,
    `marked_by` INT(11) NOT NULL,
    `marked_at` DATETIME NOT NULL,
    `fingerprint` CHAR(64) NOT NULL COMMENT 'sha256 of the active billing lines when marked',
    `state` VARCHAR(20) NOT NULL DEFAULT 'waiting' COMMENT 'waiting|held_changed|skipped|error|sent|forwarded|rejected',
    `state_reason` TEXT DEFAULT NULL,
    `attempts` TINYINT NOT NULL DEFAULT 0,
    `sent_level_1_at` DATETIME DEFAULT NULL,
    `sent_level_2_at` DATETIME DEFAULT NULL,
    `sent_level_3_at` DATETIME DEFAULT NULL,
    `last_x12_filename` VARCHAR(255) NOT NULL DEFAULT '',
    `updated_at` DATETIME DEFAULT NULL,
    UNIQUE KEY `uk_pid_encounter` (`pid`, `encounter`),
    KEY `idx_state` (`state`)
) ENGINE=InnoDB;
#EndIf

-- Auto-post: ERAs held for a person (one row per payment advice)
#IfNotTable mod_claimrev_era_exceptions
CREATE TABLE `mod_claimrev_era_exceptions` (
    `id` INT(11) PRIMARY KEY AUTO_INCREMENT NOT NULL,
    `payment_advice_id` VARCHAR(64) NOT NULL,
    `pid` BIGINT(20) DEFAULT NULL,
    `encounter` BIGINT(20) DEFAULT NULL,
    `reason` VARCHAR(40) NOT NULL,
    `detail` TEXT DEFAULT NULL,
    `era_classification` VARCHAR(40) NOT NULL DEFAULT '',
    `claim_status_code` VARCHAR(4) NOT NULL DEFAULT '',
    `amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `attempts` TINYINT NOT NULL DEFAULT 0 COMMENT 'post_error retries only',
    `first_seen_at` DATETIME NOT NULL,
    `last_seen_at` DATETIME NOT NULL,
    UNIQUE KEY `uk_payment_advice` (`payment_advice_id`),
    KEY `idx_reason` (`reason`)
) ENGINE=InnoDB;
#EndIf

-- Automation key/value state (last-run times, ERA cursor, failure counters)
#IfNotTable mod_claimrev_automation_state
CREATE TABLE `mod_claimrev_automation_state` (
    `name` VARCHAR(64) PRIMARY KEY NOT NULL,
    `value` VARCHAR(255) NOT NULL DEFAULT '',
    `updated_at` DATETIME DEFAULT NULL
) ENGINE=InnoDB;
#EndIf

-- The services tick every 5 minutes; each one gates itself on its own interval setting and on/off switch.
#IfNotRow background_services name ClaimRev_Auto_Bill
INSERT INTO `background_services` (`name`, `title`, `active`, `running`, `next_run`, `execute_interval`, `function`, `require_once`, `sort_order`) VALUES
('ClaimRev_Auto_Bill', 'ClaimRev Auto-bill (Ready to bill)', 1, 0, '2017-05-09 17:39:10', 5, 'start_claimrev_auto_bill', '/interface/modules/custom_modules/oe-module-claimrev-connect/src/ClaimRev_Auto_Bill_Service.php', 100);
#Endif

#IfNotRow background_services name ClaimRev_Auto_Post
INSERT INTO `background_services` (`name`, `title`, `active`, `running`, `next_run`, `execute_interval`, `function`, `require_once`, `sort_order`) VALUES
('ClaimRev_Auto_Post', 'ClaimRev ERA Auto-post', 1, 0, '2017-05-09 17:39:10', 5, 'start_claimrev_auto_post', '/interface/modules/custom_modules/oe-module-claimrev-connect/src/ClaimRev_Auto_Post_Service.php', 100);
#Endif
```

- [ ] **Step 2: Check the migration parser accepts it**

`ClaimRevModuleSetup::runMigrations()` reads `table.sql` line by line, handles `#IfNotTable` / `#IfNotRow` / `#EndIf` / `#Endif`, skips `--` comment lines, and executes on a trailing `;`. Confirm by eye: every statement ends with `;` on its own last line, and no comment sits inside a statement after a column (a `COMMENT '...'` clause is SQL, not a comment, and is fine).

Run: `vendor/bin/phpunit`
Expected: all existing tests still PASS (nothing reads table.sql in unit tests; this guards against an accidental edit elsewhere).

- [ ] **Step 3: Commit**

```bash
git add table.sql
git commit -m "feat(auto-bill): schema for ready-to-bill flags, ERA exceptions, automation state"
```

---

## Task 2: ModuleSession and NamedLock

**Files:**
- Create: `src/ModuleSession.php`, `src/NamedLock.php`
- Test: `tests/Unit/ModuleSessionTest.php`, `tests/Unit/NamedLockTest.php`

- [ ] **Step 1: Write the failing tests**

`tests/Unit/ModuleSessionTest.php`:
```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use PHPUnit\Framework\TestCase;

final class ModuleSessionTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testSetGetHasRemoveUseTheNativeSessionWhenNoWrapperExists(): void
    {
        self::assertFalse(ModuleSession::has('authUserID'));
        ModuleSession::set('authUserID', 7);
        self::assertTrue(ModuleSession::has('authUserID'));
        self::assertSame(7, ModuleSession::get('authUserID'));
        ModuleSession::remove('authUserID');
        self::assertFalse(ModuleSession::has('authUserID'));
        self::assertNull(ModuleSession::get('authUserID'));
    }
}
```

`tests/Unit/NamedLockTest.php`:
```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\NamedLock;
use PHPUnit\Framework\TestCase;

final class NamedLockTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testAcquireReturnsTrueOnlyWhenMysqlGrantsTheLock(): void
    {
        \ClaimRevStubState::$queryResults = [1, 0, null];
        self::assertTrue(NamedLock::acquire('x'));
        self::assertFalse(NamedLock::acquire('x'));
        self::assertFalse(NamedLock::acquire('x'));
        self::assertStringContainsString('GET_LOCK(?, 0)', \ClaimRevStubState::$queries[0]['sql']);
        self::assertSame(['x'], \ClaimRevStubState::$queries[0]['binds']);
    }

    public function testReleaseIssuesReleaseLock(): void
    {
        NamedLock::release('x');
        self::assertStringContainsString('RELEASE_LOCK(?)', \ClaimRevStubState::$queries[0]['sql']);
    }
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `vendor/bin/phpunit --filter 'ModuleSessionTest|NamedLockTest'`
Expected: FAIL — classes not found.

- [ ] **Step 3: Implement**

`src/ModuleSession.php` (body after header/namespace):
```php
/**
 * The OpenEMR session, on every version the module supports. 8.x exposes a
 * Symfony session through SessionWrapperFactory; 7.x and the unit tests use
 * $_SESSION. Same fallback CsrfHelper uses.
 */
final class ModuleSession
{
    private static function wrapper(): ?object
    {
        if (class_exists(\OpenEMR\Common\Session\SessionWrapperFactory::class)) {
            return \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
        }
        return null;
    }

    public static function get(string $key): mixed
    {
        $session = self::wrapper();
        if ($session !== null) {
            return $session->get($key);
        }
        return $_SESSION[$key] ?? null;
    }

    public static function has(string $key): bool
    {
        $session = self::wrapper();
        if ($session !== null) {
            return (bool) $session->has($key);
        }
        return isset($_SESSION) && array_key_exists($key, $_SESSION);
    }

    public static function set(string $key, mixed $value): void
    {
        $session = self::wrapper();
        if ($session !== null) {
            $session->set($key, $value);
            return;
        }
        $_SESSION[$key] = $value;
    }

    public static function remove(string $key): void
    {
        $session = self::wrapper();
        if ($session !== null) {
            $session->remove($key);
            return;
        }
        unset($_SESSION[$key]);
    }
}
```

`src/NamedLock.php`:
```php
use OpenEMR\Common\Database\QueryUtils;

/**
 * MySQL named locks, so two runs of the same background service (two cron
 * ticks, or a cron tick plus a browser-triggered run) never overlap.
 */
final class NamedLock
{
    /** Try once, no waiting. True only when this connection now holds the lock. */
    public static function acquire(string $name): bool
    {
        return TypeCoerce::asInt(QueryUtils::fetchSingleValue('SELECT GET_LOCK(?, 0) AS l', 'l', [$name])) === 1;
    }

    public static function release(string $name): void
    {
        QueryUtils::sqlStatementThrowException('DO RELEASE_LOCK(?)', [$name]);
    }
}
```

- [ ] **Step 4: Run them to see them pass**

Run: `vendor/bin/phpunit --filter 'ModuleSessionTest|NamedLockTest'`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add src/ModuleSession.php src/NamedLock.php tests/Unit/ModuleSessionTest.php tests/Unit/NamedLockTest.php
git commit -m "feat(auto-bill): session and named-lock helpers"
```

---

## Task 3: AutomationState

**Files:**
- Create: `src/AutomationState.php`
- Test: `tests/Unit/AutomationStateTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use PHPUnit\Framework\TestCase;

final class AutomationStateTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testGetReturnsNullWhenThereIsNoRow(): void
    {
        self::assertNull(AutomationState::get('auto_post_cursor'));
    }

    public function testGetReturnsTheStoredValue(): void
    {
        \ClaimRevStubState::$queryResults = ['2026-12-01'];
        self::assertSame('2026-12-01', AutomationState::get('auto_post_cursor'));
    }

    public function testSetUpserts(): void
    {
        AutomationState::set('auto_post_cursor', '2026-12-02');
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $q['sql']);
        self::assertSame(['auto_post_cursor', '2026-12-02'], $q['binds']);
    }

    public function testIsDueWhenNeverRun(): void
    {
        self::assertTrue(AutomationState::isDue('auto_bill_last_run', 60, strtotime('2026-12-07 10:00:00')));
    }

    public function testIsDueRespectsTheInterval(): void
    {
        \ClaimRevStubState::$queryResults = ['2026-12-07 09:30:00', '2026-12-07 09:00:00'];
        $now = strtotime('2026-12-07 10:00:00');
        self::assertFalse(AutomationState::isDue('auto_bill_last_run', 60, $now));
        self::assertTrue(AutomationState::isDue('auto_bill_last_run', 60, $now));
    }

    public function testUnparseableTimestampCountsAsDue(): void
    {
        \ClaimRevStubState::$queryResults = ['garbage'];
        self::assertTrue(AutomationState::isDue('auto_bill_last_run', 60, time()));
    }
}
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter AutomationStateTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/AutomationState.php`**

```php
use OpenEMR\Common\Database\QueryUtils;

/**
 * Small key/value store for the automation services: last-run times, the
 * ERA auto-post day cursor, and the fetch-failure counter.
 */
final class AutomationState
{
    public const AUTO_BILL_LAST_RUN = 'auto_bill_last_run';
    public const AUTO_POST_LAST_RUN = 'auto_post_last_run';
    public const AUTO_POST_CURSOR = 'auto_post_cursor';
    public const AUTO_POST_FETCH_FAILURES = 'auto_post_fetch_failures';

    public static function get(string $name): ?string
    {
        $value = QueryUtils::fetchSingleValue(
            'SELECT `value` FROM mod_claimrev_automation_state WHERE `name` = ?',
            'value',
            [$name]
        );
        return $value === null ? null : TypeCoerce::asString($value);
    }

    public static function set(string $name, string $value): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO mod_claimrev_automation_state (`name`, `value`, `updated_at`) VALUES (?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = NOW()',
            [$name, $value]
        );
    }

    /** True when $name has never been set, or was set at least $minutes ago. */
    public static function isDue(string $name, int $minutes, int $now): bool
    {
        $last = self::get($name);
        if ($last === null) {
            return true;
        }
        $lastTs = strtotime($last);
        if ($lastTs === false) {
            return true;
        }
        return $lastTs + ($minutes * 60) <= $now;
    }
}
```

- [ ] **Step 4: Run to see it pass**

Run: `vendor/bin/phpunit --filter AutomationStateTest`
Expected: PASS (6 tests).

- [ ] **Step 5: Commit**

```bash
git add src/AutomationState.php tests/Unit/AutomationStateTest.php
git commit -m "feat(auto-bill): automation key/value state"
```

---

## Task 4: Settings

**Files:**
- Modify: `src/GlobalConfig.php` (constants after line 58; entries in `getGlobalSettingSectionConfiguration()` before the `// --- Override settings` comment; the `@return` docblock of that method)

The automation-user dropdown needs `AutomationUser::userOptions()`, which Task 5 creates. To keep this task green on its own, Task 4 adds the setting as plain text and Task 5 switches it to the dropdown.

- [ ] **Step 1: Add the constants** (after `CONFIG_ENABLE_CALENDAR_INDICATORS`)

```php
    public const CONFIG_ENABLE_AUTO_BILL = 'oe_claimrev_enable_auto_bill';
    public const CONFIG_AUTO_BILL_INTERVAL = 'oe_claimrev_auto_bill_interval';
    public const CONFIG_AUTO_BILL_UNFLAGGED_DAYS = 'oe_claimrev_auto_bill_unflagged_days';
    public const CONFIG_ENABLE_AUTO_POST = 'oe_claimrev_enable_auto_post';
    public const CONFIG_AUTO_POST_INTERVAL = 'oe_claimrev_auto_post_interval';
    public const CONFIG_AUTO_POST_CLASSIFICATIONS = 'oe_claimrev_auto_post_classifications';
    public const CONFIG_AUTO_POST_MAX_PAGES = 'oe_claimrev_auto_post_max_pages';
    public const CONFIG_AUTO_POST_LOOKBACK_DAYS = 'oe_claimrev_auto_post_lookback_days';
    public const CONFIG_AUTOMATION_USER = 'oe_claimrev_automation_user';
```

- [ ] **Step 2: Add the settings** (insert before `// --- Override settings`)

```php
            // --- Automation (auto-bill and ERA auto-post) ---
            self::CONFIG_AUTOMATION_USER => [
                'title' => 'Automation User',
                'description' => 'OpenEMR user that automatic claim generation and ERA posting are recorded under. Required for auto-bill and auto-post to run.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '',
            ],
            self::CONFIG_ENABLE_AUTO_BILL => [
                'title' => 'Enable Auto-bill',
                'description' => 'Generate claims automatically for encounters marked Ready to bill. Claim files are uploaded only when Auto Send Claim Files is also on.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CONFIG_AUTO_BILL_INTERVAL => [
                'title' => 'Auto-bill Interval (minutes)',
                'description' => 'Minutes between auto-bill runs. Minimum 5.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '60',
            ],
            self::CONFIG_AUTO_BILL_UNFLAGGED_DAYS => [
                'title' => 'Not-flagged Warning (days)',
                'description' => 'Encounters with unbilled charges and no Ready flag older than this many days are listed on the dashboard.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '3',
            ],
            self::CONFIG_ENABLE_AUTO_POST => [
                'title' => 'Enable ERA Auto-post',
                'description' => 'Post ERAs to OpenEMR automatically when their ClaimRev ERA classification is in the list below.',
                'type' => GlobalSetting::DATA_TYPE_BOOL,
                'default' => '',
            ],
            self::CONFIG_AUTO_POST_INTERVAL => [
                'title' => 'ERA Auto-post Interval (minutes)',
                'description' => 'Minutes between auto-post runs. Minimum 5.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '60',
            ],
            self::CONFIG_AUTO_POST_CLASSIFICATIONS => [
                'title' => 'ERA Classifications to Auto-post',
                'description' => 'Comma-separated. Standard values: Paid, PartiallyPaid, PatientResponsibility, Capitation, PartiallyDenied, Denied, Pending. Anything not listed is held for review.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => 'Paid,PartiallyPaid,PatientResponsibility,Capitation',
            ],
            self::CONFIG_AUTO_POST_MAX_PAGES => [
                'title' => 'ERA Auto-post Pages per Run',
                'description' => 'Pages of 50 ERAs read per run.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '5',
            ],
            self::CONFIG_AUTO_POST_LOOKBACK_DAYS => [
                'title' => 'ERA Auto-post First-run Lookback (days)',
                'description' => 'How far back the first auto-post run starts. Later runs continue from where the last one stopped.',
                'type' => GlobalSetting::DATA_TYPE_TEXT,
                'default' => '30',
            ],
```

- [ ] **Step 3: Widen the `@return` type** of `getGlobalSettingSectionConfiguration()`

```php
    /**
     * @return array<string, array{title: string, description: string, type: string|array<string, string>, default: string}>
     */
```

- [ ] **Step 4: Run the tests**

Run: `vendor/bin/phpunit`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add src/GlobalConfig.php
git commit -m "feat(auto-bill): automation settings"
```

---

## Task 5: AutomationUser

**Files:**
- Create: `src/AutomationUser.php`
- Modify: `src/GlobalConfig.php` (automation user entry → dropdown)
- Test: `tests/Unit/AutomationUserTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutomationUser;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use PHPUnit\Framework\TestCase;

final class AutomationUserTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $_SESSION = [];
    }

    public function testResolveReturnsNullWhenTheSettingIsEmpty(): void
    {
        self::assertNull(AutomationUser::resolve());
        self::assertSame([], \ClaimRevStubState::$queries);
    }

    public function testResolveReturnsNullWhenTheUserIsMissingOrInactive(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTOMATION_USER] = '9';
        self::assertNull(AutomationUser::resolve());
        self::assertStringContainsString('active = 1', \ClaimRevStubState::$queries[0]['sql']);
    }

    public function testResolveReturnsTheUser(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_AUTOMATION_USER] = '9';
        \ClaimRevStubState::$queryResults = [['id' => 9, 'username' => 'claimrev-auto']];
        self::assertSame(['id' => 9, 'username' => 'claimrev-auto'], AutomationUser::resolve());
    }

    public function testRunAsSwapsTheSessionUserAndRestoresIt(): void
    {
        $_SESSION = ['authUserID' => 1, 'authUser' => 'admin'];
        $seen = AutomationUser::runAs(['id' => 9, 'username' => 'claimrev-auto'], fn () => [$_SESSION['authUserID'], $_SESSION['authUser']]);
        self::assertSame([9, 'claimrev-auto'], $seen);
        self::assertSame(['authUserID' => 1, 'authUser' => 'admin'], $_SESSION);
    }

    public function testRunAsRemovesKeysThatWereNotThereBefore(): void
    {
        AutomationUser::runAs(['id' => 9, 'username' => 'claimrev-auto'], fn () => null);
        self::assertSame([], $_SESSION);
    }

    public function testRunAsRestoresEvenWhenTheCallableThrows(): void
    {
        $_SESSION = ['authUserID' => 1, 'authUser' => 'admin'];
        try {
            AutomationUser::runAs(['id' => 9, 'username' => 'x'], function (): void {
                throw new \RuntimeException('boom');
            });
            self::fail('expected exception');
        } catch (\RuntimeException) {
        }
        self::assertSame(['authUserID' => 1, 'authUser' => 'admin'], $_SESSION);
    }

    public function testUserOptionsStartsWithNotSetAndLabelsUsers(): void
    {
        \ClaimRevStubState::$queryResults = [[
            ['id' => 9, 'username' => 'claimrev-auto', 'fname' => 'ClaimRev', 'lname' => 'Auto'],
        ]];
        self::assertSame(['' => '(not set)', '9' => 'Auto, ClaimRev (claimrev-auto)'], AutomationUser::userOptions());
    }

    public function testUserOptionsSurvivesADatabaseError(): void
    {
        \ClaimRevStubState::$queryResults = [new \RuntimeException('no db')];
        self::assertSame(['' => '(not set)'], AutomationUser::userOptions());
    }
}
```

The last test needs the `fetchRecords` stub to throw a queued `Throwable`. Check `tests/Stubs/OpenEMR/Common/Database/QueryUtils.php`: if `fetchRecords` returns a queued exception object instead of throwing it, add this to the stub's `fetchRecords` (and nothing else):

```php
        $next = \ClaimRevStubState::nextQueryResult([]);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        /** @var list<array<string, mixed>> */
        return $next;
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter AutomationUserTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/AutomationUser.php`**

```php
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

/**
 * The OpenEMR user the automation services act as. Core billing and posting
 * code reads the acting user from the session (authUserID), so a run gives
 * core a session where the configured user is logged in, and puts the
 * original back after.
 * There is deliberately no fallback user: if the setting is empty or the user
 * is inactive, the services don't run.
 */
final class AutomationUser
{
    /** @return array{id: int, username: string}|null */
    public static function resolve(): ?array
    {
        $id = TypeCoerce::asInt(OEGlobalsBag::getInstance()->get(GlobalConfig::CONFIG_AUTOMATION_USER) ?? 0);
        if ($id <= 0) {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            "SELECT id, username FROM users WHERE id = ? AND active = 1 AND username <> ''",
            [$id]
        );
        if ($row === false) {
            return null;
        }
        return ['id' => TypeCoerce::asInt($row['id'] ?? 0), 'username' => TypeCoerce::asString($row['username'] ?? '')];
    }

    /**
     * Options for the Automation User global (a select). Built while globals
     * load on every page, so it must never throw.
     *
     * @return array<string, string>
     */
    public static function userOptions(): array
    {
        $options = ['' => '(not set)'];
        try {
            $rows = QueryUtils::fetchRecords(
                "SELECT id, username, fname, lname FROM users WHERE active = 1 AND username <> '' ORDER BY lname, fname"
            );
            foreach ($rows as $row) {
                $options[(string) TypeCoerce::asInt($row['id'] ?? 0)] = TypeCoerce::asString($row['lname'] ?? '')
                    . ', ' . TypeCoerce::asString($row['fname'] ?? '')
                    . ' (' . TypeCoerce::asString($row['username'] ?? '') . ')';
            }
        } catch (\Throwable) {
            return ['' => '(not set)'];
        }
        return $options;
    }

    /**
     * @template T
     * @param array{id: int, username: string} $user
     * @param callable(): T $fn
     * @return T
     */
    public static function runAs(array $user, callable $fn): mixed
    {
        // ModuleSession::runWithOverrides never writes the automation user
        // into a real user's stored session (8.x write-through sessions save
        // on every set; see the Task 1-3 review, P1).
        return ModuleSession::runWithOverrides(
            ['authUserID' => $user['id'], 'authUser' => $user['username']],
            $fn
        );
    }
}
```

- [ ] **Step 4: Switch the setting to the dropdown** in `src/GlobalConfig.php`

Replace `'type' => GlobalSetting::DATA_TYPE_TEXT,` in the `CONFIG_AUTOMATION_USER` entry with:

```php
                // An array type renders as a select in Administration > Globals.
                'type' => AutomationUser::userOptions(),
```

- [ ] **Step 5: Run the tests**

Run: `vendor/bin/phpunit`
Expected: all PASS (8 new).

- [ ] **Step 6: Commit**

```bash
git add src/AutomationUser.php src/GlobalConfig.php tests/Unit/AutomationUserTest.php tests/Stubs/OpenEMR/Common/Database/QueryUtils.php
git commit -m "feat(auto-bill): automation user setting and run-as"
```

---

## Task 6: AutomationNotifier

**Files:**
- Create: `src/AutomationNotifier.php`
- Test: `tests/Unit/AutomationNotifierTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutomationNotifier;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use PHPUnit\Framework\TestCase;

final class AutomationNotifierTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    public function testNothingIsSentWithoutLines(): void
    {
        AutomationNotifier::send('Auto-bill', []);
        self::assertSame([], \ClaimRevStubState::$pnotes);
    }

    public function testOneNotePerRecipientWithEveryLine(): void
    {
        \ClaimRevStubState::$globals[GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT] = 'admin; biller1';
        AutomationNotifier::send('Auto-bill', ['Encounter 5: changed since Ready', 'Encounter 6: Missing NPI']);
        self::assertCount(2, \ClaimRevStubState::$pnotes);
        self::assertSame('admin', \ClaimRevStubState::$pnotes[0]['assigned_to']);
        self::assertSame('biller1', \ClaimRevStubState::$pnotes[1]['assigned_to']);
        self::assertStringContainsString("ClaimRev: Auto-bill", \ClaimRevStubState::$pnotes[0]['text']);
        self::assertStringContainsString('- Encounter 6: Missing NPI', \ClaimRevStubState::$pnotes[0]['text']);
    }

    public function testDefaultsToAdmin(): void
    {
        AutomationNotifier::send('ERA auto-post', ['x']);
        self::assertSame('admin', \ClaimRevStubState::$pnotes[0]['assigned_to']);
    }
}
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter AutomationNotifierTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/AutomationNotifier.php`**

```php
use OpenEMR\Core\OEGlobalsBag;

/**
 * One summary message per automation run that found problems, delivered as
 * an OpenEMR message (pnote) to the same recipients as ClaimRev notifications.
 */
final class AutomationNotifier
{
    /** @param list<string> $lines */
    public static function send(string $title, array $lines): void
    {
        if ($lines === []) {
            return;
        }
        $globals = OEGlobalsBag::getInstance();
        $fileroot = $globals->getString('fileroot');
        if ($fileroot !== '' && is_file($fileroot . '/library/pnotes.inc.php')) {
            require_once $fileroot . '/library/pnotes.inc.php';
        }

        $setting = $globals->getString(GlobalConfig::CONFIG_NOTIFICATION_RECIPIENT, 'admin');
        $recipients = array_values(array_filter(array_map(trim(...), explode(';', $setting))));
        if ($recipients === []) {
            $recipients = ['admin'];
        }

        $text = 'ClaimRev: ' . $title . "\n\n- " . implode("\n- ", $lines);
        foreach ($recipients as $recipient) {
            addPnote(0, $text, 0, 1, 'ClaimRev', $recipient, '', 'New', 'claimrev-automation');
        }
    }
}
```

- [ ] **Step 4: Run to see it pass**

Run: `vendor/bin/phpunit --filter AutomationNotifierTest`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add src/AutomationNotifier.php tests/Unit/AutomationNotifierTest.php
git commit -m "feat(auto-bill): run summary notifications"
```

---

## Task 7: BillingFingerprint

**Files:**
- Create: `src/BillingFingerprint.php`
- Test: `tests/Unit/BillingFingerprintTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\BillingFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BillingFingerprintTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function lines(): array
    {
        return [
            ['code_type' => 'CPT4', 'code' => '99213', 'modifier' => '25', 'units' => 1, 'fee' => '120.00', 'justify' => 'ICD10|J20.9:'],
            ['code_type' => 'ICD10', 'code' => 'J20.9', 'modifier' => '', 'units' => 1, 'fee' => '0', 'justify' => ''],
        ];
    }

    public function testIsA64CharHexHash(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', BillingFingerprint::compute(self::lines()));
    }

    public function testRowOrderDoesNotMatter(): void
    {
        self::assertSame(
            BillingFingerprint::compute(self::lines()),
            BillingFingerprint::compute(array_reverse(self::lines()))
        );
    }

    public function testFormattingNoiseDoesNotMatter(): void
    {
        $noisy = self::lines();
        $noisy[0]['fee'] = 120;
        $noisy[0]['code'] = ' 99213 ';
        $noisy[0]['code_type'] = 'cpt4';
        self::assertSame(BillingFingerprint::compute(self::lines()), BillingFingerprint::compute($noisy));
    }

    /** @return array<string, array{string, mixed}> */
    public static function changes(): array
    {
        return [
            'code' => ['code', '99214'],
            'modifier' => ['modifier', '59'],
            'units' => ['units', 2],
            'fee' => ['fee', '125.00'],
            'justify' => ['justify', 'ICD10|R05.9:'],
        ];
    }

    #[DataProvider('changes')]
    public function testEachBillingFieldChangesTheHash(string $field, mixed $value): void
    {
        $changed = self::lines();
        $changed[0][$field] = $value;
        self::assertNotSame(BillingFingerprint::compute(self::lines()), BillingFingerprint::compute($changed));
    }

    public function testAddingALineChangesTheHash(): void
    {
        $more = self::lines();
        $more[] = ['code_type' => 'CPT4', 'code' => '87880', 'modifier' => '', 'units' => 1, 'fee' => '30', 'justify' => ''];
        self::assertNotSame(BillingFingerprint::compute(self::lines()), BillingFingerprint::compute($more));
    }

    public function testLoadRowsExcludesInactiveAndCopayLines(): void
    {
        \ClaimRevStubState::reset();
        BillingFingerprint::loadRows(3, 9);
        $sql = \ClaimRevStubState::$queries[0]['sql'];
        self::assertStringContainsString('activity = 1', $sql);
        self::assertStringContainsString("code_type <> 'COPAY'", $sql);
        self::assertSame([3, 9], \ClaimRevStubState::$queries[0]['binds']);
    }
}
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter BillingFingerprintTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/BillingFingerprint.php`**

```php
use OpenEMR\Common\Database\QueryUtils;

/**
 * A stable hash of what would be billed for an encounter. Stored when the
 * encounter is marked Ready; if it differs at send time, the lines changed
 * after the flag and the claim is held until someone flags it again.
 */
final class BillingFingerprint
{
    /** @param list<array<string, mixed>> $rows */
    public static function compute(array $rows): string
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalized[] = implode("\x1f", [
                strtoupper(trim(TypeCoerce::asString($row['code_type'] ?? ''))),
                strtoupper(trim(TypeCoerce::asString($row['code'] ?? ''))),
                strtoupper(trim(TypeCoerce::asString($row['modifier'] ?? ''))),
                (string) TypeCoerce::asInt($row['units'] ?? 0),
                number_format(TypeCoerce::asFloat($row['fee'] ?? 0), 2, '.', ''),
                trim(TypeCoerce::asString($row['justify'] ?? '')),
            ]);
        }
        sort($normalized, SORT_STRING);
        return hash('sha256', implode("\x1e", $normalized));
    }

    /** @return list<array<string, mixed>> */
    public static function loadRows(int $pid, int $encounter): array
    {
        return QueryUtils::fetchRecords(
            "SELECT code_type, code, modifier, units, fee, justify FROM billing "
            . "WHERE pid = ? AND encounter = ? AND activity = 1 AND code_type <> 'COPAY'",
            [$pid, $encounter]
        );
    }

    public static function forEncounter(int $pid, int $encounter): string
    {
        return self::compute(self::loadRows($pid, $encounter));
    }
}
```

- [ ] **Step 4: Run to see it pass**

Run: `vendor/bin/phpunit --filter BillingFingerprintTest`
Expected: PASS (10 tests).

- [ ] **Step 5: Commit**

```bash
git add src/BillingFingerprint.php tests/Unit/BillingFingerprintTest.php
git commit -m "feat(auto-bill): billing-line fingerprint"
```

---

## Task 8: Ready-to-bill state, repository and view

**Files:**
- Create: `src/ReadyToBillState.php`, `src/ReadyToBillRepository.php`, `src/ReadyToBillView.php`
- Test: `tests/Unit/ReadyToBillRepositoryTest.php`, `tests/Unit/ReadyToBillViewTest.php`

- [ ] **Step 1: Write the failing tests**

`tests/Unit/ReadyToBillRepositoryTest.php`:
```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ReadyToBillRepository;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use PHPUnit\Framework\TestCase;

final class ReadyToBillRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    private function lastQuery(): array
    {
        return \ClaimRevStubState::$queries[array_key_last(\ClaimRevStubState::$queries)];
    }

    public function testMarkUpsertsAndResetsStateAttemptsAndReason(): void
    {
        ReadyToBillRepository::mark(3, 9, 1, str_repeat('a', 64));
        $q = $this->lastQuery();
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $q['sql']);
        self::assertStringContainsString("state = 'waiting'", $q['sql']);
        self::assertStringContainsString('attempts = 0', $q['sql']);
        self::assertStringContainsString('state_reason = NULL', $q['sql']);
        self::assertSame([3, 9, 1, str_repeat('a', 64)], $q['binds']);
    }

    public function testClearDeletes(): void
    {
        ReadyToBillRepository::clear(3, 9);
        self::assertStringStartsWith('DELETE FROM mod_claimrev_ready_to_bill', $this->lastQuery()['sql']);
    }

    public function testRecordErrorIncrementsAttempts(): void
    {
        ReadyToBillRepository::recordError(3, 9, 'boom');
        $q = $this->lastQuery();
        self::assertStringContainsString('attempts = attempts + 1', $q['sql']);
        self::assertSame([ReadyToBillState::ERROR, 'boom', 3, 9], $q['binds']);
    }

    public function testRecordSentWritesTheLevelColumn(): void
    {
        ReadyToBillRepository::recordSent(3, 9, 2, 'batch.txt');
        $q = $this->lastQuery();
        self::assertStringContainsString('sent_level_2_at = NOW()', $q['sql']);
        self::assertSame([ReadyToBillState::SENT, 'batch.txt', 3, 9], $q['binds']);
    }

    public function testRecordSentRejectsAnUnknownLevel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReadyToBillRepository::recordSent(3, 9, 4, 'batch.txt');
    }

    public function testSelectDuePicksRetryableAndSentRows(): void
    {
        ReadyToBillRepository::selectDue();
        $q = $this->lastQuery();
        self::assertStringContainsString("state IN ('waiting', 'error')", $q['sql']);
        self::assertStringContainsString('attempts < ?', $q['sql']);
        self::assertStringContainsString("state = 'sent'", $q['sql']);
        self::assertSame([ReadyToBillState::MAX_ATTEMPTS], $q['binds']);
    }

    public function testMarkRejectedOnlyTouchesSentOrForwardedRows(): void
    {
        ReadyToBillRepository::markRejected(3, 9, 'Payer rejected: invalid member id');
        $q = $this->lastQuery();
        self::assertStringContainsString("state IN ('sent', 'forwarded')", $q['sql']);
        self::assertSame([ReadyToBillState::REJECTED, 'Payer rejected: invalid member id', 3, 9], $q['binds']);
    }
}
```

`tests/Unit/ReadyToBillViewTest.php`:
```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillView;
use PHPUnit\Framework\TestCase;

final class ReadyToBillViewTest extends TestCase
{
    private const FP = 'aaaa';

    /** @param array<string, mixed> $over */
    private static function row(array $over = []): array
    {
        return $over + [
            'state' => ReadyToBillState::WAITING,
            'fingerprint' => self::FP,
            'state_reason' => null,
            'marked_at' => '2026-12-07 10:15:00',
            'marked_by_username' => 'drsmith',
            'sent_level_1_at' => null,
            'sent_level_2_at' => null,
            'sent_level_3_at' => null,
        ];
    }

    public function testNoRowIsNotMarked(): void
    {
        self::assertSame('not_marked', ReadyToBillView::describe(null, self::FP)['status']);
    }

    public function testWaitingWithMatchingLinesIsReady(): void
    {
        $d = ReadyToBillView::describe(self::row(), self::FP);
        self::assertSame('ready', $d['status']);
        self::assertStringContainsString('drsmith', $d['label']);
        self::assertStringContainsString('2026-12-07', $d['label']);
    }

    public function testWaitingWithDifferentLinesIsChanged(): void
    {
        self::assertSame('changed', ReadyToBillView::describe(self::row(), 'bbbb')['status']);
    }

    public function testHeldChangedIsChanged(): void
    {
        self::assertSame('changed', ReadyToBillView::describe(self::row(['state' => ReadyToBillState::HELD_CHANGED]), self::FP)['status']);
    }

    public function testSentShowsTheLatestLevel(): void
    {
        $d = ReadyToBillView::describe(self::row([
            'state' => ReadyToBillState::SENT,
            'sent_level_1_at' => '2026-12-01 08:00:00',
            'sent_level_2_at' => '2026-12-05 08:00:00',
        ]), self::FP);
        self::assertSame('sent', $d['status']);
        self::assertStringContainsString('secondary', $d['label']);
        self::assertStringContainsString('2026-12-05', $d['label']);
    }

    public function testReasonStatesIncludeTheReason(): void
    {
        foreach ([ReadyToBillState::SKIPPED, ReadyToBillState::ERROR, ReadyToBillState::REJECTED] as $state) {
            $d = ReadyToBillView::describe(self::row(['state' => $state, 'state_reason' => 'Missing NPI']), self::FP);
            self::assertSame($state, $d['status']);
            self::assertStringContainsString('Missing NPI', $d['label']);
        }
    }

    public function testForwarded(): void
    {
        self::assertSame('forwarded', ReadyToBillView::describe(self::row(['state' => ReadyToBillState::FORWARDED]), self::FP)['status']);
    }
}
```

- [ ] **Step 2: Run to see them fail**

Run: `vendor/bin/phpunit --filter 'ReadyToBillRepositoryTest|ReadyToBillViewTest'`
Expected: FAIL — classes not found.

- [ ] **Step 3: Implement**

`src/ReadyToBillState.php`:
```php
/** States of a mod_claimrev_ready_to_bill row. */
final class ReadyToBillState
{
    public const WAITING = 'waiting';
    public const HELD_CHANGED = 'held_changed';
    public const SKIPPED = 'skipped';
    public const ERROR = 'error';
    public const SENT = 'sent';
    public const FORWARDED = 'forwarded';
    public const REJECTED = 'rejected';

    /** Generation attempts before an errored row stops retrying until re-flagged. */
    public const MAX_ATTEMPTS = 3;
}
```

`src/ReadyToBillRepository.php`:
```php
use OpenEMR\Common\Database\QueryUtils;

/** Every query on mod_claimrev_ready_to_bill. */
final class ReadyToBillRepository
{
    public static function mark(int $pid, int $encounter, int $userId, string $fingerprint): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO mod_claimrev_ready_to_bill (pid, encounter, marked_by, marked_at, fingerprint, state, attempts, updated_at) "
            . "VALUES (?, ?, ?, NOW(), ?, 'waiting', 0, NOW()) "
            . "ON DUPLICATE KEY UPDATE marked_by = VALUES(marked_by), marked_at = NOW(), fingerprint = VALUES(fingerprint), "
            . "state = 'waiting', state_reason = NULL, attempts = 0, updated_at = NOW()",
            [$pid, $encounter, $userId, $fingerprint]
        );
    }

    public static function clear(int $pid, int $encounter): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM mod_claimrev_ready_to_bill WHERE pid = ? AND encounter = ?',
            [$pid, $encounter]
        );
    }

    /** @return array<string, mixed>|null The row plus marked_by_username. */
    public static function find(int $pid, int $encounter): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT r.*, u.username AS marked_by_username FROM mod_claimrev_ready_to_bill r '
            . 'LEFT JOIN users u ON u.id = r.marked_by WHERE r.pid = ? AND r.encounter = ?',
            [$pid, $encounter]
        );
        return $row === false ? null : $row;
    }

    public static function setState(int $pid, int $encounter, string $state, ?string $reason): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = ?, updated_at = NOW() WHERE pid = ? AND encounter = ?',
            [$state, $reason, $pid, $encounter]
        );
    }

    public static function recordError(int $pid, int $encounter, string $reason): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = ?, attempts = attempts + 1, updated_at = NOW() '
            . 'WHERE pid = ? AND encounter = ?',
            [ReadyToBillState::ERROR, $reason, $pid, $encounter]
        );
    }

    public static function recordSent(int $pid, int $encounter, int $level, string $filename): void
    {
        $column = match ($level) {
            1 => 'sent_level_1_at',
            2 => 'sent_level_2_at',
            3 => 'sent_level_3_at',
            default => throw new \InvalidArgumentException('Unknown payer level ' . $level),
        };
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = NULL, {$column} = NOW(), "
            . 'last_x12_filename = ?, updated_at = NOW() WHERE pid = ? AND encounter = ?',
            [ReadyToBillState::SENT, $filename, $pid, $encounter]
        );
    }

    public static function markForwarded(int $pid, int $encounter): void
    {
        self::setState($pid, $encounter, ReadyToBillState::FORWARDED, null);
    }

    public static function markRejected(int $pid, int $encounter, string $reason): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE mod_claimrev_ready_to_bill SET state = ?, state_reason = ?, updated_at = NOW() "
            . "WHERE pid = ? AND encounter = ? AND state IN ('sent', 'forwarded')",
            [ReadyToBillState::REJECTED, $reason, $pid, $encounter]
        );
    }

    /**
     * Rows the auto-bill run looks at: never-sent or retryable rows, plus sent
     * rows (one may now be queued for the next payer level).
     *
     * @return list<array<string, mixed>>
     */
    public static function selectDue(): array
    {
        return QueryUtils::fetchRecords(
            "SELECT * FROM mod_claimrev_ready_to_bill "
            . "WHERE (state IN ('waiting', 'error') AND attempts < ?) OR state = 'sent' ORDER BY marked_at",
            [ReadyToBillState::MAX_ATTEMPTS]
        );
    }
}
```

`src/ReadyToBillView.php`:
```php
/** What the Ready-to-bill panel shows for an encounter. Pure. */
final class ReadyToBillView
{
    private const LEVEL_NAMES = [1 => 'primary', 2 => 'secondary', 3 => 'tertiary'];

    /**
     * @param array<string, mixed>|null $row ReadyToBillRepository::find() result
     * @return array{status: string, label: string}
     */
    public static function describe(?array $row, string $currentFingerprint): array
    {
        if ($row === null) {
            return ['status' => 'not_marked', 'label' => xl('Not marked ready to bill')];
        }
        $state = TypeCoerce::asString($row['state'] ?? '');
        $reason = TypeCoerce::asString($row['state_reason'] ?? '');
        $changed = $state === ReadyToBillState::HELD_CHANGED
            || ($state === ReadyToBillState::WAITING && TypeCoerce::asString($row['fingerprint'] ?? '') !== $currentFingerprint);
        if ($changed) {
            return ['status' => 'changed', 'label' => xl('Changed since marked ready — mark ready again to send')];
        }
        return match ($state) {
            ReadyToBillState::WAITING => [
                'status' => 'ready',
                'label' => xl('Ready to bill') . ' — ' . xl('marked by') . ' '
                    . TypeCoerce::asString($row['marked_by_username'] ?? '') . ' '
                    . substr(TypeCoerce::asString($row['marked_at'] ?? ''), 0, 16),
            ],
            ReadyToBillState::SENT => self::sentLabel($row),
            ReadyToBillState::FORWARDED => ['status' => 'forwarded', 'label' => xl('Forwarded by the primary payer (crossover)')],
            ReadyToBillState::SKIPPED => ['status' => $state, 'label' => xl('Skipped') . ': ' . $reason],
            ReadyToBillState::ERROR => ['status' => $state, 'label' => xl('Error') . ': ' . $reason],
            ReadyToBillState::REJECTED => ['status' => $state, 'label' => xl('Rejected') . ': ' . $reason],
            default => ['status' => 'not_marked', 'label' => xl('Not marked ready to bill')],
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array{status: string, label: string}
     */
    private static function sentLabel(array $row): array
    {
        $latestLevel = 0;
        $latestAt = '';
        foreach (self::LEVEL_NAMES as $level => $_) {
            $at = TypeCoerce::asString($row['sent_level_' . $level . '_at'] ?? '');
            if ($at !== '') {
                $latestLevel = $level;
                $latestAt = $at;
            }
        }
        $name = self::LEVEL_NAMES[$latestLevel] ?? '';
        return ['status' => 'sent', 'label' => xl('Sent') . ' (' . xl($name) . ') ' . substr($latestAt, 0, 16)];
    }
}
```

- [ ] **Step 4: Run to see them pass**

Run: `vendor/bin/phpunit --filter 'ReadyToBillRepositoryTest|ReadyToBillViewTest'`
Expected: PASS (14 tests).

- [ ] **Step 5: Commit**

```bash
git add src/ReadyToBillState.php src/ReadyToBillRepository.php src/ReadyToBillView.php tests/Unit/ReadyToBillRepositoryTest.php tests/Unit/ReadyToBillViewTest.php
git commit -m "feat(auto-bill): ready-to-bill repository and status view"
```

---

## Task 9: AutoBillCheck, AutoBillFacts, ClaimGenerator

**Files:**
- Create: `src/AutoBillCheck.php`, `src/AutoBillFacts.php`, `src/ClaimGenerator.php`, `src/CoreClaimGenerator.php`
- Test: `tests/Unit/AutoBillCheckTest.php`

If Task 0 Step 3 showed `BillingProcessor` failing for lack of a session, first make `CoreClaimGenerator::generate()` start one before calling core (the exact fix depends on the error recorded in Task 0) and note it in the commit message.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutoBillCheck;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use PHPUnit\Framework\TestCase;

final class AutoBillCheckTest extends TestCase
{
    private const FP = 'aaaa';

    /** @param array<string, mixed> $over */
    private static function facts(array $over = []): array
    {
        return $over + [
            'fingerprint' => self::FP,
            'totalLines' => 2,
            'unbilledLines' => 2,
            'level' => 1,
            'payerId' => 12,
            'payerPartnerId' => 4,
            'claimRevPartnerId' => 4,
            'missingNpi' => [],
            'institutional' => false,
        ];
    }

    private static function row(string $state = ReadyToBillState::WAITING): array
    {
        return ['state' => $state, 'fingerprint' => self::FP];
    }

    public function testCleanEncounterIsGenerated(): void
    {
        self::assertSame(AutoBillCheck::GENERATE, AutoBillCheck::evaluate(self::row(), self::facts())['action']);
    }

    public function testNoLinesIsSkipped(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['totalLines' => 0, 'unbilledLines' => 0]));
        self::assertSame([AutoBillCheck::SKIP, 'No billable lines'], [$d['action'], $d['reason']]);
    }

    public function testAlreadyBilledWaitingRowIsSkippedAsBilledManually(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['unbilledLines' => 0]));
        self::assertSame([AutoBillCheck::SKIP, 'Billed manually'], [$d['action'], $d['reason']]);
    }

    public function testSentRowWithNothingDueIsLeftAlone(): void
    {
        $d = AutoBillCheck::evaluate(self::row(ReadyToBillState::SENT), self::facts(['unbilledLines' => 0]));
        self::assertSame(AutoBillCheck::NONE, $d['action']);
    }

    public function testSentRowQueuedForSecondaryIsGenerated(): void
    {
        $d = AutoBillCheck::evaluate(self::row(ReadyToBillState::SENT), self::facts(['level' => 2]));
        self::assertSame(AutoBillCheck::GENERATE, $d['action']);
    }

    public function testChangedLinesAreHeld(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['fingerprint' => 'bbbb']));
        self::assertSame(AutoBillCheck::HOLD, $d['action']);
    }

    public function testInstitutionalIsSkipped(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['institutional' => true]));
        self::assertSame([AutoBillCheck::SKIP, 'Institutional (837I), bill manually'], [$d['action'], $d['reason']]);
    }

    public function testNoInsuranceAtTheLevelIsSkipped(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['payerId' => 0, 'level' => 2]));
        self::assertSame([AutoBillCheck::SKIP, 'No insurance at payer level 2'], [$d['action'], $d['reason']]);
    }

    public function testPayerNotRoutedToClaimRevIsSkipped(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['payerPartnerId' => 7]));
        self::assertSame([AutoBillCheck::SKIP, 'Payer not routed to ClaimRev'], [$d['action'], $d['reason']]);
    }

    public function testMissingClaimRevPartnerIsSkipped(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['claimRevPartnerId' => 0, 'payerPartnerId' => 0]));
        self::assertSame(AutoBillCheck::SKIP, $d['action']);
    }

    public function testMissingNpiIsSkippedAndNamed(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['missingNpi' => ['provider', 'billing facility']]));
        self::assertSame([AutoBillCheck::SKIP, 'Missing NPI: provider, billing facility'], [$d['action'], $d['reason']]);
    }

    public function testChangedLinesWinOverOtherProblems(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['fingerprint' => 'bbbb', 'payerId' => 0]));
        self::assertSame(AutoBillCheck::HOLD, $d['action']);
    }
}
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter AutoBillCheckTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement**

`src/AutoBillCheck.php`:
```php
/**
 * Decide what the auto-bill run does with one flagged encounter. Pure: every
 * input comes from AutoBillFacts.
 */
final class AutoBillCheck
{
    public const GENERATE = 'generate';
    public const SKIP = 'skip';
    public const HOLD = 'hold';
    public const NONE = 'none';

    /**
     * @param array{state: string, fingerprint: string} $row
     * @param array{fingerprint: string, totalLines: int, unbilledLines: int, level: int, payerId: int,
     *              payerPartnerId: int, claimRevPartnerId: int, missingNpi: list<string>, institutional: bool} $facts
     * @return array{action: string, reason: string}
     */
    public static function evaluate(array $row, array $facts): array
    {
        if ($facts['totalLines'] === 0) {
            return ['action' => self::SKIP, 'reason' => 'No billable lines'];
        }
        if ($facts['unbilledLines'] === 0) {
            return $row['state'] === ReadyToBillState::SENT
                ? ['action' => self::NONE, 'reason' => '']
                : ['action' => self::SKIP, 'reason' => 'Billed manually'];
        }
        if ($facts['fingerprint'] !== $row['fingerprint']) {
            return ['action' => self::HOLD, 'reason' => 'Billing lines changed since marked Ready'];
        }
        if ($facts['institutional']) {
            return ['action' => self::SKIP, 'reason' => 'Institutional (837I), bill manually'];
        }
        if ($facts['payerId'] <= 0) {
            return ['action' => self::SKIP, 'reason' => 'No insurance at payer level ' . $facts['level']];
        }
        if ($facts['claimRevPartnerId'] <= 0 || $facts['payerPartnerId'] !== $facts['claimRevPartnerId']) {
            return ['action' => self::SKIP, 'reason' => 'Payer not routed to ClaimRev'];
        }
        if ($facts['missingNpi'] !== []) {
            return ['action' => self::SKIP, 'reason' => 'Missing NPI: ' . implode(', ', $facts['missingNpi'])];
        }
        return ['action' => self::GENERATE, 'reason' => ''];
    }
}
```

`src/AutoBillFacts.php`:
```php
use OpenEMR\Billing\SLEOB;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

/**
 * Database and core lookups behind AutoBillCheck. Kept thin and free of
 * decisions; covered by the integration checklist, not unit tests.
 */
final class AutoBillFacts
{
    public static function claimRevPartnerId(): int
    {
        $name = OEGlobalsBag::getInstance()->getString(GlobalConfig::CONFIG_X12_PARTNER_NAME, 'ClaimRev');
        if ($name === '') {
            $name = 'ClaimRev';
        }
        return TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            'SELECT id FROM x12_partners WHERE name = ? LIMIT 1',
            'id',
            [$name]
        ));
    }

    /**
     * @return array{fingerprint: string, totalLines: int, unbilledLines: int, level: int, payerId: int,
     *               payerPartnerId: int, claimRevPartnerId: int, missingNpi: list<string>, institutional: bool}
     */
    public static function load(int $pid, int $encounter, int $claimRevPartnerId): array
    {
        $counts = QueryUtils::querySingleRow(
            "SELECT COUNT(*) AS total, COALESCE(SUM(b.billed = 0), 0) AS unbilled FROM billing b "
            . "INNER JOIN code_types ct ON ct.ct_key = b.code_type "
            . "WHERE b.pid = ? AND b.encounter = ? AND b.activity = 1 AND ct.ct_claim = 1 AND ct.ct_active = 1",
            [$pid, $encounter]
        );

        // Core re-queues a claim for the next payer by writing a claims version
        // with status 1 at that payer type (SLEOB::arSetupSecondary).
        $claim = QueryUtils::querySingleRow(
            'SELECT status, payer_type, submitted_claim FROM claims WHERE patient_id = ? AND encounter_id = ? '
            . 'ORDER BY version DESC LIMIT 1',
            [$pid, $encounter]
        );
        $level = 1;
        if ($claim !== false && TypeCoerce::asInt($claim['status'] ?? 0) === 1) {
            $queued = TypeCoerce::asInt($claim['payer_type'] ?? 0);
            $level = $queued >= 1 && $queued <= 3 ? $queued : 1;
        }

        $enc = QueryUtils::querySingleRow(
            'SELECT fe.date, u.npi AS provider_npi, f.facility_npi FROM form_encounter fe '
            . 'LEFT JOIN users u ON u.id = fe.provider_id LEFT JOIN facility f ON f.id = fe.billing_facility '
            . 'WHERE fe.pid = ? AND fe.encounter = ?',
            [$pid, $encounter]
        );
        $dos = substr(TypeCoerce::asString($enc === false ? '' : ($enc['date'] ?? '')), 0, 10);

        $payerId = $dos === '' ? 0 : TypeCoerce::asInt(SLEOB::arGetPayerID($pid, $dos, $level));
        $payerPartnerId = $payerId <= 0 ? 0 : TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            'SELECT x12_default_partner_id FROM insurance_companies WHERE id = ?',
            'x12_default_partner_id',
            [$payerId]
        ));

        $missingNpi = [];
        if (trim(TypeCoerce::asString($enc === false ? '' : ($enc['provider_npi'] ?? ''))) === '') {
            $missingNpi[] = 'provider';
        }
        if (trim(TypeCoerce::asString($enc === false ? '' : ($enc['facility_npi'] ?? ''))) === '') {
            $missingNpi[] = 'billing facility';
        }

        return [
            'fingerprint' => BillingFingerprint::forEncounter($pid, $encounter),
            'totalLines' => TypeCoerce::asInt($counts === false ? 0 : ($counts['total'] ?? 0)),
            'unbilledLines' => TypeCoerce::asInt($counts === false ? 0 : ($counts['unbilled'] ?? 0)),
            'level' => $level,
            'payerId' => $payerId,
            'payerPartnerId' => $payerPartnerId,
            'claimRevPartnerId' => $claimRevPartnerId,
            'missingNpi' => $missingNpi,
            // A saved UB04 form on the claim means the practice bills this encounter institutionally.
            'institutional' => $claim !== false && trim(TypeCoerce::asString($claim['submitted_claim'] ?? '')) !== '',
        ];
    }

    /**
     * After generation: the batch file the encounter went into, or null when
     * it still has unbilled lines (generation did not happen for it).
     */
    public static function generatedFile(int $pid, int $encounter): ?string
    {
        $unbilled = TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM billing b INNER JOIN code_types ct ON ct.ct_key = b.code_type "
            . "WHERE b.pid = ? AND b.encounter = ? AND b.activity = 1 AND ct.ct_claim = 1 AND ct.ct_active = 1 "
            . "AND b.billed = 0",
            'n',
            [$pid, $encounter]
        ));
        if ($unbilled > 0) {
            return null;
        }
        $file = TypeCoerce::asString(QueryUtils::fetchSingleValue(
            "SELECT process_file FROM billing WHERE pid = ? AND encounter = ? AND activity = 1 "
            . "AND code_type <> 'COPAY' AND process_file <> '' ORDER BY process_date DESC LIMIT 1",
            'process_file',
            [$pid, $encounter]
        ));
        return $file === '' ? null : $file;
    }
}
```

`src/ClaimGenerator.php`:
```php
/** Generates one 837 batch for the given claims. */
interface ClaimGenerator
{
    /**
     * Implementations may throw. The caller verifies each claim afterwards
     * (AutoBillFacts::generatedFile) rather than trusting a return value.
     *
     * @param list<array{pid: int, encounter: int, partnerId: int, payerId: int, level: int}> $claims
     */
    public function generate(array $claims): void;
}
```

`src/CoreClaimGenerator.php`:
```php
use OpenEMR\Billing\BillingProcessor\BillingProcessor;

/**
 * Drives core BillingProcessor exactly as Billing Manager's "Generate X12"
 * button does (bn_x12 + btn-continue), so core marks lines billed, writes
 * claims history and queues the file in x12_remote_tracker for upload.
 */
final class CoreClaimGenerator implements ClaimGenerator
{
    public function generate(array $claims): void
    {
        if ($claims === []) {
            return;
        }
        $post = ['bn_x12' => '1', 'btn-continue' => '1', 'claims' => []];
        foreach ($claims as $claim) {
            $prefix = match ($claim['level']) {
                2 => 's',
                3 => 't',
                default => 'p',
            };
            $post['claims'][$claim['pid'] . '-' . $claim['encounter']] = [
                'bill' => '1',
                'partner' => (string) $claim['partnerId'],
                'payer' => $prefix . $claim['payerId'],
            ];
        }
        // Core prints progress for the Billing Manager pop-up; nothing reads it here.
        ob_start();
        try {
            (new BillingProcessor($post))->execute();
        } finally {
            ob_end_clean();
        }
    }
}
```

- [ ] **Step 4: Run to see it pass**

Run: `vendor/bin/phpunit --filter AutoBillCheckTest`
Expected: PASS (12 tests). (`AutoBillFacts` and `CoreClaimGenerator` reference core classes that are not stubbed; they load only when called, so the unit suite is unaffected.)

- [ ] **Step 5: Commit**

```bash
git add src/AutoBillCheck.php src/AutoBillFacts.php src/ClaimGenerator.php src/CoreClaimGenerator.php tests/Unit/AutoBillCheckTest.php
git commit -m "feat(auto-bill): send decision, encounter facts, core claim generator"
```

---

## Task 10: AutoBillService and its background service

**Files:**
- Create: `src/AutoBillService.php`, `src/ClaimRev_Auto_Bill_Service.php`
- Test: `tests/Unit/AutoBillServiceTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutoBillService;
use OpenEMR\Modules\ClaimRevConnector\ClaimGenerator;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillState;
use PHPUnit\Framework\TestCase;

final class AutoBillServiceTest extends TestCase
{
    /** @var list<list<array<string, int>>> */
    private array $generated = [];
    /** @var array<string, string|null> "pid-enc" => file after generation */
    private array $files = [];
    /** @var array<string, array<string, mixed>> "pid-enc" => facts overrides */
    private array $facts = [];
    /** @var list<int> encounters the generator throws on when batched alone */
    private array $explodeAlone = [];
    private bool $explodeBatch = false;

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    private function service(): AutoBillService
    {
        $test = $this;
        $generator = new class ($test) implements ClaimGenerator {
            public function __construct(private readonly AutoBillServiceTest $t)
            {
            }

            public function generate(array $claims): void
            {
                $this->t->recordGenerate($claims);
            }
        };
        return new AutoBillService(
            $generator,
            fn (int $pid, int $enc, int $partner): array => ($this->facts["$pid-$enc"] ?? []) + [
                'fingerprint' => 'fp', 'totalLines' => 1, 'unbilledLines' => 1, 'level' => 1, 'payerId' => 12,
                'payerPartnerId' => 4, 'claimRevPartnerId' => $partner, 'missingNpi' => [], 'institutional' => false,
            ],
            fn (int $pid, int $enc): ?string => $this->files["$pid-$enc"] ?? null,
            4
        );
    }

    /** @param list<array<string, int>> $claims */
    public function recordGenerate(array $claims): void
    {
        $this->generated[] = $claims;
        if (count($claims) > 1 && $this->explodeBatch) {
            throw new \RuntimeException('batch failed');
        }
        if (count($claims) === 1 && in_array($claims[0]['encounter'], $this->explodeAlone, true)) {
            throw new \RuntimeException('bad claim ' . $claims[0]['encounter']);
        }
        foreach ($claims as $c) {
            if (!in_array($c['encounter'], $this->explodeAlone, true)) {
                $this->files[$c['pid'] . '-' . $c['encounter']] = 'batch.txt';
            }
        }
    }

    private static function row(int $enc, string $state = ReadyToBillState::WAITING): array
    {
        return ['pid' => 1, 'encounter' => $enc, 'state' => $state, 'fingerprint' => 'fp'];
    }

    /** @return list<array{sql: string, binds: array<int|string, mixed>}> */
    private static function updates(): array
    {
        return array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_starts_with($q['sql'], 'UPDATE')));
    }

    public function testCleanEncountersAreGeneratedInOneBatchAndRecordedSent(): void
    {
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        self::assertCount(1, $this->generated);
        self::assertSame([5, 6], array_column($this->generated[0], 'encounter'));
        self::assertSame(2, $summary['sent']);
        foreach (self::updates() as $u) {
            self::assertStringContainsString('sent_level_1_at = NOW()', $u['sql']);
        }
    }

    public function testSkippedAndHeldRowsAreNotGenerated(): void
    {
        $this->facts['1-5'] = ['payerPartnerId' => 9];
        $this->facts['1-6'] = ['fingerprint' => 'changed'];
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        self::assertSame([], $this->generated);
        self::assertSame(1, $summary['skipped']);
        self::assertSame(1, $summary['held']);
        self::assertSame([ReadyToBillState::SKIPPED, 'Payer not routed to ClaimRev', 1, 5], self::updates()[0]['binds']);
        self::assertSame(ReadyToBillState::HELD_CHANGED, self::updates()[1]['binds'][0]);
        self::assertCount(1, $summary['problems']);
    }

    public function testAlreadyHeldRowIsNotReportedAgain(): void
    {
        $this->facts['1-6'] = ['fingerprint' => 'changed'];
        $row = self::row(6, ReadyToBillState::WAITING);
        $row['state'] = ReadyToBillState::HELD_CHANGED;
        $summary = $this->service()->process([$row]);
        self::assertSame([], $summary['problems']);
    }

    public function testBatchFailureRetriesOneAtATimeAndIsolatesTheBadClaim(): void
    {
        $this->explodeBatch = true;
        $this->explodeAlone = [6];
        $summary = $this->service()->process([self::row(5), self::row(6), self::row(7)]);
        // 1 batch + 3 singles
        self::assertCount(4, $this->generated);
        self::assertSame(2, $summary['sent']);
        self::assertSame(1, $summary['errors']);
        $errors = array_values(array_filter(self::updates(), fn ($u) => str_contains($u['sql'], 'attempts = attempts + 1')));
        self::assertCount(1, $errors);
        self::assertSame(['error', 'bad claim 6', 1, 6], $errors[0]['binds']);
    }

    public function testSingleClaimFailureIsRecordedWithoutARetry(): void
    {
        $this->explodeAlone = [5];
        $summary = $this->service()->process([self::row(5)]);
        self::assertCount(1, $this->generated);
        self::assertSame(1, $summary['errors']);
    }

    public function testClaimSilentlyNotGeneratedIsAnError(): void
    {
        $this->explodeAlone = [5]; // no file recorded, but the batch call does not throw
        $summary = $this->service()->process([self::row(5), self::row(6)]);
        self::assertSame(1, $summary['sent']);
        self::assertSame(1, $summary['errors']);
    }

    public function testSecondaryLevelIsPassedToTheGenerator(): void
    {
        $this->facts['1-5'] = ['level' => 2];
        $this->service()->process([self::row(5, ReadyToBillState::SENT)]);
        self::assertSame(2, $this->generated[0][0]['level']);
        self::assertStringContainsString('sent_level_2_at', self::updates()[0]['sql']);
    }
}
```

Note on `testClaimSilentlyNotGeneratedIsAnError`: encounter 5 is in `explodeAlone`, so the batch of two doesn't throw (`explodeBatch` is false) but no file is recorded for 5; the service then retries 5 alone, which throws → error.

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter AutoBillServiceTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/AutoBillService.php`**

```php
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;

/**
 * The auto-bill run: generate claims for encounters marked Ready to bill.
 * See docs/superpowers/specs/2026-12-07-auto-send-claims-design.md.
 */
final class AutoBillService
{
    public const LOCK = 'openemr.claimrev_auto_bill';

    /** @var callable(int, int, int): array<string, mixed> */
    private $loadFacts;

    /** @var callable(int, int): ?string */
    private $generatedFile;

    /**
     * @param callable(int, int, int): array<string, mixed> $loadFacts AutoBillFacts::load
     * @param callable(int, int): ?string $generatedFile AutoBillFacts::generatedFile
     */
    public function __construct(
        private readonly ClaimGenerator $generator,
        callable $loadFacts,
        callable $generatedFile,
        private readonly int $claimRevPartnerId,
    ) {
        $this->loadFacts = $loadFacts;
        $this->generatedFile = $generatedFile;
    }

    public static function run(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $logger = ServiceContainer::getLogger();
        if (!TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_ENABLE_AUTO_BILL))) {
            return;
        }
        $interval = max(5, TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTO_BILL_INTERVAL) ?? 60, 60));
        if (!AutomationState::isDue(AutomationState::AUTO_BILL_LAST_RUN, $interval, time())) {
            return;
        }
        $user = AutomationUser::resolve();
        if ($user === null) {
            $logger->warning('ClaimRev auto-bill skipped: Automation User is not set or inactive');
            return;
        }
        if (!NamedLock::acquire(self::LOCK)) {
            return;
        }
        try {
            AutomationState::set(AutomationState::AUTO_BILL_LAST_RUN, date('Y-m-d H:i:s'));
            $summary = AutomationUser::runAs($user, function (): array {
                $service = new self(
                    new CoreClaimGenerator(),
                    AutoBillFacts::load(...),
                    AutoBillFacts::generatedFile(...),
                    AutoBillFacts::claimRevPartnerId()
                );
                return $service->process(ReadyToBillRepository::selectDue());
            });
            AutomationNotifier::send('Auto-billing needs attention', $summary['problems']);
            if ($summary['sent'] + $summary['errors'] > 0) {
                $logger->info('ClaimRev auto-bill run', $summary);
            }
        } catch (\Throwable $e) {
            $logger->error('ClaimRev auto-bill run failed', ['exception' => $e]);
        } finally {
            NamedLock::release(self::LOCK);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows ReadyToBillRepository::selectDue()
     * @return array{sent: int, skipped: int, held: int, errors: int, problems: list<string>}
     */
    public function process(array $rows): array
    {
        $summary = ['sent' => 0, 'skipped' => 0, 'held' => 0, 'errors' => 0, 'problems' => []];
        $batch = [];
        foreach ($rows as $row) {
            $pid = TypeCoerce::asInt($row['pid'] ?? 0);
            $encounter = TypeCoerce::asInt($row['encounter'] ?? 0);
            $state = TypeCoerce::asString($row['state'] ?? '');
            /** @var array{fingerprint: string, totalLines: int, unbilledLines: int, level: int, payerId: int, payerPartnerId: int, claimRevPartnerId: int, missingNpi: list<string>, institutional: bool} $facts */
            $facts = ($this->loadFacts)($pid, $encounter, $this->claimRevPartnerId);
            $decision = AutoBillCheck::evaluate(
                ['state' => $state, 'fingerprint' => TypeCoerce::asString($row['fingerprint'] ?? '')],
                $facts
            );
            switch ($decision['action']) {
                case AutoBillCheck::SKIP:
                    ReadyToBillRepository::setState($pid, $encounter, ReadyToBillState::SKIPPED, $decision['reason']);
                    $summary['skipped']++;
                    break;
                case AutoBillCheck::HOLD:
                    ReadyToBillRepository::setState($pid, $encounter, ReadyToBillState::HELD_CHANGED, $decision['reason']);
                    $summary['held']++;
                    if ($state !== ReadyToBillState::HELD_CHANGED) {
                        $summary['problems'][] = "Patient $pid encounter $encounter: " . $decision['reason'];
                    }
                    break;
                case AutoBillCheck::GENERATE:
                    $batch[] = [
                        'pid' => $pid,
                        'encounter' => $encounter,
                        'partnerId' => $facts['payerPartnerId'],
                        'payerId' => $facts['payerId'],
                        'level' => $facts['level'],
                    ];
                    break;
            }
        }
        if ($batch === []) {
            return $summary;
        }

        $batchError = '';
        try {
            $this->generator->generate($batch);
        } catch (\Throwable $e) {
            $batchError = $e->getMessage();
        }
        $failed = [];
        foreach ($batch as $claim) {
            if (!$this->recordIfGenerated($claim, $summary)) {
                $failed[] = $claim;
            }
        }
        if ($failed === []) {
            return $summary;
        }

        // One bad encounter must not block the rest: retry the failures alone.
        // A batch of one has already had its only attempt.
        foreach ($failed as $claim) {
            $error = $batchError;
            if (count($batch) > 1) {
                $error = '';
                try {
                    $this->generator->generate([$claim]);
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
                if ($this->recordIfGenerated($claim, $summary)) {
                    continue;
                }
            }
            $reason = $error !== '' ? $error : 'Claim was not generated (see the billing log)';
            ReadyToBillRepository::recordError($claim['pid'], $claim['encounter'], $reason);
            $summary['errors']++;
            $summary['problems'][] = 'Patient ' . $claim['pid'] . ' encounter ' . $claim['encounter'] . ': ' . $reason;
        }
        return $summary;
    }

    /**
     * @param array{pid: int, encounter: int, partnerId: int, payerId: int, level: int} $claim
     * @param array{sent: int, skipped: int, held: int, errors: int, problems: list<string>} $summary
     */
    private function recordIfGenerated(array $claim, array &$summary): bool
    {
        $file = ($this->generatedFile)($claim['pid'], $claim['encounter']);
        if ($file === null) {
            return false;
        }
        ReadyToBillRepository::recordSent($claim['pid'], $claim['encounter'], $claim['level'], $file);
        $summary['sent']++;
        return true;
    }
}
```

`src/ClaimRev_Auto_Bill_Service.php`:
```php
<?php

/**
 * Cron-registered entry point for auto-billing. Background service tables
 * identify cron targets by global function name, so this thin wrapper just
 * delegates to the namespaced AutoBillService.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Modules\ClaimRevConnector\AutoBillService;

/**
 * @phpstan-ignore openemr.noGlobalNsFunctions
 */
function start_claimrev_auto_bill(): void
{
    AutoBillService::run();
}
```

- [ ] **Step 4: Run to see it pass**

Run: `vendor/bin/phpunit --filter AutoBillServiceTest`
Expected: PASS (7 tests). If `testSkippedAndHeldRowsAreNotGenerated` fails on update order, check that `process()` handles rows in input order — the test relies on it.

- [ ] **Step 5: Run the whole suite**

Run: `vendor/bin/phpunit`
Expected: all PASS.

- [ ] **Step 6: Commit**

```bash
git add src/AutoBillService.php src/ClaimRev_Auto_Bill_Service.php tests/Unit/AutoBillServiceTest.php
git commit -m "feat(auto-bill): auto-bill run with per-claim fallback"
```

---

## Task 11: Ready-to-bill endpoint

**Files:**
- Create: `public/ready_to_bill.php`

No unit test (it's a thin HTTP shell over tested classes); covered by the integration checklist.

- [ ] **Step 1: Create `public/ready_to_bill.php`**

```php
<?php

/**
 * JSON endpoint behind the Ready-to-bill panel (encounter page and fee sheet).
 *
 * GET               -> current state for the session's encounter, plus a CSRF token
 * POST action=mark  -> mark Ready (stores the billing-line fingerprint)
 * POST action=clear -> remove the flag
 *
 * Always acts on the session's pid/encounter; a posted encounter that doesn't
 * match (another tab switched encounters) is refused.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once "../../../../globals.php";

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Modules\ClaimRevConnector\BillingFingerprint;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\ModuleSession;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillRepository;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillView;
use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;

header('Content-Type: application/json');

/** @param array<string, mixed> $body */
function claimrev_ready_respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

try {
    $pid = TypeCoerce::asInt(ModuleSession::get('pid'));
    $encounter = TypeCoerce::asInt(ModuleSession::get('encounter'));
    if ($pid <= 0 || $encounter <= 0) {
        claimrev_ready_respond(400, ['success' => false, 'message' => xl('No active encounter')]);
    }
    $canEdit = AclMain::aclCheckCore('acct', 'bill');

    if (ModuleInput::isPostRequest()) {
        if (!$canEdit) {
            claimrev_ready_respond(403, ['success' => false, 'message' => xl('Not authorized')]);
        }
        if (!CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token'), 'ready_to_bill')) {
            claimrev_ready_respond(403, ['success' => false, 'message' => xl('Invalid CSRF token')]);
        }
        if (ModuleInput::postInt('encounter') !== $encounter) {
            claimrev_ready_respond(409, ['success' => false, 'message' => xl('The open encounter changed. Reload the page.')]);
        }
        $action = ModuleInput::postString('action');
        if ($action === 'mark') {
            ReadyToBillRepository::mark(
                $pid,
                $encounter,
                TypeCoerce::asInt(ModuleSession::get('authUserID')),
                BillingFingerprint::forEncounter($pid, $encounter)
            );
        } elseif ($action === 'clear') {
            ReadyToBillRepository::clear($pid, $encounter);
        } else {
            claimrev_ready_respond(400, ['success' => false, 'message' => xl('Unknown action')]);
        }
    }

    $view = ReadyToBillView::describe(
        ReadyToBillRepository::find($pid, $encounter),
        BillingFingerprint::forEncounter($pid, $encounter)
    );
    claimrev_ready_respond(200, $view + [
        'success' => true,
        'pid' => $pid,
        'encounter' => $encounter,
        'canEdit' => $canEdit,
        'csrf' => CsrfHelper::collectCsrfToken('ready_to_bill'),
        'labels' => [
            'mark' => xl('Ready to bill'),
            'saveAndMark' => xl('Save & mark ready'),
            'clear' => xl('Clear Ready'),
        ],
    ]);
} catch (\Throwable $e) {
    error_log('oe-module-claimrev-connect: ready_to_bill failed: ' . $e->getMessage());
    claimrev_ready_respond(500, ['success' => false, 'message' => xl('Ready to bill is unavailable')]);
}
```

- [ ] **Step 2: Lint**

Run: `php -l public/ready_to_bill.php`
Expected: `No syntax errors detected`.

- [ ] **Step 3: Commit**

```bash
git add public/ready_to_bill.php
git commit -m "feat(auto-bill): ready-to-bill endpoint"
```

---

## Task 12: Ready-to-bill panel (encounter page and fee sheet)

**Files:**
- Create: `public/assets/js/ready-to-bill.js`, `src/ReadyToBillUi.php`
- Modify: `src/Bootstrap.php` (`use` lines; `subscribeToEvents()`; new `registerReadyToBill()`)
- Test: `tests/Unit/ReadyToBillUiTest.php`

Hooks: the encounter page (`interface/patient_file/encounter/forms.php`) fires `EncounterFormsListRenderEvent::EVENT_SECTION_RENDER_PRE` — the listener echoes an empty host `<div>`. (`EncounterButtonEvent` exists in core but is never dispatched, so it can't be used.) Both the encounter page and the fee sheet call `Header::setupHeader()`, which fires `ScriptFilterEvent`; the listener adds the JS file on those two pages. On the fee sheet there is no host div, so the JS builds the panel next to the **Save Current** button (`button[name='bn_save_stay']`).

> **Review note (superseded code below).** The code in this task is the first cut. After review the shipped version differs: `isTargetPage($scriptName, $get)` also matches `load_form.php`/`view_form.php` with `formname=fee_sheet` (the fee sheet's normal entry points); the script URL includes the webroot (`ModuleWeb`, also used by `CalendarEligibilityIndicator`); the script URL carries `?encounter=N` (and `mark_after_save=1` after a real **Save & mark ready** save) and the endpoint refuses a mismatched encounter with 409; the encounter host div is skipped for group encounters and review mode; *Save & mark ready* posts a hidden `claimrev_mark_ready` field instead of using `sessionStorage`. See the spec's "The buttons" and `tests/Unit/ReadyToBillUiTest.php`.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\ReadyToBillUi;
use PHPUnit\Framework\TestCase;

final class ReadyToBillUiTest extends TestCase
{
    public function testTargetsTheFeeSheetAndTheEncounterPageOnly(): void
    {
        self::assertTrue(ReadyToBillUi::isTargetPage('/openemr/interface/forms/fee_sheet/new.php'));
        self::assertTrue(ReadyToBillUi::isTargetPage('/interface/patient_file/encounter/forms.php'));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/forms/fee_sheet/review/fee_sheet_ajax.php'));
        self::assertFalse(ReadyToBillUi::isTargetPage('/interface/main/main_screen.php'));
        self::assertFalse(ReadyToBillUi::isTargetPage(''));
    }

    public function testEncounterPanelHostIsAnEmptyDiv(): void
    {
        ob_start();
        (new ReadyToBillUi())->echoEncounterPanelHost();
        self::assertSame('<div id="claimrev-ready-to-bill" class="mb-2"></div>', trim((string) ob_get_clean()));
    }
}
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter ReadyToBillUiTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/ReadyToBillUi.php`**

```php
use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Encounter\EncounterFormsListRenderEvent;

/**
 * Puts the Ready-to-bill panel on the encounter page and the fee sheet.
 * Both listeners run inside core page rendering, so neither may ever throw
 * (see the v2.1.5 calendar and v2.1.7 portal incidents).
 */
final class ReadyToBillUi
{
    public const SCRIPT_PATH = '/interface/modules/custom_modules/oe-module-claimrev-connect/public/assets/js/ready-to-bill.js';

    private const TARGET_SUFFIXES = ['/forms/fee_sheet/new.php', '/patient_file/encounter/forms.php'];

    public static function isTargetPage(string $scriptName): bool
    {
        foreach (self::TARGET_SUFFIXES as $suffix) {
            if ($scriptName !== '' && str_ends_with($scriptName, $suffix)) {
                return true;
            }
        }
        return false;
    }

    public function addScript(ScriptFilterEvent $event): void
    {
        try {
            if (!self::isTargetPage(TypeCoerce::asString($_SERVER['SCRIPT_NAME'] ?? ''))) {
                return;
            }
            $scripts = $event->getScripts();
            $scripts[] = self::SCRIPT_PATH;
            $event->setScripts($scripts);
        } catch (\Throwable $e) {
            error_log('oe-module-claimrev-connect: ready-to-bill script skipped: ' . $e->getMessage());
        }
    }

    public function renderEncounterPanel(EncounterFormsListRenderEvent $event): void
    {
        try {
            $this->echoEncounterPanelHost();
        } catch (\Throwable $e) {
            error_log('oe-module-claimrev-connect: ready-to-bill panel skipped: ' . $e->getMessage());
        }
    }

    public function echoEncounterPanelHost(): void
    {
        echo '<div id="claimrev-ready-to-bill" class="mb-2"></div>';
    }
}
```

- [ ] **Step 4: Create `public/assets/js/ready-to-bill.js`**

```js
/**
 * Ready-to-bill panel for the encounter page and the fee sheet.
 * Talks to public/ready_to_bill.php. Must never break the host page:
 * every entry point is wrapped, and a missing hook just means no panel.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var script = document.currentScript;
    if (!script || !script.src) {
        return;
    }
    var endpoint = script.src.replace(/assets\/js\/ready-to-bill\.js.*$/, 'ready_to_bill.php');
    var PENDING_KEY = 'claimrevMarkReadyAfterSave';
    var BADGE = {
        ready: 'badge-success', sent: 'badge-info', forwarded: 'badge-info',
        changed: 'badge-warning', skipped: 'badge-warning',
        error: 'badge-danger', rejected: 'badge-danger', not_marked: 'badge-secondary'
    };

    function findHost() {
        var host = document.getElementById('claimrev-ready-to-bill');
        if (host) {
            return { el: host, saveStay: null };
        }
        // Fee sheet: the "Save Current" button saves and reloads the same page.
        var saveStay = document.querySelector("button[name='bn_save_stay']");
        if (!saveStay || !saveStay.parentNode) {
            if (window.console) { console.info('ClaimRev: fee sheet Save Current button not found; Ready to bill panel not shown'); }
            return null;
        }
        host = document.createElement('span');
        host.id = 'claimrev-ready-to-bill';
        host.className = 'ml-2';
        saveStay.parentNode.appendChild(host);
        return { el: host, saveStay: saveStay };
    }

    function request(params) {
        var opts = { credentials: 'same-origin' };
        if (params) {
            opts.method = 'POST';
            opts.body = new URLSearchParams(params);
        }
        return fetch(endpoint, opts).then(function (r) { return r.json(); });
    }

    function button(label, cls, onClick) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm ' + cls + ' mr-1';
        b.textContent = label;
        b.addEventListener('click', function () {
            try { onClick(); } catch (e) { if (window.console) { console.error('ClaimRev Ready to bill', e); } }
        });
        return b;
    }

    function act(ctx, state, action) {
        request({ action: action, encounter: String(state.encounter), csrf_token: state.csrf })
            .then(function (next) { render(ctx, next); })
            .catch(function () { /* leave the panel as it was */ });
    }

    function render(ctx, state) {
        var el = ctx.el;
        el.textContent = '';
        if (!state || !state.success) {
            return;
        }
        var badge = document.createElement('span');
        badge.className = 'badge ' + (BADGE[state.status] || 'badge-secondary') + ' mr-2';
        badge.textContent = state.label;
        el.appendChild(badge);
        if (!state.canEdit) {
            return;
        }
        if (state.status === 'ready') {
            el.appendChild(button(state.labels.clear, 'btn-secondary', function () { act(ctx, state, 'clear'); }));
            return;
        }
        el.appendChild(button(state.labels.mark, 'btn-success', function () { act(ctx, state, 'mark'); }));
        if (ctx.saveStay) {
            el.appendChild(button(state.labels.saveAndMark, 'btn-success', function () {
                try { sessionStorage.setItem(PENDING_KEY, String(state.encounter)); } catch (e) { return; }
                ctx.saveStay.click();
            }));
        }
    }

    function start() {
        var ctx = findHost();
        if (!ctx) {
            return;
        }
        request(null).then(function (state) {
            var pending = null;
            try { pending = sessionStorage.getItem(PENDING_KEY); sessionStorage.removeItem(PENDING_KEY); } catch (e) { pending = null; }
            // "Save & mark ready": the page has reloaded after saving, so the
            // fingerprint is taken from the saved lines.
            if (ctx.saveStay && state && state.success && state.canEdit && pending === String(state.encounter)) {
                act(ctx, state, 'mark');
                return;
            }
            render(ctx, state);
        }).catch(function () { /* no panel */ });
    }

    try {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () { try { start(); } catch (e) { } });
        } else {
            start();
        }
    } catch (e) {
        if (window.console) { console.error('ClaimRev Ready to bill', e); }
    }
})();
```

- [ ] **Step 5: Register the listeners in `src/Bootstrap.php`**

Add to the `use` block:
```php
use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Encounter\EncounterFormsListRenderEvent;
```

In `subscribeToEvents()`, inside the `if ($this->globalsConfig->isConfigured())` block, after `$this->registerCalendarIndicators();` add:
```php
            $this->registerReadyToBill();
```

Add the method after `registerCalendarIndicators()`:
```php
    public function registerReadyToBill(): void
    {
        if (!$this->getGlobalConfig()->getGlobalSetting(GlobalConfig::CONFIG_ENABLE_AUTO_BILL)) {
            return;
        }
        $ui = new ReadyToBillUi();
        $this->eventDispatcher->addListener(ScriptFilterEvent::EVENT_NAME, $ui->addScript(...));
        if (class_exists(EncounterFormsListRenderEvent::class)) {
            $this->eventDispatcher->addListener(
                EncounterFormsListRenderEvent::EVENT_SECTION_RENDER_PRE,
                $ui->renderEncounterPanel(...)
            );
        }
    }
```

- [ ] **Step 6: Run the tests and lint the JS**

Run: `vendor/bin/phpunit`
Expected: all PASS.

Run: `node --check public/assets/js/ready-to-bill.js`
Expected: no output (valid syntax).

- [ ] **Step 7: Commit**

```bash
git add src/ReadyToBillUi.php src/Bootstrap.php public/assets/js/ready-to-bill.js tests/Unit/ReadyToBillUiTest.php
git commit -m "feat(auto-bill): Ready to bill panel on the encounter page and fee sheet"
```

---

## Task 13: Crossover and tertiary queuing in posting

**Files:**
- Create: `src/CrossoverDetector.php`
- Modify: `src/PaymentAdvicePostingService.php` (the secondary re-queue block, currently lines ~868–873)
- Test: `tests/Unit/CrossoverDetectorTest.php`

Today `postWithinLock()` ends with:
```php
        // If primary was paid and secondary insurance exists, re-queue for
        // secondary billing. Never on a reversal: money was taken back, there
        // is nothing new to forward.
        if ($primary && !$isReversal && SLEOB::arGetPayerID($pid, $serviceDate, 2)) {
            SLEOB::arSetupSecondary($pid, $encounter, false, 0);
        }
```
That bills the secondary a second time on a crossover, and never queues a tertiary.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\CrossoverDetector;
use PHPUnit\Framework\TestCase;

final class CrossoverDetectorTest extends TestCase
{
    public function testForwardedStatusCodesAreCrossovers(): void
    {
        foreach (['19', '20', '21'] as $csc) {
            self::assertTrue(CrossoverDetector::isCrossover(['claimStatusCode' => $csc]), $csc);
        }
    }

    public function testCrossoverCarrierIsACrossover(): void
    {
        self::assertTrue(CrossoverDetector::isCrossover(['claimStatusCode' => '1', 'crossoverCarrier' => ['name' => 'MEDIGAP PLAN', 'identifier' => '']]));
        self::assertTrue(CrossoverDetector::isCrossover(['claimStatusCode' => '1', 'crossoverCarrier' => ['name' => '', 'identifier' => '12345']]));
    }

    public function testPlainPaymentIsNotACrossover(): void
    {
        self::assertFalse(CrossoverDetector::isCrossover(['claimStatusCode' => '1']));
        self::assertFalse(CrossoverDetector::isCrossover(['claimStatusCode' => '1', 'crossoverCarrier' => null]));
        self::assertFalse(CrossoverDetector::isCrossover(['claimStatusCode' => '1', 'crossoverCarrier' => ['name' => ' ', 'identifier' => '']]));
    }

    public function testNextLevelToQueue(): void
    {
        self::assertSame(2, CrossoverDetector::nextLevelToQueue(1, false));
        self::assertSame(3, CrossoverDetector::nextLevelToQueue(2, false));
        self::assertNull(CrossoverDetector::nextLevelToQueue(3, false));
        self::assertNull(CrossoverDetector::nextLevelToQueue(1, true));
    }
}
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter CrossoverDetectorTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/CrossoverDetector.php`**

```php
/**
 * Crossover = the payer already forwarded the claim to the next payer
 * (CLP02 19/20/21, or a crossover carrier on the ERA). Billing the next
 * payer ourselves would send it a duplicate claim.
 */
final class CrossoverDetector
{
    /** @param array<string, mixed> $paymentInfo */
    public static function isCrossover(array $paymentInfo): bool
    {
        $csc = TypeCoerce::asString($paymentInfo['claimStatusCode'] ?? '');
        if (in_array($csc, ['19', '20', '21'], true)) {
            return true;
        }
        $carrier = $paymentInfo['crossoverCarrier'] ?? null;
        if (!is_array($carrier)) {
            return false;
        }
        return trim(TypeCoerce::asString($carrier['name'] ?? '')) !== ''
            || trim(TypeCoerce::asString($carrier['identifier'] ?? '')) !== '';
    }

    /** The payer level to queue after level $postedLevel posts, or null. */
    public static function nextLevelToQueue(int $postedLevel, bool $isReversal): ?int
    {
        if ($isReversal || $postedLevel >= 3) {
            return null;
        }
        return $postedLevel + 1;
    }
}
```

- [ ] **Step 4: Replace the re-queue block in `src/PaymentAdvicePostingService.php`**

Replace the block quoted above with:
```php
        // After level N posts, queue level N+1 when the patient has insurance
        // there. Never on a reversal: money was taken back, there is nothing
        // new to forward. On a crossover the payer already forwarded the
        // claim, so core marks it forwarded (status 6) instead of billing it.
        $nextLevel = CrossoverDetector::nextLevelToQueue($payerType, $isReversal);
        if ($nextLevel !== null && SLEOB::arGetPayerID($pid, $serviceDate, $nextLevel)) {
            $crossover = CrossoverDetector::isCrossover($paymentInfo);
            SLEOB::arSetupSecondary($pid, $encounter, false, $crossover ? 1 : 0);
            if ($crossover) {
                ReadyToBillRepository::markForwarded($pid, $encounter);
            }
        }
```

Then check whether `$primary` is still used elsewhere in the method (it is, around line 785 for PR adjustments) — leave its definition in place.

- [ ] **Step 5: Run the tests**

Run: `vendor/bin/phpunit`
Expected: all PASS (4 new). `PaymentAdvicePostingServiceTest` must stay green.

- [ ] **Step 6: Commit**

```bash
git add src/CrossoverDetector.php src/PaymentAdvicePostingService.php tests/Unit/CrossoverDetectorTest.php
git commit -m "fix(posting): don't re-bill crossovers; queue the tertiary after the secondary posts"
```

---

## Task 14: Batch-post crossovers (CLP02 19/20/21)

**Files:**
- Modify: `src/PaymentAdvicePostingService.php` (`batchPost()`, the `in_array($csc, ['1', '2', '3', '4'], true)` check)
- Test: `tests/Unit/PaymentAdvicePostingServiceTest.php` (append)

- [ ] **Step 1: Write the failing test** (append to `PaymentAdvicePostingServiceTest`)

```php
    public function testBatchPostableStatusCodesIncludeCrossovers(): void
    {
        foreach (['1', '2', '3', '4', '19', '20', '21'] as $csc) {
            self::assertTrue(PaymentAdvicePostingService::isBatchPostable($csc), $csc);
        }
        foreach (['5', '22', '', '0', '25'] as $csc) {
            self::assertFalse(PaymentAdvicePostingService::isBatchPostable($csc), $csc);
        }
    }
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter testBatchPostableStatusCodesIncludeCrossovers`
Expected: FAIL — undefined method.

- [ ] **Step 3: Implement**

Add to `PaymentAdvicePostingService` (next to `shouldNotifyClaimRevWorked`):
```php
    /**
     * Claim status codes batch post handles: processed as primary/secondary/
     * tertiary (1-3), denied (4), and the same three when the payer also
     * forwarded the claim (19-21, crossover). Pended (5) and reversals (22)
     * are deferred for individual approval before this check.
     */
    public static function isBatchPostable(string $claimStatusCode): bool
    {
        return in_array($claimStatusCode, ['1', '2', '3', '4', '19', '20', '21'], true);
    }
```

In `batchPost()`, replace:
```php
            // Only auto-post processed claims (1=primary, 2=secondary, 3=tertiary)
            // Denials (4) are also auto-postable since they just record reason codes
            if (!in_array($csc, ['1', '2', '3', '4'], true)) {
```
with:
```php
            if (!self::isBatchPostable($csc)) {
```

- [ ] **Step 4: Run the tests**

Run: `vendor/bin/phpunit`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add src/PaymentAdvicePostingService.php tests/Unit/PaymentAdvicePostingServiceTest.php
git commit -m "fix(posting): batch post crossover advices (CLP02 19/20/21)"
```

---

## Task 15: Rejected state from the claim status sync

**Files:**
- Modify: `src/ClaimStatusSyncService.php` (after the `ClaimTrackingService::logEvent(... EVENT_REJECTED ...)` call, ~line 129)

- [ ] **Step 1: Add the flag update**

Directly after the `ClaimTrackingService::logEvent(...)` call that logs `EVENT_REJECTED`, before `return [... 'action' => 'denied']`, add:
```php
            // Show the rejection on the auto-bill dashboard. Display only:
            // nothing is re-sent until someone fixes the claim and re-flags it.
            ReadyToBillRepository::markRejected($pid, $encounter, trim($statusName . ' ' . $processFile));
```
Check the variable names in scope at that point (`$pid`, `$encounter`, `$statusName`, `$processFile` are all used by the surrounding `updateClaim`/`logEvent` calls) and use them as they are.

- [ ] **Step 2: Run the tests**

Run: `vendor/bin/phpunit`
Expected: all PASS.

- [ ] **Step 3: Commit**

```bash
git add src/ClaimStatusSyncService.php
git commit -m "feat(auto-bill): mark the Ready flag rejected when ClaimRev or the payer rejects the claim"
```

---

## Task 16: AutoPostClassifier

**Files:**
- Create: `src/AutoPostClassifier.php`
- Test: `tests/Unit/AutoPostClassifierTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutoPostClassifier;
use PHPUnit\Framework\TestCase;

final class AutoPostClassifierTest extends TestCase
{
    private const ALLOWED = ['paid', 'partiallypaid', 'patientresponsibility', 'capitation'];

    /** @param array<string, mixed> $info */
    private static function advice(string $classification = 'Paid', array $info = []): array
    {
        return ['paymentAdviceId' => 'pa-1', 'eraClassification' => $classification, 'paymentInfo' => $info + ['claimStatusCode' => '1']];
    }

    /** @param array<string, mixed> $over */
    private static function preview(array $over = []): array
    {
        return $over + ['alreadyPosted' => false, 'requiresApproval' => false, 'approvalReason' => '', 'canPost' => true, 'errors' => []];
    }

    public function testParseList(): void
    {
        self::assertSame(['paid', 'denied'], AutoPostClassifier::parseList(' Paid, ,DENIED,paid '));
        self::assertSame([], AutoPostClassifier::parseList(''));
    }

    public function testAllowedClassificationPosts(): void
    {
        self::assertSame(AutoPostClassifier::POST, AutoPostClassifier::decide(self::advice(), self::preview(), self::ALLOWED)['action']);
        self::assertSame(AutoPostClassifier::POST, AutoPostClassifier::decide(self::advice('PAID'), self::preview(), self::ALLOWED)['action']);
    }

    public function testUnclassifiedIsHeld(): void
    {
        foreach (['', 'Unknown', ' unknown '] as $c) {
            $d = AutoPostClassifier::decide(self::advice($c), self::preview(), self::ALLOWED);
            self::assertSame([AutoPostClassifier::HOLD, 'unclassified'], [$d['action'], $d['reason']], $c);
        }
    }

    public function testReversalAndPendedAreHeldEvenIfAllowed(): void
    {
        self::assertSame('reversal', AutoPostClassifier::decide(self::advice('Paid', ['claimStatusCode' => '22']), self::preview(), self::ALLOWED)['reason']);
        self::assertSame('pended', AutoPostClassifier::decide(self::advice('Paid', ['claimStatusCode' => '5']), self::preview(), self::ALLOWED)['reason']);
    }

    public function testOutOfOrderLevelIsHeldWithTheApprovalReason(): void
    {
        $d = AutoPostClassifier::decide(self::advice(), self::preview(['requiresApproval' => true, 'approvalReason' => 'secondary_before_primary']), self::ALLOWED);
        self::assertSame([AutoPostClassifier::HOLD, 'secondary_before_primary'], [$d['action'], $d['reason']]);
    }

    public function testUnmatchedIsHeldWithThePreviewError(): void
    {
        $d = AutoPostClassifier::decide(self::advice(), self::preview(['canPost' => false, 'errors' => ['Encounter not found in OpenEMR: pid=1 encounter=5']]), self::ALLOWED);
        self::assertSame([AutoPostClassifier::HOLD, 'unmatched'], [$d['action'], $d['reason']]);
        self::assertStringContainsString('Encounter not found', $d['detail']);
    }

    public function testClassificationNotOnTheListIsHeld(): void
    {
        $d = AutoPostClassifier::decide(self::advice('Denied'), self::preview(), self::ALLOWED);
        self::assertSame([AutoPostClassifier::HOLD, 'classification_not_auto', 'Denied'], [$d['action'], $d['reason'], $d['detail']]);
    }

    public function testDeniedPostsOnceAllowed(): void
    {
        self::assertSame(AutoPostClassifier::POST, AutoPostClassifier::decide(self::advice('Denied'), self::preview(), ['denied'])['action']);
    }

    public function testAlreadyPostedGoesToBatchPostSoTheExceptionClears(): void
    {
        $d = AutoPostClassifier::decide(self::advice(), self::preview(['alreadyPosted' => true, 'canPost' => false]), self::ALLOWED);
        self::assertSame(AutoPostClassifier::POST, $d['action']);
    }

    public function testChecksRunInOrder(): void
    {
        // unclassified beats reversal
        $d = AutoPostClassifier::decide(self::advice('', ['claimStatusCode' => '22']), self::preview(), self::ALLOWED);
        self::assertSame('unclassified', $d['reason']);
    }
}
```

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter AutoPostClassifierTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/AutoPostClassifier.php`**

```php
/**
 * Post or hold one ERA, and why. The first matching check decides; the
 * order is part of the spec (era-auto-post-design "Sorting each advice").
 */
final class AutoPostClassifier
{
    public const POST = 'post';
    public const HOLD = 'hold';

    /** @return list<string> lower-cased, trimmed, unique, non-empty */
    public static function parseList(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $value = strtolower(trim($part));
            if ($value !== '' && !in_array($value, $out, true)) {
                $out[] = $value;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $advice Raw SearchPaymentInfo result
     * @param array<string, mixed> $preview PaymentAdvicePostingService::preview() result
     * @param list<string> $allowed parseList() of the classifications setting
     * @return array{action: string, reason: string, detail: string}
     */
    public static function decide(array $advice, array $preview, array $allowed): array
    {
        $classification = trim(TypeCoerce::asString($advice['eraClassification'] ?? ''));
        $paymentInfo = is_array($advice['paymentInfo'] ?? null) ? $advice['paymentInfo'] : [];
        $csc = TypeCoerce::asString($paymentInfo['claimStatusCode'] ?? '');

        if ($classification === '' || strcasecmp($classification, 'Unknown') === 0) {
            return self::hold('unclassified', 'ClaimRev has not classified this ERA yet');
        }
        if ($csc === '22') {
            return self::hold('reversal', 'Payment reversal');
        }
        if ($csc === '5') {
            return self::hold('pended', 'Pended by the payer');
        }
        if (TypeCoerce::asBool($preview['alreadyPosted'] ?? false)) {
            // batchPost reports "Already posted", which clears any exception row.
            return ['action' => self::POST, 'reason' => '', 'detail' => ''];
        }
        if (TypeCoerce::asBool($preview['requiresApproval'] ?? false)) {
            return self::hold(TypeCoerce::asString($preview['approvalReason'] ?? 'requires_approval'), 'Needs approval');
        }
        if (!TypeCoerce::asBool($preview['canPost'] ?? false)) {
            $errors = is_array($preview['errors'] ?? null) ? $preview['errors'] : [];
            return self::hold('unmatched', implode('; ', array_map(TypeCoerce::asString(...), $errors)));
        }
        if (!in_array(strtolower($classification), $allowed, true)) {
            return self::hold('classification_not_auto', $classification);
        }
        return ['action' => self::POST, 'reason' => '', 'detail' => ''];
    }

    /** @return array{action: string, reason: string, detail: string} */
    private static function hold(string $reason, string $detail): array
    {
        return ['action' => self::HOLD, 'reason' => $reason, 'detail' => $detail];
    }
}
```

- [ ] **Step 4: Run to see it pass**

Run: `vendor/bin/phpunit --filter AutoPostClassifierTest`
Expected: PASS (10 tests).

- [ ] **Step 5: Commit**

```bash
git add src/AutoPostClassifier.php tests/Unit/AutoPostClassifierTest.php
git commit -m "feat(auto-post): post-or-hold classifier"
```

---

## Task 17: EraExceptionRepository

**Files:**
- Create: `src/EraExceptionRepository.php`
- Test: `tests/Unit/EraExceptionRepositoryTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\EraExceptionRepository;
use PHPUnit\Framework\TestCase;

final class EraExceptionRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    /** @return array<string, mixed> */
    private static function advice(): array
    {
        return [
            'paymentAdviceId' => 'pa-1',
            'eraClassification' => 'Denied',
            'paymentInfo' => ['patientControlNumber' => '3-9', 'claimStatusCode' => '1', 'claimPaymentAmount' => 0],
        ];
    }

    public function testRecordHoldUpsertsAndResetsAttempts(): void
    {
        EraExceptionRepository::recordHold(self::advice(), 'classification_not_auto', 'Denied');
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $q['sql']);
        self::assertStringContainsString('attempts = 0', $q['sql']);
        self::assertSame(['pa-1', 3, 9, 'classification_not_auto', 'Denied', 'Denied', '1', 0.0], $q['binds']);
    }

    public function testRecordPostErrorIncrementsAttempts(): void
    {
        EraExceptionRepository::recordPostError(self::advice(), 'Cannot post: no lines');
        self::assertStringContainsString('attempts = attempts + 1', \ClaimRevStubState::$queries[0]['sql']);
        self::assertSame('post_error', \ClaimRevStubState::$queries[0]['binds'][3]);
    }

    public function testUnparseablePcnStoresNullPidEncounter(): void
    {
        $a = self::advice();
        $a['paymentInfo']['patientControlNumber'] = 'garbage';
        EraExceptionRepository::recordHold($a, 'unmatched', 'x');
        self::assertSame([null, null], array_slice(\ClaimRevStubState::$queries[0]['binds'], 1, 2));
    }

    public function testForRecheckSkipsExhaustedPostErrors(): void
    {
        \ClaimRevStubState::$queryResults = [[['payment_advice_id' => 'pa-1'], ['payment_advice_id' => 'pa-2']]];
        self::assertSame(['pa-1', 'pa-2'], EraExceptionRepository::forRecheck(50));
        $sql = \ClaimRevStubState::$queries[0]['sql'];
        self::assertStringContainsString("NOT (reason = 'post_error' AND attempts >= 3)", $sql);
        self::assertStringContainsString('ORDER BY last_seen_at ASC LIMIT 50', $sql);
    }

    public function testExists(): void
    {
        \ClaimRevStubState::$queryResults = [1, null];
        self::assertTrue(EraExceptionRepository::exists('pa-1'));
        self::assertFalse(EraExceptionRepository::exists('pa-2'));
    }

    public function testClear(): void
    {
        EraExceptionRepository::clear('pa-1');
        self::assertStringStartsWith('DELETE FROM mod_claimrev_era_exceptions', \ClaimRevStubState::$queries[0]['sql']);
        self::assertSame(['pa-1'], \ClaimRevStubState::$queries[0]['binds']);
    }
}
```

`PaymentAdvicePostingService::parsePatientControlNumber()` already exists (line ~73) and returns `?array` — read it before Step 3 to confirm its keys (expected `['pid' => int, 'encounter' => int]`); use whatever keys it returns.

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter EraExceptionRepositoryTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/EraExceptionRepository.php`**

```php
use OpenEMR\Common\Database\QueryUtils;

/** Every query on mod_claimrev_era_exceptions (ERAs held for a person). */
final class EraExceptionRepository
{
    public const MAX_POST_ATTEMPTS = 3;

    /** @param array<string, mixed> $advice */
    public static function recordHold(array $advice, string $reason, string $detail): void
    {
        self::upsert($advice, $reason, $detail, 'attempts = 0');
    }

    /** @param array<string, mixed> $advice */
    public static function recordPostError(array $advice, string $message): void
    {
        self::upsert($advice, 'post_error', $message, 'attempts = attempts + 1');
    }

    public static function exists(string $paymentAdviceId): bool
    {
        return QueryUtils::fetchSingleValue(
            'SELECT 1 AS x FROM mod_claimrev_era_exceptions WHERE payment_advice_id = ?',
            'x',
            [$paymentAdviceId]
        ) !== null;
    }

    public static function clear(string $paymentAdviceId): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM mod_claimrev_era_exceptions WHERE payment_advice_id = ?',
            [$paymentAdviceId]
        );
    }

    /** @return list<string> Oldest-seen first, excluding post errors that used up their retries. */
    public static function forRecheck(int $limit): array
    {
        $limit = max(1, $limit);
        $rows = QueryUtils::fetchRecords(
            "SELECT payment_advice_id FROM mod_claimrev_era_exceptions "
            . "WHERE NOT (reason = 'post_error' AND attempts >= " . self::MAX_POST_ATTEMPTS . ") "
            . "ORDER BY last_seen_at ASC LIMIT " . $limit
        );
        return array_map(fn ($r) => TypeCoerce::asString($r['payment_advice_id'] ?? ''), $rows);
    }

    /** @param array<string, mixed> $advice */
    private static function upsert(array $advice, string $reason, string $detail, string $attemptsClause): void
    {
        $info = is_array($advice['paymentInfo'] ?? null) ? $advice['paymentInfo'] : [];
        $pcn = PaymentAdvicePostingService::parsePatientControlNumber(TypeCoerce::asString($info['patientControlNumber'] ?? ''));
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO mod_claimrev_era_exceptions (payment_advice_id, pid, encounter, reason, detail, era_classification, '
            . 'claim_status_code, amount, attempts, first_seen_at, last_seen_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '
            . ($attemptsClause === 'attempts = 0' ? '0' : '1') . ', NOW(), NOW()) '
            . 'ON DUPLICATE KEY UPDATE reason = VALUES(reason), detail = VALUES(detail), '
            . 'era_classification = VALUES(era_classification), claim_status_code = VALUES(claim_status_code), '
            . 'amount = VALUES(amount), ' . $attemptsClause . ', last_seen_at = NOW()',
            [
                TypeCoerce::asString($advice['paymentAdviceId'] ?? ''),
                $pcn === null ? null : $pcn['pid'],
                $pcn === null ? null : $pcn['encounter'],
                $reason,
                $detail,
                TypeCoerce::asString($advice['eraClassification'] ?? ''),
                TypeCoerce::asString($info['claimStatusCode'] ?? ''),
                TypeCoerce::asFloat($info['claimPaymentAmount'] ?? 0),
            ]
        );
    }
}
```

- [ ] **Step 4: Run to see it pass**

Run: `vendor/bin/phpunit --filter EraExceptionRepositoryTest`
Expected: PASS (6 tests). If `testRecordHoldUpsertsAndResetsAttempts` fails on the pid/encounter binds, `parsePatientControlNumber` uses different keys — adjust the two `$pcn[...]` reads to match (not the test).

- [ ] **Step 5: Commit**

```bash
git add src/EraExceptionRepository.php tests/Unit/EraExceptionRepositoryTest.php
git commit -m "feat(auto-post): ERA exceptions repository"
```

---

## Task 18: AutoPostService and its background service

**Files:**
- Create: `src/AutoPostService.php`, `src/ClaimRev_Auto_Post_Service.php`
- Test: `tests/Unit/AutoPostServiceTest.php`

If Task 0 Step 4 found that ClaimRev pages by `skip`, apply that change to `PagingSearchModel` first (see Task 0) and set `skip` in `readDay()` below.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\AutoPostService;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\MockApiFactory;
use PHPUnit\Framework\TestCase;

final class AutoPostServiceTest extends TestCase
{
    /** @var list<list<string>> ids per batchPost call */
    private array $posted = [];

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
    }

    private static function advice(string $id, string $classification = 'Paid'): array
    {
        return ['paymentAdviceId' => $id, 'eraClassification' => $classification,
            'paymentInfo' => ['claimStatusCode' => '1', 'patientControlNumber' => '1-5', 'isWorked' => false]];
    }

    /** @param list<array<string, mixed>> $results */
    private static function page(array $results, int $total): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['results' => $results, 'totalRecords' => $total], JSON_THROW_ON_ERROR));
    }

    /** @param list<Response> $responses */
    private function service(array $responses, int $maxPages = 5, string $today = '2026-12-07'): array
    {
        $factory = new MockApiFactory($responses);
        $service = new AutoPostService(
            $factory->api,
            fn (array $advice): array => ['alreadyPosted' => false, 'requiresApproval' => false, 'approvalReason' => '', 'canPost' => true, 'errors' => []],
            function (array $list): array {
                $this->posted[] = array_map(fn ($a) => $a['paymentAdviceId'], $list);
                return ['results' => array_map(fn ($a) => ['paymentAdviceId' => $a['paymentAdviceId'], 'success' => true, 'message' => 'Posted 1 service line(s)', 'skipped' => false], $list)];
            },
            ['paid'],
            $maxPages,
            $today
        );
        return [$service, $factory];
    }

    public function testReadsAWholeDayBeforePostingThenPostsPageByPage(): void
    {
        $page1 = array_map(fn ($i) => self::advice("a$i"), range(1, 50));
        [$service, $factory] = $this->service([
            self::page($page1, 51),
            self::page([self::advice('a51')], 51),
            self::page([], 0), // recheck has nothing; this response is unused if forRecheck is empty
        ], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame(2, $factory->requestCount());
        self::assertCount(2, $this->posted);
        self::assertCount(50, $this->posted[0]);
        self::assertSame(['a51'], $this->posted[1]);
        self::assertSame(51, $summary['posted']);
        self::assertSame('2026-12-01', $summary['cursor']);
        self::assertSame('2026-12-01', $factory->requestBody(0)['receivedDateStart']);
        self::assertSame('2026-12-01', $factory->requestBody(0)['receivedDateEnd']);
        self::assertFalse($factory->requestBody(0)['isWorked']);
        self::assertSame(1, $factory->requestBody(1)['pagingSearch']['pageIndex']);
    }

    public function testCompletedPastDaysAdvanceTheCursorUpToToday(): void
    {
        [$service] = $this->service([
            self::page([self::advice('d1')], 1),
            self::page([], 0),
            self::page([self::advice('d3')], 1),
        ], 5, '2026-12-03');
        $summary = $service->process('2026-12-01');
        self::assertSame('2026-12-03', $summary['cursor']);
        self::assertSame([['d1'], ['d3']], $this->posted);
    }

    public function testBudgetRunningOutMidDayKeepsTheCursor(): void
    {
        $full = array_map(fn ($i) => self::advice("a$i"), range(1, 50));
        [$service] = $this->service([self::page($full, 120)], 1, '2026-12-07');
        $summary = $service->process('2026-12-01');
        self::assertSame('2026-12-01', $summary['cursor']);
    }

    public function testHeldAdvicesAreRecordedNotPosted(): void
    {
        [$service] = $this->service([self::page([self::advice('ok'), self::advice('den', 'Denied')], 2)], 5, '2026-12-01');
        $summary = $service->process('2026-12-01');
        self::assertSame([['ok']], $this->posted);
        self::assertSame(1, $summary['held']);
        $holds = array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_contains($q['sql'], 'INSERT INTO mod_claimrev_era_exceptions')));
        self::assertSame('den', $holds[0]['binds'][0]);
        self::assertSame('classification_not_auto', $holds[0]['binds'][3]);
        self::assertCount(1, $summary['newHolds']);
    }

    public function testPostFailureBecomesAPostError(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('bad')], 1)]);
        $service = new AutoPostService(
            $factory->api,
            fn (array $a): array => ['alreadyPosted' => false, 'requiresApproval' => false, 'approvalReason' => '', 'canPost' => true, 'errors' => []],
            fn (array $list): array => ['results' => [['paymentAdviceId' => 'bad', 'success' => false, 'message' => 'Cannot post: no lines', 'skipped' => false]]],
            ['paid'],
            5,
            '2026-12-01'
        );
        $summary = $service->process('2026-12-01');
        self::assertSame(1, $summary['errors']);
        $err = array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_contains($q['sql'], 'attempts = attempts + 1')));
        self::assertCount(1, $err);
    }

    public function testSuccessfulAndAlreadyPostedClearTheExceptionRow(): void
    {
        $factory = new MockApiFactory([self::page([self::advice('p1'), self::advice('p2')], 2)]);
        $service = new AutoPostService(
            $factory->api,
            fn (array $a): array => ['alreadyPosted' => false, 'requiresApproval' => false, 'approvalReason' => '', 'canPost' => true, 'errors' => []],
            fn (array $list): array => ['results' => [
                ['paymentAdviceId' => 'p1', 'success' => true, 'message' => 'Posted', 'skipped' => false],
                ['paymentAdviceId' => 'p2', 'success' => false, 'message' => 'Already posted: duplicate detected', 'skipped' => true],
            ]],
            ['paid'],
            5,
            '2026-12-01'
        );
        $service->process('2026-12-01');
        $clears = array_values(array_filter(\ClaimRevStubState::$queries, fn ($q) => str_starts_with($q['sql'], 'DELETE FROM mod_claimrev_era_exceptions')));
        self::assertSame([['p1'], ['p2']], array_column($clears, 'binds'));
    }
}
```

Recheck needs DB rows from `forRecheck()`; with an empty `$queryResults` queue it returns `[]`, so these tests don't exercise it. The recheck loop is covered by the integration checklist (Task 23, step 6).

- [ ] **Step 2: Run to see it fail**

Run: `vendor/bin/phpunit --filter AutoPostServiceTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `src/AutoPostService.php`**

```php
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;

/**
 * The ERA auto-post run. Works one received-date day at a time: ClaimRev's
 * SearchPaymentInfo sorts by payer name then received date (sortField is
 * ignored) and filters by whole days, so a day is the stable unit to page
 * through. A day is read in full (up to the page budget) before anything is
 * posted, because posting removes advices from the unworked list and would
 * shift the pages under a read-while-posting loop.
 * See docs/superpowers/specs/2026-12-07-era-auto-post-design.md.
 */
final class AutoPostService
{
    public const LOCK = 'openemr.claimrev_auto_post';
    private const PAGE_SIZE = 50;
    private const RECHECK_LIMIT = 50;

    /** @var callable(array<string, mixed>): array<string, mixed> */
    private $preview;

    /** @var callable(list<array<string, mixed>>): array<string, mixed> */
    private $batchPost;

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $preview PaymentAdvicePostingService::preview
     * @param callable(list<array<string, mixed>>): array<string, mixed> $batchPost PaymentAdvicePostingService::batchPost
     * @param list<string> $allowed AutoPostClassifier::parseList() result
     */
    public function __construct(
        private readonly ClaimRevApi $api,
        callable $preview,
        callable $batchPost,
        private readonly array $allowed,
        private readonly int $maxPages,
        private readonly string $today,
    ) {
        $this->preview = $preview;
        $this->batchPost = $batchPost;
    }

    public static function run(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $logger = ServiceContainer::getLogger();
        if (!TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_ENABLE_AUTO_POST))) {
            return;
        }
        $interval = max(5, TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTO_POST_INTERVAL) ?? 60, 60));
        if (!AutomationState::isDue(AutomationState::AUTO_POST_LAST_RUN, $interval, time())) {
            return;
        }
        $user = AutomationUser::resolve();
        if ($user === null) {
            $logger->warning('ClaimRev auto-post skipped: Automation User is not set or inactive');
            return;
        }
        if (!NamedLock::acquire(self::LOCK)) {
            return;
        }
        try {
            AutomationState::set(AutomationState::AUTO_POST_LAST_RUN, date('Y-m-d H:i:s'));
            $lookback = max(1, TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTO_POST_LOOKBACK_DAYS) ?? 30, 30));
            $cursor = AutomationState::get(AutomationState::AUTO_POST_CURSOR)
                ?? date('Y-m-d', strtotime('-' . $lookback . ' days') ?: time());
            $allowed = AutoPostClassifier::parseList($globals->getString(
                GlobalConfig::CONFIG_AUTO_POST_CLASSIFICATIONS,
                'Paid,PartiallyPaid,PatientResponsibility,Capitation'
            ));
            $maxPages = max(1, TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTO_POST_MAX_PAGES) ?? 5, 5));

            $summary = AutomationUser::runAs($user, function () use ($cursor, $allowed, $maxPages): array {
                $service = new self(
                    ClaimRevApi::makeFromGlobals(),
                    PaymentAdvicePostingService::preview(...),
                    fn (array $list): array => PaymentAdvicePostingService::batchPost($list),
                    $allowed,
                    $maxPages,
                    date('Y-m-d')
                );
                return $service->process($cursor);
            });
            AutomationState::set(AutomationState::AUTO_POST_CURSOR, $summary['cursor']);
            AutomationState::set(AutomationState::AUTO_POST_FETCH_FAILURES, '0');
            AutomationNotifier::send('ERAs held for review', $summary['newHolds']);
        } catch (ClaimRevException $e) {
            $failures = TypeCoerce::asInt(AutomationState::get(AutomationState::AUTO_POST_FETCH_FAILURES) ?? 0) + 1;
            AutomationState::set(AutomationState::AUTO_POST_FETCH_FAILURES, (string) $failures);
            $logger->error('ClaimRev auto-post could not reach ClaimRev', ['exception' => $e, 'consecutiveFailures' => $failures]);
            if ($failures === 3) {
                AutomationNotifier::send('ERA auto-post cannot reach ClaimRev', ['3 runs in a row failed: ' . $e->getMessage()]);
            }
        } catch (\Throwable $e) {
            $logger->error('ClaimRev auto-post run failed', ['exception' => $e]);
        } finally {
            NamedLock::release(self::LOCK);
        }
    }

    /**
     * @return array{cursor: string, posted: int, held: int, errors: int, newHolds: list<string>}
     */
    public function process(string $cursor): array
    {
        $summary = ['cursor' => $cursor, 'posted' => 0, 'held' => 0, 'errors' => 0, 'newHolds' => []];
        $budget = $this->maxPages;
        $day = $cursor;
        while ($budget > 0) {
            [$advices, $complete, $used] = $this->readDay($day, $budget);
            $budget -= $used;
            foreach (array_chunk($advices, self::PAGE_SIZE) as $page) {
                $this->workPage($page, $summary);
            }
            if (!$complete || $day >= $this->today) {
                break;
            }
            $day = date('Y-m-d', (strtotime($day . ' +1 day') ?: time()));
        }
        $summary['cursor'] = $day;
        $this->recheckHeld($summary);
        return $summary;
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: int} advices, whole day read, pages used
     */
    private function readDay(string $day, int $budget): array
    {
        $all = [];
        $page = 0;
        while ($page < $budget) {
            $model = new PaymentAdviceSearchModel();
            $model->isWorked = false;
            $model->receivedDateStart = $day;
            $model->receivedDateEnd = $day;
            $model->pagingSearch->pageIndex = $page;
            $model->pagingSearch->pageSize = self::PAGE_SIZE;
            $raw = $this->api->searchPaymentInfo($model);
            $results = [];
            foreach (is_array($raw['results'] ?? null) ? $raw['results'] : [] as $entry) {
                if (is_array($entry)) {
                    $results[] = $entry;
                }
            }
            $total = TypeCoerce::asInt($raw['totalRecords'] ?? 0);
            $all = array_merge($all, $results);
            $page++;
            if (count($results) < self::PAGE_SIZE || count($all) >= $total) {
                return [$all, true, $page];
            }
        }
        return [$all, false, $page];
    }

    /**
     * @param list<array<string, mixed>> $page
     * @param array{cursor: string, posted: int, held: int, errors: int, newHolds: list<string>} $summary
     */
    private function workPage(array $page, array &$summary): void
    {
        $toPost = [];
        $byId = [];
        foreach ($page as $advice) {
            $id = TypeCoerce::asString($advice['paymentAdviceId'] ?? '');
            if ($id === '') {
                continue;
            }
            $byId[$id] = $advice;
            $decision = AutoPostClassifier::decide($advice, ($this->preview)($advice), $this->allowed);
            if ($decision['action'] === AutoPostClassifier::POST) {
                $toPost[] = $advice;
                continue;
            }
            $isNew = !EraExceptionRepository::exists($id);
            EraExceptionRepository::recordHold($advice, $decision['reason'], $decision['detail']);
            $summary['held']++;
            if ($isNew) {
                $summary['newHolds'][] = "ERA $id: " . $decision['reason'] . ($decision['detail'] !== '' ? ' (' . $decision['detail'] . ')' : '');
            }
        }
        if ($toPost === []) {
            return;
        }
        $result = ($this->batchPost)($toPost);
        foreach (is_array($result['results'] ?? null) ? $result['results'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = TypeCoerce::asString($row['paymentAdviceId'] ?? '');
            $message = TypeCoerce::asString($row['message'] ?? '');
            if (TypeCoerce::asBool($row['success'] ?? false)) {
                EraExceptionRepository::clear($id);
                $summary['posted']++;
            } elseif (str_starts_with($message, 'Already posted')) {
                EraExceptionRepository::clear($id);
            } elseif (isset($byId[$id])) {
                EraExceptionRepository::recordPostError($byId[$id], $message);
                $summary['errors']++;
            }
        }
    }

    /**
     * Held advices sit behind the cursor; re-fetch and re-sort them by id so
     * ones that have cleared (primary posted, list changed, now classified) post.
     *
     * @param array{cursor: string, posted: int, held: int, errors: int, newHolds: list<string>} $summary
     */
    private function recheckHeld(array &$summary): void
    {
        $page = new PaymentAdvicePage($this->api);
        foreach (EraExceptionRepository::forRecheck(self::RECHECK_LIMIT) as $id) {
            $advice = $page->fetchPaymentAdviceById($id);
            $info = $advice !== null && is_array($advice['paymentInfo'] ?? null) ? $advice['paymentInfo'] : [];
            if ($advice === null || TypeCoerce::asBool($info['isWorked'] ?? false)) {
                // Gone, or worked elsewhere (posted by hand, dismissed in ClaimRev).
                EraExceptionRepository::clear($id);
                continue;
            }
            $this->workPage([$advice], $summary);
        }
    }
}
```

Check `PaymentAdvicePage`'s constructor before relying on `new PaymentAdvicePage($this->api)`: the static entry points call `new self(ClaimRevApi::makeFromGlobals())`, so it takes a `ClaimRevApi`. `ClaimRevException` is the module's existing exception class (`src/ClaimRevException.php`); confirm `ClaimRevApi::searchPaymentInfo` throws it (or a subclass) on HTTP/auth failure — if it throws something else, catch that type in `run()` as well.

`src/ClaimRev_Auto_Post_Service.php`:
```php
<?php

/**
 * Cron-registered entry point for ERA auto-posting. Background service
 * tables identify cron targets by global function name, so this thin
 * wrapper just delegates to the namespaced AutoPostService.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Modules\ClaimRevConnector\AutoPostService;

/**
 * @phpstan-ignore openemr.noGlobalNsFunctions
 */
function start_claimrev_auto_post(): void
{
    AutoPostService::run();
}
```

- [ ] **Step 4: Run to see it pass**

Run: `vendor/bin/phpunit --filter AutoPostServiceTest`
Expected: PASS (6 tests). If the request-body assertions fail, open `ClaimRevApi::post()` to see how it serializes the search model (property names are sent as-is: `receivedDateStart`, `isWorked`, `pagingSearch.pageIndex`) and fix the code, not the assertion, unless the serialization deliberately renames fields.

- [ ] **Step 5: Run the whole suite**

Run: `vendor/bin/phpunit`
Expected: all PASS.

- [ ] **Step 6: Commit**

```bash
git add src/AutoPostService.php src/ClaimRev_Auto_Post_Service.php tests/Unit/AutoPostServiceTest.php
git commit -m "feat(auto-post): ERA auto-post run with day cursor and held-advice recheck"
```

---

## Task 19: Dashboard data

**Files:**
- Create: `src/AutomationDashboardService.php`

Thin SQL, no unit test; verified on the dashboard in Task 23.

- [ ] **Step 1: Create `src/AutomationDashboardService.php`**

```php
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

/** Numbers for the Auto-billing and ERA auto-post dashboard cards. */
final class AutomationDashboardService
{
    /**
     * @return array{enabled: bool, userSet: bool, autoSendOff: bool, states: array<string, int>,
     *               sentByLevel: array{1: int, 2: int, 3: int}, notFlagged: int}
     */
    public static function autoBill(): array
    {
        $globals = OEGlobalsBag::getInstance();
        $states = [];
        foreach (QueryUtils::fetchRecords('SELECT state, COUNT(*) AS n FROM mod_claimrev_ready_to_bill GROUP BY state') as $row) {
            $states[TypeCoerce::asString($row['state'] ?? '')] = TypeCoerce::asInt($row['n'] ?? 0);
        }
        $sent = QueryUtils::querySingleRow(
            'SELECT COUNT(sent_level_1_at) AS l1, COUNT(sent_level_2_at) AS l2, COUNT(sent_level_3_at) AS l3 FROM mod_claimrev_ready_to_bill'
        );
        $days = max(1, TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS) ?? 3, 3));
        $notFlagged = TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(DISTINCT b.pid, b.encounter) AS n FROM billing b "
            . "JOIN form_encounter fe ON fe.pid = b.pid AND fe.encounter = b.encounter "
            . "LEFT JOIN mod_claimrev_ready_to_bill r ON r.pid = b.pid AND r.encounter = b.encounter "
            . "WHERE b.activity = 1 AND b.billed = 0 AND b.code_type <> 'COPAY' AND r.id IS NULL "
            . "AND fe.date < DATE_SUB(NOW(), INTERVAL ? DAY)",
            'n',
            [$days]
        ));
        return [
            'enabled' => TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_ENABLE_AUTO_BILL)),
            'userSet' => AutomationUser::resolve() !== null,
            'autoSendOff' => !TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_AUTO_SEND_CLAIM_FILES)),
            'states' => $states,
            'sentByLevel' => [
                1 => TypeCoerce::asInt($sent === false ? 0 : ($sent['l1'] ?? 0)),
                2 => TypeCoerce::asInt($sent === false ? 0 : ($sent['l2'] ?? 0)),
                3 => TypeCoerce::asInt($sent === false ? 0 : ($sent['l3'] ?? 0)),
            ],
            'notFlagged' => $notFlagged,
        ];
    }

    /**
     * @return array{enabled: bool, userSet: bool, postedToday: int, postedWeek: int, held: array<string, int>,
     *               deniedHeld: int, cursor: string, workbenchUrl: string}
     */
    public static function autoPost(GlobalConfig $config): array
    {
        $globals = OEGlobalsBag::getInstance();
        $user = AutomationUser::resolve();
        $posted = ['today' => 0, 'week' => 0];
        if ($user !== null) {
            $row = QueryUtils::querySingleRow(
                "SELECT COALESCE(SUM(created_time >= CURDATE()), 0) AS today, COUNT(*) AS week FROM ar_session "
                . "WHERE reference LIKE 'ClaimRev-%' AND user_id = ? AND created_time >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)",
                [$user['id']]
            );
            $posted = [
                'today' => TypeCoerce::asInt($row === false ? 0 : ($row['today'] ?? 0)),
                'week' => TypeCoerce::asInt($row === false ? 0 : ($row['week'] ?? 0)),
            ];
        }
        $held = [];
        foreach (QueryUtils::fetchRecords('SELECT reason, COUNT(*) AS n FROM mod_claimrev_era_exceptions GROUP BY reason') as $r) {
            $held[TypeCoerce::asString($r['reason'] ?? '')] = TypeCoerce::asInt($r['n'] ?? 0);
        }
        $deniedHeld = TypeCoerce::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM mod_claimrev_era_exceptions WHERE era_classification IN ('Denied', 'PartiallyDenied')",
            'n'
        ));
        return [
            'enabled' => TypeCoerce::asBool($globals->get(GlobalConfig::CONFIG_ENABLE_AUTO_POST)),
            'userSet' => $user !== null,
            'postedToday' => $posted['today'],
            'postedWeek' => $posted['week'],
            'held' => $held,
            'deniedHeld' => $deniedHeld,
            'cursor' => AutomationState::get(AutomationState::AUTO_POST_CURSOR) ?? '',
            'workbenchUrl' => $config->getPortalUrl() . '/denialworkbench',
        ];
    }
}
```

Check the `fetchSingleValue` stub/real signature allows omitting `$binds` (the real `QueryUtils::fetchSingleValue(string $sql, string $column, array $binds = [])` does).

- [ ] **Step 2: Lint and run**

Run: `php -l src/AutomationDashboardService.php && vendor/bin/phpunit`
Expected: no syntax errors; all PASS.

- [ ] **Step 3: Commit**

```bash
git add src/AutomationDashboardService.php
git commit -m "feat(automation): dashboard numbers"
```

---

## Task 20: Dashboard cards

**Files:**
- Modify: `public/index.php` (a `use` line; data load after `$kpis = DashboardService::getKpis();`; cards before `<!-- AR & Collections -->`)

- [ ] **Step 1: Load the data**

Add to the `use` block:
```php
use OpenEMR\Modules\ClaimRevConnector\AutomationDashboardService;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
```
After `$patientAr = $kpis['patientAr'];` add:
```php
/** @var array<string, mixed> $claimrevGlobals */
$claimrevGlobals = $GLOBALS;
$autoBill = AutomationDashboardService::autoBill();
$autoPost = AutomationDashboardService::autoPost(new GlobalConfig($claimrevGlobals));
```

- [ ] **Step 2: Add the cards** immediately before `<!-- AR & Collections -->`

```php
            <?php if ($autoBill['enabled'] || $autoPost['enabled']) { ?>
            <!-- Automation -->
            <div class="section-title"><?php echo xlt("Automation"); ?></div>
            <div class="row">
                <?php if ($autoBill['enabled']) { ?>
                <div class="col-md-6">
                    <div class="card mb-3">
                        <div class="card-body">
                            <h6 class="card-title"><?php echo xlt("Auto-billing"); ?></h6>
                            <?php if (!$autoBill['userSet']) { ?>
                                <div class="alert alert-danger py-1 small"><?php echo xlt("Automation user not set — auto-billing is not running"); ?></div>
                            <?php } ?>
                            <?php if ($autoBill['autoSendOff']) { ?>
                                <div class="alert alert-warning py-1 small"><?php echo xlt("Auto Send Claim Files is off — generated claims wait in the queue"); ?></div>
                            <?php } ?>
                            <table class="table table-sm mb-0 small">
                                <?php
                                $billRows = [
                                    'waiting' => xl('Waiting'),
                                    'held_changed' => xl('Changed since Ready'),
                                    'skipped' => xl('Skipped'),
                                    'error' => xl('Error'),
                                    'generating' => xl('Interrupted'),
                                    'forwarded' => xl('Forwarded (crossover)'),
                                    'rejected' => xl('Rejected'),
                                ];
                                foreach ($billRows as $state => $label) { ?>
                                    <tr>
                                        <td><a href="automation.php?view=bill&amp;state=<?php echo attr_url($state); ?>"><?php echo text($label); ?></a></td>
                                        <td class="text-right"><?php echo text((string) ($autoBill['states'][$state] ?? 0)); ?></td>
                                    </tr>
                                <?php } ?>
                                <tr>
                                    <td><a href="automation.php?view=bill&amp;state=sent"><?php echo xlt("Sent (primary / secondary / tertiary)"); ?></a></td>
                                    <td class="text-right"><?php echo text($autoBill['sentByLevel'][1] . ' / ' . $autoBill['sentByLevel'][2] . ' / ' . $autoBill['sentByLevel'][3]); ?></td>
                                </tr>
                                <tr>
                                    <td><a href="automation.php?view=notflagged"><?php echo xlt("Not flagged"); ?></a></td>
                                    <td class="text-right"><?php echo text((string) $autoBill['notFlagged']); ?></td>
                                </tr>
                            </table>
                        </div>
                    </div>
                </div>
                <?php } ?>
                <?php if ($autoPost['enabled']) { ?>
                <div class="col-md-6">
                    <div class="card mb-3">
                        <div class="card-body">
                            <h6 class="card-title"><?php echo xlt("ERA auto-post"); ?></h6>
                            <?php if (!$autoPost['userSet']) { ?>
                                <div class="alert alert-danger py-1 small"><?php echo xlt("Automation user not set — ERA auto-post is not running"); ?></div>
                            <?php } ?>
                            <table class="table table-sm mb-0 small">
                                <tr><td><?php echo xlt("Posted today / last 7 days"); ?></td>
                                    <td class="text-right"><?php echo text($autoPost['postedToday'] . ' / ' . $autoPost['postedWeek']); ?></td></tr>
                                <?php foreach ($autoPost['held'] as $reason => $count) { ?>
                                    <tr>
                                        <td><a href="automation.php?view=era&amp;reason=<?php echo attr_url($reason); ?>"><?php echo xlt("Held"); ?>: <?php echo text($reason); ?></a></td>
                                        <td class="text-right"><?php echo text((string) $count); ?></td>
                                    </tr>
                                <?php } ?>
                                <tr>
                                    <td><a href="<?php echo attr($autoPost['workbenchUrl']); ?>" target="_blank" rel="noopener"><?php echo xlt("Denials to work"); ?></a></td>
                                    <td class="text-right"><?php echo text((string) $autoPost['deniedHeld']); ?></td>
                                </tr>
                                <tr><td><?php echo xlt("Reading ERAs received on"); ?></td>
                                    <td class="text-right"><?php echo text($autoPost['cursor']); ?></td></tr>
                            </table>
                        </div>
                    </div>
                </div>
                <?php } ?>
            </div>
            <?php } ?>
```

`attr_url()` is a core OpenEMR escaping helper (URL-encode + attribute escape). Confirm it exists in `library/htmlspecialchars.inc.php` of the fork; if not, use `attr(urlencode($state))`.

- [ ] **Step 3: Lint**

Run: `php -l public/index.php`
Expected: `No syntax errors detected`.

- [ ] **Step 4: Commit**

```bash
git add public/index.php
git commit -m "feat(automation): Auto-billing and ERA auto-post dashboard cards"
```

---

## Task 21: Automation list page and actions

**Files:**
- Create: `public/automation.php`, `public/automation_action.php`

- [ ] **Step 1: Create `public/automation_action.php`**

```php
<?php

/**
 * JSON actions for the automation lists:
 *   action=clear_flag   pid, encounter      -> remove a Ready-to-bill flag
 *   action=dismiss_era  paymentAdviceId     -> drop a held ERA and mark it worked on ClaimRev
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once "../../../../globals.php";

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\EraExceptionRepository;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\PaymentAdvicePage;
use OpenEMR\Modules\ClaimRevConnector\PaymentAdvicePostingService;
use OpenEMR\Modules\ClaimRevConnector\ReadyToBillRepository;

header('Content-Type: application/json');

if (!AclMain::aclCheckCore('acct', 'bill')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
if (!ModuleInput::isPostRequest() || !CsrfHelper::verifyCsrfToken(ModuleInput::postString('csrf_token'), 'automation')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

try {
    $action = ModuleInput::postString('action');
    if ($action === 'clear_flag') {
        ReadyToBillRepository::clear(ModuleInput::postInt('pid'), ModuleInput::postInt('encounter'));
    } elseif ($action === 'dismiss_era') {
        $id = ModuleInput::postString('paymentAdviceId');
        $api = ClaimRevApi::makeFromGlobals();
        // 2000-01-01: without a start date ClaimRev searches only ~90 days back.
        $advice = (new PaymentAdvicePage($api))->fetchPaymentAdviceById($id, '2000-01-01');
        if ($advice === null) {
            // Can't mark it worked, so clearing the row would only bring it back
            // (or hide it with ClaimRev still unworked). Leave it held.
            echo json_encode(['success' => false, 'message' => 'Payment advice not found in ClaimRev']);
            exit;
        }
        if (PaymentAdvicePostingService::shouldNotifyClaimRevWorked($advice)) {
            // Throws on failure: the catch below answers 500 and the row stays.
            (new PaymentAdvicePostingService($api))->notifyClaimRevWorked($advice);
        }
        // Only after the worked toggle succeeded (or it was already worked).
        EraExceptionRepository::clear($id);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unknown action']);
        exit;
    }
    echo json_encode(['success' => true]);
} catch (\Throwable $e) {
    error_log('oe-module-claimrev-connect: automation action failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Action failed']);
}
```

- [ ] **Step 2: Create `public/automation.php`**

```php
<?php

/**
 * Lists behind the dashboard's Auto-billing and ERA auto-post cards.
 *   ?view=bill&state=<state>   Ready-to-bill rows in one state
 *   ?view=notflagged           coded, unbilled, unflagged encounters
 *   ?view=era&reason=<reason>  held ERAs for one reason
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once "../../../../globals.php";

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\ClaimRevConnector\CsrfHelper;
use OpenEMR\Modules\ClaimRevConnector\GlobalConfig;
use OpenEMR\Modules\ClaimRevConnector\ModuleInput;
use OpenEMR\Modules\ClaimRevConnector\TypeCoerce;

$tab = "home";

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill: ClaimRev Connect - Automation", xl("ClaimRev Connect - Automation"));
}

$view = ModuleInput::getString('view', 'bill');
$rows = [];
if ($view === 'era') {
    $rows = QueryUtils::fetchRecords(
        'SELECT * FROM mod_claimrev_era_exceptions WHERE reason = ? ORDER BY first_seen_at',
        [ModuleInput::getString('reason')]
    );
} elseif ($view === 'notflagged') {
    $days = max(1, TypeCoerce::asInt(OEGlobalsBag::getInstance()->get(GlobalConfig::CONFIG_AUTO_BILL_UNFLAGGED_DAYS) ?? 3, 3));
    $rows = QueryUtils::fetchRecords(
        "SELECT b.pid, b.encounter, MIN(fe.date) AS date, CONCAT(p.lname, ', ', p.fname) AS patient FROM billing b "
        . "JOIN form_encounter fe ON fe.pid = b.pid AND fe.encounter = b.encounter "
        . "JOIN patient_data p ON p.pid = b.pid "
        . "LEFT JOIN mod_claimrev_ready_to_bill r ON r.pid = b.pid AND r.encounter = b.encounter "
        . "WHERE b.activity = 1 AND b.billed = 0 AND b.code_type <> 'COPAY' AND r.id IS NULL "
        . "AND fe.date < DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY b.pid, b.encounter ORDER BY date LIMIT 500",
        [$days]
    );
} else {
    $rows = QueryUtils::fetchRecords(
        "SELECT r.*, CONCAT(p.lname, ', ', p.fname) AS patient FROM mod_claimrev_ready_to_bill r "
        . "JOIN patient_data p ON p.pid = r.pid WHERE r.state = ? ORDER BY r.updated_at DESC LIMIT 500",
        [ModuleInput::getString('state', 'waiting')]
    );
}
$csrf = CsrfHelper::collectCsrfToken('automation');
?>
<html>
    <head>
        <title><?php echo xlt("ClaimRev Connect - Automation"); ?></title>
        <?php Header::setupHeader(); ?>
    </head>
    <body class="body_top">
        <div class="container-fluid">
            <?php require '../templates/navbar.php'; ?>
            <p class="mt-3"><a href="index.php">&larr; <?php echo xlt("Dashboard"); ?></a></p>
            <table class="table table-sm table-striped small">
                <?php if ($view === 'era') { ?>
                    <thead><tr><th><?php echo xlt("ERA"); ?></th><th><?php echo xlt("Patient / encounter"); ?></th><th><?php echo xlt("Classification"); ?></th><th><?php echo xlt("Amount"); ?></th><th><?php echo xlt("Detail"); ?></th><th><?php echo xlt("First seen"); ?></th><th></th></tr></thead>
                    <?php foreach ($rows as $r) { ?>
                        <tr>
                            <td><?php echo text(TypeCoerce::asString($r['payment_advice_id'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['pid'] ?? '') . '-' . TypeCoerce::asString($r['encounter'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['era_classification'] ?? '')); ?></td>
                            <td><?php echo text(number_format(TypeCoerce::asFloat($r['amount'] ?? 0), 2)); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['detail'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['first_seen_at'] ?? '')); ?></td>
                            <td><button class="btn btn-sm btn-secondary claimrev-act" data-action="dismiss_era" data-payment-advice-id="<?php echo attr(TypeCoerce::asString($r['payment_advice_id'] ?? '')); ?>"><?php echo xlt("Dismiss"); ?></button></td>
                        </tr>
                    <?php } ?>
                <?php } elseif ($view === 'notflagged') { ?>
                    <thead><tr><th><?php echo xlt("Patient"); ?></th><th><?php echo xlt("Encounter"); ?></th><th><?php echo xlt("Date"); ?></th></tr></thead>
                    <?php foreach ($rows as $r) { ?>
                        <tr>
                            <td><?php echo text(TypeCoerce::asString($r['patient'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['encounter'] ?? '')); ?></td>
                            <td><?php echo text(substr(TypeCoerce::asString($r['date'] ?? ''), 0, 10)); ?></td>
                        </tr>
                    <?php } ?>
                <?php } else { ?>
                    <thead><tr><th><?php echo xlt("Patient"); ?></th><th><?php echo xlt("Encounter"); ?></th><th><?php echo xlt("Reason"); ?></th><th><?php echo xlt("Last file"); ?></th><th><?php echo xlt("Updated"); ?></th><th></th></tr></thead>
                    <?php foreach ($rows as $r) { ?>
                        <tr>
                            <td><?php echo text(TypeCoerce::asString($r['patient'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['encounter'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['state_reason'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['last_x12_filename'] ?? '')); ?></td>
                            <td><?php echo text(TypeCoerce::asString($r['updated_at'] ?? '')); ?></td>
                            <td><button class="btn btn-sm btn-secondary claimrev-act" data-action="clear_flag" data-pid="<?php echo attr(TypeCoerce::asString($r['pid'] ?? '')); ?>" data-encounter="<?php echo attr(TypeCoerce::asString($r['encounter'] ?? '')); ?>"><?php echo xlt("Clear flag"); ?></button></td>
                        </tr>
                    <?php } ?>
                <?php } ?>
            </table>
        </div>
        <script>
            document.querySelectorAll('.claimrev-act').forEach(function (b) {
                b.addEventListener('click', function () {
                    var body = new URLSearchParams({ action: b.dataset.action, csrf_token: <?php echo js_escape($csrf); ?> });
                    if (b.dataset.pid) { body.set('pid', b.dataset.pid); body.set('encounter', b.dataset.encounter); }
                    if (b.dataset.paymentAdviceId) { body.set('paymentAdviceId', b.dataset.paymentAdviceId); }
                    fetch('automation_action.php', { method: 'POST', credentials: 'same-origin', body: body })
                        .then(function (r) { return r.json(); })
                        .then(function (res) { if (res.success) { b.closest('tr').remove(); } else { alert(res.message); } });
                });
            });
        </script>
    </body>
</html>
```

`js_escape()` is core's JS-string escaper (`library/htmlspecialchars.inc.php`); confirm it exists in the fork as with `attr_url()`.

- [ ] **Step 3: Lint**

Run: `php -l public/automation.php && php -l public/automation_action.php`
Expected: no syntax errors.

- [ ] **Step 4: Commit**

```bash
git add public/automation.php public/automation_action.php
git commit -m "feat(automation): lists behind the dashboard cards, clear-flag and dismiss-ERA actions"
```

---

## Task 22: Version, changelog, README

**Files:**
- Modify: `src/Bootstrap.php` (`MODULE_VERSION`), `CHANGELOG.md` (top), `README.md` (settings table near line 71)

- [ ] **Step 1: Bump the version** in `src/Bootstrap.php`

```php
    const MODULE_VERSION = "2.3.0";
```

- [ ] **Step 2: Add the changelog entry** at the top of `CHANGELOG.md`, matching the existing entries' heading style (read the 2.2.1 entry first and copy its structure):

```markdown
## 2.3.0

### Added
- **Auto-billing.** Mark an encounter **Ready to bill** from the encounter page or the fee sheet (**Save & mark ready** saves and marks in one click). A new background service generates the 837 through core OpenEMR's own claim generation and the existing uploader sends it. Off by default (`Enable Auto-bill`).
- If the billing lines change after an encounter is marked Ready, the claim is held until someone marks it again.
- **Secondary and tertiary claims** follow automatically after the previous payer's ERA posts. Crossovers (the payer forwarded the claim) are recorded as forwarded and are not billed again.
- **ERA auto-post.** ERAs post automatically when their ClaimRev ERA classification is in `ERA Classifications to Auto-post` (default: Paid, PartiallyPaid, PatientResponsibility, Capitation). Everything else, plus reversals, pended claims, out-of-order payer levels and unmatched ERAs, is held for review. Off by default (`Enable ERA Auto-post`).
- **Automation User** setting: the OpenEMR user that automatic billing and posting are recorded under. Both services stay off until it is set.
- Dashboard cards for auto-billing (waiting, changed, skipped, error, sent, forwarded, rejected, not flagged) and ERA auto-post (posted, held by reason, denials to work).

### Fixed
- Posting a crossover ERA no longer queues a duplicate secondary claim.
- Batch post now posts crossover ERAs (CLP02 19/20/21) instead of skipping them.

### Upgrade notes
- Three new tables and two background services are created on upgrade.
- Auto-bill generates 837P (professional) claims only. Encounters with a saved UB04 are skipped with "Institutional (837I), bill manually".
- Auto-bill generates files; `Auto Send Claim Files` must also be on for them to upload.
```

- [ ] **Step 3: Add the settings to the README table** (after the `oe_claimrev_config_auto_send_claim_files` row, same column layout):

```markdown
| `oe_claimrev_automation_user`                    | OpenEMR user automatic billing and posting are recorded under. Required for auto-bill and auto-post.                       |
| `oe_claimrev_enable_auto_bill`                   | Generate claims automatically for encounters marked Ready to bill.                                                          |
| `oe_claimrev_auto_bill_interval`                 | Minutes between auto-bill runs (default 60, minimum 5).                                                                     |
| `oe_claimrev_auto_bill_unflagged_days`           | Days before a coded, unflagged encounter is listed on the dashboard (default 3).                                            |
| `oe_claimrev_enable_auto_post`                   | Post ERAs automatically by ClaimRev ERA classification.                                                                     |
| `oe_claimrev_auto_post_interval`                 | Minutes between auto-post runs (default 60, minimum 5).                                                                     |
| `oe_claimrev_auto_post_classifications`          | Comma-separated classifications that auto-post (default Paid,PartiallyPaid,PatientResponsibility,Capitation).               |
| `oe_claimrev_auto_post_max_pages`                | Pages of 50 ERAs read per run (default 5).                                                                                  |
| `oe_claimrev_auto_post_lookback_days`            | How far back the first auto-post run starts (default 30).                                                                   |
```

- [ ] **Step 4: Run the suite**

Run: `vendor/bin/phpunit`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Bootstrap.php CHANGELOG.md README.md
git commit -m "release: 2.3.0 — auto-billing and ERA auto-post"
```

---

## Task 23: Integration checklist (oe8 Docker, DEMO1 / TEST01 simulator)

Run every step on the local OpenEMR with the module from this branch installed and upgraded (Modules → Manage → upgrade/enable so `table.sql` runs). Record pass/fail for each in the PR description. Don't tick a step that wasn't actually run.

- [ ] **Step 1: Setup** — create user `claimrev-auto` (active, accounting ACL). Globals → ClaimRev Connect: set Automation User = claimrev-auto, Enable Auto-bill on, Auto Send Claim Files on, Enable ERA Auto-post on, both intervals 5. Background Services shows `ClaimRev_Auto_Bill` and `ClaimRev_Auto_Post` active.
- [ ] **Step 2: Mark and send** — open an encounter whose primary routes to ClaimRev, code it, open the encounter page: the panel shows "Not marked". Click **Ready to bill** → "Ready — marked by …". Wait for a run (or trigger background services). Expected: panel "Sent (primary)", an 837 in `mod_claimrev_uploads` (status `success`) and then in ClaimRev; Billing Manager shows the encounter billed.
- [ ] **Step 3: Change after marking** — mark another encounter Ready, then change a code in the fee sheet. Expected: panel "Changed since marked ready"; after a run, dashboard "Changed since Ready" = 1, nothing sent, one pnote to the recipients. Click **Ready to bill** again → sent on the next run.
- [ ] **Step 4: Fee sheet Save & mark ready** — edit a fee sheet, click **Save & mark ready**. Expected: page saves and reloads, panel shows Ready; the stored fingerprint matches the saved lines (it sends on the next run, not held).
- [ ] **Step 4a: Fee sheet from the encounter navbar** — open the fee sheet from the encounter's form menu (`load_form.php?formname=fee_sheet`) and from the encounter's form list (`view_form.php`). Expected: the panel shows next to **Save Current** before any save.
- [ ] **Step 4b: Save & mark ready blocked by validation** — clear the fee sheet's default provider (or otherwise fail `validate()`), click **Save & mark ready**. Expected: core's alert, no post, panel unchanged, not marked. Then fix it and click plain **Save Current**: saved, still not marked.
- [ ] **Step 4c: Save & mark ready on a checksum conflict** — open the same fee sheet in two tabs, save a change in tab 1, then click **Save & mark ready** in tab 2. Expected: core's "Someone else has just changed this visit" alert, not marked.
- [ ] **Step 4d: Review mode** — with encounter A open in the session, open encounter B from the patient's past-encounters list in review mode (`forms.php?review_id=B`). Expected: no panel on B's page. Encounter A's page still shows its panel.
- [ ] **Step 4e: Re-mark a sent encounter** — on an encounter showing *Sent*, click **Ready to bill**. Expected: a confirm ("already sent … send again?"); Cancel does nothing, OK marks it Ready.
- [ ] **Step 5: Skips** — an encounter with a self-pay/no-insurance patient and one whose payer routes to another partner. Expected: dashboard Skipped shows both with the right reasons; nothing sent.
- [ ] **Step 6: ERA auto-post** — in Test Mode / TEST01, produce: a paid primary ERA, a denied ERA, a reversal, an ERA with an unknown PCN. Expected after a run: paid posted (ar_session under claimrev-auto, advice marked worked), denied held as `classification_not_auto`, reversal held, unknown held `unmatched`; dashboard counts match. Add `Denied` to the classifications setting → next run posts the denial (via recheck) and clears its row.
- [ ] **Step 6a: More than 50 ERAs from one 835** — in TEST01, produce one 835 with more than 50 claims (e.g. 60) for patients that all match, received on one day before yesterday, with that day as the cursor. Expected after runs: all 60 posted (none left unworked in ClaimRev for that day), the cursor moves past the day only once every advice was read (unique count reached `totalRecords`), and no advice posted twice. All advices from one 835 tie on the server's sort, so this is the case where pages can overlap.
- [ ] **Step 7: Secondary** — patient with primary + secondary: post the primary ERA (auto). Expected: a new claims version at payer type 2; next auto-bill run sends the secondary 837 with COB loops; panel "Sent (secondary)".
- [ ] **Step 8: Crossover** — post an ERA with CLP02 19 for a patient with a secondary. Expected: claim status 6 (forwarded), panel "Forwarded", no secondary 837 generated.
- [ ] **Step 9: Batch failure isolation** — mark three encounters Ready and break one (e.g., blank the rendering provider's NPI *after* marking so the check passes but… if the NPI check catches it, instead remove the patient's subscriber DOB so core's 837 generation errors). Expected: two sent, one Error with a message, attempts = 1.
- [ ] **Step 9a: Forced exception mid-batch** — mark two encounters Ready and make core throw after the first claim is marked billed but before the file is written (a debugger breakpoint throwing in `GeneratorX12::completeToFile`; temporarily `chmod a-w` on the edi directory does *not* throw — core's `write_batch_file()` just returns `false` and prints *Error Generating Batch File*, so use the breakpoint to get an actual exception). Expected: neither is recorded Sent; both show Error *Marked billed but the claim file could not be confirmed — review in Billing Manager* with attempts = 3; nothing in `mod_claimrev_uploads` for a missing file (or, if core stamped the claims row, a row that ends as `claim-file-error` after the 60-minute grace, never uploaded); the next run does not touch them.
- [ ] **Step 9b: Two-claim fallback produces two distinct files** — mark two encounters Ready and break one so the batch throws (as in Step 9). Expected: the retry of the good encounter writes a file whose name differs from the batch attempt's (different second), and each filename has exactly one `mod_claimrev_uploads` row; ClaimRev receives the good claim once.
- [ ] **Step 9c: Billing Manager Re-Open is skipped, not resent** — take an encounter auto-billed in Step 2 (Sent (primary)), Re-Open it in Billing Manager. After a run: panel *Skipped: New or re-opened charges after the claim was sent — bill manually*; no new 837, no new `mod_claimrev_uploads` row.
- [ ] **Step 9d: `auto_sftp_claims_to_x12_partner` = 0** — turn the core global off, mark an encounter Ready. Expected: it sends on the next runs exactly as with the global on (no warning, no "Auto-billing is not running" pnote); one `mod_claimrev_uploads` row, no `x12_remote_tracker` row; Billing Manager's Generate X12 (if used by hand) also offers the file as a download, which is expected.
- [ ] **Step 9h: Core SFTP global on and off both deliver exactly once** — with the ClaimRev partner's SFTP host/login empty: (a) global on (Save Globals, so core activates `X12_SFTP`), bill one encounter from Billing Manager's Generate X12; (b) global off, bill another. Expected for each: ClaimRev receives the file exactly once; one `mod_claimrev_uploads` row ending `success`; in (a) core's `x12_remote_tracker` row for the file also ends `success` (core's own service may mark it `parameter-error` first; the module's mirror overwrites it); in (b) no tracker row. `background_services.require_once` for `X12_SFTP` is `/library/billing_sftp_service.php`.
- [ ] **Step 9i: Upgrade from tracker-based uploads re-sends only recent broken files** — on a site running 2.2.x with the SFTP mock in place, seed `x12_remote_tracker` for the ClaimRev partner with: a `success` row, a `waiting` row, a `parameter-error` row created today, a `login-error` row created 10 days ago, a `waiting` row created 10 days ago (each with a real batch file on disk), and bill one more file with the core global off (claims row, no tracker row). Upgrade to this branch and click Run Upgrade. Expected: `mod_claimrev_uploads` has the success row as `success` (never re-sent), the waiting and today's error row sent on the next `ClaimRev_Send` run, the 10-day-old rows as `upload-error` with attempts 5 (the old waiting one *Queued before the 2.3.0 upgrade and older than 7 days…*) and the untracked file as `upload-error` (*Billed before the 2.3.0 upgrade…*), neither sent until Retry is clicked on the X12 Tracker page; `X12_SFTP` points back at `/library/billing_sftp_service.php`; Setup no longer shows the SFTP Background Service card. Repeat without clicking Run Upgrade: the first `ClaimRev_Send` run creates and seeds the table itself, with the same result. Repeat once more with an SFTP host filled in on the ClaimRev partner: `X12_SFTP` stays on the mock, the PHP log has the warning, and `mod_claimrev_automation_state` `uploads_repoint_blocked` holds the reason; clear the host and login, click Run Upgrade, and it repoints (`uploads_repoint_blocked` = '').
- [ ] **Step 9j: Two `ClaimRev_Send` runs at once upload a file once** — queue one file (bill an encounter; `mod_claimrev_uploads` row `waiting`). Start two runs together, e.g. two shells running the background-service runner for `ClaimRev_Send` at the same moment, or one from cron and one from Background Services in the browser (to widen the window, add a temporary `sleep(20)` before the upload in `ClaimUpload::uploadWaitingFiles`). Expected: ClaimRev receives the file once (one upload in the ClaimRev portal / API log); the row ends `success` with attempts 1 and one `claim_token`; the second run returns at once (`SELECT IS_USED_LOCK('openemr.claimrev_send')` shows the first run's connection while it works). Kill a run mid-upload (stop the PHP process during the sleep): the row stays `in-progress`, and the first run after 15 minutes sets it back to `waiting` (*Previous upload attempt was interrupted*) and sends it; ClaimRev marks that second copy Duplicate.
- [ ] **Step 9k: A batch appended after upload is held, not re-sent** — bill an encounter and let it upload (`success`, `uploaded_bytes` / `uploaded_sha256` set). Make core append to the same file: bill a second encounter from Billing Manager within the same second-resolution filename, or append a second `ISA…IEA` interchange to the file on disk by hand. Expected: within a minute the row becomes `changed-after-upload` with *More claims were appended to this file after it was sent…*; nothing further is uploaded automatically; the X12 Tracker page shows **Retry**, whose confirm warns that claims may be submitted twice; Retry sends the whole file once and the row ends `success` with the new size and hash. Retry on a `success` row (e.g. via the endpoint) answers *already sent* and changes nothing.
- [ ] **Step 9l: Named-lock SQL runs on every supported server, scoped per database** — against the Docker OpenEMR, run each of `ClaimUploadRepository::requeueRetryable()`, `resetInterrupted()`, `discover($partnerId, null)`, `discover($partnerId, '2026-12-01 08:00:00')`, and `ClaimUploadMigration::seedIfNeeded()` once (e.g. via a one-off CLI script or by triggering `ClaimRev_Send` once each) against MySQL 5.7, MySQL 8, and MariaDB — whichever the Docker compose file offers; swap the DB image/tag and re-run `Run Upgrade` if needed. Expected on each: no SQL error, same observable result as on the default DB image. Also run `SELECT GET_LOCK(CONCAT('claimrev.', SHA1(CONCAT(DATABASE(), '/', 'openemr.claimrev_send'))), 0)` and the matching `RELEASE_LOCK` by hand on each server: returns `1` then releases cleanly, and `SELECT GET_LOCK(...)` from a second connection on the *same* database while the first holds it returns `0` (busy) — scoping by `DATABASE()` must not itself break contention within one database.
- [ ] **Step 9e: `gen_x12_based_on_ins_co` on** — turn the core global on, mark an encounter Ready, run from cron/CLI (not the browser) and once from Background Services in the browser. Expected: file `…-batch-p<ClaimRev partner id>.txt` in the partner's `x12_sftp_local_dir` (or edi dir), one `mod_claimrev_uploads` row ending `success`, panel Sent; no CSRF exception from core's completion step (`AutomationUser::runAs()` seeds a throwaway CSRF key when the active session has none). Turn the global off again.
- [ ] **Step 9f: Interrupted run is reaped** — kill a run mid-generation (e.g. `kill -9` the PHP process / restart the container while a large batch generates), or simulate it: `UPDATE mod_claimrev_ready_to_bill SET state = 'generating' WHERE pid = ? AND encounter = ?` on a Waiting row. Expected: the panel shows *Claim generation in progress, or interrupted…* and Clear/Ready are refused (409) until the next run; after the next run the row is *Error: Claim generation was interrupted — check Billing Manager; if the claim was not sent, mark the encounter ready again* with attempts = 3 and later runs leave it alone. Click **Ready to bill** → Waiting → it sends on the next run (if it was not already billed).
- [ ] **Step 9g: Rejected claim → Re-Open → mark ready** — take a Sent encounter and get it rejected (TEST01 rejection, synced so the panel shows *Rejected: … — re-open the claim in Billing Manager, fix it, then mark ready again*; core status 7). First click **Ready to bill** without re-opening: after a run, *Skipped: Claim is marked denied — re-open it in Billing Manager, then mark ready again*, nothing sent. Then Re-Open it in Billing Manager, fix it, click **Ready to bill**: it sends on the next run (panel Sent, new 837 and `mod_claimrev_uploads` row).
- [ ] **Step 10: No automation user** — clear Automation User. Expected: both cards show "Automation user not set"; runs log a warning and do nothing.
- [ ] **Step 11: Fault boundary** — temporarily rename `mod_claimrev_ready_to_bill` (`RENAME TABLE`), load the encounter page and the fee sheet. Expected: both pages render normally (no panel), errors only in the PHP error log. Rename it back.
- [ ] **Step 12a: Browser-triggered run doesn't switch the logged-in user** — as admin in one tab, trigger the auto-bill service from Admin → Background Services ("run now" / the ajax runner). While it runs and after, reload another tab: it is still admin (top-right user, and a new note's author). Then check the session table/file: no `authUserID` of the automation user saved for admin's session. (On 7.x / 8.0.0.x the browser-triggered run records billing under admin — a known limit; a cron/CLI run records under claimrev-auto, see Step 12e.)
- [ ] **Step 12b: Disable/enable the module** — Modules → disable ClaimRev Connect: `ClaimRev_Auto_Bill` and `ClaimRev_Auto_Post` become inactive. Enable: they become active again.
- [ ] **Step 12: Supported versions** — repeat Steps 2 and 4 on each supported OpenEMR version container (fee-sheet hook check).
- [ ] **Step 12d: 7.x dashboard card renders** — on the OpenEMR 7.0.2 container with Enable Auto-bill on, open the ClaimRev dashboard. Expected: the Auto-billing card renders with its counts (no `ArgumentCountError` in the PHP log), as does the ERA auto-post card.
- [ ] **Step 12e: CLI identity on 7.x / 8.0.0.x** — on the 7.0.2 (and an 8.0.0.x) container, mark an encounter Ready and let cron/CLI run the auto-bill service. Expected: the claims history / billing log for that encounter shows claimrev-auto, not an empty or admin user.
- [ ] **Step 12c: Non-root webroot** — install the module on an OpenEMR served under `/openemr` (webroot not empty). Expected: the encounter page and the fee sheet both load `…/openemr/interface/modules/custom_modules/oe-module-claimrev-connect/public/assets/js/ready-to-bill.js` (200 in the network tab) and show the panel; the calendar eligibility stylesheet loads too.
- [ ] **Step 13a: An existing key moves to the current environment** — on a site running 2.2.x with a ZITADEL key loaded and `ClaimRev Environment` = P, upgrade to this branch and click Run Upgrade. Load any module page. Expected: `mod_claimrev_auth_keys` has one row, `environment = 'P'`, with the old key id; `mod_claimrev_automation_state` has `zitadel_keys_migrated` = `P`; `mod_claimrev_auth` row 1 still has its key (kept for a rollback); the Setup card shows the key on Production with the Active badge; Connectivity shows Environment: Production (P), Token: Yes. Repeat, copying the new files but *not* clicking Run Upgrade (drop `mod_claimrev_auth_keys` first): sign-in still works from the old row and Connectivity shows Token: Yes.
- [ ] **Step 13b: Load a P key and an S key** — on Setup, load the production key file with the environment select on **Detect automatically**. Expected: "ZITADEL key saved for Production and the connection to ClaimRev was verified." Load the test-portal (staging) key the same way. Expected: "ZITADEL key saved for Staging. The module is using another environment…", and the card lists both keys with their key ids and expiries; the Production row has the Active badge. Load a deleted or revoked key: "The ZITADEL key was not saved. Neither ClaimRev Production nor Staging accepts it…", and nothing changes. Choose **Production** for the staging key: not saved, "It works on Staging".
- [ ] **Step 13c: Switching environments signs in to the right one** — click **Use this environment** on Staging. Expected: "Now using Staging."; `globals` row `oe_claimrev_config_environment` = `S`; the Staging row is Active; Connectivity shows Environment: Staging (S), Authority `https://auth-staging.claimrev.com`, API Server `https://testapi.claimrev.com`, Token: Yes and the TEST01 default account; `mod_claimrev_auth_keys` row S gets an `access_token`, row P's token is unchanged. Switch back to Production: Connectivity shows `https://auth.claimrev.com`, `https://api.claimrev.com` and the production account, and no new token is requested while P's cached one is fresh. Each confirm prompt names the environment being switched to (for example "Switch the module to Staging (S)?"); Cancel changes nothing.
- [ ] **Step 13c2: Use this environment is hidden on rows without a key** — with keys for P and S only, the Custom (D) row shows "No key" and no **Use this environment** button, and the active row never shows one. The guards also hold against a hand-made POST: with Production active, use the browser dev tools to change the Staging row's **Use this environment** `value` to `D` and click it (confirm). With the D overrides empty: "The environment was not changed. Custom (D) needs its URL overrides set…", and the global is unchanged. Set the D API Server URL, OAuth Authority URL and OAuth Scope overrides, clear the Client Secret in Globals, and repeat: "The environment was not changed. No ZITADEL key is stored for Custom (D), and the Client ID and Client Secret in Globals are not set…". Restore the Client Secret and repeat: "Now using Custom (D). No ZITADEL key is stored for it, so the module signs in with the Client ID and Client Secret from Globals. They must belong to this environment; if sign-in fails, load its key above or switch back." Click **Use this environment** on Production to switch back, and clear the D overrides.
- [ ] **Step 13d: Remove one environment's key** — Remove on Staging (confirm prompt shows). Expected: the S row reads "No key"; the P key and sign-in are unaffected.
- [ ] **Step 13e: Rollback to 2.2 keeps signing in** — on a site migrated in 13a (marker `zitadel_keys_migrated` = `P`), copy the 2.2.x module files back over this branch. Expected: Connectivity shows Token: Yes (2.2 reads the key still in `mod_claimrev_auth` row 1). Copy this branch's files back: the key is not imported again (no `INSERT IGNORE` effect; `mod_claimrev_auth_keys` unchanged) and Production still signs in. Then Remove the Production key on Setup: `mod_claimrev_auth` row 1's `zitadel_key` and `access_token` become NULL, and after another rollback to 2.2 the module signs in with the Client ID / Client Secret, not the removed key.
- [ ] **Step 14: Setup checklist** — on a fresh install (module enabled, Run Upgrade clicked, nothing else configured) open Setup. Expected: the checklist card is first, with "N of M checks passing"; Sign-in shows Couldn't check / "Not tested yet"; Network shows Couldn't check / "Not checked yet" (click **Check network** → Pass listing the hosts); Environment has a key fails; X12 partner fails; Payers warns; Auto Send warns; Automation User is Info (Not needed); Database passes. Loading the page makes no request to ClaimRev (network tab / API log). Fix each in turn using the row's own fix (load a key, Test connection, create the partner, set an insurance company's default partner to ClaimRev, turn on Auto Send Claim Files) and confirm the row turns Pass (Payers shows Info "1 of N"). Then break each item and confirm the row reports it, and its fix works: (a) Test connection with a revoked key → Fail with the message and "Last checked …"; switch environment → "last test was for …"; (b) remove the active key with Client ID / Secret blank → Fail; with them set and a key on the other environment → Warning naming it; (c) rename the partner (X12 Partner Name global) → Fail, and the Create partner link scrolls to the partner card; (d) put an SFTP host on the ClaimRev partner → Warning; then set `uploads_repoint_blocked` (Step 9i's blocked upgrade) → Fail showing the reason; clear the host, Run Upgrade → Pass; (e) turn off Auto Send → Warning, Globals link opens Globals; (f) `UPDATE background_services SET active = 0 WHERE name = 'ClaimRev_Receive'` → Warning "Turned off", **Turn them on** → Pass; delete the row → Warning "Missing", **Set Defaults** → Pass; enable Auto-bill → ClaimRev_Auto_Bill is required too; (g) `ALTER TABLE mod_claimrev_uploads DROP COLUMN attempt_sha256` → Database Fail naming the column, Run Upgrade → Pass; `RENAME TABLE mod_claimrev_uploads TO x` → Database Fail naming the table and Uploads Couldn't check, the rest of the page renders; rename back; (h) enable Auto-bill with no Automation User → Fail "not set"; set a user then deactivate them → Fail "not an active user"; (i) with `ClaimRev_Send` turned off, set one upload row to `upload-error` and one to `waiting` with `updated_at` an hour ago → Uploads Warning with both, X12 Tracker link opens the tracker. Repeat the first screen on the 7.0.2 container and under a `/openemr` webroot (core links include the webroot).
- [ ] **Step 14a: Set Defaults on 7.0.2** — on the 7.0.2 container (no `BackgroundServiceRegistry`), `UPDATE background_services SET active = 0 WHERE name = 'ClaimRev_Receive'` and `DELETE FROM background_services WHERE name = 'ClaimRev_Notifications'`, then click **Set Defaults**. Expected: "Background services have been reset to defaults.", `ClaimRev_Notifications` is back (active 1), `ClaimRev_Receive` is still `active = 0` (toggle kept), no PHP error in the log. Repeat on an 8.0.0.x container; on 8.1+ the same result comes from core's Registry. With the `X12 Partner Name` global blank, the partner card and checklist find a partner named `ClaimRev`.
- [ ] **Step 15: Blocked network is named** — on the oe8 Docker container, block outbound traffic to the ZITADEL host: resolve it (`getent hosts auth.claimrev.com`, or `auth-staging.claimrev.com` for S) and inside the container run `iptables -I OUTPUT -d <each IP> -p tcp --dport 443 -j DROP` (needs `--cap-add=NET_ADMIN`), or instead attach the container to a Docker network without internet (`docker network create --internal claimrev-blocked`, `docker network disconnect <default> <container>`, `docker network connect claimrev-blocked <container>`; this blocks every host and DNS too). Then: (a) Setup → load a key with **Detect automatically**. Expected: "The ZITADEL key was not saved. ClaimRev sign-in could not be reached …" followed by "Couldn't reach auth.claimrev.com: connection timed out — likely an outbound firewall. Allow outbound HTTPS (443) from this server to auth.claimrev.com …" (with the internal network: "DNS lookup failed"). No key or token in the request log of the check (it is a GET of `/.well-known/openid-configuration`). (b) With a key already saved, **Test connection** → Fail; the message and the Sign-in row name the blocked host. (c) **Check network** → the Network row fails naming `auth.claimrev.com` with the allowlist fix and lists `api.claimrev.com` as reachable (iptables case). (d) Connectivity tab → **Check network**: the table shows auth.claimrev.com Blocked with its IP addresses and the fix, api.claimrev.com Reachable with its HTTP status; **Check all environments** lists all six hosts; set `HTTPS_PROXY=http://user:pass@proxy:3128` for the web server and confirm the proxy line shows `http://***@proxy:3128`. (e) Remove the rule (`iptables -D OUTPUT …`, or reconnect the default network), click **Check network** → Pass; **Test connection** → Pass; with a revoked key, Test connection fails and says the network is not blocking ClaimRev. Reloading Setup or Connectivity never runs the check by itself (no requests to ClaimRev's hosts on load beyond the Connectivity card's sign-in, which Step 15b's skip also covers).
- [ ] **Step 15a: A hostname-filtering firewall is reported as blocked within seconds** — simulate a firewall that allowlists by hostname: it lets the TCP connection through, then resets it once it sees the TLS SNI. Inside the container (`--cap-add=NET_ADMIN`): `iptables -I OUTPUT -p tcp --dport 443 -m string --string "auth.claimrev.com" --algo bm -j REJECT --reject-with tcp-reset` (matches the SNI in the ClientHello, after the TCP handshake; use `auth-staging.claimrev.com` for S). Then: (a) Setup → **Check network**. Expected within a few seconds: the Network row fails with "Couldn't reach auth.claimrev.com: the connection was cut off during the secure handshake — typically a firewall that filters by hostname." and the fix "Allow outbound HTTPS (443) from this server to auth.claimrev.com … A firewall that filters by hostname must allow these exact names: they are the TLS SNI names this server sends." — not "TLS failed" and not HTTPS inspection. (b) Connectivity tab → **Check network**: auth.claimrev.com is *Blocked* (errno 35 or 56 in the PHP log, "SSL_ERROR_SYSCALL" / "reset by peer"), api.claimrev.com *Reachable*. (c) **Test connection** → Fail within ~10 seconds; the message starts "Sign-in failed:" (not "Sign-in was refused:") and the network text names the hostname filter. (d) Optional, web filter: point `auth.claimrev.com` at a host serving an HTML "Web Page Blocked" page with a certificate the server trusts (or run an intercepting proxy such as mitmproxy as `HTTPS_PROXY` with a script that answers 403) → *Intercepted*, "answered, but not by ClaimRev — a web filter or proxy may be blocking it", with the page title in the details; a proxy that refuses CONNECT (403) → "the proxy refused this host" and "Ask your proxy administrator to allow these hosts". (e) `/etc/hosts` entry `0.0.0.0 auth.claimrev.com` → *DNS filtered*, "resolves to a blocked/sinkhole address — a DNS filter may be blocking it". Remove the rule and the hosts entry; **Check network** → Pass.
- [ ] **Step 15b: Test connection with the sign-in host blackholed answers in under 15 seconds** — with Step 15's DROP rule on the ZITADEL host's IPs (packets silently dropped, so every connect waits out its timeout) and a key saved for P: (a) click **Test connection** and time it (browser dev tools, the POST to `setup.php`). Expected: under 15 seconds (one 5-second token connect, not retried, then one 5-second probe of the API host; before this fix it was about 100 seconds), "Sign-in failed: … after 1 attempt …", the Network row updated. (b) Load a key with the environment chosen as Production → "ZITADEL key saved for Production, but its sign-in service could not be reached, so the key was not checked …" with the diagnosis shown once, in under 15 seconds (no post-save sign-in). (c) Connectivity tab → **Check network**: the Client Connection card shows "Sign-in: skipped while checking the network …" and the page returns within ~10 seconds; reload the tab within 10 minutes → "Sign-in: skipped: sign-in host unreachable (see Network)", no wait; after 10 minutes (or after removing the rule and clicking **Check network**) a reload signs in again. (d) A background service run (cron) still uses the 30-second connect timeout; nothing else changes for it. Remove the rule.

- [ ] **Step 16: Run URL — signatures, bearer, query keys** — on oe8 (8.5) and the 7.0.2 container: Setup → **Run URL** → **Turn on and generate a secret**; copy the secret (shown once; reload Setup and it is gone, `mod_claimrev_automation_state.run_url_secret` holds ciphertext, not the secret). With `U=https://<host>/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php`, `P=/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php`, `S=<secret>`: (a) good signature: `TS=$(date +%s); SIG=$(printf '%s\nPOST\n%s' "$TS" "$P" | openssl dgst -sha256 -hmac "$S" -hex | sed 's/^.* //'); curl -si -X POST -H "X-ClaimRev-Timestamp: $TS" -H "X-ClaimRev-Signature: $SIG" "$U"` → `202` with an empty body, and `background_services.next_run` moves for the due `ClaimRev_*` rows only (core's own services untouched); the card's Last call shows the time, address and `ran`. Re-send the exact same request (same `TS` and `SIG`) after 60 s → `403` (replay: timestamps must increase), and Last refused call shows it. (b) Same with one hex digit changed → `403 forbidden`; Last refused call updates, Last call doesn't. (c) A timestamp 301 seconds old → `403`, answered before OpenEMR loads (nothing new in `mod_claimrev_automation_state`, nothing in `log`). (d) `curl -si -X POST -H "Authorization: Bearer $S" "$U"` (wait 60 s after (a)) → `202`; `Bearer wrong` (not 43 characters) → `403` before OpenEMR loads; a 43-character wrong token → `403` and counted. (e) `curl -si -X POST "$U?key=$S"` and `"$U?secret=$S"` → `403` without running, and the secret does not appear in the PHP error log. (f) `curl -si "$U"` (GET) → `405` with `Allow: POST`. (g) `?site=nosuchsite` and `?site=../default` → `403`; on a multi-site install the card's URL carries `?site=<id>` and signing that full path works. (h) **Turn off** → the same good request answers `503` with an empty body and the header `X-ClaimRev-Run: disabled` (`curl -si` shows it); a 429 / 403 / 202 never carries that header. Disable the module in Modules → Manage → the same, `503` + `X-ClaimRev-Run: disabled`. (i) HTTPS only: the same good request to `http://` (the container's port 80, or through a proxy that doesn't set `HTTPS=on`) → `403` with an empty body (`Content-Length: 0`), whatever headers it carries, including `X-Forwarded-Proto: https`; open Setup over plain HTTP → the card says "The run URL needs this site to be served over HTTPS with a trusted certificate…", its Turn on / Regenerate / Register buttons are disabled, and a hand-made POST of `runUrlEnable` is refused with the same message. Check `grep -c "$S"` over the Apache access and error logs is 0. (j) The audit log stays quiet: after (a)–(h), `SELECT COUNT(*) FROM log WHERE comments LIKE '%run_url%'` did not grow (the run URL's bookkeeping is written with noLog); Turn on / Regenerate / Turn off are still logged. (k) Response headers: Setup has `Cache-Control: no-store`; no answer from run.php sets a cookie (`Set-Cookie` absent), and no new session file appears per call.
- [ ] **Step 17: Run URL — rate limit and failed-auth throttle** — (a) two good calls within 60 seconds: the second is `429 wait` (last call `rate-limited`); after 60 seconds `204` again. (b) Lockout never locks out the secret: ten bad-signature calls (well-formed: 64 hex, current timestamp) from one address within 10 minutes all answer `403`; the eleventh bad call also answers `403` but is no longer counted or recorded (Last refused call keeps the 10th's time); then a *good* call from that same address answers `202` and runs. `mod_claimrev_automation_state` has one `run_url_fail_<hash>` row for the address, keyed on `REMOTE_ADDR` only (varying `X-Forwarded-For` doesn't create rows; no raw IP in the name); rows untouched for an hour are pruned on the next failure. (c) With a slow run (a temporary `sleep(30)` in `start_X12_Claimrev_send_files`), a second good call during it answers `429` and nothing runs twice (`SELECT IS_USED_LOCK(...)` shows the first connection).
- [ ] **Step 18: Run URL — no double runs with cron or the browser** — on 8.5 (core runner) and 7.0.2 (running-flag claim): with cron also running `background:services run` / `execute_background_services.php` every minute and an admin logged in, call the run URL every minute for 10 minutes. Expected: each `mod_claimrev_uploads` file uploads once, `ClaimRev_Send` never shows two overlapping runs in the PHP log, and on 7.0.2 `running` returns to 0 after each run (also after killing PHP mid-run: the shutdown handler, or `ClaimRev_Watchdog` after 10 minutes, clears it).
- [ ] **Step 19: Run URL — logged-out flow with a pinger** — log everyone out of OpenEMR and remove any cron. Point an external pinger (cron-job.org, or a `while sleep 300; do curl …; done` loop on another machine) at the run URL with the Bearer header. Mark an encounter Ready (then log out). Expected: within ~10 minutes the claim is generated and uploaded, an ERA in Test Mode auto-posts, the Setup checklist's **Background services are running** row is Pass, and the dashboard has no "Claims haven't been sent since …" banner. Stop the pinger for 30 minutes: the dashboard shows the banner with the last run time; the checklist row warns after 10 minutes with this version's cron line (`bin/console background:services run --site=default` on 8.1+, `library/ajax/execute_background_services.php default` on 7.0.2) and a **Set up the run URL** / **Check the run URL** link to the card.
- [ ] **Step 20: Run URL — registration with ClaimRev** — (a) before ClaimRev deploys `OpenEmrRunner`: **Register with ClaimRev** → "ClaimRev hasn't enabled this yet — use an external pinger with the URL and secret."; nothing recorded. (b) On a URL ClaimRev would refuse (the local Docker `https://localhost:9300`, an IP, `http://`), the card lists the reasons and the button is disabled. (c) With a self-signed certificate on a public name → "ClaimRev will refuse this site's certificate (self-signed or untrusted)…", nothing sent. (d) On oe8.claimrev.com (trusted certificate) once the API exists: Registered; the card then shows ClaimRev's Status (last call, last answer 202, failures in a row 0) and ClaimRev's pings show in Last call. Reloading Setup within 90 s doesn't call Status again (cached); **Refresh status** does. **Regenerate secret** re-registers with the new secret and pings keep answering 202; the card says when the previous secret stops working (10 minutes), and a call with the old secret still answers `202` until then and `403` after. A second **Turn on** POST (resubmit an old form) is refused with "already on" and the secret doesn't change. The self-check is a GET: it leaves Last call and Last refused call unchanged. Break the secret on ClaimRev's side (or turn the run URL off and on without re-registering) until ClaimRev pauses: the card shows "ClaimRev has paused calling this site: <lastError>" and **Re-register** recovers. With the API unreachable, the card shows "ClaimRev status unavailable." and Setup still renders. **Turn off** unregisters (DELETE) and the next ping is refused `503`.
- [ ] **Step 21: Run URL — behind Cloudflare → nginx (oe8), and 202 timing** — (a) oe8 is Cloudflare → nginx → PHP. With nginx forwarding `proxy_set_header X-Forwarded-Proto $http_x_forwarded_proto;` (Cloudflare Flexible) or terminating TLS itself (Full / Full strict), a good call through `https://oe8.claimrev.com/...run.php` answers `202`, not `403`; Setup's buttons are enabled and the card shows no HTTPS warning. Remove the `X-Forwarded-Proto` line (Flexible) and reload nginx: run.php answers `403` with an empty body, and **Register with ClaimRev** stops with "PHP on this server doesn't see requests as HTTPS …"; restore it. `curl -si -X POST -H "X-Forwarded-Proto: https" http://<origin-ip>/...run.php` straight at a public origin address → `403` (the header is ignored from a public peer). (b) 202 timing: with a slow run (a temporary `sleep(30)` in `start_X12_Claimrev_send_files`), `curl -s -o /dev/null -w '%{http_code} %{time_total}\n' -X POST -H "Authorization: Bearer $S" "$U"` prints `202` in well under a second on PHP-FPM (oe8), and the run still completes (Last call `ran` ~30 s later). On the mod_php 7.0.2 container record the time too (Content-Length: 0 / Connection: close should let curl return at once; if it waits, note it — the run then starts no new service after 25 s). (c) Make a service fail (temporarily throw in `start_X12_Claimrev_send_files`): the call still answers `202`; the card's Last call shows "ran with errors; see the server error log" in red and the checklist row **Background services are running** warns with **Check the run URL**.

---

## Task 24: Spec corrections

Two spec statements turned out unnecessary while planning; align the Part 2 spec with what was built.

**Files:**
- Modify: `docs/superpowers/specs/2026-12-07-era-auto-post-design.md`

- [ ] **Step 1: Edit the spec**

1. In "Changes to `PaymentAdvicePostingService`", delete the **Classification on the preview** bullet and replace it with: "The classification is read from the advice (`eraClassification`, top level of `ClaimPaymentAggregation`); `PaymentAdvicePage::normalizeAdvice()` already passes it to the Payment Advice page, so `preview()` is unchanged."
2. In "Dashboard: ERA auto-post card", change the *Denials to work* source to: "Held exception rows with a classification of `Denied` or `PartiallyDenied`. The link opens ClaimRev's Denial Workbench (`<portal>/denialworkbench`), which lists all denials."
3. In "Exceptions", change "or when someone dismisses it from Payment Advice" to "or when someone dismisses it from the automation list (dashboard → held ERAs)".

- [ ] **Step 2: Commit**

```bash
git add docs/superpowers/specs/2026-12-07-era-auto-post-design.md
git commit -m "docs: align ERA auto-post spec with the implementation plan"
```

---

## Task 25: Final review and PR

- [ ] **Step 1: Full suite**

Run: `vendor/bin/phpunit`
Expected: all PASS; record the test count.

- [ ] **Step 2: Lint every changed PHP file**

Run: `git diff --name-only main...HEAD -- '*.php' | xargs -n1 php -l`
Expected: `No syntax errors detected` for each.

- [ ] **Step 3: Code review** — use superpowers:requesting-code-review on the branch diff. Fix confirmed findings, re-run Steps 1–2.

- [ ] **Step 4: Push and open the PR** (only when the user asks)

```bash
git push -u origin release/2.3.0
gh pr create --base main --title "2.3.0: auto-billing and ERA auto-post" --body-file <scratchpad>/pr-body.md
```
The PR body: summary, the Task 0 spike results, the Task 23 checklist with pass/fail per step, and the attribution line `🤖 Generated with [Claude Code](https://claude.com/claude-code)`. Other items planned for 2.3.0 land on this branch before merge.
