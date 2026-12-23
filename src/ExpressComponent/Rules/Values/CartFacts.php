<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\ExpressComponent\Rules\Values;

use Mollie\WooCommerce\Shared\Values\Money;

/**
 * Pricing fields are optional: availability needs only the shipping state.
 */
final class CartFacts
{
    /**
     * @param list<CartLine> $lines
     * @param Money|null $total Including VAT and fees, without shipping: the shipping options are priced apart.
     * @param list<CartFee> $fees
     * @param list<CartCoupon> $coupons
     * @param string $destination The one the shipping rates were calculated for.
     * @param string $taxBasedOn 'base', 'billing' or 'shipping': the address the taxes follow.
     * @param list<string> $taxCountries Countries whose address the taxes can follow (shipping or selling countries); empty when they could not be read.
     * @param bool $ratesVaryWithinCountry The tax rates of the only such country differ by state, postcode or city; false when the taxes do not follow the customer's address, where it cannot matter.
     * @param string $taxableCountry The country the cart's taxes were calculated for; empty when the customer has none.
     */
    public function __construct(
        private array $lines,
        private bool $needsShipping,
        private bool $shippingDestinationComplete,
        private bool $shippingRateChosen,
        private ?Money $total = null,
        private array $fees = [],
        private array $coupons = [],
        private ?\Mollie\WooCommerce\ExpressComponent\Rules\Values\CartShipping $shipping = null,
        private string $cartHash = '',
        private string $destination = '',
        private bool $taxEnabled = false,
        private string $taxBasedOn = 'base',
        private array $taxCountries = [],
        private bool $ratesVaryWithinCountry = false,
        private string $taxableCountry = ''
    ) {
    }

    /**
     * @return list<CartLine>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function needsShipping(): bool
    {
        return $this->needsShipping;
    }

    public function shippingDestinationComplete(): bool
    {
        return $this->shippingDestinationComplete;
    }

    public function shippingRateChosen(): bool
    {
        return $this->shippingRateChosen;
    }

    public function total(): ?Money
    {
        return $this->total;
    }

    /**
     * @return list<CartFee>
     */
    public function fees(): array
    {
        return $this->fees;
    }

    /**
     * @return list<CartCoupon>
     */
    public function coupons(): array
    {
        return $this->coupons;
    }

    public function shipping(): ?\Mollie\WooCommerce\ExpressComponent\Rules\Values\CartShipping
    {
        return $this->shipping;
    }

    public function cartHash(): string
    {
        return $this->cartHash;
    }

    public function destination(): string
    {
        return $this->destination;
    }

    public function taxEnabled(): bool
    {
        return $this->taxEnabled;
    }

    public function taxBasedOn(): string
    {
        return $this->taxBasedOn;
    }

    /**
     * @return list<string>
     */
    public function taxCountries(): array
    {
        return $this->taxCountries;
    }

    public function ratesVaryWithinCountry(): bool
    {
        return $this->ratesVaryWithinCountry;
    }

    public function taxableCountry(): string
    {
        return $this->taxableCountry;
    }
}
