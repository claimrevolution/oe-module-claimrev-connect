<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use ClaimRevStubState;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\ClaimRevConnector\AutomationState;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApi;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevApiException;
use OpenEMR\Modules\ClaimRevConnector\ClaimRevAuthenticationException;
use OpenEMR\Modules\ClaimRevConnector\ClaimUpload;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\FakeUploadsTable;
use OpenEMR\Modules\ClaimRevConnector\Tests\Support\MockApiFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClaimUploadTest extends TestCase
{
    private const X12 = "ISA*00*CLAIM~GS*HC~IEA*1*000000001~";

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

    private function writeEdi(string $name, string $contents = self::X12): void
    {
        file_put_contents($this->siteDir . '/documents/edi/' . $name, $contents);
    }

    /** @return list<array<int|string, mixed>> Binds of each core tracker mirror update. */
    private static function mirrors(): array
    {
        $out = [];
        foreach (ClaimRevStubState::$queries as $q) {
            if (str_starts_with($q['sql'], 'UPDATE x12_remote_tracker SET status = ?, messages = ?')) {
                $out[] = $q['binds'];
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function sqlLog(): array
    {
        return array_column(ClaimRevStubState::$queries, 'sql');
    }

    private static function indexOf(string $needle): int
    {
        foreach (self::sqlLog() as $i => $s) {
            if (str_contains($s, $needle)) {
                return $i;
            }
        }
        return -1;
    }

    private static function okResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{}');
    }

    // --- uploadWaitingFiles -------------------------------------------------

    public function testUploadsTheFileAndRecordsTheSizeAndHashOfWhatWasSent(): void
    {
        $this->writeEdi('claim1.txt');
        $db = new FakeUploadsTable();
        $db->addRow(1, 'claim1.txt');
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, '', 'tok'))->uploadWaitingFiles($db->waiting());

        self::assertSame('/api/InputFile/v1', $factory->requestTarget());
        self::assertSame('claim1.txt', $factory->requestBody()['FileName'] ?? null);
        self::assertSame(ClaimUpload::STATUS_SUCCESS, $db->rows[1]['status']);
        self::assertSame(1, $db->rows[1]['attempts']);
        self::assertSame('tok', $db->rows[1]['claim_token']);
        self::assertSame(strlen(self::X12), $db->rows[1]['uploaded_bytes']);
        self::assertSame(hash('sha256', self::X12), $db->rows[1]['uploaded_sha256']);
        $mirrors = self::mirrors();
        self::assertSame(ClaimUpload::STATUS_IN_PROGRESS, $mirrors[0][0]);
        self::assertSame([ClaimUpload::STATUS_SUCCESS, null, 'claim1.txt', 4], $mirrors[array_key_last($mirrors)]);
    }

    public function testThePartnerLocalDirectoryIsTriedFirst(): void
    {
        file_put_contents($this->siteDir . '/partner/claim1.txt', self::X12);
        $db = new FakeUploadsTable();
        $db->addRow(1, 'claim1.txt');
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, $this->siteDir . '/partner', 'tok'))->uploadWaitingFiles($db->waiting());

        self::assertSame(1, $factory->requestCount());
        self::assertSame(ClaimUpload::STATUS_SUCCESS, $db->rows[1]['status']);
    }

    public function testAnIncompleteCopyInThePartnerDirectoryFallsThroughToTheEdiDirectory(): void
    {
        file_put_contents($this->siteDir . '/partner/claim1.txt', 'ISA*00*');
        $this->writeEdi('claim1.txt');
        $db = new FakeUploadsTable();
        $db->addRow(1, 'claim1.txt');
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, $this->siteDir . '/partner', 'tok'))->uploadWaitingFiles($db->waiting());

        self::assertSame(1, $factory->requestCount());
        self::assertSame(hash('sha256', self::X12), $db->rows[1]['uploaded_sha256']);
    }

    public function testAMissingYoungFileStaysWaitingWithoutAnAttempt(): void
    {
        $db = new FakeUploadsTable();
        $db->addRow(1, 'later.txt', age: 2);
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, '', 'tok'))->uploadWaitingFiles($db->waiting());

        self::assertSame(0, $factory->requestCount());
        self::assertSame(ClaimUpload::STATUS_WAITING, $db->rows[1]['status']);
        self::assertSame(0, $db->rows[1]['attempts']);
        self::assertStringContainsString('to be written', (string) $db->rows[1]['messages']);
        self::assertSame([], self::mirrors());
    }

    public function testAnIncompleteYoungFileStaysWaiting(): void
    {
        $this->writeEdi('half.txt', "ISA*00*~GS*HC~IEA*1*000000001~ISA*00*~GS*HC~");
        $db = new FakeUploadsTable();
        $db->addRow(1, 'half.txt', age: 0);
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, '', 'tok'))->uploadWaitingFiles($db->waiting());

        self::assertSame(0, $factory->requestCount(), 'a second interchange still being written is not complete');
        self::assertSame(ClaimUpload::STATUS_WAITING, $db->rows[1]['status']);
    }

    public function testAFileStillMissingAfterTheGracePeriodIsAClaimFileError(): void
    {
        $db = new FakeUploadsTable();
        $db->addRow(1, 'missing.txt', age: ClaimUpload::FILE_GRACE_MINUTES);
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, '', 'tok'))->uploadWaitingFiles($db->waiting());

        self::assertSame(0, $factory->requestCount(), 'An unreadable file must not be uploaded');
        self::assertSame(ClaimUpload::STATUS_CLAIM_FILE_ERROR, $db->rows[1]['status']);
        self::assertSame(ClaimUpload::STATUS_CLAIM_FILE_ERROR, self::mirrors()[0][0]);
    }

    public function testAnUploadFailureIsAnUploadErrorAndTheNextFileStillGoes(): void
    {
        $this->writeEdi('a.txt');
        $this->writeEdi('b.txt', "ISA*00*B~IEA*1*000000002~");
        $db = new FakeUploadsTable();
        $db->addRow(1, 'a.txt');
        $db->addRow(2, 'b.txt');
        $factory = new MockApiFactory([
            new Response(200, ['Content-Type' => 'application/json'], '{"isError":true}'),
            self::okResponse(),
        ]);

        (new ClaimUpload($factory->api, 4, '', 'tok'))->uploadWaitingFiles($db->waiting());

        self::assertSame(2, $factory->requestCount());
        self::assertSame(ClaimUpload::STATUS_UPLOAD_ERROR, $db->rows[1]['status']);
        self::assertStringStartsWith('Could not upload file:', (string) $db->rows[1]['messages']);
        self::assertSame(1, $db->rows[1]['attempts']);
        self::assertSame(ClaimUpload::STATUS_SUCCESS, $db->rows[2]['status']);
    }

    public function testAnUnreadableReplyAfterHttp200SaysTheUploadMayHaveReachedClaimRev(): void
    {
        $this->writeEdi('a.txt');
        $db = new FakeUploadsTable();
        $db->addRow(1, 'a.txt');
        $factory = new MockApiFactory([new Response(200, ['Content-Type' => 'application/json'], '{not json')]);

        (new ClaimUpload($factory->api, 4, '', 'tok'))->uploadWaitingFiles($db->waiting());

        self::assertSame(ClaimUpload::STATUS_UPLOAD_ERROR, $db->rows[1]['status']);
        self::assertStringStartsWith(ClaimUpload::MESSAGE_MAY_HAVE_REACHED, (string) $db->rows[1]['messages']);
    }

    public function testARowAnotherRunAlreadyClaimedIsNotUploaded(): void
    {
        $this->writeEdi('a.txt');
        $db = new FakeUploadsTable();
        $db->addRow(1, 'a.txt');
        $rows = $db->waiting();
        // Between this run's read and its claim, the row stopped being waiting.
        $db->rows[1]['status'] = ClaimUpload::STATUS_IN_PROGRESS;
        $db->rows[1]['claim_token'] = 'other-run';
        $factory = MockApiFactory::withJson([]);

        (new ClaimUpload($factory->api, 4, '', 'tok'))->uploadWaitingFiles($rows);

        self::assertSame(0, $factory->requestCount());
        self::assertSame('other-run', $db->rows[1]['claim_token']);
        self::assertSame([], self::mirrors());
    }

    public function testTwoSendersWorkingFromTheSameReadUploadEachFileOnce(): void
    {
        $this->writeEdi('a.txt');
        $this->writeEdi('b.txt', "ISA*00*B~IEA*1*000000002~");
        $db = new FakeUploadsTable();
        $db->addRow(1, 'a.txt');
        $db->addRow(2, 'b.txt');
        $rows = $db->waiting();
        $first = new MockApiFactory([self::okResponse(), self::okResponse()]);
        $second = new MockApiFactory([self::okResponse(), self::okResponse()]);

        (new ClaimUpload($first->api, 4, '', 'run-a'))->uploadWaitingFiles($rows);
        (new ClaimUpload($second->api, 4, '', 'run-b'))->uploadWaitingFiles($rows);

        self::assertSame(2, $first->requestCount());
        self::assertSame(0, $second->requestCount(), 'the second sender finds both rows already claimed');
        self::assertSame(1, $db->rows[1]['attempts']);
        self::assertSame(1, $db->rows[2]['attempts']);
    }

    // --- run() --------------------------------------------------------------

    private function seededDb(): FakeUploadsTable
    {
        $db = new FakeUploadsTable();
        $db->state[AutomationState::UPLOADS_SEEDED] = '2026-12-09 10:00:00';
        return $db;
    }

    public function testRunResetsInterruptedRowsAndRequeuesBeforeDiscoveringThenUploads(): void
    {
        $this->writeEdi('claim1.txt');
        $db = $this->seededDb();
        $db->addRow(1, 'claim1.txt');
        $factory = MockApiFactory::withJson([]);

        ClaimUpload::run(static fn (): ClaimRevApi => $factory->api);

        $lock = self::indexOf('GET_LOCK(');
        $interrupted = self::indexOf('INTERVAL 15 MINUTE');
        $requeue = self::indexOf('POW(2, GREATEST(attempts, 1) - 1)');
        $discover = self::indexOf('INSERT IGNORE INTO mod_claimrev_uploads');
        $fetch = self::indexOf('AS age_minutes');
        $release = self::indexOf('RELEASE_LOCK(');
        self::assertSame(0, $lock, 'the lock comes first');
        self::assertGreaterThan($lock, $interrupted);
        self::assertGreaterThan($interrupted, $requeue);
        self::assertGreaterThan($requeue, $discover, 'retries are requeued before discovery');
        self::assertGreaterThan($discover, $fetch);
        self::assertSame(count(ClaimRevStubState::$queries) - 1, $release, 'the lock is released last');
        self::assertSame(1, $factory->requestCount());
        self::assertSame(ClaimUpload::STATUS_SUCCESS, $db->rows[1]['status']);
        self::assertFalse($db->lockHeld);
    }

    public function testRunDoesNothingWhileAnotherRunHoldsTheLock(): void
    {
        $this->writeEdi('claim1.txt');
        $db = $this->seededDb();
        $db->addRow(1, 'claim1.txt');
        $db->lockHeld = true;
        $made = false;

        ClaimUpload::run(static function () use (&$made): ClaimRevApi {
            $made = true;
            throw new \LogicException('not reached');
        });

        self::assertFalse($made);
        self::assertCount(1, ClaimRevStubState::$queries, 'only the lock attempt');
        self::assertSame(-1, self::indexOf('RELEASE_LOCK('), 'a lock it did not take is not released');
        self::assertSame(ClaimUpload::STATUS_WAITING, $db->rows[1]['status']);
    }

    public function testTwoOverlappingRunsUploadTheFileOnce(): void
    {
        $this->writeEdi('claim1.txt');
        $db = $this->seededDb();
        $db->addRow(1, 'claim1.txt');
        $outer = MockApiFactory::withJson([]);
        $inner = MockApiFactory::withJson([]);

        // The second ClaimRev_Send starts while the first is signing in.
        ClaimUpload::run(static function () use ($outer, $inner): ClaimRevApi {
            ClaimUpload::run(static fn (): ClaimRevApi => $inner->api);
            return $outer->api;
        });

        self::assertSame(1, $outer->requestCount() + $inner->requestCount());
        self::assertSame(0, $inner->requestCount(), 'the overlapping run did not get the lock');
        self::assertSame(1, $db->rows[1]['attempts']);
    }

    public function testRunReleasesTheLockWhenSigningInThrowsSomethingElse(): void
    {
        $db = $this->seededDb();
        $db->addRow(1, 'claim1.txt');

        try {
            ClaimUpload::run(static fn (): ClaimRevApi => throw new \LogicException('module not configured'));
            self::fail('expected the exception to propagate');
        } catch (\LogicException) {
        }

        self::assertFalse($db->lockHeld);
    }

    public function testRunSkipsDiscoveryUntilTheUpgradeHasSeededTheTable(): void
    {
        $db = new FakeUploadsTable();
        $db->partnerId = 0; // the seed waits for the partner
        $made = false;

        ClaimUpload::run(static function () use (&$made): ClaimRevApi {
            $made = true;
            throw new \LogicException('not reached');
        });

        self::assertSame(-1, self::indexOf('INSERT IGNORE INTO mod_claimrev_uploads'));
        self::assertFalse($made, 'no sign-in when nothing is waiting');
        self::assertFalse($db->lockHeld);
    }

    public function testRunMarksEveryWaitingFileLoginErrorWhenSignInFails(): void
    {
        $db = $this->seededDb();
        $db->addRow(1, 'a.txt');
        $db->addRow(2, 'b.txt');

        ClaimUpload::run(static function (): ClaimRevApi {
            throw new ClaimRevAuthenticationException('bad secret');
        });

        self::assertSame(ClaimUpload::STATUS_LOGIN_ERROR, $db->rows[1]['status']);
        self::assertSame(ClaimUpload::STATUS_LOGIN_ERROR, $db->rows[2]['status']);
        self::assertSame(0, $db->rows[1]['attempts'], 'a sign-in failure is not an upload attempt');
        self::assertCount(2, self::mirrors());
    }

    public function testRunStopsAndReleasesTheLockWhenTheQueueCannotBeRead(): void
    {
        $db = $this->seededDb();
        ClaimRevStubState::$queryResults = [new \RuntimeException('db down')]; // resetInterrupted

        ClaimUpload::run(static fn (): ClaimRevApi => throw new \LogicException('not reached'));

        self::assertSame('error', ClaimRevStubState::$logs[0]['level']);
        self::assertSame(-1, self::indexOf('AS age_minutes'));
        self::assertFalse($db->lockHeld);
    }

    // --- discovery throttle and high-water mark ------------------------------

    public function testFirstDiscoveryUsesThirtyDaysAndRecordsTheDatabaseClock(): void
    {
        $db = $this->seededDb();

        ClaimUpload::run(static fn (): ClaimRevApi => throw new \LogicException('not reached'));

        $q = ClaimRevStubState::$queries[self::indexOf('INSERT IGNORE INTO mod_claimrev_uploads')];
        self::assertNull($q['binds'][array_key_last($q['binds'])], 'no previous discovery: the plain 30-day window');
        self::assertSame('2026-12-09 12:00:00', $db->state[AutomationState::UPLOADS_LAST_DISCOVERY]);
    }

    public function testDiscoveryIsThrottledToEveryFiveMinutes(): void
    {
        $db = $this->seededDb();
        $db->state[AutomationState::UPLOADS_LAST_DISCOVERY] = '2026-12-09 11:58:00';

        ClaimUpload::run(static fn (): ClaimRevApi => throw new \LogicException('not reached'));

        self::assertSame(-1, self::indexOf('INSERT IGNORE INTO mod_claimrev_uploads'));
        self::assertGreaterThan(-1, self::indexOf('AS age_minutes'), 'waiting rows are still uploaded every run');
    }

    public function testDiscoveryRunsAfterTheIntervalWithTheLastMarkAsTheWindow(): void
    {
        $db = $this->seededDb();
        $db->state[AutomationState::UPLOADS_LAST_DISCOVERY] = '2026-12-09 11:50:00';

        ClaimUpload::run(static fn (): ClaimRevApi => throw new \LogicException('not reached'));

        $q = ClaimRevStubState::$queries[self::indexOf('INSERT IGNORE INTO mod_claimrev_uploads')];
        self::assertSame('2026-12-09 11:50:00', $q['binds'][array_key_last($q['binds'])]);
        self::assertSame('2026-12-09 12:00:00', $db->state[AutomationState::UPLOADS_LAST_DISCOVERY]);
    }

    public function testARequestedDiscoveryIgnoresTheThrottleAndIsCleared(): void
    {
        $db = $this->seededDb();
        $db->state[AutomationState::UPLOADS_LAST_DISCOVERY] = '2026-12-09 11:59:00';
        ClaimUpload::requestDiscovery();
        self::assertSame('1', $db->state[AutomationState::UPLOADS_DISCOVER_NOW]);

        ClaimUpload::run(static fn (): ClaimRevApi => throw new \LogicException('not reached'));

        self::assertGreaterThan(-1, self::indexOf('INSERT IGNORE INTO mod_claimrev_uploads'));
        self::assertSame('0', $db->state[AutomationState::UPLOADS_DISCOVER_NOW]);
    }

    public function testDiscoveryDoesNotAdvanceTheMarkWithoutAPartner(): void
    {
        $db = $this->seededDb();
        $db->partnerId = 0;

        ClaimUpload::run(static fn (): ClaimRevApi => throw new \LogicException('not reached'));

        self::assertArrayNotHasKey(AutomationState::UPLOADS_LAST_DISCOVERY, $db->state);
    }

    public function testRequestDiscoveryNeverThrows(): void
    {
        ClaimRevStubState::$queryResults = [new \RuntimeException('db down')];
        ClaimUpload::requestDiscovery();
        self::assertSame('warning', ClaimRevStubState::$logs[0]['level']);
    }

    /** @return iterable<string, array{0: ?string, 1: bool}> */
    public static function discoveryDueCases(): iterable
    {
        yield 'never ran' => [null, true];
        yield 'empty mark' => ['', true];
        yield 'four minutes ago' => ['2026-12-09 11:56:00', false];
        yield 'five minutes ago' => ['2026-12-09 11:55:00', true];
        yield 'mark in the future' => ['2026-12-09 13:00:00', true];
        yield 'unparseable' => ['nonsense', true];
    }

    #[DataProvider('discoveryDueCases')]
    public function testDiscoveryDue(?string $last, bool $due): void
    {
        self::assertSame($due, ClaimUpload::discoveryDue($last, '2026-12-09 12:00:00'));
    }

    // --- appended batches ----------------------------------------------------

    public function testAFileAppendedToAfterUploadIsFlaggedAndNeverResent(): void
    {
        $this->writeEdi('claim1.txt');
        $db = $this->seededDb();
        $db->addRow(1, 'claim1.txt');
        $first = MockApiFactory::withJson([]);
        ClaimUpload::run(static fn (): ClaimRevApi => $first->api);
        self::assertSame(ClaimUpload::STATUS_SUCCESS, $db->rows[1]['status']);

        // Core writes a second batch under the same filename. The changed-file
        // check runs on the same 5-minute cadence as discovery, so the clock
        // has to move on for the second run to look again.
        $this->writeEdi('claim1.txt', self::X12 . "ISA*00*MORE~IEA*1*000000002~");
        $db->now = '2026-12-09 12:05:00';
        $second = MockApiFactory::withJson([]);
        ClaimUpload::run(static fn (): ClaimRevApi => $second->api);

        self::assertSame(ClaimUpload::STATUS_CHANGED_AFTER_UPLOAD, $db->rows[1]['status']);
        self::assertSame(ClaimUpload::MESSAGE_CHANGED_AFTER_UPLOAD, $db->rows[1]['messages']);
        self::assertSame(0, $second->requestCount(), 'a changed file is never sent automatically');
        self::assertSame('warning', ClaimRevStubState::$logs[0]['level']);
    }

    public function testAnUnchangedOrMissingUploadedFileIsLeftAlone(): void
    {
        $this->writeEdi('same.txt');
        $db = new FakeUploadsTable();
        $db->addRow(1, 'same.txt', ClaimUpload::STATUS_SUCCESS);
        $db->rows[1]['uploaded_bytes'] = strlen(self::X12);
        $db->rows[1]['uploaded_sha256'] = hash('sha256', self::X12);
        $db->addRow(2, 'gone.txt', ClaimUpload::STATUS_SUCCESS);
        $db->rows[2]['uploaded_bytes'] = 10;
        $db->rows[2]['uploaded_sha256'] = str_repeat('0', 64);

        ClaimUpload::flagChangedFiles(array_values($db->rows), '');

        self::assertSame(ClaimUpload::STATUS_SUCCESS, $db->rows[1]['status']);
        self::assertSame(ClaimUpload::STATUS_SUCCESS, $db->rows[2]['status']);
    }

    public function testASameSizeEditIsCaughtByTheHash(): void
    {
        $this->writeEdi('edited.txt', str_replace('CLAIM', 'CLAIX', self::X12));
        $db = new FakeUploadsTable();
        $db->addRow(1, 'edited.txt', ClaimUpload::STATUS_SUCCESS);
        $db->rows[1]['uploaded_bytes'] = strlen(self::X12);
        $db->rows[1]['uploaded_sha256'] = hash('sha256', self::X12);

        ClaimUpload::flagChangedFiles(array_values($db->rows), '');

        self::assertSame(ClaimUpload::STATUS_CHANGED_AFTER_UPLOAD, $db->rows[1]['status']);
    }

    // --- pure helpers ----------------------------------------------------------

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function completeFileCases(): iterable
    {
        yield 'one interchange' => [self::X12, true];
        yield 'line breaks after terminators' => ["ISA*00*~\nGS*HC~\nIEA*1*000000001~\n", true];
        yield 'no trailing terminator' => ['ISA*00*~IEA*1*000000001', true];
        yield 'two complete interchanges' => [self::X12 . self::X12, true];
        yield 'no IEA yet' => ['ISA*00*~GS*HC~', false];
        yield 'IEA mid-file only' => ['ISA*00*~IEA*1*000000001~ISA*00*~GS*HC~', false];
        yield 'IEA text inside a segment' => ['ISA*00*~NM1*IEA~', false];
        yield 'short control number' => ['ISA*00*~IEA*1*0001~', false];
        yield 'IEA without ISA' => ['GS*HC~IEA*1*000000001~', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('completeFileCases')]
    public function testIsCompleteX12(string $contents, bool $complete): void
    {
        self::assertSame($complete, ClaimUpload::isCompleteX12($contents));
    }

    public function testUploadFailureMessages(): void
    {
        $rejected = new ClaimRevApiException('ClaimRev API returned HTTP 400', 400, '', '/api/InputFile/v1');
        $flagged = new ClaimRevApiException('ClaimRev reported an error uploading file', 200, '{}', '/api/InputFile/v1');
        $server = new ClaimRevApiException('ClaimRev API returned HTTP 502', 502, '', '/api/InputFile/v1');
        $transport = new ClaimRevApiException('ClaimRev API request failed: timed out', 0, '', '/api/InputFile/v1');

        self::assertStringStartsWith('Could not upload file:', ClaimUpload::uploadFailureMessage($rejected));
        self::assertStringStartsWith('Could not upload file:', ClaimUpload::uploadFailureMessage($flagged));
        self::assertStringStartsWith(ClaimUpload::MESSAGE_MAY_HAVE_REACHED, ClaimUpload::uploadFailureMessage($server));
        self::assertStringStartsWith(ClaimUpload::MESSAGE_MAY_HAVE_REACHED, ClaimUpload::uploadFailureMessage($transport));
        self::assertStringStartsWith(ClaimUpload::MESSAGE_MAY_HAVE_REACHED, ClaimUpload::uploadFailureMessage(new \JsonException('Syntax error')));
    }
}
