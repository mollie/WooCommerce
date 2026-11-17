<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\webhooks;

use Mockery;
use Mollie\WooCommerce\Payment\ProcessRecordStore;
use Mollie\WooCommerce\Payment\Rules\Values\ProcessRecord;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;
use Mollie\WooCommerceTests\Integration\Common\Traits\WebhookOrderFixtures;
use WC_Order;
use WC_Order_Item_Fee;

/**
 * A paid webhook for a payment whose amount no longer equals the order total.
 *
 * @group integration
 * @group Webhooks
 */
class PaidAmountMismatchTest extends ExpressFlowTestCase
{
    use ExpressCheckoutFixtures;
    use WebhookOrderFixtures;

    private const CANCEL_UNPAID_ACTION = 'mollie_woocommerce_cancel_unpaid_orders';

    /**
     * Whether the site had the action scheduled before a scenario ran the plugin's init; null when none did.
     */
    private ?bool $cancelUnpaidWasScheduled = null;

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpExpressCheckout();
        $this->recordWebhookHooks();
    }

    public function tearDown(): void
    {
        if ($this->cancelUnpaidWasScheduled === false) {
            as_unschedule_all_actions(self::CANCEL_UNPAID_ACTION);
        }
        $this->cancelUnpaidWasScheduled = null;
        $this->container = null;
        $this->tearDownExpressCheckout();
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @scenario The order total rises while its Mollie payment is still open
     *   Given an order with an open Mollie payment for the order total
     *   And a fee is added to the order afterwards, as the pay-for-order surcharge update does
     *   When the open payment is paid at Mollie for its original amount and the webhook arrives
     *   Then the order is not marked paid, because Mollie received less than the order total
     *
     * @group REQ-348
     * @test
     */
    public function it_does_not_mark_the_order_paid_when_mollie_paid_less_than_the_order_total(): void
    {
        // Given
        [$order, $payment] = $this->orderWithPayment('open', 'mollie_wc_gateway_creditcard');
        $paidAmount = $this->formattedTotal($order);
        $fee = new WC_Order_Item_Fee();
        $fee->set_name('Gateway Fee');
        $fee->set_amount('10');
        $fee->set_total('10');
        $fee->set_tax_status('none');
        $order->add_item($fee);
        $order->calculate_totals();
        $this->assertNotSame($paidAmount, $this->formattedTotal($this->fresh($order)), 'The order total changed.');

        // When
        $this->fakeMollie()->setPaymentStatus($payment['id'], 'paid');
        $this->assertSame(200, $this->deliverWebhook($payment['id']));

        // Then
        $fresh = $this->fresh($order);
        $this->assertFalse(
            $fresh->is_paid(),
            sprintf('Order %s total %s was marked paid by a payment of %s.', $fresh->get_id(), $fresh->get_total(), $paidAmount)
        );
    }

    /**
     * @scenario A payment that does not pay the order total is reported once, also on redelivery
     *   Given an order with an open Mollie payment, whose total then rises by a fee
     *   When the payment is paid at Mollie and its webhook is delivered twice
     *   Then the order keeps its status
     *   And it has exactly one note naming the payment and the reason amount_mismatch
     *   And the process record holds the open question amount_mismatch for that payment
     *
     * @group REQ-348
     * @test
     */
    public function it_leaves_one_note_and_one_open_question_when_a_mismatched_payment_is_redelivered(): void
    {
        // Given
        [$order, $payment] = $this->orderWithPayment('open', 'mollie_wc_gateway_creditcard');
        $statusBefore = $order->get_status();
        $this->addFee($order, '10');

        // When
        $this->fakeMollie()->setPaymentStatus($payment['id'], 'paid');
        $this->assertSame(200, $this->deliverWebhook($payment['id']));
        $this->assertSame(200, $this->deliverWebhook($payment['id']));

        // Then
        $fresh = $this->fresh($order);
        $this->assertSame($statusBefore, $fresh->get_status());
        $notes = $this->notesContaining($fresh, 'amount_mismatch');
        $this->assertCount(1, $notes, 'One note tells the merchant the payment was not applied.');
        $this->assertStringContainsString($payment['id'], $notes[0]);
        $this->assertContains(
            ['question' => 'amount_mismatch', 'mollieId' => $payment['id']],
            $this->openQuestions($fresh)
        );
    }

    /**
     * @scenario A payment that does not pay the order total in its currency does not complete the order
     *   Given an order with an open Mollie payment for its total
     *   And the payment ends authorized for less, paid for more, or paid in another currency
     *   When its webhook arrives
     *   Then the order is not paid and keeps its status
     *   And it gets the amount_mismatch note
     *
     * @dataProvider mismatches
     * @group REQ-348
     * @test
     *
     * @param array<string, mixed> $paymentFields
     */
    public function it_does_not_complete_the_order_when_the_payment_does_not_pay_its_total(
        string $status,
        string $feeAfterCreation,
        array $paymentFields
    ): void {

        // Given
        [$order, $payment] = $this->orderWithPayment('open', 'mollie_wc_gateway_creditcard');
        $statusBefore = $order->get_status();
        if ($feeAfterCreation !== '0') {
            $this->addFee($order, $feeAfterCreation);
        }

        // When
        $this->fakeMollie()->setPaymentStatus($payment['id'], $status, $this->withPaidAmount($payment, $paymentFields));
        $this->assertSame(200, $this->deliverWebhook($payment['id']));

        // Then
        $fresh = $this->fresh($order);
        $this->assertFalse($fresh->is_paid(), 'The order is not paid by a payment that does not pay its total.');
        $this->assertSame($statusBefore, $fresh->get_status());
        $this->assertNotSame('1', $fresh->get_meta('_mollie_authorized'));
        $this->assertCount(1, $this->notesContaining($fresh, 'amount_mismatch'));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public function mismatches(): array
    {
        return [
            'authorized for less than a total that rose' => ['authorized', '10', []],
            'paid for more than a total that fell' => ['paid', '-5', []],
            'paid in another currency' => ['paid', '0', ['currency' => 'USD']],
        ];
    }

    /**
     * @scenario A plugin accepts the amount mismatch of its own order only
     *   Given two orders whose totals rose by a fee after their Mollie payments were created
     *   And a callback on mollie-payments-for-woocommerce_accept_paid_amount_mismatch that accepts only the first order
     *   When both payments are paid and their webhooks arrive
     *   Then the first order is completed with its payment id and has no amount_mismatch note or open question
     *   And the second order is not paid
     *
     * @group REQ-348
     * @test
     */
    public function it_completes_the_order_when_a_plugin_accepts_the_amount_mismatch(): void
    {
        // Given
        [$accepted, $acceptedPayment] = $this->orderWithPayment('open', 'mollie_wc_gateway_creditcard');
        [$refused, $refusedPayment] = $this->orderWithPayment('open', 'mollie_wc_gateway_creditcard');
        $this->addFee($accepted, '10');
        $this->addFee($refused, '10');
        $acceptedId = $accepted->get_id();
        $this->addTestFilter(
            'mollie-payments-for-woocommerce_accept_paid_amount_mismatch',
            static function ($accept, $order) use ($acceptedId): bool {
                return $order instanceof \WC_Order && $order->get_id() === $acceptedId ? true : (bool) $accept;
            },
            10,
            3
        );

        // When
        $this->fakeMollie()->setPaymentStatus($acceptedPayment['id'], 'paid');
        $this->fakeMollie()->setPaymentStatus($refusedPayment['id'], 'paid');
        $this->assertSame(200, $this->deliverWebhook($acceptedPayment['id']));
        $this->assertSame(200, $this->deliverWebhook($refusedPayment['id']));

        // Then
        $freshAccepted = $this->fresh($accepted);
        $this->assertTrue($freshAccepted->is_paid());
        $this->assertSame($acceptedPayment['id'], $freshAccepted->get_transaction_id());
        $this->assertSame([], $this->notesContaining($freshAccepted, 'amount_mismatch'));
        $this->assertNotContains(
            ['question' => 'amount_mismatch', 'mollieId' => $acceptedPayment['id']],
            $this->openQuestions($freshAccepted)
        );
        $this->assertFalse($this->fresh($refused)->is_paid(), 'The callback accepts only its own order.');
    }

    /**
     * @scenario The due-date sweep keeps an order whose payment did not pay its total
     *   Given an order whose total rose by a fee after its Mollie payment was created
     *   And the payment was paid for its original amount and left the amount_mismatch question open
     *   And the gateway cancels unpaid orders after a due date that has passed
     *   When the cancel-unpaid action runs
     *   Then the order is still pending, has no cancellation note and is not cancelled at Mollie
     *
     * @group REQ-348
     * @test
     * @covers \Mollie\WooCommerce\Payment\PaymentModule::cancelOrderOnExpiryDate
     */
    public function it_keeps_a_mismatched_order_when_its_due_date_passes(): void
    {
        // Given
        $this->cancelUnpaidWasScheduled = as_next_scheduled_action(self::CANCEL_UNPAID_ACTION) !== false;
        $this->container = $this->bootExpressOwning(['init', self::CANCEL_UNPAID_ACTION]);
        [$order, $payment] = $this->orderWithPayment('open');
        $this->addFee($order, '10');
        $this->fakeMollie()->setPaymentStatus($payment['id'], 'paid');
        $this->assertSame(200, $this->deliverWebhook($payment['id']));
        $this->assertContains(
            ['question' => 'amount_mismatch', 'mollieId' => $payment['id']],
            $this->openQuestions($order)
        );
        $this->setGatewaySettingsForTest('paypal', ['activate_expiry_days_setting' => 'yes', 'order_dueDate' => '10']);
        $this->lastModifiedAt($order, time() - 3600);
        do_action('init');
        $this->assertNotFalse(
            has_action(self::CANCEL_UNPAID_ACTION),
            'Nothing listens on the cancel-unpaid action, so the scenario proves nothing.'
        );

        // When
        do_action(self::CANCEL_UNPAID_ACTION);

        // Then
        $fresh = $this->fresh($order);
        $this->assertSame('pending', $fresh->get_status());
        $this->assertSame([], $this->notesContaining($fresh, 'Unpaid order cancelled'));
        $this->assertSame([], $this->fakeMollie()->requests('DELETE'));
    }

    /**
     * The same item and total recalculation as GatewaySurchargeHandler::orderAddFee(); calculate_totals() saves.
     */
    private function addFee(WC_Order $order, string $amount): void
    {
        $fee = new WC_Order_Item_Fee();
        $fee->set_name('Gateway Fee');
        $fee->set_amount($amount);
        $fee->set_total($amount);
        $fee->set_tax_status('none');
        $order->add_item($fee);
        $order->calculate_totals();
    }

    /**
     * The payment keeps the amount it was created with; only the listed fields change.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $amountFields
     * @return array<string, mixed>
     */
    private function withPaidAmount(array $payment, array $amountFields): array
    {
        if ($amountFields === []) {
            return [];
        }

        return ['amount' => array_merge((array) $payment['amount'], $amountFields)];
    }

    /**
     * @return list<array{question: string, mollieId: string}>
     */
    private function openQuestions(WC_Order $order): array
    {
        $stored = wc_get_order($order->get_id())->get_meta(ProcessRecordStore::META_KEY);

        return is_array($stored) ? ProcessRecord::fromArray($stored)->open() : [];
    }
}
