<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\webhooks;

use Mockery;
use Mollie\WooCommerce\Payment\MollieOrderService;
use Mollie\WooCommerce\Payment\OrderLock;
use Mollie\WooCommerce\SDK\HttpResponse;
use Mollie\WooCommerceTests\Integration\Common\Doubles\CanaryData;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\Common\FakeMollie\FakeMollieApi;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;
use Mollie\WooCommerceTests\Integration\Common\Traits\WebhookOrderFixtures;
use WC_Order;
use wpdb;

/**
 * @group integration
 * @group Webhooks
 * @group WebhookConcurrentDeliveries
 */
class WebhookConcurrentDeliveriesTest extends ExpressFlowTestCase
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
        unset($_GET['mollie_webhook_secret'], $_GET['order_id'], $_GET['key']);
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
     * Given a pending order and a payment in the given status
     * When Mollie calls the webhook once
     * Then status, notes, meta keys and hooks are the pinned ones
     *
     * @test
     * @dataProvider singleDeliveries
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::doPaymentForOrder
     *
     * @param array<int, string> $notes
     * @param array<int, string> $metaKeys
     * @param array<int, string> $hooks
     */
    public function it_writes_the_same_status_notes_meta_and_hooks_for_a_single_webhook(
        string $paymentStatus,
        string $status,
        array $notes,
        array $metaKeys,
        array $hooks
    ): void {
        [$order, $payment] = $this->orderWithPayment($paymentStatus);
        $before = $this->freshState($order);
        $notesBefore = $this->noteIds($order);

        $this->assertSame(200, $this->deliverWebhook($payment['id']));

        $after = $this->freshState($order);
        $this->assertSame($status, $after['status']);
        $this->assertSame($notes, $this->notesAddedSince($order, $notesBefore, $payment['id']));
        $this->assertSame($metaKeys, $this->metaKeysChanged($before['meta'], $after['meta']));
        $this->assertSame($hooks, $this->hooksFired);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<int, string>, 3: array<int, string>, 4: array<int, string>}>
     */
    public function singleDeliveries(): array
    {
        return [
            'paid' => [
                'paid',
                'processing',
                ['Payment complete.', 'Order completed using Mollie - Paypal payment ({payment}).'],
                ['_mollie_paid_and_processed'],
                [
                    'before_webhook_payment_action',
                    'woocommerce_order_status_changed:pending>processing',
                    'woocommerce_payment_complete',
                    'after_webhook_action',
                ],
            ],
            'failed' => [
                'failed',
                'failed',
                ['Mollie - Paypal payment failed via Mollie ({payment}) Order status changed from Pending payment to Failed.'],
                [],
                [
                    'before_webhook_payment_action',
                    'woocommerce_order_status_changed:pending>failed',
                    'after_webhook_action',
                ],
            ],
            'canceled' => [
                'canceled',
                'pending',
                ['Mollie - Paypal payment ({payment}) cancelled .'],
                ['_mollie_cancelled_payment_id'],
                ['before_webhook_payment_action', 'after_webhook_action'],
            ],
            // cancelOrderAtMollie() reads only _mollie_order_id.
            'expired' => [
                'expired',
                'cancelled',
                [
                    'Order contains Mollie payment method, but not a valid Mollie Order ID. Canceling order failed.',
                    'Order status changed from Pending payment to Cancelled.',
                    'Mollie - Paypal payment expired ({payment}).',
                ],
                [],
                [
                    'before_webhook_payment_action',
                    'woocommerce_order_status_changed:pending>cancelled',
                    'after_webhook_action',
                ],
            ],
            'pending' => [
                'pending',
                'pending',
                ['Mollie - Paypal payment pending ({payment}).'],
                [],
                ['before_webhook_payment_action', 'after_webhook_action'],
            ],
        ];
    }

    /**
     * Given an order loaded before another request paid it
     * When doPaymentForOrder() runs with that order
     * Then the payment is completed once
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::doPaymentForOrder
     */
    public function it_does_not_complete_a_payment_twice_for_an_order_loaded_before_another_request_paid_it(): void
    {
        [$order, $payment] = $this->orderWithPayment('paid');
        $stale = wc_get_order($order->get_id());
        $this->assertInstanceOf(WC_Order::class, $stale);

        $this->assertSame(200, $this->deliverWebhook($payment['id']));
        $this->assertTrue($this->fresh($order)->is_paid());
        $this->assertSame('pending', $stale->get_status(), 'The scenario needs an order loaded before the payment was processed.');

        $this->container->get(MollieOrderService::class)->doPaymentForOrder($stale);

        $this->assertCount(1, $this->notesContaining($order, 'Order completed using'));
        $this->assertSame(1, $this->fired('woocommerce_payment_complete'));
        $this->assertSame(1, $this->fired('before_webhook_payment_action'));
        $this->assertSame(1, $this->fired('after_webhook_action'));
    }

    /**
     * Given the order lock is held elsewhere
     * When Mollie calls the webhook
     * Then the payment was fetched before the 503
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::doPaymentForOrder
     */
    public function it_fetches_the_payment_from_mollie_before_waiting_for_the_order_lock(): void
    {
        [$order, $payment] = $this->orderWithPayment('paid');
        $fetchesBefore = $this->paymentFetches($payment['id']);

        $holder = $this->holdTheLock((string) $order->get_id());
        try {
            $status = $this->deliverWebhook($payment['id']);
        } finally {
            $this->releaseTheLock($holder, (string) $order->get_id());
        }

        $this->assertSame(503, $status);
        $this->assertGreaterThan($fetchesBefore, $this->paymentFetches($payment['id']));
    }

    /**
     * Given the order lock is held elsewhere
     * When Mollie calls the REST webhook, then retries after the release
     * Then 503 with the order untouched, then 200 and paid
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\Webhooks\RestApi::callback
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::doPaymentForOrder
     */
    public function it_answers_503_on_the_rest_webhook_and_writes_nothing_while_the_order_lock_is_held(): void
    {
        [$order, $payment] = $this->orderWithPayment('paid');
        $before = $this->freshState($order);
        $notesBefore = $this->notes($order);

        $holder = $this->holdTheLock((string) $order->get_id());
        try {
            $status = $this->deliverWebhook($payment['id']);
        } finally {
            $this->releaseTheLock($holder, (string) $order->get_id());
        }

        $this->assertSame(503, $status);
        $this->assertSame($before, $this->freshState($order));
        $this->assertSame($notesBefore, $this->notes($order));
        $this->assertSame(0, $this->fired('woocommerce_payment_complete'));

        $this->assertSame(200, $this->deliverWebhook($payment['id']));
        $this->assertTrue($this->fresh($order)->is_paid());
    }

    /**
     * Given a database that offers no user locks (GET_LOCK answers NULL: a proxy or a db.php drop-in)
     * When Mollie calls the REST webhook for a paid payment
     * Then 200 and paid, as before the lock existed, and order.lock_unavailable is logged
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\OrderLock::withLock
     * @covers \Mollie\WooCommerce\Payment\Webhooks\RestApi::callback
     */
    public function it_pays_the_order_unlocked_and_warns_when_the_database_offers_no_user_locks(): void
    {
        [$order, $payment] = $this->orderWithPayment('paid');
        $noUserLocks = static function (string $query): string {
            return stripos($query, 'SELECT GET_LOCK(') === 0 ? 'SELECT NULL' : $query;
        };

        add_filter('query', $noUserLocks);
        try {
            $status = $this->deliverWebhook($payment['id']);
        } finally {
            remove_filter('query', $noUserLocks);
        }

        $this->assertSame(200, $status, 'A database without user locks must not turn every webhook into a 503.');
        $this->assertTrue($this->fresh($order)->is_paid());
        $this->assertSame(1, $this->fired('woocommerce_payment_complete'));
        $this->assertNotSame([], $this->loggedEvents('order.lock_unavailable'));
        $this->assertSame([], $this->loggedEvents('order.lock_timeout'));
    }

    /**
     * Given the order lock is held elsewhere
     * When Mollie calls the WC-API webhook
     * Then 503 with the order untouched
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::onWebhookAction
     */
    public function it_answers_503_on_the_wc_api_webhook_and_writes_nothing_while_the_order_lock_is_held(): void
    {
        [$order, $payment] = $this->orderWithPayment('paid');
        $before = $this->freshState($order);
        $notesBefore = $this->notes($order);
        $_GET['mollie_webhook_secret'] = CanaryData::WEBHOOK_SECRET;
        $_GET['order_id'] = (string) $order->get_id();
        $_GET['key'] = $order->get_order_key();
        $httpResponse = Mockery::spy(HttpResponse::class);
        $service = $this->legacyWebhookService($payment['id'], $httpResponse);

        $holder = $this->holdTheLock((string) $order->get_id());
        try {
            $service->onWebhookAction();
        } finally {
            $this->releaseTheLock($holder, (string) $order->get_id());
        }

        $httpResponse->shouldHaveReceived('setHttpResponseCode')->with(503)->once();
        $this->assertSame($before, $this->freshState($order));
        $this->assertSame($notesBefore, $this->notes($order));
        $this->assertSame(0, $this->fired('woocommerce_payment_complete'));
        $this->assertSame([], $this->loggedEvents('webhook.failed'), 'A busy lock is logged by the lock.');
    }

    /**
     * Given a pending order past its gateway's expiry setting, whose payment is paid at Mollie
     * And the order lock is held elsewhere, as by the webhook that is paying it
     * When the cancel-unpaid action runs
     * Then the order is not cancelled: the next run looks at it again
     *
     * @test
     */
    public function it_does_not_cancel_an_unpaid_order_while_the_order_lock_is_held(): void
    {
        $order = $this->orderPastItsExpirySetting();

        $holder = $this->holdTheLock((string) $order->get_id());
        try {
            do_action(self::CANCEL_UNPAID_ACTION);
        } finally {
            $this->releaseTheLock($holder, (string) $order->get_id());
        }

        $this->assertSame('pending', $this->fresh($order)->get_status());
        $this->assertSame([], $this->notesContaining($order, 'Unpaid order cancelled'));
        $this->assertSame([], $this->loggedEvents('order.unpaid.kept'), 'A busy lock is logged by the lock.');
    }

    /**
     * Given the same order with its lock free
     * When the cancel-unpaid action runs
     * Then the order is paid, as before the lock existed
     *
     * @test
     */
    public function it_pays_an_unpaid_order_past_its_expiry_setting_when_mollie_says_paid(): void
    {
        $order = $this->orderPastItsExpirySetting();

        do_action(self::CANCEL_UNPAID_ACTION);

        $this->assertTrue($this->fresh($order)->is_paid());
    }

    /**
     * Given a pending Orders API order past its gateway's expiry setting, still unpaid at Mollie
     * When the cancel-unpaid action runs
     * Then the order is cancelled in WooCommerce and the Mollie order is cancelled at Mollie
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\PaymentModule::cancelOrderOnExpiryDate
     * @covers \Mollie\WooCommerce\Payment\PaymentModule::cancelOrderAtMollie
     */
    public function it_cancels_an_unpaid_order_past_its_expiry_setting_also_at_mollie(): void
    {
        $this->cancelUnpaidWasScheduled = as_next_scheduled_action(self::CANCEL_UNPAID_ACTION) !== false;
        $this->container = $this->bootExpressOwning(['init', self::CANCEL_UNPAID_ACTION]);
        $order = $this->pendingOrder('mollie_wc_gateway_ideal');
        $mollieOrder = $this->fakeMollie()->seedOrder([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($order)],
            'method' => 'ideal',
            'status' => 'created',
            'paymentStatus' => 'open',
            'orderNumber' => (string) $order->get_id(),
            'metadata' => ['order_id' => $order->get_id()],
        ]);
        $order->set_transaction_id($mollieOrder['id']);
        $order->update_meta_data('_mollie_order_id', $mollieOrder['id']);
        $order->update_meta_data('_mollie_payment_id', $mollieOrder['paymentId']);
        $order->save();
        $this->setGatewaySettingsForTest('ideal', ['activate_expiry_days_setting' => 'yes', 'order_dueDate' => '10']);
        $this->lastModifiedAt($order, time() - 3600);
        do_action('init');

        do_action(self::CANCEL_UNPAID_ACTION);

        $this->assertSame('cancelled', $this->fresh($order)->get_status());
        $this->assertCount(1, $this->fakeMollie()->requests('DELETE', 'orders/' . $mollieOrder['id']));
        $this->assertNotSame([], $this->notesContaining($order, 'Order also cancelled at Mollie.'));
    }

    /**
     * Given the order lock is held elsewhere
     * When checkPaymentForUnpaidOrder() runs
     * Then it returns true with the order untouched
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::checkPaymentForUnpaidOrder
     */
    public function it_leaves_the_order_alone_for_other_callers_while_the_order_lock_is_held(): void
    {
        [$order] = $this->orderWithPayment('paid');
        $before = $this->freshState($order);
        $notesBefore = $this->notes($order);

        $holder = $this->holdTheLock((string) $order->get_id());
        try {
            $result = $this->container->get(MollieOrderService::class)->checkPaymentForUnpaidOrder($this->fresh($order));
        } finally {
            $this->releaseTheLock($holder, (string) $order->get_id());
        }

        $this->assertTrue($result);
        $this->assertSame($before, $this->freshState($order));
        $this->assertSame($notesBefore, $this->notes($order));
        $this->assertSame([], $this->loggedEvents('order.unpaid.kept'), 'A busy lock is logged by the lock.');
    }

    /**
     * @scenario The WC-API webhook cannot ask Mollie for the payment's status
     *   Given a pending order whose Mollie payment is paid at Mollie
     *   And the order is linked to the payment, or not linked yet (the webhook's fallback finds it by the order id it carries)
     *   And Mollie answers the status lookup with an error (outage, rate limit) or not at all
     *   When Mollie calls the WC-API webhook with the shop's secret and the order key
     *   Then the webhook is answered 503, so Mollie delivers it again
     *   And the order is left exactly as it was
     *   And one webhook.failed event names the payment and the kind of failure
     *
     * @test
     * @dataProvider lookupFailures
     * @group REQ-340
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::onWebhookAction
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::onWebhookActionFallback
     */
    public function it_answers_503_on_the_wc_api_webhook_when_the_status_lookup_fails(
        string $linked,
        int $mollieStatus,
        string $kind
    ): void
    {
        // Given
        [$order, $mollieId, $lookupPath] = $linked === 'linked payment'
            ? $this->wcApiOrderLinkedToPaidPayment()
            : $this->wcApiOrderNotLinkedToPaidMollieOrder();
        $before = $this->freshState($order);
        $notesBefore = $this->notes($order);
        $_GET['mollie_webhook_secret'] = CanaryData::WEBHOOK_SECRET;
        $_GET['order_id'] = (string) $order->get_id();
        $_GET['key'] = $order->get_order_key();
        $httpResponse = $this->recordedHttpResponse();
        $service = $this->legacyWebhookService($mollieId, $httpResponse);
        $this->fakeMollie()->failNext('GET', $lookupPath, $mollieStatus);

        // When
        $service->onWebhookAction();

        // Then
        $this->assertCount(1, $this->fakeMollie()->requests('GET', $lookupPath), 'The webhook asked Mollie once and got no status.');
        $this->assertSame([503], $httpResponse->codes, 'Mollie retries a webhook answered with anything but 200.');
        $this->assertSame($before, $this->freshState($order));
        $this->assertSame($notesBefore, $this->notes($order));
        $this->assertSame(0, $this->fired('woocommerce_payment_complete'));
        $failed = $this->loggedEvents('webhook.failed');
        $this->assertCount(1, $failed, 'One webhook.failed event says why Mollie must retry.');
        $this->assertSame($mollieId, $failed[0]['context']['mollie_id'] ?? null);
        $this->assertSame($kind, $failed[0]['context']['kind'] ?? null);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public function lookupFailures(): array
    {
        return [
            'linked payment, Mollie outage (503)' => ['linked payment', 503, 'outage'],
            'linked payment, rate limited (429)' => ['linked payment', 429, 'rate_limit'],
            'linked payment, no response (timeout, DNS, TLS)' => ['linked payment', FakeMollieApi::NO_RESPONSE, 'outage'],
            'not linked, Mollie outage (503)' => ['not linked', 503, 'outage'],
        ];
    }

    /**
     * @return array{0: WC_Order, 1: string, 2: string}
     */
    private function wcApiOrderLinkedToPaidPayment(): array
    {
        [$order, $payment] = $this->orderWithPayment('paid');

        return [$order, (string) $payment['id'], 'payments/' . $payment['id']];
    }

    /**
     * A pending order no Mollie id is linked to, with a paid Mollie order (ord_ ids are never matched
     * as express payments, so the webhook goes straight to its fallback).
     *
     * @return array{0: WC_Order, 1: string, 2: string}
     */
    private function wcApiOrderNotLinkedToPaidMollieOrder(): array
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
        ]);
        $this->hooksFired = [];

        return [$this->fresh($order), (string) $mollieOrder['id'], 'orders/' . $mollieOrder['id']];
    }

    /**
     * @scenario An unpaid-order check cannot ask Mollie for the payment's status
     *   Given a pending checkout order past its hold-stock time or expiry setting, whose payment is paid at Mollie
     *   And Mollie answers the status lookup with an outage
     *   When the plugin's due-date sweep, or WooCommerce's hold-stock cleanup, checks the order
     *   Then the order is not cancelled: it stays pending with no cancellation note
     *   And nothing is cancelled at Mollie; the next run looks at the order again
     *   And one order.unpaid.kept event names the order and the kind of failure
     *
     * @test
     * @dataProvider unpaidOrderChecks
     * @group REQ-124
     * @group REQ-380
     * @covers \Mollie\WooCommerce\Payment\PaymentModule::cancelOrderOnExpiryDate
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::checkPaymentForUnpaidOrder
     */
    public function it_does_not_cancel_an_unpaid_order_when_the_status_lookup_fails(string $checkedBy): void
    {
        // Given
        $order = $checkedBy === 'due-date sweep' ? $this->orderPastItsExpirySetting() : $this->orderWithPayment('paid')[0];
        $order->set_created_via('checkout');
        $order->save();
        $paymentId = (string) $order->get_meta('_mollie_payment_id');
        $this->fakeMollie()->failNext('GET', 'payments/' . $paymentId, 503);

        // When
        $cancelled = null;
        if ($checkedBy === 'due-date sweep') {
            do_action(self::CANCEL_UNPAID_ACTION);
        } else {
            $cancelled = (bool) apply_filters('woocommerce_cancel_unpaid_order', true, $this->fresh($order));
        }

        // Then
        $this->assertSame(1, $this->paymentFetches($paymentId), 'The check asked Mollie once and got no status.');
        $this->assertNotTrue($cancelled, 'WooCommerce is told not to cancel an order whose payment is unknown.');
        $this->assertSame('pending', $this->fresh($order)->get_status());
        $this->assertSame([], $this->notesContaining($order, 'Unpaid order cancelled'));
        $this->assertSame([], $this->fakeMollie()->requests('DELETE'), 'Nothing is cancelled at Mollie.');
        $kept = $this->loggedEvents('order.unpaid.kept');
        $this->assertCount(1, $kept, 'One order.unpaid.kept event says why the order was not cancelled.');
        $this->assertSame($order->get_id(), $kept[0]['context']['order'] ?? null);
        $this->assertSame('outage', $kept[0]['context']['kind'] ?? null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function unpaidOrderChecks(): array
    {
        return [
            'the plugin\'s due-date sweep' => ['due-date sweep'],
            'WooCommerce\'s hold-stock cleanup' => ['hold-stock filter'],
        ];
    }

    /**
     * Given the order lock is held elsewhere
     * When both webhooks are called unauthenticated
     * Then 401, no Mollie call, no lock wait
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\Webhooks\RestApi::registerRoutes
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService::onWebhookAction
     */
    public function it_rejects_an_unauthenticated_webhook_before_any_lock_or_mollie_call_on_both_routes(): void
    {
        [$order, $payment] = $this->orderWithPayment('paid');
        $before = $this->freshState($order);
        $requestsBefore = count($this->fakeMollie()->requests('GET', 'payments'));
        $_GET['order_id'] = (string) $order->get_id();
        $_GET['key'] = 'wc_order_not_the_key';
        $httpResponse = Mockery::spy(HttpResponse::class);
        $service = $this->legacyWebhookService($payment['id'], $httpResponse);

        $holder = $this->holdTheLock((string) $order->get_id());
        try {
            $restStatus = $this->deliverWebhook('tr_unknownToTheShop', false);
            $service->onWebhookAction();
        } finally {
            $this->releaseTheLock($holder, (string) $order->get_id());
        }

        $this->assertSame(401, $restStatus);
        $httpResponse->shouldHaveReceived('setHttpResponseCode')->with(401)->once();
        $httpResponse->shouldNotHaveReceived('setHttpResponseCode', [503]);
        $this->assertSame($requestsBefore, count($this->fakeMollie()->requests('GET', 'payments')));
        $this->assertSame([], $this->loggedEvents('order.lock_timeout'));
        $this->assertSame($before, $this->freshState($order));
    }

    /**
     * Given an order whose payment was created before the webhook secret existed
     * When Mollie calls the REST webhook with that payment id and no secret
     * Then 200 and the order is paid, so in-flight payments survive the upgrade
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\Webhooks\RestApi::registerRoutes
     * @covers \Mollie\WooCommerce\Payment\Webhooks\RestApi::callback
     */
    public function it_pays_an_order_from_a_secretless_rest_webhook_for_a_payment_it_tracks(): void
    {
        [$order, $payment] = $this->orderWithPayment('paid');

        $this->assertSame(200, $this->deliverWebhook($payment['id'], false));
        $this->assertTrue($this->fresh($order)->is_paid());
        $this->assertSame(1, $this->fired('woocommerce_payment_complete'));
    }

    /**
     * A pending PayPal order the cancel-unpaid action selects, whose payment is paid at Mollie.
     */
    private function orderPastItsExpirySetting(): WC_Order
    {
        // The plugin attaches its listener to the action on init, so this boot owns both.
        $this->cancelUnpaidWasScheduled = as_next_scheduled_action(self::CANCEL_UNPAID_ACTION) !== false;
        $this->container = $this->bootExpressOwning(['init', self::CANCEL_UNPAID_ACTION]);
        [$order] = $this->orderWithPayment('paid');
        $this->setGatewaySettingsForTest('paypal', ['activate_expiry_days_setting' => 'yes', 'order_dueDate' => '10']);
        $this->lastModifiedAt($order, time() - 3600);
        do_action('init');
        $this->assertNotFalse(
            has_action(self::CANCEL_UNPAID_ACTION),
            'Nothing listens on the cancel-unpaid action, so the scenario proves nothing.'
        );

        return $order;
    }

    /**
     * The codes the legacy webhook answered with, in order.
     *
     * @return HttpResponse&object{codes: list<int>}
     */
    private function recordedHttpResponse(): HttpResponse
    {
        return new class extends HttpResponse {
            /** @var list<int> */
            public array $codes = [];

            public function setHttpResponseCode($statusCode): void
            {
                $this->codes[] = (int) $statusCode;
            }
        };
    }

    private function holdTheLock(string $orderKey): wpdb
    {
        $holder = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $taken = $holder->get_var($holder->prepare('SELECT GET_LOCK(%s, 0)', OrderLock::lockName($orderKey)));
        $this->assertSame('1', (string) $taken, 'The test could not take the lock it needs to hold.');

        return $holder;
    }

    private function releaseTheLock(wpdb $holder, string $orderKey): void
    {
        $holder->get_var($holder->prepare('SELECT RELEASE_LOCK(%s)', OrderLock::lockName($orderKey)));
        $holder->close();
    }
}
