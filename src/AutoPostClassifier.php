<?php

/**
 * Decides whether ERA auto-post posts or holds one payment advice.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brad Sharp <brad.sharp@claimrev.com>
 * @copyright Copyright (c) 2026 Brad Sharp <brad.sharp@claimrev.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector;

/**
 * Post or hold one ERA, and why. The first matching check decides; the
 * order is part of the spec (era-auto-post-design "Sorting each advice").
 */
final class AutoPostClassifier
{
    public const POST = 'post';
    public const HOLD = 'hold';
    /** OpenEMR already has this advice: nothing to post, clear any exception row. */
    public const CLEAR = 'clear';

    /** @return list<string> lower-cased, trimmed, unique, non-empty */
    public static function parseList(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $value = strtolower(trim($part));
            if ($value !== '' && !in_array($value, $out, true)) {
                $out[] = $value;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $advice Raw SearchPaymentInfo result
     * @param array<string, mixed> $preview PaymentAdvicePostingService::preview() result
     * @param list<string> $allowed parseList() of the classifications setting
     * @return array{action: string, reason: string, detail: string}
     */
    public static function decide(array $advice, array $preview, array $allowed): array
    {
        $classification = trim(TypeCoerce::asString($advice['eraClassification'] ?? ''));
        $paymentInfo = is_array($advice['paymentInfo'] ?? null) ? $advice['paymentInfo'] : [];
        $csc = trim(TypeCoerce::asString($paymentInfo['claimStatusCode'] ?? ''));

        if (TypeCoerce::asBool($preview['alreadyPosted'] ?? false)) {
            // Posted already (by hand, or an earlier run that could not mark it
            // worked); whatever would have held it no longer matters.
            return ['action' => self::CLEAR, 'reason' => '', 'detail' => ''];
        }
        if ($classification === '' || strcasecmp($classification, 'Unknown') === 0) {
            return self::hold('unclassified', 'ClaimRev has not classified this ERA yet');
        }
        if ($csc === '22') {
            return self::hold('reversal', 'Payment reversal');
        }
        if ($csc === '5') {
            return self::hold('pended', 'Pended by the payer');
        }
        if (!PaymentAdvicePostingService::isBatchPostable($csc)) {
            // batchPost would skip it; hold it for a person instead of
            // retrying it as a post error.
            return self::hold('unsupported_status', 'CLP02 ' . ($csc !== '' ? $csc : '(none)'));
        }
        if (TypeCoerce::asBool($preview['requiresApproval'] ?? false)) {
            $reason = TypeCoerce::asString($preview['approvalReason'] ?? '');
            return self::hold($reason !== '' ? $reason : 'requires_approval', 'Needs approval');
        }
        if (!TypeCoerce::asBool($preview['canPost'] ?? false)) {
            $errors = is_array($preview['errors'] ?? null) ? $preview['errors'] : [];
            return self::hold('unmatched', implode('; ', array_map(
                static fn (mixed $e): string => TypeCoerce::asString($e),
                array_values($errors)
            )));
        }
        if (!in_array(strtolower($classification), $allowed, true)) {
            return self::hold('classification_not_auto', $classification);
        }
        return ['action' => self::POST, 'reason' => '', 'detail' => ''];
    }

    /** @return array{action: string, reason: string, detail: string} */
    private static function hold(string $reason, string $detail): array
    {
        return ['action' => self::HOLD, 'reason' => $reason, 'detail' => $detail];
    }
}
