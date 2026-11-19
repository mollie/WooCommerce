<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Subscription\Flow;

use Mollie\Api\Resources\Payment;

/**
 * How ChargeRenewal ended. A refused, unknown or unverified charge has already left the order failed, with its note.
 */
final class RenewalChargeOutcome
{
    public const CREATED = 'created';
    public const SKIPPED = 'skipped';
    public const ADOPTED = 'adopted';
    public const REFUSED = 'refused';
    public const UNKNOWN = 'unknown';
    public const BUSY = 'busy';
    public const NOT_RECORDED = 'not_recorded';
    public const UNVERIFIED = 'unverified';

    private function __construct(
        private string $kind,
        private ?Payment $payment = null
    ) {
    }

    public static function created(Payment $payment): self
    {
        return new self(self::CREATED, $payment);
    }

    public static function refused(): self
    {
        return new self(self::REFUSED);
    }

    public static function skipped(): self
    {
        return new self(self::SKIPPED);
    }

    public static function adopted(): self
    {
        return new self(self::ADOPTED);
    }

    public static function unknown(): self
    {
        return new self(self::UNKNOWN);
    }

    /**
     * Mollie could not be checked, so nothing was charged; the order failed, so WooCommerce Subscriptions retries it.
     */
    public static function unverified(): self
    {
        return new self(self::UNVERIFIED);
    }

    public static function busy(): self
    {
        return new self(self::BUSY);
    }

    /**
     * The attempt could not be stored on the order, so nothing was charged and the order is unchanged.
     */
    public static function notRecorded(): self
    {
        return new self(self::NOT_RECORDED);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * The renewal is settled without a new charge: one is under way, already taken, or adopted.
     */
    public function succeeded(): bool
    {
        return $this->kind === self::SKIPPED || $this->kind === self::ADOPTED;
    }

    public function payment(): ?Payment
    {
        return $this->payment;
    }
}
