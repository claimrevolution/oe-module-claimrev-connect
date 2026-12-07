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
