<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Subscription\Rules;

/**
 * Whether a scheduled renewal may charge the mandate, from what Mollie says about the renewal
 * order's payments and whether an earlier charge of ours is still unanswered.
 */
final class RenewalChargeDecision
{
    public const CHARGE = 'charge';
    public const SKIP_IN_FLIGHT = 'skip_in_flight';
    public const SKIP_UNVERIFIED = 'skip_unverified';
    public const ADOPT = 'adopt';

    // A payment in one of these took the money or may still take it.
    private const IN_FLIGHT_STATUSES = ['open', 'pending', 'authorized', 'paid'];

    /**
     * Whether Mollie must be searched for a payment of the renewal order: only an open attempt
     * may have one there that the order does not link, and an unreadable linked payment stops the charge anyway.
     */
    public static function needsSearch(bool $attemptOpen, bool $linkedReadFailed): bool
    {
        return $attemptOpen && !$linkedReadFailed;
    }

    /**
     * @param string|null $linkedStatus Mollie status of the payment linked on the renewal order; null when none is linked.
     * @param bool $linkedReadFailed Mollie could not be asked about the linked payment.
     * @param bool $attemptOpen A charge we sent has no known outcome yet.
     * @param string|null $foundStatus Status of a payment for this renewal order found at Mollie; null when none was found.
     * @param bool $searchFailed Mollie could not be searched for such a payment.
     */
    public static function decide(
        ?string $linkedStatus,
        bool $linkedReadFailed,
        bool $attemptOpen,
        ?string $foundStatus,
        bool $searchFailed
    ): string {

        if ($linkedReadFailed) {
            return self::SKIP_UNVERIFIED;
        }
        if ($linkedStatus !== null && in_array($linkedStatus, self::IN_FLIGHT_STATUSES, true)) {
            return self::SKIP_IN_FLIGHT;
        }
        if (!$attemptOpen) {
            return self::CHARGE;
        }
        if ($searchFailed) {
            return self::SKIP_UNVERIFIED;
        }

        return $foundStatus !== null ? self::ADOPT : self::CHARGE;
    }
}
