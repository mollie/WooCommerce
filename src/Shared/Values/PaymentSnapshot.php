<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Shared\Values;

/**
 * expressRef is metadata.express_ref, inherited from the express session.
 * wallet is details.wallet: Mollie reports Apple Pay and Google Pay both as creditcard.
 * shippingFee is the payment's shipping_fee line: the option the shopper chose in the wallet.
 * orderId is metadata.order_id, the WooCommerce order the plugin created the payment for; 0 when it names none.
 */
final class PaymentSnapshot
{
    public function __construct(
        private string $id,
        private string $status,
        private ?string $method,
        private \Mollie\WooCommerce\Shared\Values\Money $amount,
        private string $mode = 'live',
        private ?string $expressRef = null,
        private ?\Mollie\WooCommerce\Shared\Values\MollieAddress $billingAddress = null,
        private ?\Mollie\WooCommerce\Shared\Values\MollieAddress $shippingAddress = null,
        private ?string $wallet = null,
        private ?\Mollie\WooCommerce\Shared\Values\ShippingFee $shippingFee = null,
        private int $orderId = 0
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function method(): ?string
    {
        return $this->method;
    }

    public function amount(): \Mollie\WooCommerce\Shared\Values\Money
    {
        return $this->amount;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function expressRef(): ?string
    {
        return $this->expressRef;
    }

    public function billingAddress(): ?\Mollie\WooCommerce\Shared\Values\MollieAddress
    {
        return $this->billingAddress;
    }

    public function shippingAddress(): ?\Mollie\WooCommerce\Shared\Values\MollieAddress
    {
        return $this->shippingAddress;
    }

    public function wallet(): ?string
    {
        return $this->wallet;
    }

    public function shippingFee(): ?\Mollie\WooCommerce\Shared\Values\ShippingFee
    {
        return $this->shippingFee;
    }

    public function orderId(): int
    {
        return $this->orderId;
    }
}
