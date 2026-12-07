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
