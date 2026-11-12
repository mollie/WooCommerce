<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Security\RefundCapture;

use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\spec\Security\RefundCapture\Support\RefundCaptureFixtures;
use WC_Order;
use WP_Error;

/**
 * A refund asked for through the gateway exists in WooCommerce only if it exists at Mollie.
 */
class RefundMollieDoesNotCreateTest extends ExpressFlowTestCase
{
    use RefundCaptureFixtures;

    /**
     * @scenario A refund Mollie does not create leaves no refund in WooCommerce
     * Given a paid order of 100.00
     * And Mollie will not refund it: it answers an error, the payment is not paid there, or Mollie does not know it
     * When the shop manager refunds 10.00 with "refund via Mollie" through WooCommerce
     * Then WooCommerce gets an error carrying the reason, and no refund remains on the order
     *
     * @test
     * @group security
     * @group integration
     * @group Refund
     * @group REQ-396
     * @dataProvider paymentsMollieWillNotRefund
     */
    public function it_leaves_no_woocommerce_refund_when_mollie_does_not_create_the_refund(string $mollieWillNotRefund, string $why): void
    {
        // Given
        [$order, $paymentId] = $this->paidOrderOf('100.00');
        $this->{$mollieWillNotRefund}($order, $paymentId);

        // When
        $refund = wc_create_refund([
            'order_id' => $order->get_id(),
            'amount' => '10.00',
            'reason' => 'Returned',
            'refund_payment' => true,
        ]);

        // Then
        $this->assertSame([], $this->fakeMollie()->refunds(), 'Mollie must hold no refund in this scenario.');
        $this->assertInstanceOf(WP_Error::class, $refund, 'WooCommerce must be told the refund failed.');
        $this->assertStringContainsString($why, $refund->get_error_message());
        $after = $this->fresh($order);
        $this->assertSame([], $after->get_refunds(), 'No refund may remain on the order.');
        $this->assertSame(0.0, (float) $after->get_total_refunded());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function paymentsMollieWillNotRefund(): array
    {
        return [
            'Mollie refuses the refund' => ['mollieRefusesTheRefund', 'The refund cannot be created.'],
            'Mollie has an outage' => ['mollieHasAnOutage', 'Internal server error.'],
            'the payment is open at Mollie' => ['thePaymentIsOpenAtMollie', 'as it is not paid.'],
            'Mollie does not know the payment' => ['mollieDoesNotKnowThePayment', 'Could not find active Mollie payment'],
        ];
    }

    private function mollieRefusesTheRefund(WC_Order $order, string $paymentId): void
    {
        $this->fakeMollie()->failNext('POST', "payments/{$paymentId}/refunds", 422, 'The refund cannot be created.');
    }

    private function mollieHasAnOutage(WC_Order $order, string $paymentId): void
    {
        $this->fakeMollie()->failNext('POST', "payments/{$paymentId}/refunds", 500, 'Internal server error.');
    }

    private function thePaymentIsOpenAtMollie(WC_Order $order, string $paymentId): void
    {
        $this->fakeMollie()->setPaymentStatus($paymentId, 'open', ['paidAt' => null]);
    }

    private function mollieDoesNotKnowThePayment(WC_Order $order): void
    {
        $order->update_meta_data('_mollie_payment_id', 'tr_notknowntomollie');
        $order->set_transaction_id('tr_notknowntomollie');
        $order->save();
    }

    /**
     * @scenario A refund of a Mollie order that is shipping leaves no refund in WooCommerce
     * Given a paid order created through the Orders API, whose Mollie order is shipping
     * When the shop manager refunds 1.00 with "refund via Mollie" through WooCommerce
     * Then WooCommerce gets an error naming the Mollie order's status, and no refund remains on the order
     *
     * @test
     * @group security
     * @group integration
     * @group Refund
     * @group REQ-396
     */
    public function it_leaves_no_woocommerce_refund_for_a_mollie_order_that_is_shipping(): void
    {
        // Given
        $this->newRequest();
        $order = $this->pendingOrder('mollie_wc_gateway_ideal');
        $mollieOrder = $this->fakeMollie()->seedOrder([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($order)],
            'method' => 'ideal',
            'status' => 'paid',
            'paymentStatus' => 'paid',
            'metadata' => ['order_id' => $order->get_id()],
        ]);
        $order->set_transaction_id($mollieOrder['id']);
        $order->update_meta_data('_mollie_order_id', $mollieOrder['id']);
        $order->update_meta_data('_mollie_payment_id', $mollieOrder['paymentId']);
        $order->save();
        $this->assertSame(200, $this->deliverWebhook($mollieOrder['id']));
        $this->fakeMollie()->setOrderStatus($mollieOrder['id'], 'shipping');
        $this->newRequest();

        // When
        $refund = wc_create_refund([
            'order_id' => $order->get_id(),
            'amount' => '1.00',
            'reason' => 'Returned',
            'refund_payment' => true,
        ]);

        // Then
        $this->assertSame([], $this->fakeMollie()->refunds(), 'Mollie must hold no refund in this scenario.');
        $this->assertInstanceOf(WP_Error::class, $refund, 'WooCommerce must be told the refund failed.');
        $this->assertStringContainsString('Shipping', $refund->get_error_message());
        $this->assertSame([], $this->fresh($order)->get_refunds(), 'No refund may remain on the order.');
    }
}
