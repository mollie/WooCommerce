<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Payment\Request\Middleware;

use Mollie\WooCommerce\Payment\Rules\PaymentDescription;
use WC_Order;

/**
 * Class PaymentDescriptionMiddleware
 *
 * Middleware to handle payment description in the request.
 *
 * @package Mollie\WooCommerce\Payment\Request\Middleware
 */
class PaymentDescriptionMiddleware implements \Mollie\WooCommerce\Payment\Request\Middleware\RequestMiddlewareInterface
{
    /**
     * @var mixed The data helper instance.
     */
    private mixed $dataHelper;

    /**
     * PaymentDescriptionMiddleware constructor.
     *
     * @param mixed $dataHelper The data helper instance.
     */
    public function __construct($dataHelper)
    {
        $this->dataHelper = $dataHelper;
    }

    /**
     * Invoke the middleware.
     *
     * @param array $requestData The request data.
     * @param WC_Order $order The WooCommerce order object.
     * @param string $context The context of the request.
     * @param callable $next The next middleware to call.
     * @return array The modified request data.
     */
    public function __invoke(array $requestData, WC_Order $order, string $context, $next): array
    {
        $optionName = $this->dataHelper->getPluginId() . '_' . 'api_payment_description';
        $option = get_option($optionName);
        $paymentDescription = $this->getPaymentDescription($order, $option);

        $requestData['description'] = $paymentDescription;
        return $next($requestData, $order, $context);
    }

    /**
     * Get the payment description.
     *
     * @param WC_Order $order The WooCommerce order object.
     * @param mixed $option The option value.
     * @return string The payment description.
     */
    private function getPaymentDescription(WC_Order $order, $option): string
    {
        $templates = [
            '{orderNumber}' => _x(
                'Order {orderNumber}',
                'Payment description for {orderNumber}',
                'mollie-payments-for-woocommerce'
            ),
            '{storeName}' => _x(
                'StoreName {storeName}',
                'Payment description for {storeName}',
                'mollie-payments-for-woocommerce'
            ),
            '{customer.firstname}' => _x(
                'Customer Firstname {customer.firstname}',
                'Payment description for {customer.firstname}',
                'mollie-payments-for-woocommerce'
            ),
            '{customer.lastname}' => _x(
                'Customer Lastname {customer.lastname}',
                'Payment description for {customer.lastname}',
                'mollie-payments-for-woocommerce'
            ),
            '{customer.company}' => _x(
                'Customer Company {customer.company}',
                'Payment description for {customer.company}',
                'mollie-payments-for-woocommerce'
            ),
        ];
        $tags = [
            '{orderNumber}' => $order->get_order_number(),
            '{storeName}' => get_bloginfo('name'),
            '{customer.firstname}' => $order->get_billing_first_name(),
            '{customer.lastname}' => $order->get_billing_last_name(),
            '{customer.company}' => $order->get_billing_company(),
        ];

        return PaymentDescription::build(
            !$option ? '' : (string) $option,
            $templates,
            $tags,
            __('Order', 'woocommerce') . ' ' . $order->get_order_number()
        );
    }
}
