<?php

// phpcs:disable Inpsyde.CodeQuality.NoAccessors.NoGetter
// phpcs:disable Inpsyde.CodeQuality.ArgumentTypeDeclaration.NoArgumentType
// phpcs:disable Inpsyde.CodeQuality.ReturnTypeDeclaration.NoReturnType
// phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint


declare(strict_types=1);

namespace Mollie\WooCommerce\ExpressComponent\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Google Pay is a wallet button, never a payment method of the block checkout. WooCommerce's payments
 * settings shows "Limited compatibility" for a gateway whose id is missing among the registered blocks
 * types, active or not. This type only holds the id there: it is never active, so the checkout lists
 * nothing and loads no script.
 */
class GooglePayListingBlocksType extends AbstractPaymentMethodType
{
    public const GATEWAY_ID = 'mollie_wc_gateway_googlepay';

    /**
     * @var string
     */
    protected $name = self::GATEWAY_ID;

    public function initialize()
    {
    }

    public function is_active()
    {
        return false;
    }

    public function get_payment_method_script_handles()
    {
        return [];
    }

    public function get_payment_method_data()
    {
        return [];
    }
}
