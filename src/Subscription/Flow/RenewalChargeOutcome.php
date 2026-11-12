<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Subscription\Flow;

use Mollie\Api\Resources\Payment;

/**
 * How ChargeRenewal ended. A refused or unknown charge has already left the order failed, with its note.
 */
final class RenewalChargeOutcome
{
    public const CREATED = 'created';
    public const SKIPPED = 'skipped';
    public const ADOPTED = 'adopted';
    public const REFUSED = 'refused';
    public const UNKNOWN = 'unknown';
    public const BUSY = 'busy';

    private function __construct(
        private string $kind,
        private ?Payment $payment = null,
        private string $refusal = ''
    ) {
    }

    public static function created(Payment $payment): self
    {
        return new self(self::CREATED, $payment);
    }

    public static function refused(string $refusal): self
    {
        return new self(self::REFUSED, null, $refusal);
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

    public static function busy(): self
    {
        return new self(self::BUSY);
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

    /**
     * Mollie's words for a refused charge; for the order note only.
     */
    public function refusal(): string
    {
        return $this->refusal;
    }
}
