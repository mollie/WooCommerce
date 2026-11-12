<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Payment\Rules;

/**
 * Which of a list of Mollie payments was created for a WooCommerce order, by the order id
 * the plugin writes into each payment's metadata.
 */
final class PaymentOfOrder
{
    /**
     * @param list<int> $metadataOrderIds The order id in each payment's metadata, 0 when it has none; newest payment first.
     * @return int|null Position of the newest payment for the order; null when none names it.
     */
    public static function indexIn(array $metadataOrderIds, int $orderId): ?int
    {
        if ($orderId <= 0) {
            return null;
        }
        $index = array_search($orderId, $metadataOrderIds, true);

        return is_int($index) ? $index : null;
    }
}
