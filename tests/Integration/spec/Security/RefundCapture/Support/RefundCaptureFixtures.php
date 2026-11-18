<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Security\RefundCapture\Support;

use Mockery;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;
use Mollie\WooCommerceTests\Integration\Common\Traits\WebhookOrderFixtures;
use WC_Order;

/**
 * Orders in the state a refund starts from, with their payment at the fake Mollie.
 * For classes extending ExpressFlowTestCase.
 */
trait RefundCaptureFixtures
{
    use ExpressCheckoutFixtures;
    use WebhookOrderFixtures;

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpExpressCheckout();
    }

    public function tearDown(): void
    {
        $this->container = null;
        $this->tearDownExpressCheckout();
        Mockery::close();

        parent::tearDown();
    }

    /**
     * Boots the plugin as a new request does: the capture listeners are attached on init, and a
     * webhook switches the status listener off for the rest of its own request.
     */
    private function newRequest(): void
    {
        $this->removePluginListenersOfEarlierBoots();
        $this->container = $this->bootExpressOwning(['init']);
        do_action('init');
    }

    /**
     * An order of that total whose payment the paid webhook already moved to processing.
     *
     * @return array{0: WC_Order, 1: string}
     */
    private function paidOrderOf(string $total): array
    {
        $this->newRequest();
        $order = $this->pendingOrderOf('mollie_wc_gateway_ideal', $total);
        $payment = $this->fakeMollie()->seedPayment([
            'amount' => ['currency' => 'EUR', 'value' => $total],
            'method' => 'ideal',
            'status' => 'paid',
            'metadata' => ['order_id' => $order->get_id()],
        ]);
        $order->update_meta_data('_mollie_payment_id', $payment['id']);
        $order->set_transaction_id($payment['id']);
        $order->save();
        $this->assertSame(200, $this->deliverWebhook($payment['id']));
        $this->newRequest();
        $paid = $this->fresh($order);
        $this->assertSame('processing', $paid->get_status(), 'The order must be paid before it is refunded.');

        return [$paid, $payment['id']];
    }

    private function pendingOrderOf(string $gatewayId, string $total): WC_Order
    {
        $order = $this->pendingOrder($gatewayId);
        $order->set_total($total);
        $order->save();

        return $this->fresh($order);
    }
}
