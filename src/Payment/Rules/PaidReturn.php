<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Payment\Rules;

/**
 * A failed order whose retry Mollie took money for is settled on return; any other order waits for the webhook.
 */
final class PaidReturn
{
    private const MONEY_TAKEN_STATUSES = ['paid', 'authorized'];

    /**
     * @param string $orderStatus the order status read inside the lock, without the "wc-" prefix
     * @param string $paymentStatus the payment status fetched from Mollie
     */
    public static function settlesOnReturn(string $orderStatus, string $paymentStatus): bool
    {
        return $orderStatus === 'failed'
            && in_array($paymentStatus, self::MONEY_TAKEN_STATUSES, true);
    }
}
