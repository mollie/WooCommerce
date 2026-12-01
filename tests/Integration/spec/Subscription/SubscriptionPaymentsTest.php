<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Subscription;

use Mockery;
use Mollie\WooCommerce\Payment\OrderLock;
use Mollie\WooCommerce\SDK\IdempotencyKey;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;
use Mollie\WooCommerceTests\Integration\Common\Traits\WebhookOrderFixtures;
use WC_Order;
use WC_Subscription;
use wpdb;

/**
 * A subscription paid with Mollie: the first payment at the checkout, which leaves a mandate, and
 * the renewals WooCommerce Subscriptions asks for later, charged on that mandate without the shopper.
 *
 * The e2e suite covers both in tests/qa/tests/07-subscription; tests/Integration/e2e-equivalence.md
 * has the list. Needs WooCommerce Subscriptions on the test site.
 *
 * @group integration
 * @group Subscription
 */
class SubscriptionPaymentsTest extends ExpressFlowTestCase
{
    use ExpressCheckoutFixtures;
    use WebhookOrderFixtures;

    private const METHODS = ['ideal', 'bancontact', 'eps', 'kbc', 'belfius', 'creditcard', 'directdebit'];

    public function setUp(): void
    {
        parent::setUp();
        if (!class_exists(\WC_Subscriptions::class)) {
            $this->markTestSkipped('WooCommerce Subscriptions is not active.');
        }

        $this->setUpExpressCheckout();
        $this->recordWebhookHooks();
        $this->fakeMollie()->setMethods(self::METHODS);
    }

    public function tearDown(): void
    {
        $this->container = null;
        $this->tearDownExpressCheckout();
        Mockery::close();

        parent::tearDown();
    }

    /**
     * Scenario: the first payment of a subscription activates it and keeps the mandate
     *   Given a subscription bought at the checkout, its order waiting for the first payment
     *   When the shopper pays and Mollie calls the webhook
     *   Then the order is being processed and the subscription is active
     *   And the mandate Mollie made from the payment is kept on the order and on the subscription
     *
     * @test
     * @dataProvider firstPaymentMethods
     * @covers \Mollie\WooCommerce\Payment\Webhooks\WebhookHandler::onWebhookPaid
     */
    public function it_activates_the_subscription_and_keeps_the_mandate_of_the_first_payment(string $method, string $mandateMethod): void
    {
        [$subscription, $parent] = $this->subscriptionWaitingForItsFirstPayment($method);
        $customer = $this->fakeMollie()->seedCustomer([$mandateMethod => 'valid']);
        $payment = $this->fakeMollie()->seedPayment([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($parent)],
            'method' => $method,
            'status' => 'paid',
            'sequenceType' => 'first',
            'customerId' => $customer['id'],
            'mandateId' => $customer['mandates'][$mandateMethod],
            'metadata' => ['order_id' => $parent->get_id()],
        ]);
        $parent->update_meta_data('_mollie_payment_id', $payment['id']);
        $parent->set_transaction_id($payment['id']);
        $parent->save();

        $this->assertSame(200, $this->deliverWebhook($payment['id']));

        $paid = $this->fresh($parent);
        $this->assertSame('processing', $paid->get_status());
        $this->assertSame($customer['mandates'][$mandateMethod], $paid->get_meta('_mollie_mandate_id'));
        $active = wcs_get_subscription($subscription->get_id());
        $this->assertSame('active', $active->get_status());
        $this->assertSame($customer['mandates'][$mandateMethod], $active->get_meta('_mollie_mandate_id'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function firstPaymentMethods(): array
    {
        return [
            'ideal, which leaves a direct debit mandate' => ['ideal', 'directdebit'],
            'creditcard' => ['creditcard', 'creditcard'],
        ];
    }

    /**
     * Scenario: a renewal is charged on the mandate, without the shopper
     *   Given an active subscription whose first payment left a valid mandate
     *   When WooCommerce Subscriptions asks the gateway to pay the renewal order
     *   Then Mollie is asked once for a recurring payment of the renewal total, for that customer and mandate
     *   And the renewal order is linked to that payment and waits for it
     *   When Mollie confirms the payment through the webhook
     *   Then the renewal order is being processed and the subscription is active
     *
     * @test
     * @dataProvider renewalMethods
     * @covers \Mollie\WooCommerce\Subscription\MollieSubscriptionGatewayHandler::scheduled_subscription_payment
     */
    public function it_charges_a_renewal_on_the_mandate_and_completes_it_when_mollie_confirms(
        string $method,
        string $mandateMethod,
        string $renewalGateway,
        string $waitingStatus
    ): void {
        [$subscription, $renewal, $customer] = $this->activeSubscriptionDueForRenewal($method, [$mandateMethod => 'valid']);

        do_action('woocommerce_scheduled_subscription_payment_mollie_wc_gateway_' . $method, (float) $renewal->get_total(), $renewal);

        $created = $this->fakeMollie()->requests('POST', 'payments');
        $this->assertCount(1, $created);
        $sent = $created[0]['body'];
        $this->assertSame('recurring', $sent['sequenceType']);
        $this->assertSame($customer['id'], $sent['customerId']);
        $this->assertSame($customer['mandates'][$mandateMethod], $sent['mandateId']);
        $this->assertSame($mandateMethod, $sent['method']);
        $this->assertSame(['currency' => 'EUR', 'value' => $this->formattedTotal($renewal)], $sent['amount']);
        $this->assertSame($renewal->get_id(), (int) $sent['metadata']['order_id']);

        $payments = $this->fakeMollie()->payments();
        $paymentId = (string) array_key_last($payments);
        $waiting = $this->fresh($renewal);
        $this->assertSame($paymentId, $waiting->get_meta('_mollie_payment_id'));
        $this->assertSame($waitingStatus, $waiting->get_status());
        $this->assertSame($renewalGateway, $waiting->get_payment_method());
        $this->assertCount(1, $this->notesContaining($waiting, "payment started ({$paymentId})"));

        $this->fakeMollie()->setPaymentStatus($paymentId, 'paid');
        $this->assertSame(200, $this->deliverWebhook($paymentId));

        $this->assertSame('processing', $this->fresh($renewal)->get_status());
        $this->assertSame('active', wcs_get_subscription($subscription->get_id())->get_status());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function renewalMethods(): array
    {
        return [
            'C4132915 ideal' => ['ideal', 'directdebit', 'mollie_wc_gateway_directdebit', 'on-hold'],
            'C4211824 bancontact' => ['bancontact', 'directdebit', 'mollie_wc_gateway_directdebit', 'on-hold'],
            'C4211825 eps' => ['eps', 'directdebit', 'mollie_wc_gateway_directdebit', 'on-hold'],
            'C4211826 kbc' => ['kbc', 'directdebit', 'mollie_wc_gateway_directdebit', 'on-hold'],
            'C4211827 belfius' => ['belfius', 'directdebit', 'mollie_wc_gateway_directdebit', 'on-hold'],
            'C4132916 creditcard' => ['creditcard', 'creditcard', 'mollie_wc_gateway_creditcard', 'pending'],
        ];
    }

    /**
     * Scenario: a renewal without a usable mandate fails and charges nothing
     *   Given an active subscription whose customer has no valid mandate at Mollie
     *   When WooCommerce Subscriptions asks the gateway to pay the renewal order
     *   Then no payment is created and the renewal order has failed, with a note saying why
     *
     * @test
     * @covers \Mollie\WooCommerce\Subscription\MollieSubscriptionGatewayHandler::scheduled_subscription_payment
     */
    public function it_fails_a_renewal_whose_customer_has_no_valid_mandate(): void
    {
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'invalid']);

        do_action('woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard', (float) $renewal->get_total(), $renewal);

        $this->assertSame([], $this->fakeMollie()->requests('POST', 'payments'));
        $failed = $this->fresh($renewal);
        $this->assertSame('failed', $failed->get_status());
        $this->assertCount(1, $this->notesContaining($failed, 'does not have a valid mandate'));
    }

    /**
     * Scenario: a renewal order whose payment is under way is not charged a second time
     *   Given a renewal order already linked to a payment Mollie is still collecting
     *   When WooCommerce Subscriptions asks the gateway to pay that renewal order again
     *   Then no second payment is created
     *
     * @test
     * @covers \Mollie\WooCommerce\Subscription\MollieSubscriptionGatewayHandler::scheduled_subscription_payment
     */
    public function it_does_not_charge_a_renewal_twice_while_its_payment_is_under_way(): void
    {
        [, $renewal] = $this->activeSubscriptionDueForRenewal('ideal', ['directdebit' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_ideal';
        do_action($hook, (float) $renewal->get_total(), $renewal);
        $this->assertCount(1, $this->fakeMollie()->requests('POST', 'payments'), 'The first request must have charged.');

        do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));

        $this->assertCount(1, $this->fakeMollie()->requests('POST', 'payments'));
    }

    /**
     * Scenario: a renewal order whose payment Mollie already collected is not charged a second time
     *   Given a card renewal order linked to a payment Mollie reports as paid
     *   And the webhook for that payment has not reached the shop, so the order still needs payment
     *   When WooCommerce Subscriptions asks the gateway to pay that renewal order again
     *   Then no second payment is created on the mandate
     *   And the renewal order keeps its status, its payment and its notes
     *
     * @test
     * @group REQ-457
     * @group REQ-454
     * @covers \Mollie\WooCommerce\Subscription\MollieSubscriptionGatewayHandler::scheduled_subscription_payment
     */
    public function it_does_not_charge_a_renewal_again_when_its_payment_is_already_paid(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        do_action($hook, (float) $renewal->get_total(), $renewal);
        $this->assertCount(1, $this->fakeMollie()->requests('POST', 'payments'), 'The first request must have charged.');
        $linked = $this->fresh($renewal);
        $this->assertTrue($linked->needs_payment(), 'The renewal order must still need payment.');
        $this->fakeMollie()->setPaymentStatus((string) $linked->get_meta('_mollie_payment_id'), 'paid');
        $before = $this->freshState($linked);
        $notesBefore = $this->notes($linked);

        // When
        do_action($hook, (float) $linked->get_total(), $linked);

        // Then
        $this->assertCount(1, $this->fakeMollie()->requests('POST', 'payments'));
        $this->assertSame($before, $this->freshState($renewal));
        $this->assertSame($notesBefore, $this->notes($renewal));
    }

    /**
     * Scenario: a renewal order whose payment cannot be read at Mollie is not charged a second time
     *   Given a card renewal order linked to a payment Mollie already received
     *   And Mollie does not answer the lookup of that payment
     *   When WooCommerce Subscriptions asks the gateway to pay that renewal order again
     *   Then no second payment is created on the mandate
     *   And the renewal order has failed, keeps its payment, and has one note saying Mollie could not be checked
     *
     * @test
     * @group REQ-457
     * @group REQ-454
     * @covers \Mollie\WooCommerce\Subscription\MollieSubscriptionGatewayHandler::scheduled_subscription_payment
     */
    public function it_does_not_charge_a_renewal_again_when_its_payment_cannot_be_read(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        do_action($hook, (float) $renewal->get_total(), $renewal);
        $this->assertCount(1, $this->fakeMollie()->requests('POST', 'payments'), 'The first request must have charged.');
        $linked = $this->fresh($renewal);
        $linkedId = (string) $linked->get_meta('_mollie_payment_id');
        $this->fakeMollie()->failNext('GET', 'payments/' . $linkedId, 500);

        // When
        do_action($hook, (float) $linked->get_total(), $linked);

        // Then
        $this->assertCount(1, $this->fakeMollie()->requests('POST', 'payments'));
        $after = $this->fresh($renewal);
        $this->assertSame('failed', $after->get_status());
        $this->assertSame($linkedId, (string) $after->get_meta('_mollie_payment_id'));
        $this->assertCount(1, $this->notesContaining($after, 'could not be checked'));
    }

    /**
     * Scenario: a renewal whose first charge was accepted but whose answer was lost is not charged again
     *   Given a card renewal whose payment Mollie created, but the answer never reached the shop
     *   When WooCommerce Subscriptions retries the renewal order later
     *   Then the first attempt leaves the renewal order failed, with a note saying the outcome is unknown
     *   And Mollie holds one payment for that renewal order, not two, and the renewal order is linked to it
     *   And the renewal order gets one note naming that payment
     *
     * @test
     * @group REQ-457
     * @group REQ-454
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     * @covers \Mollie\WooCommerce\Subscription\MollieSubscriptionGatewayHandler::scheduled_subscription_payment
     */
    public function it_does_not_charge_a_renewal_again_after_the_answer_to_its_charge_was_lost(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        $this->chargeLosingTheAnswer($hook, $renewal);
        $retried = $this->fresh($renewal);
        $this->assertSame('failed', $retried->get_status());
        $this->assertCount(1, $this->notesContaining($retried, 'unknown'));
        $retried->set_status('pending');
        $retried->save();

        // When
        do_action($hook, (float) $retried->get_total(), $this->fresh($retried));

        // Then
        $atMollie = $this->renewalPaymentsAtMollie($renewal);
        $this->assertCount(1, $atMollie);
        $this->assertSame((string) array_key_first($atMollie), $this->fresh($renewal)->get_meta('_mollie_payment_id'));
        $this->assertCount(1, $this->notesContaining($this->fresh($renewal), 'already holds payment ' . array_key_first($atMollie)));
    }

    /**
     * Scenario: a renewal whose payment failed is charged once more, under a key of its own
     *   Given a card renewal order linked to a payment Mollie reports as failed
     *   When WooCommerce Subscriptions asks the gateway to pay that renewal order again
     *   Then exactly one new payment is created
     *   And each charge carries the idempotency key of its own attempt, never the same one twice
     *
     * @test
     * @group REQ-457
     * @group REQ-454
     * @covers \Mollie\WooCommerce\Subscription\MollieSubscriptionGatewayHandler::scheduled_subscription_payment
     */
    public function it_charges_a_renewal_once_more_with_a_new_key_when_its_payment_failed(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        do_action($hook, (float) $renewal->get_total(), $renewal);
        $this->assertCount(1, $this->fakeMollie()->requests('POST', 'payments'), 'The first request must have charged.');
        $linked = $this->fresh($renewal);
        $this->fakeMollie()->setPaymentStatus((string) $linked->get_meta('_mollie_payment_id'), 'failed');

        // When
        do_action($hook, (float) $linked->get_total(), $linked);

        // Then
        $created = $this->fakeMollie()->requests('POST', 'payments');
        $this->assertCount(2, $created);
        $keyOf = static function (int $attempt) use ($renewal): string {
            return IdempotencyKey::for('subscription.renewal.charge.v1', ['order' => $renewal->get_id(), 'attempt' => $attempt]);
        };
        $this->assertSame($keyOf(1), $created[0]['idempotencyKey']);
        $this->assertSame($keyOf(2), $created[1]['idempotencyKey']);
        $this->assertNotSame($created[0]['idempotencyKey'], $created[1]['idempotencyKey']);
    }

    /**
     * Scenario: a renewal retried by WooCommerce Subscriptions is charged again
     *   Given an automatic card subscription whose renewal payment failed
     *   When WooCommerce Subscriptions retries the renewal: it sets the renewal order to pending,
     *     copies the subscription's payment meta onto it and asks the gateway to pay it
     *   Then one new payment is created on the mandate
     *
     * @test
     * @group REQ-457
     * @group REQ-454
     * @covers \Mollie\WooCommerce\Subscription\Flow\ChargeRenewal::run
     */
    public function it_charges_a_renewal_again_when_woocommerce_subscriptions_retries_it(): void
    {
        // Given
        $this->addTestFilter('woocommerce_subscription_is_manual', '__return_false');
        [$subscription, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        do_action($hook, (float) $renewal->get_total(), $renewal);
        $paymentId = (string) $this->fresh($renewal)->get_meta('_mollie_payment_id');
        $this->fakeMollie()->setPaymentStatus($paymentId, 'failed');
        $this->assertSame(200, $this->deliverWebhook($paymentId));

        // When
        $retried = $this->fresh($renewal);
        $retried->set_status('pending');
        wcs_copy_payment_method_to_order(wcs_get_subscription($subscription->get_id()), $retried);
        $retried->save();
        $this->assertNotSame($paymentId, (string) $this->fresh($renewal)->get_meta('_mollie_payment_id'), 'The retry must link a payment of another order.');
        do_action($hook, (float) $retried->get_total(), $this->fresh($renewal));

        // Then
        $this->assertCount(2, $this->fakeMollie()->requests('POST', 'payments'));
    }

    /**
     * Scenario: a second run that takes the lock as the first releases it does not charge again
     *   Given a card renewal whose scheduled payment is running
     *   When a second run for the same renewal order gets the order's lock the moment the first lets go of it
     *   Then the second run finds the payment the first created and creates none
     *
     * @test
     * @group REQ-457
     * @group REQ-454
     * @covers \Mollie\WooCommerce\Subscription\Flow\ChargeRenewal::run
     */
    public function it_does_not_charge_a_renewal_again_when_a_second_run_takes_the_lock_as_the_first_releases_it(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        $lockName = OrderLock::lockName((string) $renewal->get_id());
        $secondRunRan = false;
        $runAgainAtRelease = function (string $query) use (&$secondRunRan, $lockName, $hook, $renewal): string {
            if (!$secondRunRan && stripos($query, 'SELECT RELEASE_LOCK(') === 0 && strpos($query, $lockName) !== false) {
                $secondRunRan = true;
                do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));
            }

            return $query;
        };

        // When
        add_filter('query', $runAgainAtRelease);
        try {
            do_action($hook, (float) $renewal->get_total(), $renewal);
        } finally {
            remove_filter('query', $runAgainAtRelease);
        }

        // Then
        $this->assertTrue($secondRunRan, 'The second run never happened, so the scenario proves nothing.');
        $atMollie = $this->renewalPaymentsAtMollie($renewal);
        $this->assertCount(1, $atMollie);
        $this->assertSame((string) array_key_first($atMollie), $this->fresh($renewal)->get_meta('_mollie_payment_id'));
    }

    /**
     * Scenario: a payment found at Mollie that could not be linked is found again, not charged again
     *   Given a card renewal whose charge Mollie accepted but whose answer was lost
     *   And the retry finds that payment at Mollie, but WooCommerce cannot save it on the renewal order
     *   When the renewal order is retried once more
     *   Then Mollie still holds one payment for the renewal order, and the order is linked to it
     *
     * @test
     * @group REQ-457
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     * @covers \Mollie\WooCommerce\Subscription\Flow\ChargeRenewal::run
     */
    public function it_does_not_charge_a_renewal_again_when_linking_the_payment_found_at_mollie_failed(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        $this->chargeLosingTheAnswer($hook, $renewal);
        $lostPaymentId = (string) array_key_first($this->renewalPaymentsAtMollie($renewal));
        $this->backToPending($renewal);
        $failTheLink = static function ($order) use ($renewal, $lostPaymentId): void {
            if ($order instanceof WC_Order && $order->get_id() === $renewal->get_id() && $order->get_meta('_mollie_payment_id') === $lostPaymentId) {
                throw new \RuntimeException('The order could not be saved.');
            }
        };
        add_action('woocommerce_before_order_object_save', $failTheLink);
        try {
            do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));
        } finally {
            remove_action('woocommerce_before_order_object_save', $failTheLink);
        }
        $this->assertSame(
            '',
            (string) $this->fresh($renewal)->get_meta('_mollie_payment_id'),
            'Linking the found payment must have failed, or the scenario proves nothing.'
        );

        // When
        do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));

        // Then
        $this->assertSame([$lostPaymentId], array_keys($this->renewalPaymentsAtMollie($renewal)));
        $this->assertSame($lostPaymentId, $this->fresh($renewal)->get_meta('_mollie_payment_id'));
    }

    /**
     * Scenario: a renewal whose only payment at Mollie failed is charged again after a lost answer
     *   Given a card renewal order linked to a payment Mollie reports as failed
     *   And a second charge that Mollie never received, so its outcome is unknown to the shop
     *   When the renewal order is retried
     *   Then Mollie is asked, holds only the failed payment for the renewal order, and a new payment takes the money
     *   And the new charge carries the idempotency key of its own attempt, and the renewal order is linked to it
     *
     * @test
     * @group REQ-457
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     * @covers \Mollie\WooCommerce\Subscription\Flow\ChargeRenewal::run
     */
    public function it_charges_a_renewal_again_when_the_only_payment_mollie_holds_for_it_failed(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        do_action($hook, (float) $renewal->get_total(), $renewal);
        $failedPaymentId = (string) $this->fresh($renewal)->get_meta('_mollie_payment_id');
        $this->fakeMollie()->setPaymentStatus($failedPaymentId, 'failed');
        $this->fakeMollie()->failNext('POST', 'payments', 503);
        do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));
        $this->assertSame([$failedPaymentId], array_keys($this->renewalPaymentsAtMollie($renewal)), 'Mollie must not have received the second charge.');
        $this->assertCount(1, $this->notesContaining($this->fresh($renewal), 'unknown'));
        $this->backToPending($renewal);

        // When
        do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));

        // Then
        $atMollie = $this->renewalPaymentsAtMollie($renewal);
        $this->assertCount(2, $atMollie);
        $newPaymentId = (string) array_key_last($atMollie);
        $this->assertSame('paid', $atMollie[$newPaymentId]['status']);
        $this->assertSame($newPaymentId, $this->fresh($renewal)->get_meta('_mollie_payment_id'));
        $created = $this->fakeMollie()->requests('POST', 'payments');
        $this->assertSame(
            IdempotencyKey::for('subscription.renewal.charge.v1', ['order' => $renewal->get_id(), 'attempt' => 3]),
            $created[array_key_last($created)]['idempotencyKey']
        );
    }

    /**
     * Scenario: paying the subscription itself on order-pay does not settle a failed renewal
     *   Given an on-hold subscription paid by card whose last renewal order has failed
     *   And the customer submits the order-pay form of the subscription itself, with its order key, choosing the Mollie card method
     *   When WooCommerce handles the form and Mollie reports every payment it was asked for as paid
     *   Then WooCommerce refuses the method as invalid and Mollie was never asked for a payment
     *   And the failed renewal order is still failed and the subscription is still on hold
     *
     * @test
     * @group REQ-456
     * @covers \Mollie\WooCommerce\Gateway\GatewayModule::disableMollieOnPaymentMethodChange
     * @covers \Mollie\WooCommerce\Payment\PaymentProcessor::processPayment
     */
    public function it_keeps_a_failed_renewal_unpaid_when_the_subscription_is_paid_on_order_pay(): void
    {
        // Given
        [$subscription, $renewal] = $this->subscriptionOnHoldAfterAFailedRenewal();
        wc_clear_notices();
        $this->addTestFilter('wp_redirect', static function (): void {
            throw new \RuntimeException('pay_action redirected after a successful payment');
        });

        // When
        $this->submitOrderPayForm($subscription, 'mollie_wc_gateway_creditcard');
        foreach (array_keys($this->fakeMollie()->payments()) as $paymentId) {
            $this->fakeMollie()->setPaymentStatus((string) $paymentId, 'paid');
            $this->deliverWebhook((string) $paymentId);
        }

        // Then
        $this->assertContains('Invalid payment method.', array_column(wc_get_notices('error'), 'notice'));
        $this->assertSame([], $this->fakeMollie()->requests('POST', 'payments'));
        $this->assertSame('failed', $this->fresh($renewal)->get_status());
        $this->assertSame('on-hold', wcs_get_subscription($subscription->get_id())->get_status());
    }

    /**
     * Scenario: no Mollie gateway is offered on the order-pay page of a subscription object
     *   Given an on-hold subscription whose last renewal order failed
     *   And an ordinary pending order paid by card
     *   When the gateways are listed for the order-pay page of the ordinary order, of the renewal order, then of the subscription itself
     *   Then the ordinary order and the renewal order are offered the Mollie card gateway
     *   And the subscription itself is offered no Mollie gateway
     *
     * The subscription object (shop_subscription) is a different object from its renewal order; only the
     * renewal order carries the amount owed. REQ-new:subscription-object-not-payable.
     *
     * @test
     * @group REQ-456
     * @covers \Mollie\WooCommerce\Gateway\GatewayModule::disableMollieOnPaymentMethodChange
     */
    public function it_offers_no_mollie_gateway_on_order_pay_of_a_subscription_object(): void
    {
        // Given
        [$subscription, $renewal] = $this->subscriptionOnHoldAfterAFailedRenewal();
        $ordinary = $this->pendingOrder('mollie_wc_gateway_creditcard');

        // When
        $forOrdinary = $this->onOrderPayOf($ordinary->get_id(), static function (): array {
            return WC()->payment_gateways()->get_available_payment_gateways();
        });
        $forRenewal = $this->onOrderPayOf($renewal->get_id(), static function (): array {
            return WC()->payment_gateways()->get_available_payment_gateways();
        });
        $forSubscription = $this->onOrderPayOf($subscription->get_id(), static function (): array {
            return WC()->payment_gateways()->get_available_payment_gateways();
        });

        // Then
        $this->assertArrayHasKey('mollie_wc_gateway_creditcard', $forOrdinary);
        $this->assertArrayHasKey('mollie_wc_gateway_creditcard', $forRenewal);
        $this->assertSame([], $this->mollieGatewayIds($forSubscription));
    }

    /**
     * Scenario: a Mollie payment is never created for a subscription object
     *   Given an on-hold subscription whose last renewal order failed
     *   When the Mollie card gateway is asked to process a payment for the subscription itself
     *   Then no request reaches Mollie
     *   And the result is a failure with a notice saying the method cannot pay a subscription directly
     *
     * REQ-new:subscription-object-not-payable.
     *
     * @test
     * @group REQ-456
     * @covers \Mollie\WooCommerce\Payment\PaymentProcessor::processPayment
     */
    public function it_refuses_to_create_a_mollie_payment_for_a_subscription_object(): void
    {
        // Given
        [$subscription] = $this->subscriptionOnHoldAfterAFailedRenewal();
        wc_clear_notices();

        // When
        $result = $this->mollieCardGateway()->process_payment($subscription->get_id());

        // Then
        $this->assertSame([], $this->fakeMollie()->requests('POST', 'payments'));
        $this->assertSame('failure', $result['result'] ?? null);
        $this->assertContains(
            'This payment method cannot be used to pay a subscription directly.',
            array_column(wc_get_notices('error'), 'notice')
        );
    }

    /**
     * Scenario: the payment that took the money is adopted, not a newer one that failed
     *   Given a card renewal whose charge Mollie accepted but whose answer was lost
     *   And Mollie also holds a newer payment for the same renewal order that failed
     *   When the renewal order is retried
     *   Then no payment is created and the renewal order is linked to the payment that took the money
     *
     * @test
     * @group REQ-457
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     * @covers \Mollie\WooCommerce\Subscription\Flow\ChargeRenewal::run
     */
    public function it_adopts_the_payment_that_took_the_money_when_a_newer_one_for_the_renewal_failed(): void
    {
        // Given
        [, $renewal, $customer] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        $this->chargeLosingTheAnswer($hook, $renewal);
        $lostPaymentId = (string) array_key_first($this->renewalPaymentsAtMollie($renewal));
        $this->fakeMollie()->seedPayment([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($renewal)],
            'method' => 'creditcard',
            'status' => 'failed',
            'sequenceType' => 'recurring',
            'customerId' => $customer['id'],
            'metadata' => ['order_id' => $renewal->get_id()],
        ]);
        $this->backToPending($renewal);

        // When
        do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));

        // Then
        $this->assertCount(1, $this->fakeMollie()->requests('POST', 'payments'));
        $this->assertSame($lostPaymentId, $this->fresh($renewal)->get_meta('_mollie_payment_id'));
    }

    /**
     * Scenario: the lost payment of a renewal is found behind the customer's newer payments
     *   Given a card renewal whose charge Mollie accepted but whose answer was lost
     *   And the customer's payments at Mollie, some newer and some older than the renewal order
     *   When the renewal order is retried
     *   Then Mollie's list is read as far as the renewal order goes back
     *   And no payment is created and the renewal order is linked to the lost payment
     *
     * @test
     * @dataProvider customerHistories
     * @group REQ-457
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     * @covers \Mollie\WooCommerce\SDK\SdkMollieApi::paymentsOfOrderForCustomer
     */
    public function it_finds_the_lost_payment_of_a_renewal_in_a_long_customer_history(int $olderPayments, int $newerPayments): void
    {
        // Given
        [, $renewal, $customer] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        $otherPayment = ['amount' => ['currency' => 'EUR', 'value' => '10.00'], 'customerId' => $customer['id']];
        $this->fakeMollie()->seedPayments($olderPayments, $otherPayment + ['createdAt' => gmdate('c', time() - 30 * DAY_IN_SECONDS)]);
        $this->chargeLosingTheAnswer($hook, $renewal);
        $lostPaymentId = (string) array_key_first($this->renewalPaymentsAtMollie($renewal));
        $this->fakeMollie()->seedPayments($newerPayments, $otherPayment);
        $this->backToPending($renewal);

        // When
        do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));

        // Then
        $this->assertSame([$lostPaymentId], array_keys($this->renewalPaymentsAtMollie($renewal)));
        $this->assertSame($lostPaymentId, $this->fresh($renewal)->get_meta('_mollie_payment_id'));
    }

    /**
     * Columns: the customer's payments older than the renewal order, and newer than its lost payment.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public function customerHistories(): array
    {
        return [
            'a page of newer payments in front of it' => [0, 250],
            'more older payments than are ever read' => [1200, 0],
        ];
    }

    /**
     * Scenario: a paid or authorized Mollie payment that names a subscription object settles nothing
     *   Given an on-hold subscription whose last renewal order failed
     *   And a paid or authorized zero-amount first payment at Mollie whose metadata names the subscription itself
     *   And whose redirect URL names the subscription, as the plugin creates it: the webhook finds a subscription object only through it
     *   When Mollie calls the webhook for that payment twice
     *   Then the renewal order is still failed and the subscription is still on hold
     *   And the subscription has exactly one note naming the payment as not applied (not_payable)
     *   And payment.not_applied is written once, with the reason not_payable
     *
     * REQ-new:subscription-object-not-payable; the second delivery is the redelivery case (R-29).
     *
     * @test
     * @group REQ-456
     * @dataProvider moneyTakenStatuses
     * @covers \Mollie\WooCommerce\Payment\MollieOrderService
     */
    public function it_leaves_subscription_and_renewal_unchanged_when_a_paid_payment_names_the_subscription(string $status): void
    {
        // Given
        [$subscription, $renewal, $customer] = $this->subscriptionOnHoldAfterAFailedRenewal();
        $payment = $this->fakeMollie()->seedPayment([
            'amount' => ['currency' => 'EUR', 'value' => '0.00'],
            'method' => 'creditcard',
            'status' => $status,
            'sequenceType' => 'first',
            'customerId' => $customer['id'],
            'metadata' => ['order_id' => $subscription->get_id()],
            'redirectUrl' => add_query_arg(
                ['order_id' => $subscription->get_id(), 'key' => $subscription->get_order_key()],
                home_url('/')
            ),
        ]);
        $subscription->update_meta_data('_mollie_payment_id', $payment['id']);
        $subscription->save();

        // When
        $first = $this->deliverWebhook($payment['id']);
        $second = $this->deliverWebhook($payment['id']);

        // Then
        $this->assertSame([200, 200], [$first, $second]);
        $this->assertSame('failed', $this->fresh($renewal)->get_status());
        $after = wcs_get_subscription($subscription->get_id());
        $this->assertSame('on-hold', $after->get_status());
        $notApplied = array_filter($this->notesContaining($after, $payment['id']), static function (string $note): bool {
            return stripos($note, 'not_payable') !== false;
        });
        $this->assertCount(1, $notApplied);
        $events = array_values(array_filter($this->logger()->records(), static function (array $record): bool {
            return $record['message'] === 'payment.not_applied';
        }));
        $this->assertCount(1, $events);
        $this->assertSame('not_payable', $events[0]['context']['reason'] ?? null);
        $this->assertSame($subscription->get_id(), $events[0]['context']['order'] ?? null);
        // The not_payable verdict shows why: the log names the subscription flag.
        $decided = array_values(array_filter($this->logger()->records(), static function (array $record): bool {
            return $record['message'] === 'rule.decided'
                && ($record['context']['rule'] ?? null) === 'WebhookGuards'
                && ($record['context']['verdict'] ?? null) === 'not_payable';
        }));
        $this->assertNotEmpty($decided);
        $this->assertStringEndsWith('subscription=1', (string) ($decided[0]['context']['inputs'] ?? ''));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function moneyTakenStatuses(): array
    {
        return [
            'paid' => ['paid'],
            'authorized' => ['authorized'],
        ];
    }

    /**
     * Scenario: a payment older than the renewal order is not taken for its charge
     *   Given a customer whose history at Mollie holds a paid payment naming the renewal order's number, made a month before the order existed
     *   And a charge for the renewal order that Mollie never received, so its outcome is unknown to the shop
     *   When the renewal order is retried
     *   Then the old payment is left alone, a new payment takes the money and the renewal order is linked to it
     *
     * @test
     * @group REQ-457
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     * @covers \Mollie\WooCommerce\SDK\SdkMollieApi::paymentsOfOrderForCustomer
     */
    public function it_does_not_take_a_payment_older_than_the_renewal_order_for_its_charge(): void
    {
        // Given
        [, $renewal, $customer] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        $older = $this->fakeMollie()->seedPayment([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($renewal)],
            'method' => 'creditcard',
            'status' => 'paid',
            'sequenceType' => 'recurring',
            'customerId' => $customer['id'],
            'metadata' => ['order_id' => $renewal->get_id()],
            'createdAt' => gmdate('c', time() - 30 * DAY_IN_SECONDS),
        ]);
        $this->fakeMollie()->failNext('POST', 'payments', 503);
        do_action($hook, (float) $renewal->get_total(), $renewal);
        $this->assertSame([$older['id']], array_keys($this->renewalPaymentsAtMollie($renewal)), 'Mollie must not have received the charge.');
        $this->backToPending($renewal);

        // When
        do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));

        // Then
        $atMollie = $this->renewalPaymentsAtMollie($renewal);
        $this->assertCount(2, $atMollie);
        $newPaymentId = (string) array_key_last($atMollie);
        $this->assertNotSame($older['id'], $newPaymentId);
        $this->assertSame($newPaymentId, $this->fresh($renewal)->get_meta('_mollie_payment_id'));
    }

    /**
     * Scenario: a renewal is not charged when Mollie's list is too long to know whether it was charged
     *   Given a card renewal whose charge Mollie accepted but whose answer was lost
     *   And more newer payments of that customer than the shop reads from Mollie
     *   When the renewal order is retried
     *   Then no payment is created
     *   And the renewal order has failed, with one note saying Mollie could not be checked
     *
     * @test
     * @group REQ-457
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     * @covers \Mollie\WooCommerce\SDK\SdkMollieApi::paymentsOfOrderForCustomer
     */
    public function it_does_not_charge_a_renewal_when_mollies_list_is_too_long_to_know(): void
    {
        // Given
        [, $renewal, $customer] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $hook = 'woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard';
        $this->chargeLosingTheAnswer($hook, $renewal);
        $this->fakeMollie()->seedPayments(1000, ['amount' => ['currency' => 'EUR', 'value' => '10.00'], 'customerId' => $customer['id']]);
        $this->backToPending($renewal);

        // When
        do_action($hook, (float) $renewal->get_total(), $this->fresh($renewal));

        // Then
        $this->assertCount(1, $this->renewalPaymentsAtMollie($renewal));
        $after = $this->fresh($renewal);
        $this->assertSame('failed', $after->get_status());
        $this->assertCount(1, $this->notesContaining($after, 'could not be checked'));
    }

    /**
     * Scenario: a renewal Mollie refuses fails with Mollie's reason under the gateway's title
     *   Given a card renewal order whose own payment method title differs from the gateway's
     *   When the scheduled payment runs and Mollie refuses the charge
     *   Then the renewal order has failed, with one note naming the gateway's title and Mollie's reason
     *   And Mollie holds no payment for the renewal order
     *
     * @test
     * @group REQ-459
     * @covers \Mollie\WooCommerce\Subscription\MollieSubscriptionGatewayHandler::scheduled_subscription_payment
     */
    public function it_fails_a_renewal_mollie_refuses_with_mollies_reason_under_the_gateway_title(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $gatewayTitle = (string) WC()->payment_gateways()->payment_gateways()['mollie_wc_gateway_creditcard']->title;
        $this->assertNotSame('', $gatewayTitle, 'The gateway must have a title, or the note cannot name it.');
        $renewal->set_payment_method_title('The title the order kept');
        $renewal->save();
        $this->fakeMollie()->failNext('POST', 'payments', 422, 'The amount is higher than the maximum.', 'amount');

        // When
        do_action('woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard', (float) $renewal->get_total(), $this->fresh($renewal));

        // Then
        $refused = $this->fresh($renewal);
        $this->assertSame('failed', $refused->get_status());
        $notes = $this->notesContaining($refused, "Could not create {$gatewayTitle} renewal payment.");
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('The amount is higher than the maximum.', $notes[0]);
        $this->assertSame([], $this->notesContaining($refused, 'unknown'));
        $this->assertSame([], $this->renewalPaymentsAtMollie($renewal));
    }

    /**
     * Scenario: a renewal whose charge attempt cannot be remembered is not charged
     *   Given a card renewal order that WooCommerce cannot save while the charge attempt is written on it
     *   When the scheduled payment runs
     *   Then no payment is created, and the renewal order keeps its status and its payment and gets no note from the plugin
     *
     * @test
     * @group REQ-457
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     * @covers \Mollie\WooCommerce\Subscription\Flow\ChargeRenewal::run
     */
    public function it_charges_nothing_when_the_attempt_cannot_be_stored_on_the_renewal_order(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $before = $this->freshState($renewal);
        $notesBefore = $this->notes($renewal);
        $failTheAttemptWrite = static function ($order) use ($renewal): void {
            $record = $order instanceof WC_Order && $order->get_id() === $renewal->get_id() ? $order->get_meta('_mollie_process') : null;
            if (is_array($record) && !empty($record['inFlight'])) {
                throw new \RuntimeException('The order could not be saved.');
            }
        };

        // When
        add_action('woocommerce_before_order_object_save', $failTheAttemptWrite);
        try {
            do_action('woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard', (float) $renewal->get_total(), $renewal);
        } finally {
            remove_action('woocommerce_before_order_object_save', $failTheAttemptWrite);
        }

        // Then
        $this->assertSame([], $this->fakeMollie()->requests('POST', 'payments'));
        $this->assertSame($before, $this->freshState($renewal));
        $notesOfThePlugin = array_values(array_filter($this->notes($renewal), static function (string $note): bool {
            return strpos($note, 'Error saving order') !== 0;
        }));
        $this->assertSame($notesBefore, $notesOfThePlugin, 'Only WooCommerce may have noted its failed save.');
    }

    /**
     * Scenario: a renewal whose order another request is working on is left alone
     *   Given a card renewal order that another request holds the lock of
     *   When the scheduled payment runs
     *   Then no payment is created, and the renewal order keeps its status, its payment and its notes
     *
     * @test
     * @group REQ-457
     * @covers \Mollie\WooCommerce\Subscription\Flow\ChargeRenewal::run
     */
    public function it_charges_nothing_and_leaves_the_renewal_alone_while_another_request_holds_its_lock(): void
    {
        // Given
        [, $renewal] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $before = $this->freshState($renewal);
        $notesBefore = $this->notes($renewal);
        $holder = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $lockName = OrderLock::lockName((string) $renewal->get_id());
        $this->assertSame('1', (string) $holder->get_var($holder->prepare('SELECT GET_LOCK(%s, 0)', $lockName)), 'The test could not take the lock it needs to hold.');

        // When
        try {
            do_action('woocommerce_scheduled_subscription_payment_mollie_wc_gateway_creditcard', (float) $renewal->get_total(), $renewal);
        } finally {
            $holder->get_var($holder->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
            $holder->close();
        }

        // Then
        $this->assertSame([], $this->fakeMollie()->requests('POST', 'payments'));
        $this->assertSame($before, $this->freshState($renewal));
        $this->assertSame($notesBefore, $this->notes($renewal));
    }

    /**
     * Runs the scheduled payment once; Mollie creates the payment, but its answer never reaches the shop.
     */
    private function chargeLosingTheAnswer(string $hook, WC_Order $renewal): void
    {
        $loseTheAnswer = static function ($preempt, $args, $url) {
            $isCreate = strtoupper((string) ($args['method'] ?? '')) === 'POST'
                && (string) wp_parse_url((string) $url, PHP_URL_PATH) === '/v2/payments';

            return $isCreate && is_array($preempt)
                ? new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out')
                : $preempt;
        };
        add_filter('pre_http_request', $loseTheAnswer, 2, 3);
        try {
            do_action($hook, (float) $renewal->get_total(), $renewal);
        } finally {
            remove_filter('pre_http_request', $loseTheAnswer, 2);
        }
        $this->assertCount(1, $this->renewalPaymentsAtMollie($renewal), 'Mollie must have created the first payment.');
    }

    /**
     * What WooCommerce Subscriptions does to a failed renewal order before it retries its payment.
     */
    private function backToPending(WC_Order $renewal): void
    {
        $retried = $this->fresh($renewal);
        $retried->set_status('pending');
        $retried->save();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function renewalPaymentsAtMollie(WC_Order $renewal): array
    {
        return array_filter($this->fakeMollie()->payments(), static function (array $payment) use ($renewal): bool {
            return ($payment['sequenceType'] ?? '') === 'recurring'
                && (int) ($payment['metadata']['order_id'] ?? 0) === $renewal->get_id();
        });
    }

    /**
     * Scenario: a failed renewal order is still paid for its own total on order-pay
     *   Given an on-hold subscription whose last renewal order failed
     *   When the shopper pays the renewal order on its order-pay page with the Mollie card gateway
     *   Then Mollie is asked once for a payment of the renewal order's total, for the renewal order
     *   When Mollie confirms the payment through the webhook
     *   Then the renewal order is being processed and the subscription is active
     *
     * A regression pin: green before and after the fix, it proves the fix does not block the legitimate path.
     *
     * @test
     * @group REQ-456
     * @covers \Mollie\WooCommerce\Payment\PaymentProcessor::processPayment
     */
    public function it_charges_the_renewal_total_when_the_failed_renewal_order_is_paid_on_order_pay(): void
    {
        // Given
        [$subscription, $renewal] = $this->subscriptionOnHoldAfterAFailedRenewal();
        $gateway = $this->mollieCardGateway();

        // When
        $result = $this->onOrderPayOf($renewal->get_id(), static function () use ($gateway, $renewal): array {
            return $gateway->process_payment($renewal->get_id());
        });

        // Then
        $this->assertSame('success', $result['result'] ?? null);
        $created = $this->fakeMollie()->requests('POST', 'payments');
        $this->assertCount(1, $created);
        $this->assertSame(['currency' => 'EUR', 'value' => $this->formattedTotal($renewal)], $created[0]['body']['amount']);
        $this->assertSame($renewal->get_id(), (int) $created[0]['body']['metadata']['order_id']);

        // When
        $paymentId = (string) array_key_last($this->fakeMollie()->payments());
        $this->fakeMollie()->setPaymentStatus($paymentId, 'paid');
        $this->assertSame(200, $this->deliverWebhook($paymentId));

        // Then
        $this->assertSame('processing', $this->fresh($renewal)->get_status());
        $this->assertSame('active', wcs_get_subscription($subscription->get_id())->get_status());
    }

    /**
     * @return array{0: WC_Subscription, 1: WC_Order, 2: array{id: string, mandates: array<string, string>}}
     */
    private function subscriptionOnHoldAfterAFailedRenewal(): array
    {
        [$subscription, $renewal, $customer] = $this->activeSubscriptionDueForRenewal('creditcard', ['creditcard' => 'valid']);
        $renewal->update_status('failed');
        wcs_get_subscription($subscription->get_id())->update_status('on-hold');
        $subscription = wcs_get_subscription($subscription->get_id());
        $this->assertTrue($subscription->needs_payment(), 'WooCommerce must offer the subscription for payment.');
        $this->assertSame('on-hold', $subscription->get_status());

        return [$subscription, $this->fresh($renewal), $customer];
    }

    private function mollieCardGateway(): \WC_Payment_Gateway
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        $this->assertArrayHasKey('mollie_wc_gateway_creditcard', $gateways);

        return $gateways['mollie_wc_gateway_creditcard'];
    }

    /**
     * Runs $callback as WooCommerce runs a request to the order-pay page of $orderId.
     *
     * @return mixed
     */
    private function onOrderPayOf(int $orderId, callable $callback)
    {
        global $wp;
        $queryVarsBackup = $wp->query_vars;
        $wp->query_vars['order-pay'] = (string) $orderId;
        try {
            return $callback();
        } finally {
            $wp->query_vars = $queryVarsBackup;
        }
    }

    /**
     * Runs WooCommerce's order-pay form handler as a POST from the order-pay page of $order.
     */
    private function submitOrderPayForm(WC_Order $order, string $gatewayId): void
    {
        $postBackup = $_POST;
        $getBackup = $_GET;
        $requestBackup = $_REQUEST;
        $_POST = [
            'woocommerce_pay' => '1',
            'payment_method' => $gatewayId,
            'woocommerce-pay-nonce' => wp_create_nonce('woocommerce-pay'),
        ];
        $_GET = ['key' => $order->get_order_key()];
        $_REQUEST = array_merge($_GET, $_POST);
        $bufferLevel = ob_get_level();
        try {
            $this->onOrderPayOf($order->get_id(), static function (): void {
                \WC_Form_Handler::pay_action();
            });
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            $_POST = $postBackup;
            $_GET = $getBackup;
            $_REQUEST = $requestBackup;
        }
    }

    /**
     * @param array<string, mixed> $gateways
     * @return list<string>
     */
    private function mollieGatewayIds(array $gateways): array
    {
        return array_values(array_filter(array_keys($gateways), static function (string $id): bool {
            return strpos($id, 'mollie_') === 0;
        }));
    }

    /**
     * The plugin attaches its subscription listeners to the gateways once WooCommerce registered
     * its post types, which on a real request follows the boot; here it is fired for this boot only.
     */
    private function bootWithSubscriptionHooks(): void
    {
        if ($this->container !== null) {
            return;
        }
        $this->removePluginListenersOfEarlierBoots();
        $this->container = $this->bootExpressOwning(['woocommerce_after_register_post_type']);
        do_action('woocommerce_after_register_post_type');
    }

    /**
     * @return array{0: WC_Subscription, 1: WC_Order}
     */
    private function subscriptionWaitingForItsFirstPayment(string $method): array
    {
        $this->bootWithSubscriptionHooks();
        $gatewayId = 'mollie_wc_gateway_' . $method;
        $parent = $this->getConfiguredOrder($this->customer_id, $gatewayId, ['subscription'], [], false);
        $parent->set_transaction_id('');
        $parent->set_status('pending');
        $parent->save();

        $subscription = wcs_create_subscription([
            'order_id' => $parent->get_id(),
            'customer_id' => $this->customer_id,
            'billing_period' => 'day',
            'billing_interval' => 1,
        ]);
        $this->assertInstanceOf(WC_Subscription::class, $subscription);
        foreach ($parent->get_items() as $item) {
            $subscription->add_product($item->get_product(), $item->get_quantity());
        }
        $subscription->set_payment_method($gatewayId);
        $subscription->calculate_totals();
        $subscription->save();

        return [$subscription, wc_get_order($parent->get_id())];
    }

    /**
     * A subscription whose first payment is behind it, with the renewal order WooCommerce
     * Subscriptions makes when the next payment is due.
     *
     * @param array<string, string> $mandates Method => status, as the customer has them at Mollie.
     * @return array{0: WC_Subscription, 1: WC_Order, 2: array{id: string, mandates: array<string, string>}}
     */
    private function activeSubscriptionDueForRenewal(string $method, array $mandates): array
    {
        [$subscription, $parent] = $this->subscriptionWaitingForItsFirstPayment($method);
        $customer = $this->fakeMollie()->seedCustomer($mandates);
        $mandateId = array_values($customer['mandates'])[0];
        $first = $this->fakeMollie()->seedPayment([
            'amount' => ['currency' => 'EUR', 'value' => $this->formattedTotal($parent)],
            'method' => $method,
            'status' => 'paid',
            'sequenceType' => 'first',
            'customerId' => $customer['id'],
            'mandateId' => $mandateId,
            'metadata' => ['order_id' => $parent->get_id()],
        ]);
        foreach ([$parent, $subscription] as $object) {
            $object->update_meta_data('_mollie_payment_id', $first['id']);
            $object->update_meta_data('_mollie_customer_id', $customer['id']);
            $object->update_meta_data('_mollie_mandate_id', $mandateId);
        }
        $parent->set_transaction_id($first['id']);
        $parent->update_meta_data('_mollie_paid_and_processed', '1');
        $parent->set_status('processing');
        $parent->save();
        $subscription->set_status('active');
        $subscription->save();

        $renewal = wcs_create_renewal_order(wcs_get_subscription($subscription->get_id()));
        $this->assertInstanceOf(WC_Order::class, $renewal);
        $renewal->set_payment_method('mollie_wc_gateway_' . $method);
        $renewal->save();
        $this->logger()->reset();

        return [wcs_get_subscription($subscription->get_id()), wc_get_order($renewal->get_id()), $customer];
    }
}
