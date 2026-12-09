<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use ClaimRevStubState;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException;
use OpenEMR\Modules\ClaimRevConnector\ClaimUpload;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\MockApiFactory;
use PHPUnit\Framework\TestCase;

final class ClaimUploadTest extends TestCase
{
    private const X12 = "ISA*00*CLAIM~IEA*1*000000001~";

    private string $siteDir;

    protected function setUp(): void
    {
        ClaimRevStubState::reset();
        $this->siteDir = sys_get_temp_dir() . '/claimrev-upload-' . bin2hex(random_bytes(6));
        mkdir($this->siteDir . '/documents/edi', 0777, true);
        mkdir($this->siteDir . '/partner', 0777, true);
        ClaimRevStubState::$globals['OE_SITE_DIR'] = $this->siteDir;
    }

    protected function tearDown(): void
    {
        foreach (['/documents/edi', '/partner'] as $dir) {
            foreach (glob($this->siteDir . $dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($this->siteDir . $dir);
        }
        @rmdir($this->siteDir . '/documents');
        @rmdir($this->siteDir);
        ClaimRevStubState::reset();
    }

    /** @return array<string, mixed> */
    private static function row(int $id, string $file, int $age = 10): array
    {
        return ['id' => $id, 'x12_filename' => $file, 'attempts' => 0, 'age_minutes' => $age];
    }

    /**
     * Status writes to mod_claimrev_uploads, in order, as [status, id].
     *
     * @return list<array{0: mixed, 1: mixed}>
     */
    private static function uploadStatuses(): array
    {
        $out = [];
        foreach (ClaimRevStubState::$queries as $q) {
            if (str_starts_with($q['sql'], 'UPDATE mod_claimrev_uploads SET status = ?') && !str_contains($q['sql'], 'IN (?, ?)')) {
                $out[] = [$q['binds'][0], $q['binds'][array_key_last($q['binds'])]];
            }
        }
        return $out;
    }

    /** @return list<array<int|string, mixed>> Binds of each core tracker mirror update. */
    private static function mirrors(): array
    {
        $out = [];
        foreach (ClaimRevStubState::$queries as $q) {
            if (str_starts_with($q['sql'], 'UPDATE x12_remote_tracker')) {
                $out[] = $q['binds'];
            }
        }
        return $out;
    }

    public function testUploadsTheFileFromTheEdiDirectoryAndMarksItSuccessful(): void
    {
        file_put_contents($this->siteDir . '/documents/edi/claim1.txt', self::X12);
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, ''))->uploadWaitingFiles([self::row(1, 'claim1.txt')]);

        self::assertSame('/api/InputFile/v1', $factory->requestTarget());
        self::assertSame('claim1.txt', $factory->requestBody()['FileName'] ?? null);
        self::assertSame([[ClaimUpload::STATUS_IN_PROGRESS, 1], [ClaimUpload::STATUS_SUCCESS, 1]], self::uploadStatuses());
        $mirrors = self::mirrors();
        self::assertSame([ClaimUpload::STATUS_SUCCESS, null, 'claim1.txt', 4], $mirrors[array_key_last($mirrors)]);
    }

    public function testThePartnerLocalDirectoryIsTriedFirst(): void
    {
        file_put_contents($this->siteDir . '/partner/claim1.txt', self::X12);
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, $this->siteDir . '/partner'))->uploadWaitingFiles([self::row(1, 'claim1.txt')]);

        self::assertSame(1, $factory->requestCount());
        self::assertContains([ClaimUpload::STATUS_SUCCESS, 1], self::uploadStatuses());
    }

    public function testAMissingYoungFileStaysWaitingWithoutAnAttempt(): void
    {
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, ''))->uploadWaitingFiles([self::row(1, 'later.txt', 2)]);

        self::assertSame(0, $factory->requestCount());
        self::assertSame([], self::uploadStatuses());
        self::assertSame([], self::mirrors());
        $last = ClaimRevStubState::$queries[array_key_last(ClaimRevStubState::$queries)];
        self::assertStringStartsWith('UPDATE mod_claimrev_uploads SET messages = ?', $last['sql']);
    }

    public function testAnIncompleteYoungFileStaysWaiting(): void
    {
        file_put_contents($this->siteDir . '/documents/edi/half.txt', 'ISA*00*');
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, ''))->uploadWaitingFiles([self::row(1, 'half.txt', 0)]);

        self::assertSame(0, $factory->requestCount());
        self::assertSame([], self::uploadStatuses());
    }

    public function testAFileStillMissingAfterTheGracePeriodIsAClaimFileError(): void
    {
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, ''))->uploadWaitingFiles([self::row(1, 'missing.txt', ClaimUpload::FILE_GRACE_MINUTES)]);

        self::assertSame(0, $factory->requestCount(), 'An unreadable file must not be uploaded');
        self::assertSame([[ClaimUpload::STATUS_CLAIM_FILE_ERROR, 1]], self::uploadStatuses());
        self::assertSame(ClaimUpload::STATUS_CLAIM_FILE_ERROR, self::mirrors()[0][0]);
    }

    public function testAnUploadFailureIsAnUploadErrorAndTheNextFileStillGoes(): void
    {
        file_put_contents($this->siteDir . '/documents/edi/a.txt', self::X12);
        file_put_contents($this->siteDir . '/documents/edi/b.txt', self::X12);
        $factory = new MockApiFactory([
            new Response(200, ['Content-Type' => 'application/json'], '{"isError":true}'),
            new Response(200, ['Content-Type' => 'application/json'], '{}'),
        ]);

        (new ClaimUpload($factory->api, 4, ''))->uploadWaitingFiles([self::row(1, 'a.txt'), self::row(2, 'b.txt')]);

        self::assertSame(2, $factory->requestCount());
        self::assertSame([
            [ClaimUpload::STATUS_IN_PROGRESS, 1],
            [ClaimUpload::STATUS_UPLOAD_ERROR, 1],
            [ClaimUpload::STATUS_IN_PROGRESS, 2],
            [ClaimUpload::STATUS_SUCCESS, 2],
        ], self::uploadStatuses());
    }

    public function testRunDiscoversThenUploadsWaitingFiles(): void
    {
        file_put_contents($this->siteDir . '/documents/edi/claim1.txt', self::X12);
        $factory = MockApiFactory::withJson([]);
        ClaimRevStubState::$queryResults = [
            '2026-12-09 10:00:00', // uploads seeded flag
            true, // requeueRetryable
            4, // claimRevPartnerId
            true, // discover
            [self::row(1, 'claim1.txt')], // fetchWaiting
            '', // partner local dir
        ];

        ClaimUpload::run(static fn (): ClaimRevApi => $factory->api);

        $sql = array_column(ClaimRevStubState::$queries, 'sql');
        $requeue = self::indexOf($sql, 'IN (?, ?) AND attempts < ?');
        $discover = self::indexOf($sql, 'INSERT IGNORE INTO mod_claimrev_uploads');
        $fetch = self::indexOf($sql, 'AS age_minutes');
        self::assertGreaterThan(-1, $requeue);
        self::assertGreaterThan($requeue, $discover, 'retries are requeued before discovery');
        self::assertGreaterThan($discover, $fetch);
        self::assertSame(1, $factory->requestCount());
        self::assertContains([ClaimUpload::STATUS_SUCCESS, 1], self::uploadStatuses());
    }

    public function testRunSkipsDiscoveryUntilTheUpgradeHasSeededTheTable(): void
    {
        ClaimRevStubState::$queryResults = [
            null, // uploads seeded flag: not yet
            0, // claimRevPartnerId for seeding: not found, so seeding waits
            true, // requeueRetryable
            4, // claimRevPartnerId (found now, but the seed has not run)
            [], // fetchWaiting
        ];
        $made = false;

        ClaimUpload::run(static function () use (&$made): ClaimRevApi {
            $made = true;
            throw new \LogicException('not reached');
        });

        $sql = array_column(ClaimRevStubState::$queries, 'sql');
        self::assertSame(-1, self::indexOf($sql, 'INSERT IGNORE INTO mod_claimrev_uploads'));
        self::assertFalse($made, 'no sign-in when nothing is waiting');
    }

    public function testRunMarksEveryWaitingFileLoginErrorWhenSignInFails(): void
    {
        ClaimRevStubState::$queryResults = [
            '2026-12-09 10:00:00',
            true,
            4,
            true,
            [self::row(1, 'a.txt'), self::row(2, 'b.txt')],
            '',
        ];

        ClaimUpload::run(static function (): ClaimRevApi {
            throw new ClaimRevAuthenticationException('bad secret');
        });

        self::assertSame(
            [[ClaimUpload::STATUS_LOGIN_ERROR, 1], [ClaimUpload::STATUS_LOGIN_ERROR, 2]],
            self::uploadStatuses()
        );
        self::assertCount(2, self::mirrors());
    }

    public function testRunStopsWhenTheUploadsTableCannotBePrepared(): void
    {
        ClaimRevStubState::$queryResults = [new \RuntimeException('db down')];

        ClaimUpload::run(static fn (): ClaimRevApi => throw new \LogicException('not reached'));

        self::assertSame('error', ClaimRevStubState::$logs[0]['level']);
        $sql = array_column(ClaimRevStubState::$queries, 'sql');
        self::assertSame(-1, self::indexOf($sql, 'AS age_minutes'));
    }

    /** @param list<string> $sql */
    private static function indexOf(array $sql, string $needle): int
    {
        foreach ($sql as $i => $s) {
            if (str_contains($s, $needle)) {
                return $i;
            }
        }
        return -1;
    }
}
