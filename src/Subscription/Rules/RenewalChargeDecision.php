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
     * Which of the payments Mollie holds for the renewal order speaks for it: the newest that
     * took or may take the money; when none did, the newest.
     *
     * @param list<string> $foundStatuses Mollie status of each payment found for the renewal order, newest first.
     * @return int|null Its position; null when none was found.
     */
    public static function decisivePosition(array $foundStatuses): ?int
    {
        foreach ($foundStatuses as $position => $status) {
            if (self::tookOrMayTakeMoney($status)) {
                return $position;
            }
        }

        return $foundStatuses === [] ? null : 0;
    }

    /**
     * @param string|null $linkedStatus Mollie status of the payment linked on the renewal order; null when none is linked.
     * @param bool $linkedReadFailed Mollie could not be asked about the linked payment.
     * @param bool $attemptOpen A charge we sent has no known outcome yet.
     * @param string|null $foundStatus Status of the payment decisivePosition() picked among those found at Mollie for this renewal order; null when none was found.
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
        if ($linkedStatus !== null && self::tookOrMayTakeMoney($linkedStatus)) {
            return self::SKIP_IN_FLIGHT;
        }
        if (!$attemptOpen) {
            return self::CHARGE;
        }
        if ($searchFailed) {
            return self::SKIP_UNVERIFIED;
        }

        // A found payment that failed, was canceled or expired took nothing: as if Mollie held none.
        return $foundStatus !== null && self::tookOrMayTakeMoney($foundStatus) ? self::ADOPT : self::CHARGE;
    }

    private static function tookOrMayTakeMoney(string $status): bool
    {
        return in_array($status, self::IN_FLIGHT_STATUSES, true);
    }
}
