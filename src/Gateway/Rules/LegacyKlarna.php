<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Gateway\Rules;

use Mollie\WooCommerce\PaymentMethods\Constants;

/** Legacy Klarna works only with the Orders API: on the Payments API it stays registered but is never active. */
final class LegacyKlarna
{
    public const LEGACY_METHOD_IDS = [
        Constants::KLARNAPAYLATER,
        Constants::KLARNAPAYNOW,
        Constants::KLARNASLICEIT,
    ];

    public static function canBeActive(string $methodId, bool $ordersApiSelected): bool
    {
        return $ordersApiSelected || !in_array($methodId, self::LEGACY_METHOD_IDS, true);
    }
}
