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

    public function testExhaustedPostErrors(): void
    {
        self::assertSame([], EraExceptionRepository::exhaustedPostErrors([]));
        self::assertSame([], \ClaimRevStubState::$queries);

        \ClaimRevStubState::$queryResults = [[['payment_advice_id' => 'pa-2']]];
        self::assertSame(['pa-2'], EraExceptionRepository::exhaustedPostErrors(['pa-1', 'pa-2']));
        $q = \ClaimRevStubState::$queries[0];
        self::assertStringContainsString("reason = 'post_error' AND attempts >= 3", $q['sql']);
        self::assertStringContainsString('IN (?, ?)', $q['sql']);
        self::assertSame(['pa-1', 'pa-2'], $q['binds']);
    }

    public function testLongValuesAreCutToTheColumnWidths(): void
    {
        $a = self::advice();
        $a['eraClassification'] = str_repeat('c', 60);
        $a['paymentInfo']['claimStatusCode'] = '123456';
        EraExceptionRepository::recordHold($a, str_repeat('r', 60), 'x');
        $binds = \ClaimRevStubState::$queries[0]['binds'];
        self::assertSame([40, 40, 4], [strlen($binds[3]), strlen($binds[5]), strlen($binds[6])]);
    }

    public function testExists(): void
    {
        \ClaimRevStubState::$queryResults = [1, null];
        self::assertTrue(EraExceptionRepository::exists('pa-1'));
        self::assertFalse(EraExceptionRepository::exists('pa-2'));
    }

    public function testTouchMovesTheRowToTheBackOfTheRecheckQueue(): void
    {
        EraExceptionRepository::touch('pa-1');
        self::assertStringStartsWith('UPDATE mod_claimrev_era_exceptions SET last_seen_at = NOW()', \ClaimRevStubState::$queries[0]['sql']);
        self::assertSame(['pa-1'], \ClaimRevStubState::$queries[0]['binds']);
    }

    public function testClear(): void
    {
        EraExceptionRepository::clear('pa-1');
        self::assertStringStartsWith('DELETE FROM mod_claimrev_era_exceptions', \ClaimRevStubState::$queries[0]['sql']);
        self::assertSame(['pa-1'], \ClaimRevStubState::$queries[0]['binds']);
    }
}
