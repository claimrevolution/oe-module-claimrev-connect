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

    public function testApprovalWithoutAReasonStillHasOne(): void
    {
        $d = AutoPostClassifier::decide(self::advice(), self::preview(['requiresApproval' => true, 'approvalReason' => '']), self::ALLOWED);
        self::assertSame([AutoPostClassifier::HOLD, 'requires_approval'], [$d['action'], $d['reason']]);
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

    public function testAlreadyPostedClearsBeforeAnyOtherCheck(): void
    {
        $d = AutoPostClassifier::decide(self::advice(), self::preview(['alreadyPosted' => true, 'canPost' => false]), self::ALLOWED);
        self::assertSame(AutoPostClassifier::CLEAR, $d['action']);
        // Even an advice that would otherwise be held (unclassified, reversal,
        // pended) is done once OpenEMR already has it.
        foreach ([self::advice('Unknown'), self::advice('Paid', ['claimStatusCode' => '22']), self::advice('Paid', ['claimStatusCode' => '5'])] as $advice) {
            self::assertSame(AutoPostClassifier::CLEAR, AutoPostClassifier::decide($advice, self::preview(['alreadyPosted' => true]), self::ALLOWED)['action']);
        }
    }

    public function testStatusesBatchPostCannotHandleAreHeld(): void
    {
        $d = AutoPostClassifier::decide(self::advice('Paid', ['claimStatusCode' => '23']), self::preview(), self::ALLOWED);
        self::assertSame([AutoPostClassifier::HOLD, 'unsupported_status', 'CLP02 23'], [$d['action'], $d['reason'], $d['detail']]);
        $d = AutoPostClassifier::decide(self::advice('Paid', ['claimStatusCode' => '']), self::preview(), self::ALLOWED);
        self::assertSame(['unsupported_status', 'CLP02 (none)'], [$d['reason'], $d['detail']]);
        foreach (['1', '2', '3', '4', '19', '20', '21'] as $csc) {
            self::assertSame(AutoPostClassifier::POST, AutoPostClassifier::decide(self::advice('Paid', ['claimStatusCode' => $csc]), self::preview(), self::ALLOWED)['action'], $csc);
        }
    }

    public function testUnsupportedStatusComesBeforeThePreviewChecks(): void
    {
        $d = AutoPostClassifier::decide(self::advice('Paid', ['claimStatusCode' => '23']), self::preview(['canPost' => false, 'errors' => ['x']]), self::ALLOWED);
        self::assertSame('unsupported_status', $d['reason']);
    }

    public function testChecksRunInOrder(): void
    {
        // unclassified beats reversal
        $d = AutoPostClassifier::decide(self::advice('', ['claimStatusCode' => '22']), self::preview(), self::ALLOWED);
        self::assertSame('unclassified', $d['reason']);
    }
}
