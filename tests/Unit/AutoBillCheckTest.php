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

    private static function row(string $state = ReadyToBillState::WAITING, int $sentLevel = 0): array
    {
        return ['state' => $state, 'fingerprint' => self::FP, 'sentLevel' => $sentLevel];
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
        $d = AutoBillCheck::evaluate(self::row(ReadyToBillState::SENT, 1), self::facts(['level' => 2]));
        self::assertSame(AutoBillCheck::GENERATE, $d['action']);
    }

    public function testSentRowReopenedAtTheSameLevelIsSkipped(): void
    {
        $d = AutoBillCheck::evaluate(self::row(ReadyToBillState::SENT, 1), self::facts(['level' => 1]));
        self::assertSame([AutoBillCheck::SKIP, AutoBillCheck::REOPENED_REASON], [$d['action'], $d['reason']]);
    }

    public function testSentRowReopenedAtALowerLevelIsSkipped(): void
    {
        $d = AutoBillCheck::evaluate(self::row(ReadyToBillState::SENT, 2), self::facts(['level' => 1]));
        self::assertSame(AutoBillCheck::SKIP, $d['action']);
    }

    public function testReflaggedRowIsSentEvenIfALevelWasSentBefore(): void
    {
        // Marking Ready again resets state to waiting: an explicit request to send.
        $d = AutoBillCheck::evaluate(self::row(ReadyToBillState::WAITING, 1), self::facts(['level' => 1]));
        self::assertSame(AutoBillCheck::GENERATE, $d['action']);
    }

    public function testHighestSentLevel(): void
    {
        self::assertSame(0, AutoBillCheck::highestSentLevel(['sent_level_1_at' => null]));
        self::assertSame(1, AutoBillCheck::highestSentLevel(['sent_level_1_at' => '2026-12-07 10:00:00']));
        self::assertSame(2, AutoBillCheck::highestSentLevel([
            'sent_level_1_at' => '2026-12-07 10:00:00', 'sent_level_2_at' => '2026-12-20 10:00:00', 'sent_level_3_at' => '',
        ]));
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
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['missingNpi' => ['provider', 'billing facility', 'line provider', 'supervising provider']]));
        self::assertSame(
            [AutoBillCheck::SKIP, 'Missing NPI: provider, billing facility, line provider, supervising provider'],
            [$d['action'], $d['reason']]
        );
    }

    public function testChangedLinesWinOverOtherProblems(): void
    {
        $d = AutoBillCheck::evaluate(self::row(), self::facts(['fingerprint' => 'bbbb', 'payerId' => 0]));
        self::assertSame(AutoBillCheck::HOLD, $d['action']);
    }
}
