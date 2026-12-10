<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use OpenEMR\Modules\ClaimRevConnector\RunUrlSignature;
use PHPUnit\Framework\TestCase;

final class RunUrlSignatureTest extends TestCase
{
    private const PATH = '/interface/modules/custom_modules/oe-module-claimrev-connect/public/run.php';

    /** The test vector agreed with the ClaimRev server (OpenEmrRunner pinger). */
    public function testMatchesClaimRevsTestVector(): void
    {
        self::assertSame(
            '718a90af5cece0f0bbb8888238dc812ea7e2e41c44feb0f440819db29eda1de8',
            RunUrlSignature::compute('test-secret', '1765400000', self::PATH)
        );
    }

    public function testTheKeyIsTheSecretTextNotItsDecodedBytes(): void
    {
        $secret = RunUrlSignature::generateSecret();
        $decoded = base64_decode(strtr($secret, '-_', '+/'), true);
        self::assertIsString($decoded);
        self::assertSame(
            hash_hmac('sha256', "1765400000\nPOST\n" . self::PATH, $secret),
            RunUrlSignature::compute($secret, '1765400000', self::PATH)
        );
        self::assertNotSame(
            hash_hmac('sha256', "1765400000\nPOST\n" . self::PATH, $decoded),
            RunUrlSignature::compute($secret, '1765400000', self::PATH)
        );
    }

    public function testGeneratedSecretIs32BytesOfBase64Url(): void
    {
        $secret = RunUrlSignature::generateSecret();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $secret);
        $bytes = base64_decode(strtr($secret, '-_', '+/') . '=', true);
        self::assertIsString($bytes);
        self::assertSame(32, strlen($bytes));
        self::assertNotSame($secret, RunUrlSignature::generateSecret());
    }

    public function testValidSignatureInsideTheWindowVerifies(): void
    {
        $sig = RunUrlSignature::compute('test-secret', '1765400000', self::PATH);
        self::assertTrue(RunUrlSignature::verify('test-secret', '1765400000', $sig, self::PATH, 1765400000));
        self::assertTrue(RunUrlSignature::verify('test-secret', '1765400000', strtoupper($sig), self::PATH, 1765400000));
    }

    public function testTimestampWindowIsPlusOrMinus300Seconds(): void
    {
        $sig = RunUrlSignature::compute('test-secret', '1765400000', self::PATH);
        self::assertTrue(RunUrlSignature::verify('test-secret', '1765400000', $sig, self::PATH, 1765400300));
        self::assertTrue(RunUrlSignature::verify('test-secret', '1765400000', $sig, self::PATH, 1765399700));
        self::assertFalse(RunUrlSignature::verify('test-secret', '1765400000', $sig, self::PATH, 1765400301));
        self::assertFalse(RunUrlSignature::verify('test-secret', '1765400000', $sig, self::PATH, 1765399699));
    }

    public function testWrongSecretPathOrSignatureFails(): void
    {
        $sig = RunUrlSignature::compute('test-secret', '1765400000', self::PATH);
        self::assertFalse(RunUrlSignature::verify('other-secret', '1765400000', $sig, self::PATH, 1765400000));
        self::assertFalse(RunUrlSignature::verify('test-secret', '1765400000', $sig, self::PATH . '?site=other', 1765400000));
        self::assertFalse(RunUrlSignature::verify('test-secret', '1765400000', str_repeat('0', 64), self::PATH, 1765400000));
        self::assertFalse(RunUrlSignature::verify('test-secret', '1765400000', 'not-hex', self::PATH, 1765400000));
        self::assertFalse(RunUrlSignature::verify('test-secret', '1765400000', '', self::PATH, 1765400000));
    }

    public function testMalformedTimestampFails(): void
    {
        foreach (['', 'abc', '-1765400000', '1765400000.5', ' 1765400000', '17654000001234'] as $ts) {
            $sig = RunUrlSignature::compute('test-secret', $ts, self::PATH);
            self::assertFalse(RunUrlSignature::verify('test-secret', $ts, $sig, self::PATH, 1765400000), "timestamp '$ts'");
        }
    }

    public function testThePathIncludesTheQueryString(): void
    {
        $path = self::PATH . '?site=clinic2';
        $sig = RunUrlSignature::compute('test-secret', '1765400000', $path);
        self::assertSame(hash_hmac('sha256', "1765400000\nPOST\n" . $path, 'test-secret'), $sig);
        self::assertTrue(RunUrlSignature::verify('test-secret', '1765400000', $sig, $path, 1765400000));
    }

    public function testBearerMatchesOnlyTheExactSecret(): void
    {
        self::assertTrue(RunUrlSignature::bearerMatches('abc_DEF-123', 'Bearer abc_DEF-123'));
        self::assertTrue(RunUrlSignature::bearerMatches('abc_DEF-123', 'bearer abc_DEF-123'));
        self::assertFalse(RunUrlSignature::bearerMatches('abc_DEF-123', 'Bearer abc_DEF-12'));
        self::assertFalse(RunUrlSignature::bearerMatches('abc_DEF-123', 'Bearer abc_DEF-1234'));
        self::assertFalse(RunUrlSignature::bearerMatches('abc_DEF-123', 'Basic abc_DEF-123'));
        self::assertFalse(RunUrlSignature::bearerMatches('abc_DEF-123', 'abc_DEF-123'));
        self::assertFalse(RunUrlSignature::bearerMatches('abc_DEF-123', ''));
        self::assertFalse(RunUrlSignature::bearerMatches('', 'Bearer '));
    }
}
