<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Payment;

use Mockery;
use Mollie\WooCommerce\Payment\MollieObject;
use Mollie\WooCommerce\Payment\PaymentModule;
use Mollie\WooCommerce\PaymentMethods\InstructionStrategies\OrderInstructionsManager;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;
use Mollie\WooCommerceTests\Integration\Common\Traits\WebhookOrderFixtures;
use ReflectionFunction;
use ReflectionProperty;
use WC_Order;

/**
 * The order-received page a shopper sees after a paid retry of a failed order, before the webhook.
 *
 * @group integration
 * @group ReturnPage
 */
class PaidRetryThankYouPageTest extends ExpressFlowTestCase
{
    use ExpressCheckoutFixtures;
    use WebhookOrderFixtures;

    private const GATEWAY = 'mollie_wc_gateway_creditcard';

    private const CARD_DETAILS = ['cardHolder' => 'Card Holder', 'cardNumber' => '0000'];

    private const DECLINED = 'Unfortunately your order cannot be processed as the originating bank/merchant has declined your transaction.';

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpExpressCheckout();
        $this->resetInstructionState();
    }

    public function tearDown(): void
    {
        $this->resetInstructionState();
        $this->container = null;
        $this->tearDownExpressCheckout();
        Mockery::close();

        parent::tearDown();
    }

    /**
     * Scenario: a shopper retries a failed card order, pays, and is back before the webhook
     *   Given a card order whose first payment failed, so the order is failed
     *   And a second card payment for the same order that Mollie reports as paid
     *   And the webhook of the second payment has not arrived yet
     *   When the shopper returns from Mollie and the order-received page renders
     *   Then the page says the payment was completed
     *   And the page does not tell the shopper their transaction was declined
     *
     * @test
     * @group REQ-320
     */
    public function it_does_not_show_the_declined_notice_when_the_retry_is_paid_before_the_webhook(): void
    {
        // Given
        $order = $this->failedOrderRetriedWithPaidPayment();

        // When
        $redirectUrl = $this->returnFromMollie($order);
        $page = $this->renderOrderReceivedPage($this->fresh($order));

        // Then
        $this->assertSame(
            WC()->payment_gateways()->payment_gateways()[self::GATEWAY]->get_return_url($this->fresh($order)),
            $redirectUrl,
            'The shopper of a paid retry lands on the order-received page.'
        );
        $this->assertStringContainsString('Payment completed by', $page, 'Mollie says the retry is paid.');
        $this->assertStringNotContainsString(
            self::DECLINED,
            $page,
            'A page that says the payment was completed must not also say it was declined.'
        );
    }

    /**
     * Scenario: the paid webhook arrives after the return already settled the order
     *   Given a failed card order whose paid retry was settled when the shopper returned
     *   When Mollie's webhook for that paid payment arrives
     *   Then the order stays processing
     *   And the order carries exactly one "Order completed using" note
     *
     * @test
     * @group REQ-320
     */
    public function it_leaves_the_order_unchanged_when_the_paid_webhook_arrives_after_the_return(): void
    {
        // Given
        $order = $this->failedOrderRetriedWith('paid', self::CARD_DETAILS);
        $this->returnFromMollie($order);
        $this->assertSame('processing', $this->fresh($order)->get_status(), 'Precondition: the return settled the order.');

        // When
        $this->resetInstructionState();
        $this->assertSame(200, $this->deliverWebhook($this->fresh($order)->get_transaction_id()));

        // Then
        $this->assertSame('processing', $this->fresh($order)->get_status());
        $this->assertCount(1, $this->notesContaining($order, 'Order completed using'), 'The order is completed once, not again by the webhook.');
    }

    /**
     * Scenario: a failed order whose retry is not paid is left alone on return
     *   Given a failed card order whose retry Mollie reports as <status>
     *   When the shopper returns from Mollie
     *   Then the order is still failed and has no new note
     *   And the shopper is redirected where they are today
     *
     * @test
     * @dataProvider unpaidRetryStatuses
     * @group REQ-320
     */
    public function it_leaves_a_failed_order_unchanged_on_return_when_the_retry_is_not_paid(string $status, string $destination): void
    {
        // Given
        $order = $this->failedOrderRetriedWith($status);
        $notesBefore = count(wc_get_order_notes(['order_id' => $order->get_id()]));

        // When
        $redirectUrl = $this->returnFromMollie($order);

        // Then
        $after = $this->fresh($order);
        $this->assertSame('failed', $after->get_status());
        $this->assertCount($notesBefore, wc_get_order_notes(['order_id' => $order->get_id()]), 'No note is written for a retry that is not paid.');
        $expected = $destination === 'order-pay'
            ? $after->get_checkout_payment_url(false)
            : WC()->payment_gateways()->payment_gateways()[self::GATEWAY]->get_return_url($after);
        $this->assertSame($expected, $redirectUrl);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function unpaidRetryStatuses(): array
    {
        return [
            'failed' => ['failed', 'order-pay'],
            'canceled' => ['canceled', 'order-pay'],
            'expired' => ['expired', 'order-pay'],
            'open' => ['open', 'order-received'],
        ];
    }

    /**
     * Scenario: a first checkout's return keeps waiting for the webhook
     *   Given a pending card order whose only payment Mollie reports as paid
     *   When the return step settles paid returns
     *   Then the order is still pending
     *   And Mollie was not asked for the payment
     *
     * @test
     * @group REQ-320
     */
    public function it_does_not_ask_mollie_on_return_when_the_order_is_pending(): void
    {
        // Given
        $this->boot();
        $order = $this->pendingOrder(self::GATEWAY);
        $payment = $this->seedCardPayment($order, 'paid', self::CARD_DETAILS);
        $order->update_meta_data('_mollie_payment_id', $payment['id']);
        $order->update_meta_data('_mollie_payment_mode', 'live');
        $order->set_transaction_id($payment['id']);
        $order->save();
        $fetchesBefore = count($this->fakeMollie()->requests('GET', 'payments'));

        // When
        $this->paymentModule()->settlePaidReturn($this->fresh($order));

        // Then
        $this->assertSame('pending', $this->fresh($order)->get_status());
        $this->assertCount($fetchesBefore, $this->fakeMollie()->requests('GET', 'payments'), 'A pending order costs no Mollie call on return.');
    }

    /**
     * Scenario: Mollie cannot be asked on return
     *   Given a failed card order whose paid retry Mollie cannot be asked about (it answers 500)
     *   When the shopper returns from Mollie
     *   Then the return goes on without an error
     *   And the order is still failed with no new note
     *   And the shopper is redirected as today, to the order-received page
     *
     * @test
     * @group REQ-320
     */
    public function it_redirects_as_today_when_mollie_cannot_be_asked_on_return(): void
    {
        // Given
        $order = $this->failedOrderRetriedWith('paid', self::CARD_DETAILS);
        $notesBefore = count(wc_get_order_notes(['order_id' => $order->get_id()]));
        $this->fakeMollie()->failNext('GET', 'payments', 500);

        // When
        $redirectUrl = $this->returnFromMollie($order);

        // Then
        $after = $this->fresh($order);
        $this->assertSame('failed', $after->get_status());
        $this->assertCount($notesBefore, wc_get_order_notes(['order_id' => $order->get_id()]));
        $this->assertSame(
            WC()->payment_gateways()->payment_gateways()[self::GATEWAY]->get_return_url($after),
            $redirectUrl
        );
    }

    /**
     * The state the reporter describes: attempt 1 failed (its webhook failed the order), attempt 2
     * created from the order-pay page and paid at Mollie, its webhook still on the way.
     */
    private function failedOrderRetriedWithPaidPayment(): WC_Order
    {
        return $this->failedOrderRetriedWith('paid', self::CARD_DETAILS);
    }

    /**
     * Attempt 1 failed (its webhook failed the order); attempt 2, created from the order-pay page,
     * is in $status at Mollie and its webhook has not arrived.
     *
     * @param array<string, string> $details
     */
    private function failedOrderRetriedWith(string $status, array $details = []): WC_Order
    {
        $this->boot();
        $order = $this->pendingOrder(self::GATEWAY);

        $first = $this->seedCardPayment($order, 'failed');
        $order->update_meta_data('_mollie_payment_id', $first['id']);
        $order->update_meta_data('_mollie_payment_mode', 'live');
        $order->set_transaction_id($first['id']);
        $order->save();
        $this->assertSame(200, $this->deliverWebhook($first['id']));
        $this->assertSame('failed', $this->fresh($order)->get_status(), 'Precondition: the first attempt failed the order.');

        $second = $this->seedCardPayment($order, $status, $details);
        $order = $this->fresh($order);
        $order->update_meta_data('_mollie_payment_id', $second['id']);
        $order->set_transaction_id($second['id']);
        $order->save();
        $this->resetInstructionState();

        return $this->fresh($order);
    }

    /**
     * @param array<string, string> $details
     * @return array<string, mixed>
     */
    private function seedCardPayment(WC_Order $order, string $status, array $details = []): array
    {
        $fields = [
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($order)],
            'method' => 'creditcard',
            'status' => $status,
            'redirectUrl' => add_query_arg(['order_id' => $order->get_id(), 'key' => $order->get_order_key()], home_url('/')),
            'metadata' => ['order_id' => $order->get_id()],
        ];
        if ($details !== []) {
            $fields['details'] = $details;
        }

        return $this->fakeMollie()->seedPayment($fields);
    }

    /**
     * What PaymentModule::onMollieReturn() does once it has resolved the order (that resolution
     * reads INPUT_GET, which is empty under CLI): settle a paid return, then ask the handler where to go.
     */
    private function returnFromMollie(WC_Order $order): string
    {
        $order = $this->paymentModule()->settlePaidReturn($order);

        return $this->returnRedirectUrlFor($order);
    }

    /**
     * The PaymentModule instance the boot ran: the one bound to the mollie return listener.
     */
    private function paymentModule(): PaymentModule
    {
        $this->boot();
        foreach ($GLOBALS['wp_filter']['woocommerce_api_mollie_return']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                if ($callback['function'] instanceof \Closure) {
                    $bound = (new ReflectionFunction($callback['function']))->getClosureThis();
                    if ($bound instanceof PaymentModule) {
                        return $bound;
                    }
                }
            }
        }
        $this->fail('No booted PaymentModule is listening on woocommerce_api_mollie_return.');
    }

    /**
     * @return array<int, object>
     */
    private function notesContaining(WC_Order $order, string $text): array
    {
        return array_values(array_filter(
            wc_get_order_notes(['order_id' => $order->get_id()]),
            static function ($note) use ($text): bool {
                return strpos($note->content, $text) !== false;
            }
        ));
    }

    /**
     * Where PaymentModule::onMollieReturn() sends the shopper; it takes the handler from the same place.
     */
    private function returnRedirectUrlFor(WC_Order $order): string
    {
        $helpers = $this->boot()->get('__deprecated.gateway_helpers');

        return $helpers[self::GATEWAY]->getReturnRedirectUrlForOrder($order);
    }

    /**
     * WooCommerce's own order-received template, with the gateway thank-you actions the plugin registers.
     */
    private function renderOrderReceivedPage(WC_Order $order): string
    {
        remove_all_actions('woocommerce_thankyou_' . self::GATEWAY);
        do_action('woocommerce_after_register_post_type');

        ob_start();
        wc_get_template('checkout/thankyou.php', ['order' => $order]);

        return (string) ob_get_clean();
    }

    /**
     * Instructions render once per request (two static flags) and fetched payments are cached statically.
     */
    private function resetInstructionState(): void
    {
        foreach (['alreadyDisplayedAdminInstructions', 'alreadyDisplayedCustomerInstructions'] as $property) {
            $flag = new ReflectionProperty(OrderInstructionsManager::class, $property);
            $flag->setAccessible(true);
            $flag->setValue(null, false);
        }
        $cache = new ReflectionProperty(MollieObject::class, 'paymentObjectCache');
        $cache->setAccessible(true);
        $cache->setValue(null, []);
    }
}
