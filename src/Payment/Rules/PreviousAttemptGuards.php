<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Payment\Rules;

/**
 * What a new checkout of an order does with the order's earlier Mollie attempt, from what Mollie
 * reports about it: a payment (Payments API) or a Mollie order (Orders API).
 */
final class PreviousAttemptGuards
{
    public const RESOURCE_PAYMENT = 'payment';
    public const RESOURCE_ORDER = 'order';

    // The earlier attempt took the money: apply it, never start another.
    public const APPLY = 'apply';
    // Still open and cancellable: cancel it, then start a new payment.
    public const CANCEL = 'cancel';
    // Finished without taking money, or the money was charged back: start a new payment.
    public const START_NEW = 'start_new';
    // Still open and not cancellable: send the shopper back to it, or start a new one on a method switch.
    public const REUSE = 'reuse';
    // Mollie could not be read: the state is not known, so nothing new is started.
    public const UNKNOWN = 'unknown';

    // The status for an attempt Mollie does not know (answers 404): nothing to apply or cancel.
    public const NOT_FOUND = 'not_found';

    private const MONEY_TAKEN = [
        self::RESOURCE_PAYMENT => ['paid', 'authorized'],
        self::RESOURCE_ORDER => ['paid', 'authorized', 'shipping', 'completed'],
    ];

    private const FINISHED_UNPAID = [
        self::RESOURCE_PAYMENT => ['canceled', 'expired', 'failed'],
        self::RESOURCE_ORDER => ['canceled', 'expired'],
    ];

    /**
     * @param string $status The attempt's status at Mollie, '' when it could not be read, NOT_FOUND when Mollie does not know it.
     * @param bool $chargedBack The money went back to the shopper. The status at Mollie stays `paid`.
     */
    public static function decide(string $resource, string $status, bool $cancelable, bool $chargedBack = false): string
    {
        if ($chargedBack) {
            return self::START_NEW;
        }
        if ($status === '') {
            return self::UNKNOWN;
        }
        if ($status === self::NOT_FOUND) {
            return self::START_NEW;
        }
        if (in_array($status, self::MONEY_TAKEN[$resource] ?? [], true)) {
            return self::APPLY;
        }
        if (in_array($status, self::FINISHED_UNPAID[$resource] ?? [], true)) {
            return self::START_NEW;
        }
        if ($resource === self::RESOURCE_ORDER) {
            return $status === 'created' ? self::CANCEL : self::REUSE;
        }

        return $cancelable ? self::CANCEL : self::REUSE;
    }
}
