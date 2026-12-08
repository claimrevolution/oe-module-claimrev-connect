<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\AutoBillFacts;
use PHPUnit\Framework\TestCase;

final class AutoBillFactsTest extends TestCase
{
    private string $siteDir = '';

    protected function setUp(): void
    {
        \ClaimRevStubState::reset();
        $this->siteDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'claimrev-facts-' . bin2hex(random_bytes(4));
        mkdir($this->siteDir . '/documents/edi', 0777, true);
        \ClaimRevStubState::$globals['OE_SITE_DIR'] = $this->siteDir;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->siteDir . '/documents/edi/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->siteDir . '/documents/edi');
        rmdir($this->siteDir . '/documents');
        rmdir($this->siteDir);
    }

    private function writeBatch(string $name): void
    {
        file_put_contents($this->siteDir . '/documents/edi/' . $name, 'ISA*');
    }

    public function testUnbilledLinesMeanNotBilled(): void
    {
        \ClaimRevStubState::$queryResults = [2];
        $r = AutoBillFacts::generatedFile(1, 5, '2026-12-07 10:00:00');
        self::assertSame(AutoBillFacts::NOT_BILLED, $r['outcome']);
    }

    public function testBilledButNotStampedSinceTheRunStartedIsNoFile(): void
    {
        \ClaimRevStubState::$queryResults = [0, false];
        $r = AutoBillFacts::generatedFile(1, 5, '2026-12-07 10:00:00');
        self::assertSame(AutoBillFacts::NO_FILE, $r['outcome']);
        self::assertSame([1, 5, '2026-12-07 10:00:00'], \ClaimRevStubState::$queries[1]['binds']);
        self::assertStringContainsString('b.process_date >= ?', \ClaimRevStubState::$queries[1]['sql']);
    }

    public function testStampedFileMissingOnDiskIsNoFile(): void
    {
        \ClaimRevStubState::$queryResults = [0, ['process_file' => '2026-12-07-100001-batch.txt', 'x12_partner_id' => 0]];
        $r = AutoBillFacts::generatedFile(1, 5, '2026-12-07 10:00:00');
        self::assertSame(AutoBillFacts::NO_FILE, $r['outcome']);
    }

    public function testFileOnDiskWithUploadsOffIsGenerated(): void
    {
        $this->writeBatch('2026-12-07-100001-batch.txt');
        \ClaimRevStubState::$queryResults = [0, ['process_file' => '2026-12-07-100001-batch.txt', 'x12_partner_id' => 0]];
        $r = AutoBillFacts::generatedFile(1, 5, '2026-12-07 10:00:00');
        self::assertSame(['outcome' => AutoBillFacts::GENERATED, 'file' => '2026-12-07-100001-batch.txt'], $r);
    }

    public function testUploadsOnRequireATrackerRow(): void
    {
        \ClaimRevStubState::$globals['auto_sftp_claims_to_x12_partner'] = '1';
        $this->writeBatch('2026-12-07-100001-batch.txt');
        // unbilled, stamped row, partner dir (none), tracker count
        \ClaimRevStubState::$queryResults = [0, ['process_file' => '2026-12-07-100001-batch.txt', 'x12_partner_id' => 4], '', 0];
        self::assertSame(AutoBillFacts::NO_FILE, AutoBillFacts::generatedFile(1, 5, 'x')['outcome']);

        \ClaimRevStubState::$queryResults = [0, ['process_file' => '2026-12-07-100001-batch.txt', 'x12_partner_id' => 4], '', 1];
        self::assertSame(AutoBillFacts::GENERATED, AutoBillFacts::generatedFile(1, 5, 'x')['outcome']);
        $last = \ClaimRevStubState::$queries[array_key_last(\ClaimRevStubState::$queries)];
        self::assertStringContainsString('x12_remote_tracker', $last['sql']);
        self::assertSame(['2026-12-07-100001-batch.txt'], $last['binds']);
    }

    public function testPerInsuranceFileInThePartnerDirectoryIsFound(): void
    {
        $partnerDir = $this->siteDir . '/documents/edi';
        $name = '2026-12-07-100001-batch-p4.txt';
        file_put_contents($partnerDir . '/' . $name, 'ISA*');
        \ClaimRevStubState::$globals['OE_SITE_DIR'] = $this->siteDir . '/nowhere';
        \ClaimRevStubState::$queryResults = [0, ['process_file' => $name, 'x12_partner_id' => 4], $partnerDir . '/'];
        self::assertSame(AutoBillFacts::GENERATED, AutoBillFacts::generatedFile(1, 5, 'x')['outcome']);
    }

    public function testQueuedLevelReadsStatusOneAtPayerTypesOneToThree(): void
    {
        self::assertSame(1, AutoBillFacts::queuedLevel(false));
        self::assertSame(2, AutoBillFacts::queuedLevel(['status' => 1, 'payer_type' => 2]));
        self::assertSame(3, AutoBillFacts::queuedLevel(['status' => '1', 'payer_type' => '3']));
        // billed, not queued
        self::assertSame(1, AutoBillFacts::queuedLevel(['status' => 2, 'payer_type' => 2]));
    }

    public function testPayerTypeOutsideOneToThreeIsNotQueued(): void
    {
        self::assertSame(1, AutoBillFacts::queuedLevel(['status' => 1, 'payer_type' => -1]));
        self::assertSame(1, AutoBillFacts::queuedLevel(['status' => 1, 'payer_type' => 0]));
        self::assertSame(1, AutoBillFacts::queuedLevel(['status' => 1, 'payer_type' => 4]));
    }

    public function testMissingNpiNamesEachProvider(): void
    {
        self::assertSame([], AutoBillFacts::missingNpi('1', '2', ['3'], null));
        self::assertSame(
            ['provider', 'billing facility', 'line provider', 'supervising provider'],
            AutoBillFacts::missingNpi(' ', '', ['3', '', ''], '')
        );
        self::assertSame([], AutoBillFacts::missingNpi('1', '2', [], '4'));
    }

    public function testIsDeniedOnlyForALatestClaimAtStatus7(): void
    {
        self::assertTrue(AutoBillFacts::isDenied(['status' => '7', 'payer_type' => '1']));
        self::assertTrue(AutoBillFacts::isDenied(['status' => 7]));
        self::assertFalse(AutoBillFacts::isDenied(['status' => '2']));
        self::assertFalse(AutoBillFacts::isDenied(['status' => '1']));
        self::assertFalse(AutoBillFacts::isDenied(false));
    }
}
