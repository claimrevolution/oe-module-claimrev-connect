<?php

declare(strict_types=1);

namespace OpenEMR\Billing;

/**
 * Doubles OpenEMR\Billing\SLEOB. Only the two static methods the module
 * calls after posting a payment advice:
 *
 * - arGetPayerID(): "does the patient have insurance at this level" probe.
 *   Returns ClaimRevStubState::$sleobPayerId (a configurable truthy/falsy
 *   value), falling back to 0 (no payer) so tests must opt in.
 * - arSetupSecondary(): core's own re-queue logic. Doubled rather than
 *   exercised for real because the decision it makes reads
 *   form_encounter.last_level_billed, which this test suite has no table
 *   for; the module's own decision to call it (and to raise
 *   last_level_billed first) is what is under test.
 *
 * Both calls are recorded to ClaimRevStubState::$sleobCalls, each stamped
 * with the shared sequence counter QueryUtils also stamps its queries with,
 * so a test can assert ordering between a QueryUtils write and a SLEOB call.
 */
class SLEOB
{
    public static function arGetPayerID($patient_id, $date_of_service, $payer_type)
    {
        \ClaimRevStubState::$sleobCalls[] = [
            'method' => 'arGetPayerID',
            'args' => [$patient_id, $date_of_service, $payer_type],
            'seq' => \ClaimRevStubState::nextSequence(),
        ];
        return \ClaimRevStubState::$sleobPayerId;
    }

    public static function arSetupSecondary($patient_id, $encounter_id, $debug, $crossover = 0): void
    {
        \ClaimRevStubState::$sleobCalls[] = [
            'method' => 'arSetupSecondary',
            'args' => [$patient_id, $encounter_id, $debug, $crossover],
            'seq' => \ClaimRevStubState::nextSequence(),
        ];
    }
}
