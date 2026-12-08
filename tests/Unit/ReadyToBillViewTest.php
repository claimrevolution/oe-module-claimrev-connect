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

    public function testSentWithDifferentFingerprintIsChanged(): void
    {
        $d = ReadyToBillView::describe(self::row([
            'state' => ReadyToBillState::SENT,
            'sent_level_1_at' => '2026-12-01 08:00:00',
        ]), 'bbbb');
        self::assertSame('changed', $d['status']);
    }

    public function testSentWithNoLevelTimestampsShowsPlainSent(): void
    {
        $d = ReadyToBillView::describe(self::row(['state' => ReadyToBillState::SENT]), self::FP);
        self::assertSame('sent', $d['status']);
        self::assertSame('Sent', $d['label']);
    }

    public function testErrorWithDifferentFingerprintIsChanged(): void
    {
        $d = ReadyToBillView::describe(self::row([
            'state' => ReadyToBillState::ERROR,
            'state_reason' => 'boom',
        ]), 'bbbb');
        self::assertSame('changed', $d['status']);
    }

    public function testDeletedMarkingUserShowsIdInsteadOfName(): void
    {
        $d = ReadyToBillView::describe(self::row([
            'marked_by' => 7,
            'marked_by_username' => '',
        ]), self::FP);
        self::assertStringContainsString('#7', $d['label']);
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

    public function testGeneratingShowsTheInterruptedLabel(): void
    {
        $d = ReadyToBillView::describe(['state' => ReadyToBillState::GENERATING, 'fingerprint' => 'x'], 'x');
        self::assertSame(['status' => 'generating', 'label' => 'Claim generation in progress, or interrupted — check Billing Manager if this persists'], $d);
    }

    public function testRejectedLabelSaysToReOpenBeforeMarkingReadyAgain(): void
    {
        $d = ReadyToBillView::describe(
            self::row(['state' => ReadyToBillState::REJECTED, 'state_reason' => 'Invalid member id']),
            self::FP
        );
        self::assertSame(
            'Rejected: Invalid member id — re-open the claim in Billing Manager, fix it, then mark ready again',
            $d['label']
        );
    }
}
