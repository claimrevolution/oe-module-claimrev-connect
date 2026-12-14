<?php

/**
 * The ERA auto-post run: post unworked payment advices from ClaimRev.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;

/**
 * The ERA auto-post run. When the cursor is behind yesterday it first asks
 * for the whole span from the cursor to today in one search: a catch-up
 * (first run, auto-post just switched on, a long outage) would otherwise
 * spend a page of the budget on every day, empty ones included, and creep
 * forward a few days per run. If the span holds more advices than the page
 * budget can read, it falls back to one received-date day at a time:
 * ClaimRev's SearchPaymentInfo sorts by payer name then received date
 * (sortField is ignored) and filters by whole days, so a day is the stable
 * unit to page through. A span or day is read in full (up to the page
 * budget) before anything is posted, because posting removes advices from
 * the unworked list and would shift the pages under a read-while-posting loop.
 * See docs/superpowers/specs/2026-12-07-era-auto-post-design.md.
 *
 * @phpstan-type Summary array{cursor: string, posted: int, held: int, errors: int, newHolds: list<string>, fetchError: string}
 */
final class AutoPostService
{
    public const LOCK = 'openemr.claimrev_auto_post';
    private const PAGE_SIZE = 50;
    private const RECHECK_LIMIT = 50;
    /** Consecutive recheck fetch failures after which the recheck stops for this run. */
    private const RECHECK_MAX_FAILURES = 3;
    /** Received-date start for re-fetching a held advice by id; see PaymentAdvicePage::fetchPaymentAdviceById(). */
    private const FETCH_BY_ID_START = '2000-01-01';
    /** Consecutive failed runs that send one "cannot reach ClaimRev" notice. */
    private const FETCH_FAILURE_NOTICE_AT = 3;

    /** @var callable(array<string, mixed>): array<string, mixed> */
    private $preview;

    /** @var callable(list<array<string, mixed>>, bool): array<string, mixed> */
    private $batchPost;

    private readonly int $maxPages;

    /** @var array<string, true> Advice ids already sorted in this run. */
    private array $handled = [];

    /** @var list<string> The last process() call's new holds, even if it threw. */
    private array $newHolds = [];

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $preview PaymentAdvicePostingService::preview
     * @param callable(list<array<string, mixed>>, bool): array<string, mixed> $batchPost PaymentAdvicePostingService::batchPost
     * @param list<string> $allowed AutoPostClassifier::parseList() result
     * @param string $today Y-m-d; the cursor never moves past the day before it
     * @param bool $skipMarkWorked The module's Test Mode: post in OpenEMR but leave
     *     the advice unworked in ClaimRev, as the manual post endpoint does
     */
    public function __construct(
        private readonly ClaimRevApi $api,
        callable $preview,
        callable $batchPost,
        private readonly array $allowed,
        int $maxPages,
        private readonly string $today,
        private readonly bool $skipMarkWorked = false,
    ) {
        $this->preview = $preview;
        $this->batchPost = $batchPost;
        // A budget of 0 would read nothing and leave the cursor stuck forever.
        $this->maxPages = max(1, $maxPages);
    }

    public static function run(): void
    {
        // Everything is inside the try, the cheap checks before the lock
        // included: this runs from the background-service runner on any page
        // load, and nothing here may throw into it. The lock is released only
        // when this call took it.
        $acquired = false;
        $user = null;
        try {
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
            $acquired = true;
            // Another process may have finished a run between the check above
            // and taking the lock.
            if (!AutomationState::isDue(AutomationState::AUTO_POST_LAST_RUN, $interval, time())) {
                return;
            }
            AutomationState::set(AutomationState::AUTO_POST_LAST_RUN, date('Y-m-d H:i:s'));
            $lookback = max(1, TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTO_POST_LOOKBACK_DAYS) ?? 30, 30));
            $cursor = self::startCursor(AutomationState::get(AutomationState::AUTO_POST_CURSOR), $lookback, time());
            $allowed = AutoPostClassifier::parseList($globals->getString(
                GlobalConfig::CONFIG_AUTO_POST_CLASSIFICATIONS,
                'Paid,PartiallyPaid,PatientResponsibility,Capitation'
            ));
            $maxPages = max(1, TypeCoerce::asInt($globals->get(GlobalConfig::CONFIG_AUTO_POST_MAX_PAGES) ?? 5, 5));
            // Same rule as public/payment_advice_post.php: Test Mode skips the
            // mark-worked call to ClaimRev.
            $testMode = GlobalConfig::isTestModeValue($globals->get(GlobalConfig::CONFIG_ENABLE_TEST_MODE));

            $summary = AutomationUser::runAs($user, function () use ($cursor, $allowed, $maxPages, $testMode): array {
                $service = new self(
                    ClaimRevApi::makeFromGlobals(),
                    PaymentAdvicePostingService::preview(...),
                    PaymentAdvicePostingService::batchPost(...),
                    $allowed,
                    $maxPages,
                    date('Y-m-d'),
                    $testMode
                );
                try {
                    return $service->process($cursor);
                } finally {
                    // Inside runAs so the message is authored by the automation
                    // user; in finally so holds recorded before an unexpected
                    // failure are still reported.
                    AutomationNotifier::send('ERAs held for review', $service->newHolds());
                }
            });
            // Saved even after a fetch error: days fully read before it are done.
            AutomationState::set(AutomationState::AUTO_POST_CURSOR, $summary['cursor']);
            if ($summary['fetchError'] !== '') {
                self::recordFetchFailure($user, $summary['fetchError']);
            } else {
                AutomationState::set(AutomationState::AUTO_POST_FETCH_FAILURES, '0');
            }
            if ($summary['posted'] + $summary['held'] + $summary['errors'] > 0) {
                $logger->info('ClaimRev auto-post run', $summary);
            }
        } catch (ClaimRevException $e) {
            // Authentication / configuration failures from makeFromGlobals().
            try {
                if ($user === null) {
                    throw $e;
                }
                self::recordFetchFailure($user, $e->getMessage(), $e);
            } catch (\Throwable $inner) {
                ServiceContainer::getLogger()->error('ClaimRev auto-post run failed', ['exception' => $inner]);
            }
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error('ClaimRev auto-post run failed', ['exception' => $e]);
        } finally {
            if ($acquired) {
                NamedLock::release(self::LOCK);
            }
        }
    }

    /**
     * Where this run starts: the stored cursor, clamped to today, or today
     * minus the lookback when there is none (or it is not a valid date).
     */
    public static function startCursor(?string $stored, int $lookbackDays, int $now): string
    {
        $today = date('Y-m-d', $now);
        if ($stored === null || !self::isDate($stored)) {
            return date('Y-m-d', strtotime('-' . max(1, $lookbackDays) . ' days', $now) ?: $now);
        }
        return $stored > $today ? $today : $stored;
    }

    /**
     * @param array{id: int, username: string, authorized: int, group: string} $user
     */
    private static function recordFetchFailure(array $user, string $message, ?\Throwable $e = null): void
    {
        $failures = TypeCoerce::asInt(AutomationState::get(AutomationState::AUTO_POST_FETCH_FAILURES) ?? 0) + 1;
        AutomationState::set(AutomationState::AUTO_POST_FETCH_FAILURES, (string) $failures);
        ServiceContainer::getLogger()->error(
            'ClaimRev auto-post could not reach ClaimRev',
            ['error' => $message, 'exception' => $e, 'consecutiveFailures' => $failures]
        );
        if ($failures === self::FETCH_FAILURE_NOTICE_AT) {
            AutomationUser::runAs($user, static function () use ($message): void {
                AutomationNotifier::send(
                    'ERA auto-post cannot reach ClaimRev',
                    [self::FETCH_FAILURE_NOTICE_AT . ' runs in a row failed: ' . $message]
                );
            });
        }
    }

    private static function nextDay(string $day, int $offset): string
    {
        return date('Y-m-d', strtotime($day . ' ' . sprintf('%+d', $offset) . ' day') ?: time());
    }

    private static function isDate(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    /**
     * @return Summary
     */
    public function process(string $cursor): array
    {
        $this->handled = [];
        // A cursor after today (clock moved back, bad stored value) would read
        // only future days and never come back to today.
        $day = (!self::isDate($cursor) || $cursor > $this->today) ? $this->today : $cursor;
        $summary = ['cursor' => $day, 'posted' => 0, 'held' => 0, 'errors' => 0, 'newHolds' => [], 'fetchError' => ''];
        try {
            // Today and yesterday are re-read every run: ClaimRev filters by UTC
            // day and ends a day at 23:59:59, so an advice received late in the
            // local day can land on a day already read. Only a completed day
            // before yesterday moves the cursor.
            $yesterday = self::nextDay($this->today, -1);
            $cursor = $day;
            $budget = $this->maxPages;
            $byDay = true;
            if ($day < $yesterday) {
                try {
                    [$advices, $complete, $used] = $this->readSpan($day, $this->today, $budget, true);
                    if ($complete) {
                        foreach (array_chunk($advices, self::PAGE_SIZE) as $page) {
                            $this->workPage($page, $summary);
                        }
                        $cursor = $yesterday;
                        $byDay = false;
                    } else {
                        // Too many for one run, or the pages overlapped: read
                        // day by day with what is left (at least one page, so
                        // the cursor can still move).
                        $budget = max(1, $budget - $used);
                    }
                } catch (ClaimRevException $e) {
                    $summary['fetchError'] = $e->getMessage();
                    $byDay = false;
                }
            }
            while ($byDay && $budget > 0) {
                try {
                    [$advices, $complete, $used] = $this->readSpan($day, $day, $budget, false);
                } catch (ClaimRevException $e) {
                    // Nothing of this day was posted; the next run re-reads it.
                    $summary['fetchError'] = $e->getMessage();
                    break;
                }
                $budget -= $used;
                foreach (array_chunk($advices, self::PAGE_SIZE) as $page) {
                    $this->workPage($page, $summary);
                }
                if (!$complete) {
                    break;
                }
                if ($day < $yesterday) {
                    $cursor = self::nextDay($day, 1);
                }
                if ($day >= $this->today) {
                    break;
                }
                $day = self::nextDay($day, 1);
            }
            $summary['cursor'] = $cursor;
            if ($summary['fetchError'] === '') {
                $this->recheckHeld($summary);
            }
        } finally {
            // Kept even when something unexpected ends the run part-way, so the
            // caller can still report the holds already recorded: next run they
            // exist and would not be reported as new.
            $this->newHolds = $summary['newHolds'];
        }
        return $summary;
    }

    /**
     * New holds from the last process() call, including one that threw.
     *
     * @return list<string>
     */
    public function newHolds(): array
    {
        return $this->newHolds;
    }

    /**
     * Read the unworked advices received from $start to $end (whole days).
     *
     * @param bool $giveUpIfOver stop after the first page when its total is
     *     more than the budget can read, instead of reading a part of it
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: int} advices, whole span read, pages used
     */
    private function readSpan(string $start, string $end, int $budget, bool $giveUpIfOver): array
    {
        /** @var array<string, array<string, mixed>> $all */
        $all = [];
        $page = 0;
        while ($page < $budget) {
            $model = new PaymentAdviceSearchModel();
            $model->isWorked = false;
            $model->receivedDateStart = $start;
            $model->receivedDateEnd = $end;
            $model->pagingSearch->pageIndex = $page;
            $model->pagingSearch->pageSize = self::PAGE_SIZE;
            $raw = $this->api->searchPaymentInfo($model);
            $results = [];
            foreach (is_array($raw['results'] ?? null) ? $raw['results'] : [] as $entry) {
                if (is_array($entry)) {
                    /** @var array<string, mixed> $entry */
                    $results[] = $entry;
                }
            }
            $total = TypeCoerce::asInt($raw['totalRecords'] ?? 0);
            $page++;
            $new = 0;
            foreach ($results as $entry) {
                $id = TypeCoerce::asString($entry['paymentAdviceId'] ?? '');
                if ($id !== '' && !isset($all[$id])) {
                    $all[$id] = $entry;
                    $new++;
                }
            }
            // With a total, the day is whole only once every advice it
            // counts has been seen: advices from one 835 tie on the server's
            // sort, so pages can overlap and a short last page can still
            // leave some unread. Without one, a short page is the end.
            $complete = $total > 0 ? count($all) >= $total : count($results) < self::PAGE_SIZE;
            if ($complete) {
                return [array_values($all), true, $page];
            }
            if ($giveUpIfOver && $total > $budget * self::PAGE_SIZE) {
                return [[], false, $page];
            }
            if (count($results) < self::PAGE_SIZE) {
                // The last page came up short of the total. Not complete; the
                // next run re-reads the day.
                return [array_values($all), false, $page];
            }
            if ($new === 0) {
                // A full page of advices already read: the pages shifted or
                // paging isn't honored. Stop without calling the day complete;
                // the next run re-reads it after this run's posts drop out.
                return [array_values($all), false, $page];
            }
        }
        return [array_values($all), false, $page];
    }

    /**
     * @param list<array<string, mixed>> $page
     * @param Summary $summary
     */
    private function workPage(array $page, array &$summary): void
    {
        /** @var array<string, array<string, mixed>> $byId */
        $byId = [];
        foreach ($page as $advice) {
            $id = TypeCoerce::asString($advice['paymentAdviceId'] ?? '');
            if ($id === '' || isset($this->handled[$id])) {
                continue;
            }
            $this->handled[$id] = true;
            $byId[$id] = $advice;
        }
        if ($byId === []) {
            return;
        }
        // Post errors out of retries stay held until a person acts on them.
        // Not counted in held: they were counted when held, and today and
        // yesterday are re-read every run.
        foreach (EraExceptionRepository::exhaustedPostErrors(array_keys($byId)) as $id) {
            unset($byId[$id]);
        }

        $toPost = [];
        foreach ($byId as $id => $advice) {
            try {
                $preview = ($this->preview)($advice);
            } catch (\Throwable $e) {
                // One advice that can't be checked must not end the run. The
                // classifier still applies its own checks (unclassified,
                // reversal, pended) first; otherwise it is held as unmatched.
                $preview = ['canPost' => false, 'errors' => ['Could not check this ERA against OpenEMR: ' . $e->getMessage()]];
            }
            $decision = AutoPostClassifier::decide($advice, $preview, $this->allowed);
            if ($decision['action'] === AutoPostClassifier::POST) {
                $toPost[] = $advice;
                continue;
            }
            if ($decision['action'] === AutoPostClassifier::CLEAR) {
                EraExceptionRepository::clear($id);
                continue;
            }
            $this->hold($advice, $id, $decision['reason'], $decision['detail'], $summary);
        }
        if ($toPost === []) {
            return;
        }

        try {
            $result = ($this->batchPost)($toPost, $this->skipMarkWorked);
        } catch (\Throwable $e) {
            foreach ($toPost as $advice) {
                $this->postError($advice, 'Batch post failed: ' . $e->getMessage(), $summary);
            }
            return;
        }
        $reported = [];
        foreach (is_array($result['results'] ?? null) ? $result['results'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = TypeCoerce::asString($row['paymentAdviceId'] ?? '');
            if ($id === '') {
                continue;
            }
            $reported[$id] = true;
            $message = TypeCoerce::asString($row['message'] ?? '');
            if (TypeCoerce::asBool($row['success'] ?? false)) {
                EraExceptionRepository::clear($id);
                $summary['posted']++;
            } elseif (str_starts_with($message, 'Already posted')) {
                EraExceptionRepository::clear($id);
            } elseif (str_starts_with($message, 'Skipped') && isset($byId[$id])) {
                // A status batchPost does not handle; retrying won't change it.
                $this->hold($byId[$id], $id, 'unsupported_status', $message, $summary);
            } elseif (isset($byId[$id])) {
                $this->postError($byId[$id], $message !== '' ? $message : 'Post failed with no message', $summary);
            }
        }
        foreach ($toPost as $advice) {
            $id = TypeCoerce::asString($advice['paymentAdviceId'] ?? '');
            if (!isset($reported[$id])) {
                $this->postError($advice, 'Batch post returned no result for this ERA', $summary);
            }
        }
    }

    /**
     * @param array<string, mixed> $advice
     * @param Summary $summary
     */
    private function hold(array $advice, string $id, string $reason, string $detail, array &$summary): void
    {
        $isNew = !EraExceptionRepository::exists($id);
        EraExceptionRepository::recordHold($advice, $reason, $detail);
        $summary['held']++;
        if ($isNew) {
            $summary['newHolds'][] = "ERA $id: " . $reason . ($detail !== '' ? ' (' . $detail . ')' : '');
        }
    }

    /**
     * @param array<string, mixed> $advice
     * @param Summary $summary
     */
    private function postError(array $advice, string $message, array &$summary): void
    {
        $id = TypeCoerce::asString($advice['paymentAdviceId'] ?? '');
        $isNew = !EraExceptionRepository::exists($id);
        EraExceptionRepository::recordPostError($advice, $message);
        $summary['errors']++;
        if ($isNew) {
            $summary['newHolds'][] = "ERA $id: post_error ($message)";
        }
    }

    /**
     * Held advices sit behind the cursor; re-fetch and re-sort them by id so
     * ones that have cleared (primary posted, list changed, now classified) post.
     * Advices already sorted earlier in this run are skipped.
     *
     * @param Summary $summary
     */
    private function recheckHeld(array &$summary): void
    {
        $page = new PaymentAdvicePage($this->api);
        $failures = 0;
        $missing = [];
        foreach (EraExceptionRepository::forRecheck(self::RECHECK_LIMIT) as $id) {
            if ($id === '' || isset($this->handled[$id])) {
                continue;
            }
            try {
                $advice = $page->fetchPaymentAdviceById($id, self::FETCH_BY_ID_START);
            } catch (ClaimRevException $e) {
                // Leave the row for the next run. Several in a row means
                // ClaimRev is down; stop instead of making 50 failing calls.
                ServiceContainer::getLogger()->warning(
                    'ClaimRev auto-post could not re-check a held ERA',
                    ['paymentAdviceId' => $id, 'error' => $e->getMessage()]
                );
                if (++$failures >= self::RECHECK_MAX_FAILURES) {
                    break;
                }
                continue;
            }
            $failures = 0;
            if ($advice === null) {
                // Not returned is not proof it was worked (a search filter or
                // account change can hide it). Keep it held for a person, but
                // let the other rows have their turn at the recheck.
                EraExceptionRepository::touch($id);
                $missing[] = $id;
                continue;
            }
            $info = is_array($advice['paymentInfo'] ?? null) ? $advice['paymentInfo'] : [];
            if (TypeCoerce::asBool($info['isWorked'] ?? false)) {
                // Worked elsewhere (posted by hand, dismissed in ClaimRev).
                EraExceptionRepository::clear($id);
                continue;
            }
            $this->workPage([$advice], $summary);
        }
        if ($missing !== []) {
            ServiceContainer::getLogger()->warning(
                'ClaimRev auto-post: held ERAs not returned by ClaimRev were left held',
                ['paymentAdviceIds' => $missing]
            );
        }
    }
}
