<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Payment;

use Mockery;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;
use Mollie\WooCommerceTests\Integration\Common\Traits\WebhookOrderFixtures;
use WC_Order;

/**
 * A shopper who comes back to the pay-for-order page because the order still says pending, while
 * the earlier attempt may already have taken the money at Mollie and its webhook is not in yet.
 *
 * @group integration
 * @group PaymentRetry
 */
class OrderPayRetryAfterSettledPaymentTest extends ExpressFlowTestCase
{
    use ExpressCheckoutFixtures;
    use WebhookOrderFixtures;

    private const COULD_NOT_CHECK = 'We could not check the status of your earlier payment. Please try again in a moment.';

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpExpressCheckout();
        $this->fakeMollie()->setMethods(['ideal', 'bancontact', 'creditcard']);
        $this->setGatewaySettingsForTest('ideal', ['enabled' => 'yes']);
        $this->setGatewaySettingsForTest('bancontact', ['enabled' => 'yes']);
        $this->setGatewaySettingsForTest('creditcard', ['enabled' => 'yes']);
        $this->boot();
        $this->actAsCustomer();
    }

    public function tearDown(): void
    {
        global $wp;

        unset($_POST['woocommerce_pay'], $_POST['payment_method'], $_REQUEST['_wpnonce'], $_GET['key'], $wp->query_vars['order-pay']);
        if (function_exists('wc_clear_notices') && WC()->session) {
            wc_clear_notices();
        }
        $this->container = null;
        $this->tearDownExpressCheckout();
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @scenario the shopper submits the pay-for-order form again after the money was taken
     *   Given a pending order linked to a payment Mollie reports as paid or authorized
     *   And the webhook for that payment has not been processed yet
     *   When the shopper submits the pay-for-order form again with the same method
     *   Then no second payment is created at Mollie
     *
     * @test
     * @dataProvider settledStatuses
     * @group REQ-277
     */
    public function it_creates_no_second_payment_when_the_linked_payment_is_settled_at_mollie(string $status): void
    {
        // Given
        [$order, $payment] = $this->orderLinkedToAPayment($status, 'ideal', 'mollie_wc_gateway_ideal');

        // When
        $this->submitOrderPayForm($order, 'mollie_wc_gateway_ideal');

        // Then
        $this->assertSame([], $this->paymentsCreatedAtMollie(), "Payment {$payment['id']} is already {$status} at Mollie: no second payment.");
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function settledStatuses(): array
    {
        return [
            'paid' => ['paid'],
            'authorized' => ['authorized'],
        ];
    }

    /**
     * @scenario the earlier payment that took the money is applied instead of being replaced
     *   Given a pending order linked to a payment Mollie reports as paid or authorized, its webhook not processed
     *   When the shopper submits the pay-for-order form again, with the same method or another one
     *   Then the earlier payment is applied to the order as its webhook would, and the order stays linked to it
     *   And the shopper is sent to the gateway's return page for the order
     *
     * @test
     * @dataProvider settledPaymentsAndRetryMethods
     * @group REQ-277
     */
    public function it_applies_the_settled_payment_and_returns_the_shopper_when_the_order_pay_form_is_resubmitted(
        string $status,
        string $mollieMethod,
        string $creatingGateway,
        string $retryGateway
    ): void {

        // Given
        [$order, $payment] = $this->orderLinkedToAPayment($status, $mollieMethod, $creatingGateway);

        // When
        $location = $this->submitOrderPayForm($order, $retryGateway);

        // Then
        $retried = $this->fresh($order);
        $this->assertSame($payment['id'], $retried->get_meta('_mollie_payment_id'), 'The order stays linked to the payment that took the money.');
        $this->assertNotSame('pending', $retried->get_status(), "The {$status} payment must be applied to the order.");
        $this->assertSame($this->returnUrl($retryGateway, $retried), $location);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function settledPaymentsAndRetryMethods(): array
    {
        return [
            'paid, same method' => ['paid', 'ideal', 'mollie_wc_gateway_ideal', 'mollie_wc_gateway_ideal'],
            'authorized, another method' => ['authorized', 'creditcard', 'mollie_wc_gateway_creditcard', 'mollie_wc_gateway_ideal'],
        ];
    }

    /**
     * @scenario a Mollie order that took the money is kept on a retry
     *   Given a pending order linked to a Mollie order that is authorized, paid, shipping or completed, its webhook not processed
     *   When the shopper submits the pay-for-order form again
     *   Then that Mollie order is not cancelled
     *   And no payment and no Mollie order is created
     *
     * @test
     * @dataProvider mollieOrdersThatTookTheMoney
     * @group REQ-277
     */
    public function it_keeps_a_mollie_order_that_took_the_money_when_the_order_pay_form_is_resubmitted(string $status, string $paymentStatus): void
    {
        // Given
        $order = $this->pendingOrder('mollie_wc_gateway_ideal');
        $mollieOrder = $this->fakeMollie()->seedOrder([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($order)],
            'status' => $status,
            'paymentStatus' => $paymentStatus,
            'method' => 'ideal',
            'orderNumber' => (string) $order->get_id(),
            'metadata' => ['order_id' => $order->get_id()],
        ]);
        $order->update_meta_data('_mollie_order_id', $mollieOrder['id']);
        $order->update_meta_data('_mollie_payment_method', 'mollie_wc_gateway_ideal');
        $order->save();

        // When
        $this->submitOrderPayForm($this->fresh($order), 'mollie_wc_gateway_ideal');

        // Then
        $this->assertSame([], $this->fakeMollie()->requests('DELETE', 'orders'), "Mollie order {$mollieOrder['id']} is {$status}: it must not be cancelled.");
        $this->assertSame([], $this->paymentsCreatedAtMollie(), "Mollie order {$mollieOrder['id']} is {$status}: no second payment.");
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function mollieOrdersThatTookTheMoney(): array
    {
        return [
            'authorized' => ['authorized', 'authorized'],
            'paid' => ['paid', 'paid'],
            'shipping' => ['shipping', 'paid'],
            'completed' => ['completed', 'paid'],
        ];
    }

    /**
     * @scenario a shopper whose payment failed pays with another method
     *   Given a pending order linked to an iDEAL payment that failed at Mollie
     *   When the shopper submits the pay-for-order form with Bancontact
     *   Then exactly one new payment is created, for Bancontact
     *
     * Kept green before and after the fix: it pins the method switch the fix must not take away.
     *
     * @test
     * @group REQ-117
     */
    public function it_creates_one_payment_for_the_new_method_when_the_earlier_payment_failed(): void
    {
        // Given
        [$order] = $this->orderLinkedToAPayment('failed', 'ideal', 'mollie_wc_gateway_ideal');

        // When
        $this->submitOrderPayForm($order, 'mollie_wc_gateway_bancontact');

        // Then
        $created = $this->fakeMollie()->requests('POST', 'payments');
        $this->assertCount(1, $created, 'A failed payment must not stop the shopper from paying with another method.');
        $this->assertSame('bancontact', $created[0]['body']['method'] ?? null);
    }

    /**
     * @scenario the retry is refused while the earlier payment cannot be checked
     *   Given a pending order linked to a Mollie payment
     *   And Mollie answers with an error when that payment is read
     *   When the shopper submits the pay-for-order form again
     *   Then no payment is created
     *   And one error notice asks the shopper to try again in a moment, and the form is not redirected
     *
     * @test
     * @group REQ-277
     */
    public function it_refuses_the_retry_when_the_earlier_payment_cannot_be_read(): void
    {
        // Given
        [$order, $payment] = $this->orderLinkedToAPayment('paid', 'ideal', 'mollie_wc_gateway_ideal');
        $this->fakeMollie()->failNext('GET', 'payments/' . $payment['id'], 500);

        // When
        $location = $this->submitOrderPayForm($order, 'mollie_wc_gateway_ideal');

        // Then
        $this->assertSame([], $this->paymentsCreatedAtMollie(), 'An unknown earlier payment must not be replaced.');
        $notices = array_map(static function ($notice): string {
            return is_array($notice) ? (string) $notice['notice'] : (string) $notice;
        }, wc_get_notices('error'));
        $this->assertSame(1, count(array_keys($notices, self::COULD_NOT_CHECK, true)), 'Notices: ' . implode(' | ', $notices));
        $this->assertNull($location, 'The shopper stays on the pay-for-order page.');
    }

    /**
     * @scenario an earlier payment Mollie does not know does not block the retry
     *   Given a pending order linked to a payment id that Mollie answers 404 for
     *   When the shopper submits the pay-for-order form again
     *   Then exactly one new payment is created
     *   And no error notice is shown
     *
     * @test
     * @group REQ-277
     */
    public function it_starts_a_new_payment_when_mollie_does_not_know_the_earlier_payment(): void
    {
        // Given
        $order = $this->pendingOrder('mollie_wc_gateway_ideal');
        $order->update_meta_data('_mollie_payment_id', 'tr_unknownToMollie');
        $order->update_meta_data('_mollie_payment_method', 'mollie_wc_gateway_ideal');
        $order->save();

        // When
        $location = $this->submitOrderPayForm($this->fresh($order), 'mollie_wc_gateway_ideal');

        // Then
        $this->assertCount(1, $this->paymentsCreatedAtMollie(), 'A payment Mollie does not know must not block the retry.');
        $this->assertSame([], wc_get_notices('error'));
        $this->assertStringContainsString('mollie.com/checkout', (string) $location);
    }

    /**
     * @scenario the shopper is sent back when the settled payment cannot be read a second time
     *   Given a pending order linked to a payment Mollie reports as paid, its webhook not processed
     *   And Mollie answers with an error when that payment is read again to apply it
     *   When the shopper submits the pay-for-order form again
     *   Then no payment is created and the order is left as it is
     *   And the shopper is sent to the gateway's return page for the order
     *
     * @test
     * @group REQ-277
     */
    public function it_returns_the_shopper_without_a_new_payment_when_the_settled_payment_cannot_be_read_again(): void
    {
        // Given
        [$order, $payment] = $this->orderLinkedToAPayment('paid', 'ideal', 'mollie_wc_gateway_ideal');
        $this->fakeMollie()->failNext('GET', 'payments/' . $payment['id'], 500, 'Simulated failure.', null, 1);

        // When
        $location = $this->submitOrderPayForm($order, 'mollie_wc_gateway_ideal');

        // Then
        $retried = $this->fresh($order);
        $this->assertSame([], $this->paymentsCreatedAtMollie(), "Payment {$payment['id']} took the money: no second payment.");
        $this->assertSame('pending', $retried->get_status(), 'Nothing is written while Mollie cannot be asked.');
        $this->assertSame($this->returnUrl('mollie_wc_gateway_ideal', $retried), $location);
    }

    /**
     * @return array{0: WC_Order, 1: array<string, mixed>}
     */
    private function orderLinkedToAPayment(string $status, string $mollieMethod, string $creatingGateway): array
    {
        $order = $this->pendingOrder($creatingGateway);
        $payment = $this->fakeMollie()->seedPayment([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($order)],
            'method' => $mollieMethod,
            'status' => $status,
            'metadata' => ['order_id' => $order->get_id()],
        ]);
        $order->update_meta_data('_mollie_payment_id', $payment['id']);
        $order->update_meta_data('_mollie_payment_method', $creatingGateway);
        $order->save();
        $this->assertFalse($this->fresh($order)->is_paid(), 'The order must still look unpaid to the shop.');

        return [$this->fresh($order), $payment];
    }

    private function returnUrl(string $gatewayId, WC_Order $order): string
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        $this->assertArrayHasKey($gatewayId, $gateways);

        return (string) $gateways[$gatewayId]->get_return_url($order);
    }

    /**
     * One line per payment or Mollie order the plugin asked for, so a failure reads as what was sent.
     *
     * @return array<int, string>
     */
    private function paymentsCreatedAtMollie(): array
    {
        $requests = array_merge($this->fakeMollie()->requests('POST', 'payments'), $this->fakeMollie()->requests('POST', 'orders'));

        return array_map(static function (array $request): string {
            return 'POST /' . $request['path'] . ' ' . ($request['body']['amount']['value'] ?? '?') . ' ' . ($request['body']['method'] ?? '?');
        }, $requests);
    }

    /**
     * The classic pay-for-order form, as WooCommerce's own handler reads it: it checks the nonce and
     * the order key itself, then hands the order to the gateway. A redirect is stopped with an Error,
     * because the handler turns any Exception into a notice.
     *
     * @return string|null Where the shopper was redirected, or null when the page was shown again.
     */
    private function submitOrderPayForm(WC_Order $order, string $gatewayId): ?string
    {
        global $wp;

        $_POST['woocommerce_pay'] = '1';
        $_POST['payment_method'] = $gatewayId;
        $_REQUEST['_wpnonce'] = wp_create_nonce('woocommerce-pay');
        $_GET['key'] = $order->get_order_key();
        $wp->query_vars['order-pay'] = (string) $order->get_id();
        $this->addTestFilter('wp_redirect', static function ($location): void {
            throw new \Error('Redirect to ' . $location);
        }, PHP_INT_MAX, 1);

        $buffers = ob_get_level();
        try {
            \WC_Form_Handler::pay_action();

            return null;
        } catch (\Error $redirect) {
            if (strpos($redirect->getMessage(), 'Redirect to ') !== 0) {
                throw $redirect;
            }

            return substr($redirect->getMessage(), strlen('Redirect to '));
        } finally {
            while (ob_get_level() > $buffers) {
                ob_end_clean();
            }
        }
    }
}
