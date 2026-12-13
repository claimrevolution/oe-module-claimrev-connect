<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The chart-side eligibility endpoints take a pid in POST. acct/bill alone
 * would let a billing user act on a patient they cannot open, so each one
 * must refuse any pid other than the patient open in the session (issue #26).
 */
final class EligibilityEndpointPatientCheckTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function endpoints(): iterable
    {
        foreach (glob(dirname(__DIR__, 2) . '/public/eligibility_*.php') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    #[DataProvider('endpoints')]
    public function testPostedPidMustBeTheOpenPatient(string $file): void
    {
        $source = (string) file_get_contents($file);
        if (preg_match("/post(String|Int)\\('pid'\\)/", $source) !== 1) {
            self::assertTrue(true);
            return;
        }
        $check = strpos($source, 'PatientContext::pidMatchesActivePatient(');
        self::assertNotFalse($check, basename($file) . ' takes a pid but never checks it is the open patient');

        $firstUse = preg_match('/^(?!\s*\/\/).*(EligibilityData|EligibilityTransfer|sqlStatement|sqlQuery)\w*::/m', $source, $m, PREG_OFFSET_CAPTURE) === 1
            ? $m[0][1]
            : PHP_INT_MAX;
        self::assertLessThan($firstUse, $check, basename($file) . ' must check the patient before using the pid');
    }
}
