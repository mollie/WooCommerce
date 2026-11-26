<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\ExpressComponent\WooCommerce;

use Mollie\WooCommerce\Payment\ProcessRecordStore;
use Mollie\WooCommerce\Payment\Rules\PaymentDescription;
use WC_Order;

/**
 * The description an express payment gets from the merchant's setting, once per payment.
 * Callers pass the order as OrderLock::withFreshOrder() read it.
 */
final class ExpressPaymentDescription
{
    private const OPTION = 'mollie-payments-for-woocommerce_api_payment_description';

    public function __construct(private ProcessRecordStore $records)
    {
    }

    /**
     * Null when the update was already sent for this payment.
     */
    public function pendingFor(WC_Order $order, string $paymentId): ?string
    {
        if (in_array($this->processedEntry($paymentId), $this->records->read($order)->processed(), true)) {
            return null;
        }

        $option = get_option(self::OPTION);

        return PaymentDescription::build(
            is_string($option) ? $option : '',
            [
                '{orderNumber}' => _x('Order {orderNumber}', 'Payment description for {orderNumber}', 'mollie-payments-for-woocommerce'),
                '{storeName}' => _x('StoreName {storeName}', 'Payment description for {storeName}', 'mollie-payments-for-woocommerce'),
                '{customer.firstname}' => _x('Customer Firstname {customer.firstname}', 'Payment description for {customer.firstname}', 'mollie-payments-for-woocommerce'),
                '{customer.lastname}' => _x('Customer Lastname {customer.lastname}', 'Payment description for {customer.lastname}', 'mollie-payments-for-woocommerce'),
                '{customer.company}' => _x('Customer Company {customer.company}', 'Payment description for {customer.company}', 'mollie-payments-for-woocommerce'),
            ],
            [
                '{orderNumber}' => $order->get_order_number(),
                '{storeName}' => get_bloginfo('name'),
                '{customer.firstname}' => $order->get_billing_first_name(),
                '{customer.lastname}' => $order->get_billing_last_name(),
                '{customer.company}' => $order->get_billing_company(),
            ],
            __('Order', 'woocommerce') . ' ' . $order->get_order_number()
        );
    }

    public function recordSent(WC_Order $order, string $paymentId): void
    {
        $this->records->write($order, $this->records->read($order)->withProcessed($this->processedEntry($paymentId)));
        $order->save();
    }

    private function processedEntry(string $paymentId): string
    {
        return $paymentId . ':description';
    }
}
