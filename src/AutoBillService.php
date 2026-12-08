<?php

/**
 * The auto-bill run: generate claims for encounters marked Ready to bill.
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
 * The auto-bill run: generate claims for encounters marked Ready to bill.
 * See docs/superpowers/specs/2026-12-07-auto-send-claims-design.md.
 */
final class AutoBillService
{
    public const LOCK = 'openemr.claimrev_auto_bill';

    public const UNRECOVERABLE_REASON = 'Marked billed but the claim file could not be confirmed — review in Billing Manager';

    /** Lines of core's billing messages kept in an error reason. */
    private const REASON_MESSAGE_LINES = 3;

    /** @var callable(int, int, int): array<string, mixed> */
    private $loadFacts;

    /** @var callable(int, int, string): array{outcome: string, file: string} */
    private $generatedFile;

    /** @var callable(): string */
    private $dbNow;

    /** @var callable(list<array{pid: int, encounter: int, partnerId: int, payerId: int, level: int}>): list<array{pid: int, encounter: int, partnerId: int, payerId: int, level: int}> */
    private $filterGenerating;

    /**
     * @param callable(int, int, int): array<string, mixed> $loadFacts AutoBillFacts::load
     * @param callable(int, int, string): array{outcome: string, file: string} $generatedFile AutoBillFacts::generatedFile
     * @param callable(): string $dbNow AutoBillFacts::dbNow (database clock, compared with billing.process_date)
     * @param ?callable $filterGenerating ReadyToBillRepository::filterGenerating (the default)
     */
    public function __construct(
        private readonly ClaimGenerator $generator,
        callable $loadFacts,
        callable $generatedFile,
        callable $dbNow,
        private readonly int $claimRevPartnerId,
        ?callable $filterGenerating = null,
    ) {
        $this->loadFacts = $loadFacts;
        $this->generatedFile = $generatedFile;
        $this->dbNow = $dbNow;
        $this->filterGenerating = $filterGenerating ?? ReadyToBillRepository::filterGenerating(...);
    }

    public static function run(): void
    {
        // Everything is inside the try, the cheap checks before the lock
        // included: this runs from the background-service runner on any page
        // load, and nothing here may throw into it. The lock is released only
        // when this call took it.
        $acquired = false;
        try {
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
            $acquired = true;
            // Holding the lock proves no run is live (MySQL frees it when a
            // dead process's connection closes), so any generating row is left
            // over from a run that died mid-generation. Release those first,
            // before the due check and the config check, so they surface even
            // while the settings are broken.
            ReadyToBillRepository::reapGenerating();
            // Another process may have finished a run between the check above
            // and taking the lock.
            if (!AutomationState::isDue(AutomationState::AUTO_BILL_LAST_RUN, $interval, time())) {
                return;
            }
            AutomationState::set(AutomationState::AUTO_BILL_LAST_RUN, date('Y-m-d H:i:s'));
            $partnerId = AutoBillFacts::claimRevPartnerId();
            $problem = self::configProblem($partnerId, $globals->get('auto_sftp_claims_to_x12_partner'));
            if ($problem !== null) {
                // Leave every row alone: skipping them all would need every
                // encounter re-flagged once the setting is fixed.
                $logger->warning('ClaimRev auto-bill skipped: ' . $problem);
                $today = date('Y-m-d');
                if (self::configNoticeDue(AutomationState::get(AutomationState::AUTO_BILL_CONFIG_NOTICE), $today)) {
                    AutomationUser::runAs($user, static function () use ($problem): void {
                        AutomationNotifier::send('Auto-billing is not running', [$problem]);
                    });
                    AutomationState::set(AutomationState::AUTO_BILL_CONFIG_NOTICE, $today);
                }
                return;
            }
            $summary = AutomationUser::runAs($user, function () use ($partnerId): array {
                $service = new self(
                    new CoreClaimGenerator(),
                    AutoBillFacts::load(...),
                    AutoBillFacts::generatedFile(...),
                    AutoBillFacts::dbNow(...),
                    $partnerId
                );
                $summary = $service->process(ReadyToBillRepository::selectDue());
                // Inside runAs so the message is authored by the automation user.
                AutomationNotifier::send('Auto-billing needs attention', $summary['problems']);
                return $summary;
            });
            if ($summary['sent'] + $summary['errors'] > 0) {
                $logger->info('ClaimRev auto-bill run', $summary);
            }
        } catch (\Throwable $e) {
            ServiceContainer::getLogger()->error('ClaimRev auto-bill run failed', ['exception' => $e]);
        } finally {
            if ($acquired) {
                NamedLock::release(self::LOCK);
            }
        }
    }

    /**
     * A setting that would make every run fail or strand its files, or null.
     * Checked before any row is touched.
     *
     * Without core's auto_sftp_claims_to_x12_partner, core writes the batch
     * but never queues it in x12_remote_tracker, so nothing would upload it.
     */
    public static function configProblem(int $claimRevPartnerId, mixed $autoSftp): ?string
    {
        if ($claimRevPartnerId <= 0) {
            return 'The ClaimRev X12 partner was not found. Check the X12 partner name in the ClaimRev Connect settings.';
        }
        if (!TypeCoerce::asBool($autoSftp)) {
            return 'Core setting "Automatically SFTP Claims To X12 Partner" is off, so generated claims would never be '
                . 'queued for upload. Turn it on under Administration > Globals > Billing.';
        }
        return null;
    }

    /** At most one config-problem notice per day. */
    public static function configNoticeDue(?string $lastSentDate, string $today): bool
    {
        return $lastSentDate !== $today;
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
            /** @var array{fingerprint: string, totalLines: int, unbilledLines: int, level: int, payerId: int, payerPartnerId: int, claimRevPartnerId: int, missingNpi: list<string>, institutional: bool, denied: bool} $facts */
            $facts = ($this->loadFacts)($pid, $encounter, $this->claimRevPartnerId);
            $decision = AutoBillCheck::evaluate(
                [
                    'state' => $state,
                    'fingerprint' => TypeCoerce::asString($row['fingerprint'] ?? ''),
                    'sentLevel' => AutoBillCheck::highestSentLevel($row),
                ],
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
                    // selectDue never returns held rows, so each hold is new.
                    $summary['problems'][] = "Patient $pid encounter $encounter: " . $decision['reason'];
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

        // Read before markGenerating() so a DB error here can't strand the
        // batch marked generating with no attempt ever made on it.
        $since = ($this->dbNow)();
        // Visible if core die()s or the process is killed mid-generation (the
        // next run reaps it to an error); every outcome below overwrites it.
        ReadyToBillRepository::markGenerating(array_map(
            static fn (array $c): array => ['pid' => $c['pid'], 'encounter' => $c['encounter']],
            $batch
        ));
        // markGenerating() leaves alone a row someone cleared (or otherwise
        // changed) since selectDue(); generate only the ones it took.
        $batch = ($this->filterGenerating)($batch);
        if ($batch === []) {
            return $summary;
        }
        [$batchRun, $batchMessages] = $this->attempt($batch, $since);
        $failed = [];
        foreach ($batch as $claim) {
            if (!$this->recordOutcome($claim, $batchRun['since'], $summary)) {
                $failed[] = $claim;
            }
        }
        if ($batchRun['error'] !== '') {
            // Logged even when every claim verified: core threw after the
            // last claim (e.g. in its completion step) and someone should know.
            ServiceContainer::getLogger()->warning(
                'ClaimRev auto-bill: claim generation threw',
                ['error' => $batchRun['error'], 'claims' => count($batch)]
            );
        }
        if ($failed === []) {
            return $summary;
        }

        // One bad encounter must not block the rest: retry the failures alone.
        // A batch of one has already had its only attempt.
        foreach ($failed as $claim) {
            $error = $batchRun['error'];
            $messages = $batchMessages;
            if (count($batch) > 1) {
                [$single, $messages] = $this->attempt([$claim]);
                $error = $single['error'];
                if ($this->recordOutcome($claim, $single['since'], $summary)) {
                    continue;
                }
            }
            $reason = self::failureReason($error, $messages);
            ReadyToBillRepository::recordError($claim['pid'], $claim['encounter'], $reason);
            $summary['errors']++;
            $summary['problems'][] = 'Patient ' . $claim['pid'] . ' encounter ' . $claim['encounter'] . ': ' . $reason;
        }
        return $summary;
    }

    /**
     * Error reason for a claim that was not generated: the exception message
     * if there was one, otherwise the last few lines core reported.
     *
     * @param list<string> $messages
     */
    public static function failureReason(string $error, array $messages): string
    {
        if ($error !== '') {
            return $error;
        }
        $lines = array_values(array_filter(array_map(
            static fn (string $m): string => trim(strip_tags($m)),
            $messages
        ), static fn (string $m): bool => $m !== ''));
        if ($lines === []) {
            return 'Claim was not generated (no message from core billing)';
        }
        return 'Claim was not generated: ' . implode(' / ', array_slice($lines, -self::REASON_MESSAGE_LINES));
    }

    /**
     * @param list<array{pid: int, encounter: int, partnerId: int, payerId: int, level: int}> $claims
     * @param ?string $since Pre-read dbNow() for the batch call, read before
     *                       the rows were marked generating. Omitted (null)
     *                       for per-retry calls, which read a fresh dbNow().
     * @return array{0: array{since: string, error: string}, 1: list<string>}
     */
    private function attempt(array $claims, ?string $since = null): array
    {
        $since ??= ($this->dbNow)();
        try {
            $messages = $this->generator->generate($claims);
            return [['since' => $since, 'error' => ''], $messages];
        } catch (\Throwable $e) {
            return [['since' => $since, 'error' => $e->getMessage()], []];
        }
    }

    /**
     * Records sent or unrecoverable; returns false when the claim was not
     * billed at all (the caller may retry it).
     *
     * @param array{pid: int, encounter: int, partnerId: int, payerId: int, level: int} $claim
     * @param array{sent: int, skipped: int, held: int, errors: int, problems: list<string>} $summary
     */
    private function recordOutcome(array $claim, string $since, array &$summary): bool
    {
        $result = ($this->generatedFile)($claim['pid'], $claim['encounter'], $since);
        switch ($result['outcome']) {
            case AutoBillFacts::GENERATED:
                ReadyToBillRepository::recordSent($claim['pid'], $claim['encounter'], $claim['level'], $result['file']);
                $summary['sent']++;
                return true;
            case AutoBillFacts::NO_FILE:
                ReadyToBillRepository::recordUnrecoverable($claim['pid'], $claim['encounter'], self::UNRECOVERABLE_REASON);
                $summary['errors']++;
                $summary['problems'][] = 'Patient ' . $claim['pid'] . ' encounter ' . $claim['encounter'] . ': '
                    . self::UNRECOVERABLE_REASON;
                return true;
            default:
                return false;
        }
    }
}
