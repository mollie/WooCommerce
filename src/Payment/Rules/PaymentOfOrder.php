<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Payment\Rules;

/**
 * Which of a list of Mollie payments were created for a WooCommerce order, by the order id
 * the plugin writes into each payment's metadata.
 */
final class PaymentOfOrder
{
    /**
     * @param list<int> $metadataOrderIds The order id in each payment's metadata, 0 when it has none.
     * @return list<int> Positions of the payments that name the order, in the order given.
     */
    public static function positionsIn(array $metadataOrderIds, int $orderId): array
    {
        if ($orderId <= 0) {
            return [];
        }

        return array_keys($metadataOrderIds, $orderId, true);
    }
}
