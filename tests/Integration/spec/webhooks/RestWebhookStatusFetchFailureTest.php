<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\webhooks;

use Mockery;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\Common\FakeMollie\FakeMollieApi;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;
use Mollie\WooCommerceTests\Integration\Common\Traits\WebhookOrderFixtures;
use WC_Order;

/**
 * The REST webhook when the plugin cannot ask Mollie for the payment's status.
 *
 * Mollie retries a webhook only when it is not answered 200. Mollie is faked at the HTTP edge;
 * the webhook enters through the plugin's REST route.
 *
 * @group integration
 * @group Webhooks
 */
class RestWebhookStatusFetchFailureTest extends ExpressFlowTestCase
{
    use ExpressCheckoutFixtures;
    use WebhookOrderFixtures;

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpExpressCheckout();
        $this->recordWebhookHooks();
    }

    public function tearDown(): void
    {
        $this->container = null;
        $this->tearDownExpressCheckout();
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @scenario Mollie cannot be asked for the status of a paid payment
     *   Given a pending order whose Mollie payment is paid at Mollie
     *   And the order is found by its payment id, or only by the metadata of its Mollie order
     *   And Mollie answers one of the webhook's status lookups with an error (outage, rate limit) or not at all:
     *     the one that processes the order, or, for an order named by metadata, the earlier ones that find it
     *   When Mollie calls the REST webhook with the shop's secret
     *   Then the webhook stops at the failed lookup and is answered 503, so Mollie delivers it again
     *   And the order is left exactly as it was, waiting for that delivery
     *   And one webhook.failed event names the payment and the kind of failure
     *
     * @test
     * @dataProvider lookupFailures
     * @group REQ-339
     * @covers \Mollie\WooCommerce\Payment\Webhooks\RestApi::callback
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::doPaymentForOrder
     */
    public function it_asks_mollie_to_retry_when_the_payment_status_cannot_be_fetched(
        string $foundBy,
        int $mollieStatus,
        string $kind,
        int $failingLookup
    ): void {
        // Given
        [$order, $mollieId, $lookupPath] = $foundBy === 'payment id'
            ? $this->orderTrackedToPaidPayment()
            : $this->orderNamedOnlyByPaidMollieOrder();
        $before = $this->freshState($order);
        $notesBefore = $this->notes($order);
        $this->fakeMollie()->failNext('GET', $lookupPath, $mollieStatus, 'Simulated failure.', null, $failingLookup);

        // When
        $answer = $this->deliverWebhook($mollieId);

        // Then
        $this->assertCount(
            $failingLookup + 1,
            $this->fakeMollie()->requests('GET', $lookupPath),
            'The webhook asked Mollie up to the lookup that failed, and no further.'
        );
        $this->assertSame(
            503,
            $answer,
            'A 200 tells Mollie the webhook was handled; it then never retries and the paid order stays pending.'
        );
        $this->assertSame($before, $this->freshState($order), 'Nothing was learned, so the order is untouched.');
        $this->assertSame($notesBefore, $this->notes($order));
        $this->assertSame(0, $this->fired('woocommerce_payment_complete'));
        $failed = $this->loggedEvents('webhook.failed');
        $this->assertCount(1, $failed, 'One webhook.failed event says why Mollie must retry.');
        $this->assertSame($mollieId, $failed[0]['context']['mollie_id'] ?? null);
        $this->assertSame($kind, $failed[0]['context']['kind'] ?? null);
    }

    /**
     * The last value is which GET of the resource fails: 0 is the first. An order named by metadata is
     * looked up three times: for the redirectUrl, for the metadata, then to process the payment.
     *
     * @return array<string, array{0: string, 1: int, 2: string, 3: int}>
     */
    public function lookupFailures(): array
    {
        return [
            'payment id, Mollie outage (503)' => ['payment id', 503, 'outage', 0],
            'payment id, Mollie server error (500)' => ['payment id', 500, 'outage', 0],
            'payment id, rate limited (429)' => ['payment id', 429, 'rate_limit', 0],
            'payment id, no response (timeout, DNS, TLS)' => ['payment id', FakeMollieApi::NO_RESPONSE, 'outage', 0],
            'order metadata, redirectUrl lookup, Mollie outage (503)' => ['order metadata', 503, 'outage', 0],
            'order metadata, redirectUrl lookup, no response' => ['order metadata', FakeMollieApi::NO_RESPONSE, 'outage', 0],
            'order metadata, metadata lookup, Mollie server error (500)' => ['order metadata', 500, 'outage', 1],
            'order metadata, metadata lookup, rate limited (429)' => ['order metadata', 429, 'rate_limit', 1],
            'order metadata, processing lookup, Mollie outage (503)' => ['order metadata', 503, 'outage', 2],
            'order metadata, processing lookup, rate limited (429)' => ['order metadata', 429, 'rate_limit', 2],
        ];
    }

    /**
     * @scenario Mollie delivers again after a failed status lookup
     *   Given a pending order whose Mollie payment is paid at Mollie
     *   And the first status lookup fails with an outage, so the webhook was answered 503
     *   When Mollie delivers the same webhook again and the lookup answers
     *   Then the second delivery is answered 200
     *   And the order is paid, with payment completion run exactly once and one completion note
     *
     * @test
     * @group REQ-348
     * @group REQ-339
     * @covers \Mollie\WooCommerce\Payment\Webhooks\RestApi::callback
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::doPaymentForOrder
     */
    public function it_completes_the_order_once_when_mollie_redelivers_after_a_failed_lookup(): void
    {
        // Given
        [$order, $paymentId] = $this->orderTrackedToPaidPayment();
        $this->fakeMollie()->failNext('GET', 'payments/' . $paymentId, 503);

        // When
        $first = $this->deliverWebhook($paymentId);
        $second = $this->deliverWebhook($paymentId);

        // Then
        $this->assertSame([503, 200], [$first, $second], 'Mollie retries the failed delivery; the retry is handled.');
        $this->assertTrue($this->fresh($order)->is_paid());
        $this->assertSame(1, $this->fired('woocommerce_payment_complete'), 'Payment completion runs once.');
        $this->assertCount(1, $this->notesContaining($this->fresh($order), 'Order completed using'));
    }

    /**
     * @scenario Mollie does not know the payment
     *   Given a pending order tracked to a Mollie payment
     *   And Mollie answers the status lookup with 404: it holds no such payment
     *   When Mollie calls the REST webhook with the shop's secret
     *   Then the webhook is answered 200, since a retry cannot change Mollie's answer
     *   And the order is left exactly as it was
     *
     * Keep-guard: green before the fix. The fix tells 404 apart on the line where it makes every other
     * failure retryable; this pins that a fix answering 503 for every error is wrong.
     *
     * @test
     * @group REQ-339
     * @covers \Mollie\WooCommerce\Payment\Webhooks\RestApi::callback
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::doPaymentForOrder
     */
    public function it_answers_200_and_leaves_the_order_when_mollie_does_not_know_the_payment(): void
    {
        // Given
        [$order, $paymentId] = $this->orderTrackedToPaidPayment();
        $before = $this->freshState($order);
        $notesBefore = $this->notes($order);
        $this->fakeMollie()->failNext('GET', 'payments/' . $paymentId, 404);

        // When
        $answer = $this->deliverWebhook($paymentId);

        // Then
        $this->assertSame(1, $this->paymentFetches($paymentId), 'The webhook asked Mollie and was told 404.');
        $this->assertSame(200, $answer);
        $this->assertSame($before, $this->freshState($order));
        $this->assertSame($notesBefore, $this->notes($order));
        $this->assertSame(0, $this->fired('woocommerce_payment_complete'));
    }

    /**
     * A pending order linked to its paid Mollie payment, found by the payment id.
     *
     * @return array{0: WC_Order, 1: string, 2: string}
     */
    private function orderTrackedToPaidPayment(): array
    {
        [$order, $payment] = $this->orderWithPayment('paid');

        return [$order, (string) $payment['id'], 'payments/' . $payment['id']];
    }

    /**
     * A pending order no Mollie id is linked to yet, named only by its paid Mollie order's metadata and
     * answered without a redirectUrl, as Mollie does for an Apple Pay token order charged at creation.
     *
     * @return array{0: WC_Order, 1: string, 2: string}
     */
    private function orderNamedOnlyByPaidMollieOrder(): array
    {
        $this->boot();
        $order = $this->pendingOrder('mollie_wc_gateway_creditcard');
        $mollieOrder = $this->fakeMollie()->seedOrder([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($order)],
            'method' => 'creditcard',
            'status' => 'paid',
            'paymentStatus' => 'paid',
            'orderNumber' => (string) $order->get_order_number(),
            'metadata' => ['order_id' => $order->get_id()],
            'redirectUrl' => null,
        ]);
        $this->logger()->reset();
        $this->hooksFired = [];

        return [$this->fresh($order), (string) $mollieOrder['id'], 'orders/' . $mollieOrder['id']];
    }
}
