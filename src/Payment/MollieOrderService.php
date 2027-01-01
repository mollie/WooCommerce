<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Payment;

use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\Resources\Order;
use Mollie\Api\Resources\Payment;
use Mollie\WooCommerce\ExpressComponent\Rules\AddressMapping;
use Mollie\WooCommerce\ExpressComponent\Rules\FirstSight;
use Mollie\WooCommerce\Payment\Webhooks\WebhookHandler;
use Mollie\WooCommerce\Payment\Webhooks\WebhookOrderLookup;
use Mollie\WooCommerce\Payment\Webhooks\WebhookSecret;
use Mollie\WooCommerce\SDK\HttpResponse;
use Mollie\WooCommerce\SDK\MollieCallFailed;
use Mollie\WooCommerce\Shared\Data;
use Mollie\WooCommerce\Shared\SharedDataDictionary;
use Mollie\WooCommerce\Shared\Values\Admit;
use Mollie\WooCommerce\Shared\Values\Money;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\WooCommerceAmount;
use Mollie\WooCommerce\ExpressComponent\Flow\ResolveExpressPayment;
use Mollie\WooCommerce\Log\EventLog;
use Mollie\WooCommerce\Payment\Rules\PaidReturn;
use Mollie\WooCommerce\Payment\Rules\PendingPaymentHold;
use Mollie\WooCommerce\Payment\Rules\UnlinkedPaymentMatch;
use Mollie\WooCommerce\Payment\Rules\WebhookGuards;
use Mollie\WooCommerce\PaymentMethods\PaymentMethodI;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface as Logger;
use WC_Order;

class MollieOrderService
{
    protected $gateway;
    /**
     * @var HttpResponse
     */
    private $httpResponse;
    /**
     * @var Logger
     */
    protected $logger;
    /**
     * @var PaymentFactory
     */
    protected $paymentFactory;
    /**
     * @var Data
     */
    protected $data;
    protected $pluginId;
    private ContainerInterface $container;
    // phpstan:ignore [dead-code] declared but never assigned after construction; likely a concurrency guard placeholder
    // @phpstan-ignore-next-line
    private string $currentLockValue;
    private WebhookHandler $webhookHandler;
    private ResolveExpressPayment $resolveExpressPayment;
    private OrderLock $orderLock;
    private EventLog $eventLog;
    private ProcessRecordStore $processRecords;

    /**
     * MollieOrderService constructor.
     */
    public function __construct(
        HttpResponse $httpResponse,
        Logger $logger,
        PaymentFactory $paymentFactory,
        Data $data,
        string $pluginId,
        ContainerInterface $container,
        WebhookHandler $webhookHandler,
        ResolveExpressPayment $resolveExpressPayment,
        OrderLock $orderLock,
        EventLog $eventLog,
        ProcessRecordStore $processRecords
    ) {

        $this->httpResponse = $httpResponse;
        $this->logger = $logger;
        $this->paymentFactory = $paymentFactory;
        $this->data = $data;
        $this->pluginId = $pluginId;
        $this->container = $container;
        $this->webhookHandler = $webhookHandler;
        $this->resolveExpressPayment = $resolveExpressPayment;
        $this->orderLock = $orderLock;
        $this->eventLog = $eventLog;
        $this->processRecords = $processRecords;
    }

    public function setGateway($gateway)
    {
        $this->gateway = $gateway;
    }

    public function onWebhookAction()
    {
        // Reject unauthenticated callers before any processing (including the testByMollie probe).
        if (!$this->isWebhookRequestAuthenticated()) {
            $this->httpResponse->setHttpResponseCode(401);
            $this->logger->debug(__METHOD__ . ': Unauthenticated webhook request rejected.');
            return;
        }

        if (empty($_GET['order_id']) || empty($_GET['key'])) {
            $this->httpResponse->setHttpResponseCode(400);
            $this->logger->debug(__METHOD__ . ":  No order ID or order key provided.");
            return;
        }

        $order_id = sanitize_text_field(wp_unslash($_GET['order_id']));
        $key = sanitize_text_field(wp_unslash($_GET['key']));
        $paymentId = $this->getPaymentIdFromRequest();
        if (empty($paymentId)) {
            $this->httpResponse->setHttpResponseCode(400);
            $this->logger->debug(__METHOD__ . ': No payment object ID provided.', [true]);
            return;
        }
        $transactionID = sanitize_text_field(wp_unslash($paymentId));
        $this->logger->debug(__METHOD__ . ': Received WC-API webhook with transaction ID: ' . $transactionID);

        $orders = WebhookOrderLookup::find($transactionID);

        if (! $orders) {
            try {
                $expressOrder = $this->resolveExpressPayment->resolve($transactionID);
            } catch (OrderLockTimeout | MollieCallFailed $retryable) {
                // Nothing was written; Mollie retries.
                $this->httpResponse->setHttpResponseCode(503);
                return;
            }
            if ($expressOrder !== null) {
                $orders = [$expressOrder];
            }
        }

        if (! $orders) {
            $this->logger->debug(__METHOD__ . ': No orders found in mollie meta for transaction ID: ' . $transactionID);
            try {
                $this->onWebhookActionFallback($order_id, $key, $transactionID);
                return;
            } catch (OrderLockTimeout) {
                $this->httpResponse->setHttpResponseCode(503);
                return;
            } catch (MollieCallFailed $failure) {
                $this->retryLater($transactionID, $failure);
                return;
            }
        }

        if (count($orders) > 1) {
            $this->logger->debug(__METHOD__ . ': More than one order found for transaction ID: ' . $transactionID);
            return;
        }

        $order = $orders[0];

        if ((int) $order->get_id() !== (int) $order_id) {
            $this->httpResponse->setHttpResponseCode(401);
            $this->logger->debug(__METHOD__ . ":  found order {$order->get_id()} is not the same as provided order $order_id.");
            return;
        }

        if (!$order->key_is_valid($key)) {
            $this->httpResponse->setHttpResponseCode(401);
            $this->logger->debug(__METHOD__ . ":  Invalid key $key for order $order_id.");
            return;
        }

        try {
            if (!$this->doPaymentForOrder($order)) {
                $this->httpResponse->setHttpResponseCode(400);
            }
        } catch (OrderLockTimeout) {
            // Nothing was written; Mollie retries.
            $this->httpResponse->setHttpResponseCode(503);
            return;
        } catch (MollieCallFailed $failure) {
            $this->retryLater($transactionID, $failure);
            return;
        }
        // Status 200
    }

    /**
     * Mollie could not be asked for the payment's status: nothing was written, so Mollie must deliver again.
     */
    private function retryLater(string $transactionId, MollieCallFailed $failure): void
    {
        $this->eventLog->warning('webhook.failed', ['mollie_id' => $transactionId, 'kind' => $failure->kind()]);
        $this->httpResponse->setHttpResponseCode(503);
    }

    /**
     * Authenticate an incoming WC-API webhook request.
     *
     * A request is trusted when it carries EITHER:
     *  - a valid mollie_webhook_secret (used by webhook URLs built after the secret was
     *    introduced), OR
     *  - a valid order_id + order key pair (used by webhook URLs created before the secret
     *    existed, so in-flight payments keep working after an upgrade — the order key is the
     *    per-order secret WooCommerce already relies on).
     *
     * An anonymous caller has neither and is rejected before any lookup or outbound call.
     */
    private function isWebhookRequestAuthenticated(): bool
    {
        $incomingSecret = isset($_GET['mollie_webhook_secret'])
            ? sanitize_text_field(wp_unslash($_GET['mollie_webhook_secret']))
            : null;
        if ($this->container->get(WebhookSecret::class)->check($incomingSecret)) {
            return true;
        }

        if (empty($_GET['order_id']) || empty($_GET['key'])) {
            return false;
        }
        $orderId = sanitize_text_field(wp_unslash($_GET['order_id']));
        $key = sanitize_text_field(wp_unslash($_GET['key']));
        $order = wc_get_order($orderId);

        return $order instanceof WC_Order && $order->key_is_valid($key);
    }

    /**
     * Fallback webhook handler using the old implementation logic without lock mechanism
     *
     * @param string $order_id
     * @param string $key
     * @param string $payment_object_id
     * @return void
     * @throws OrderLockTimeout
     * @throws MollieCallFailed
     */
    public function onWebhookActionFallback(string $order_id, string $key, string $payment_object_id)
    {
        $order = wc_get_order($order_id);

        if (!$order instanceof WC_Order) {
            $this->httpResponse->setHttpResponseCode(404);
            $this->logger->debug(__METHOD__ . ":  Could not find order {$order_id}.");
            return;
        }

        if (!$order->key_is_valid($key)) {
            $this->httpResponse->setHttpResponseCode(401);
            $this->logger->debug(__METHOD__ . ":  Invalid key {$key} for order {$order_id}.");
            return;
        }

        $this->doPaymentForOrder($order, $payment_object_id);
    }

    protected function getPaymentIdFromRequest(): ?string
    {
        return filter_input(INPUT_POST, 'id', FILTER_SANITIZE_SPECIAL_CHARS);
    }

    /**
     * Checks the Mollie payment status for a given WooCommerce order.
     *
     * This method determines if the order requires payment and verifies the payment status by interacting with
     * the Mollie payment objects and gateways. It ensures that payment metadata matches the order and processes
     * additional actions based on the payment status, method, and gateway setup.
     *
     * @param \WC_Order $order The WooCommerce order object to check the payment status for.
     * @return bool Returns true if the payment is valid, if the order does not need payment, or if it is locked.
     *              Returns false if there is a payment issue, the payment cannot be verified, or it was cancelled
     *              and the shopper has not started another one.
     */
    public function checkPaymentForUnpaidOrder(\WC_Order $order): bool
    {
        if (!$order->has_status(['pending'])) {
            return true;
        }

        try {
            return $this->doPaymentForOrder($order) && !$this->waitsAfterCancelledPayment($order->get_id());
        } catch (OrderLockTimeout) {
            // Locked by another request: not known to be unpaid.
            return true;
        } catch (MollieCallFailed $failure) {
            $this->eventLog->warning('order.unpaid.kept', ['order' => $order->get_id(), 'kind' => $failure->kind()]);
            return true;
        }
    }

    /**
     * A cancelled payment leaves the order pending so that the shopper can pay again, and a new payment removes the mark.
     * The order is read again: the webhook handler has just written to its own copy.
     */
    private function waitsAfterCancelledPayment(int $orderId): bool
    {
        $order = wc_get_order($orderId);

        return $order instanceof WC_Order
            && $order->has_status(['pending'])
            && (string) $order->get_meta('_mollie_cancelled_payment_id') !== '';
    }

    /**
     * Processes the payment for a given WooCommerce order.
     *
     * @param \WC_Order $order The order object for which the payment is being processed.
     * @param bool $onReturn asked by the shopper's return: only what PaidReturn settles changes the order
     * @return bool Returns true if the payment was successfully processed, false otherwise.
     * @throws OrderLockTimeout
     * @throws MollieCallFailed Mollie could not be asked for the status (any error but 404); nothing was written.
     */
    public function doPaymentForOrder(\WC_Order $order, $payment_object_id = '', bool $onReturn = false): bool
    {
        $gateway = wc_get_payment_gateway_by_order($order);
        $isMollieGateway = $gateway && mollieWooCommerceIsMollieGateway($gateway->id);
        // Before the fetch: a foreign order costs no Mollie call.
        if (WebhookGuards::decide($isMollieGateway, false, false, '', false) === WebhookGuards::NOT_OURS) {
            $this->logRuleDecided($order, WebhookGuards::NOT_OURS, 'mollie=0');
            return false;
        }
        $this->setGateway($gateway);

        if (empty($payment_object_id)) {
            $payment_object_id = $order->get_transaction_id();
        }
        if (!$payment_object_id) {
            $payment_object_id = $order->get_meta('_mollie_order_id');
        }
        if (!$payment_object_id) {
            $payment_object_id = $order->get_meta('_mollie_payment_id');
        }

        try {
            $payment_object = $this->paymentFactory->getPaymentObject(
                $payment_object_id
            );
            if (!$payment_object) {
                $this->logger->debug(__METHOD__ . ": payment object $payment_object_id not found.", [true]);
                return false;
            }
        } catch (ApiException $exception) {
            $this->logger->debug($exception->getMessage());
            return false;
        }

        $payment = $this->paymentAtMollie($payment_object);
        if (!$payment) {
            $this->logger->debug(__METHOD__ . ": payment $payment_object_id not found.", [true]);
            return false;
        }

        $this->logger->debug($this->gateway->id . ": Mollie payment object {$payment->id} (" . $payment->mode . ") action call for order {$order->get_id()}.");

        $method_name = 'onWebhook' . ucfirst($payment->status);
        $payment_method_title = $this->getPaymentMethodTitle($payment);
        $logMethod = __METHOD__;

        return $this->orderLock->withFreshOrder(
            $order->get_id(),
            function (WC_Order $order) use ($payment, $payment_object, $method_name, $payment_method_title, $logMethod, $onReturn): bool {
                $tracksThisPayment = MolliePaymentAttempt::isCurrentAttempt($order, (string) $payment->id);
                // Mollie's metadata.order_id, written by the plugin at creation: the caller cannot set it.
                $createdForOrder = MolliePaymentAttempt::wasCreatedForOrder($order, $payment);
                $status = isset($payment->status) ? (string) $payment->status : '';

                // Before orderNeedsPayment(), which must not log for a superseded payment.
                if (WebhookGuards::superseded($tracksThisPayment, $createdForOrder, $status)) {
                    $this->logger->debug(
                        $logMethod . ": webhook for superseded payment {$payment->id} (status {$payment->status}) ignored — "
                        . "order {$order->get_id()} is linked to a different attempt."
                    );
                    $this->logRuleDecided($order, WebhookGuards::SUPERSEDED, sprintf(
                        'mollie=1 tracks=0 created=%d status=%s',
                        (int) $createdForOrder,
                        $status
                    ));
                    return true;
                }

                if ($onReturn) {
                    $settles = PaidReturn::settlesOnReturn($order->get_status(), $status);
                    $this->logRuleDecided(
                        $order,
                        $settles ? 'settle' : 'wait',
                        sprintf('order_status=%s status=%s', $order->get_status(), $status),
                        'PaidReturn'
                    );
                    if (!$settles) {
                        return true;
                    }
                }

                $needsPayment = $this->orderNeedsPayment($order);
                $inLinkedMollieOrder = MolliePaymentAttempt::belongsToLinkedMollieOrder($order, $payment);
                $paysOrderTotal = $this->paysOrderTotal($payment, $order);
                $isSubscriptionObject = function_exists('wcs_is_subscription') && wcs_is_subscription($order);
                $verdict = WebhookGuards::decide(
                    true,
                    $tracksThisPayment,
                    $createdForOrder,
                    $status,
                    $needsPayment,
                    $inLinkedMollieOrder,
                    $paysOrderTotal,
                    $isSubscriptionObject
                );
                $this->logRuleDecided($order, $verdict, sprintf(
                    'mollie=1 tracks=%d created=%d status=%s needsPayment=%d paysTotal=%d subscription=%d',
                    (int) $tracksThisPayment,
                    (int) $createdForOrder,
                    $status,
                    (int) $needsPayment,
                    (int) $paysOrderTotal,
                    (int) $isSubscriptionObject
                ));

                if ($verdict === WebhookGuards::NOT_PAYABLE || $verdict === WebhookGuards::PAID_ELSEWHERE) {
                    // Its refunds and chargebacks are not the order's money: they must not change the order.
                    if (WebhookGuards::tookMoney($status)) {
                        $this->recordPaymentNotApplied($order, $payment, $verdict);
                    }
                    return true;
                }

                /**
                 * Filter: accept a paid or authorized payment that is not the order total in its currency.
                 *
                 * @param bool $accept Default false: the order stays unpaid.
                 * @param WC_Order $order The order, read under the lock.
                 * @param Payment|Order $payment The payment as Mollie returned it.
                 */
                if (
                    $verdict === WebhookGuards::AMOUNT_MISMATCH
                    && !(bool) apply_filters($this->pluginId . '_accept_paid_amount_mismatch', false, $order, $payment)
                ) {
                    $this->recordPaymentNotApplied($order, $payment, WebhookGuards::AMOUNT_MISMATCH);
                    return true;
                }

                if ($verdict === WebhookGuards::SETTLED) {
                    $this->handlePaidOrderWebhook($order, $payment);
                    $this->processRefunds($order, $payment);
                    $this->processChargebacks($order, $payment);
                    if (
                        $order->get_status() === 'processing'
                        && method_exists($payment, 'isCompleted')
                        && $payment->isCompleted()
                        && method_exists($this->webhookHandler, 'onWebhookCompleted')
                    ) {
                        $this->webhookHandler->onWebhookCompleted($order, $payment, $payment_method_title, $payment_object);
                    }
                    return true;
                }

                if ($payment->method === 'paypal' && isset($payment->billingAddress) && $this->isOrderButtonPayment($order)) {
                    $this->logger->debug($this->gateway->id . ": updating address from express button");
                    $this->setBillingAddressAfterPayment($payment, $order);
                }

                if (method_exists($this->webhookHandler, $method_name)) {
                    do_action($this->pluginId . '_before_webhook_payment_action', $payment, $order);
                    $this->webhookHandler->{$method_name}($order, $payment, $payment_method_title, $payment_object);
                    $this->holdOrderForPendingPayment($order, $status, (string) ($payment->method ?? ''));
                } else {
                    $order->add_order_note(sprintf(
                       /* translators: Placeholder 1: payment method title, placeholder 2: payment status, placeholder 3: payment ID */
                        __('%1$s payment %2$s (%3$s), not processed.', 'mollie-payments-for-woocommerce'),
                        $this->gateway->method_title,
                        $payment->status,
                        $payment->id . ($payment->mode === 'test' ? (' - ' . __('test mode', 'mollie-payments-for-woocommerce')) : '')
                    ));
                    return false;
                }

                do_action($this->pluginId . '_after_webhook_action', $payment, $order);

                return true;
            }
        );
    }

    private function holdOrderForPendingPayment(WC_Order $order, string $paymentStatus, string $paymentMethod): void
    {
        if ($paymentStatus !== 'pending') {
            return;
        }

        $orderStatus = (string) $order->get_status();
        $initialOrderStatus = $this->initialOrderStatusOf($order);
        $holds = PendingPaymentHold::holds($paymentStatus, $paymentMethod, $orderStatus, $initialOrderStatus);
        $this->eventLog->info('rule.decided', [
            'order' => $order->get_id(),
            'rule' => 'PendingPaymentHold',
            'verdict' => $holds ? 'hold' : 'keep',
            'inputs' => sprintf(
                'status=%s method=%s order_status=%s initial=%s',
                $paymentStatus,
                $paymentMethod,
                $orderStatus,
                $initialOrderStatus
            ),
        ]);

        if ($holds) {
            $this->updateOrderStatus(
                $order,
                SharedDataDictionary::STATUS_ON_HOLD,
                __('Awaiting payment confirmation.', 'mollie-payments-for-woocommerce') . "\n"
            );
        }
    }

    /**
     * The status the order's method starts its orders in, as the payment processor reads it.
     */
    private function initialOrderStatusOf(WC_Order $order): string
    {
        $gateway = wc_get_payment_gateway_by_order($order);
        if (!$gateway instanceof \WC_Payment_Gateway) {
            return '';
        }
        try {
            $paymentMethod = $this->container->get('payment_gateway.getPaymentMethod')($gateway->id);
        } catch (\Throwable $notFound) {
            return '';
        }
        if (!$paymentMethod instanceof PaymentMethodI) {
            return '';
        }

        $initialOrderStatus = apply_filters(
            $this->pluginId . '_initial_order_status',
            $paymentMethod->getInitialOrderStatus()
        );

        return (string) apply_filters(
            $this->pluginId . '_initial_order_status_' . $paymentMethod->getProperty('id'),
            $initialOrderStatus
        );
    }

    /**
     * Once per payment: a redelivery, or a later refund of it, finds the question already open.
     *
     * @param Payment|Order $payment
     */
    private function recordPaymentNotApplied(WC_Order $order, $payment, string $reason): void
    {
        $stored = $this->processRecords->read($order);
        $record = $stored->withOpen($reason, (string) $payment->id);
        if ($record->open() === $stored->open()) {
            return;
        }
        $this->processRecords->write($order, $record);
        $order->save();

        $amount = (string) ($payment->amount->value ?? '');
        $currency = (string) ($payment->amount->currency ?? '');
        $order->add_order_note(strtr(
            /* translators: {payment} payment id, {amount} {currency} its amount, {reason} reason code. */
            __('Mollie payment {payment} ({amount} {currency}) was not applied to this order ({reason}). Check it in your Mollie dashboard and refund it or handle it by hand.', 'mollie-payments-for-woocommerce'),
            ['{payment}' => (string) $payment->id, '{amount}' => $amount, '{currency}' => $currency, '{reason}' => $reason]
        ));
        $this->eventLog->warning('payment.not_applied', [
            'order' => $order->get_id(),
            'mollie_id' => (string) $payment->id,
            'status' => (string) $payment->status,
            'amount' => $amount,
            'currency' => $currency,
            'reason' => $reason,
        ]);
    }

    /**
     * Whether Mollie's amount is the order total in the order currency; unreadable on either side is no.
     *
     * @param Payment|Order $payment
     */
    private function paysOrderTotal($payment, WC_Order $order): bool
    {
        $paid = $this->mollieAmount($payment->amount ?? null);
        $total = $this->wooCommerceAmount($order);

        return $paid !== null && $total !== null && $total->isSameAs($paid);
    }

    /**
     * Null when Mollie answers 404.
     *
     * @param MolliePayment|MollieOrder $paymentObject
     * @return Payment|Order|null
     * @throws MollieCallFailed Mollie could not be asked: any other error, or no answer.
     */
    private function paymentAtMollie($paymentObject)
    {
        try {
            return $paymentObject->fetchPaymentObject($paymentObject->data());
        } catch (ApiException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only the code is read; the message is fixed
            $failure = MollieCallFailed::fromRead($exception);
            if ($failure->kind() !== MollieCallFailed::NOT_FOUND) {
                throw $failure;
            }

            return null;
        }
    }

    private function logRuleDecided(WC_Order $order, string $verdict, string $inputs, string $rule = 'WebhookGuards'): void
    {
        $this->eventLog->info('rule.decided', [
            'order' => $order->get_id(),
            'rule' => $rule,
            'verdict' => $verdict,
            'inputs' => $inputs,
        ]);
    }

    /**
     * @param \WC_Order $order
     * @param $payment
     */
    public function handlePaidOrderWebhook(\WC_Order $order, $payment)
    {
        $order_id = $order->get_id();

        $this->logger->debug(
            __METHOD__ . ' - ' . $order_id
            . ": Order does not need a payment by Mollie (payment {$payment->id}).",
            [true]
        );
    }

    /**
     * @param WC_Order $order
     *
     * @return bool
     */
    public function orderNeedsPayment(WC_Order $order)
    {
        $order_id = $order->get_id();
        $gateway = wc_get_payment_gateway_by_order($order);
        $paymentMethod = $this->container->get('payment_gateway.getPaymentMethod')($gateway->id);

        $paidByOtherGateway = (bool) $this->isOrderPaidByOtherGateway($order);
        $paidAndProcessed = (bool) $this->isOrderPaidAndProcessed($order);
        $authorized = '1' === $order->get_meta('_mollie_authorized');
        $wcNeedsPayment = $order->needs_payment();
        $onHoldAsInitialStatus = $paymentMethod->getInitialOrderStatus() === SharedDataDictionary::STATUS_ON_HOLD
            && $order->has_status(SharedDataDictionary::STATUS_ON_HOLD);

        $needsPayment = WebhookGuards::needsPayment(
            $paidByOtherGateway,
            $paidAndProcessed,
            $authorized,
            $wcNeedsPayment,
            $onHoldAsInitialStatus
        );

        $checksInRuleOrder = [
            [$paidByOtherGateway, 'no, previously processed by other (non-Mollie) gateway.', [true]],
            [!$paidAndProcessed, 'yes, order not previously processed by Mollie gateway.', [true]],
            [$authorized, 'yes, order is authorized.', []],
            [$wcNeedsPayment, 'yes, WooCommerce thinks order needs payment.', [true]],
            [$onHoldAsInitialStatus, 'yes, has status On-Hold. ', [true]],
        ];
        foreach ($checksInRuleOrder as [$matched, $line, $context]) {
            if ($matched) {
                $this->logger->debug(
                    __METHOD__ . ' ' . $gateway->id . ': Order ' . $order_id . ' orderNeedsPayment check: ' . $line,
                    $context
                );
                break;
            }
        }

        return $needsPayment;
    }

    /**
     * @return bool
     */
    protected function isOrderPaidAndProcessed(WC_Order $order)
    {
        return $order->get_meta('_mollie_paid_and_processed', true);
    }

    /**
     * @return bool
     */
    protected function isOrderPaidByOtherGateway(WC_Order $order)
    {
        return $order->get_meta('_mollie_paid_by_other_gateway', true);
    }

    /**
     * @param WC_Order $order
     * @param Payment|Order $payment
     */
    protected function processRefunds(WC_Order $order, $payment)
    {
        $orderId = $order->get_id();

        // Debug log ID (order id/payment id)
        $logId = "order {$orderId} / payment{$payment->id}";

        // Add message to log
        $this->logger->debug(__METHOD__ . " called for {$logId}");
        $hasLineRefund = $this->hasLineRefund($payment);

        // Make sure there are refunds to process at all
        if (empty($payment->_links->refunds) && !$hasLineRefund) {
            $this->logger->debug(
                __METHOD__ . ": No refunds to process for {$logId}",
                [true]
            );

            return;
        }

        $refundIds = $this->findRefundIds($payment);
        // Check for new refund
        $this->logger->debug(
            __METHOD__ . " All refund IDs for {$logId}: " . wp_json_encode(
                $refundIds
            )
        );

        // Get possibly already processed refunds
        $processedRefundIds = $this->getProcessedRefundIds($order, $logId);

        // Order the refund arrays by value (refund ID)
        asort($refundIds);
        asort($processedRefundIds);

        // Check if no new refunds need processing return
        if ($refundIds === $processedRefundIds) {
            $this->logger->debug(
                __METHOD__ . " No new refunds, stop processing for {$logId}"
            );
            return;
        }
        // There are new refunds.
        $refundsToProcess = array_diff($refundIds, $processedRefundIds);
        $this->logger->debug(
            __METHOD__
            . " Refunds that need to be processed for {$logId}: "
            . wp_json_encode($refundsToProcess)
        );
        $order = wc_get_order($orderId);

        $this->notifyProcessedRefunds($refundsToProcess, $logId, $order, $processedRefundIds);

        $order->save();
        $this->processUpdateStateRefund($order, $payment);
        $this->logger->debug(
            __METHOD__ . " Updated state for order {$orderId}"
        );

        do_action(
            $this->pluginId . '_refunds_processed',
            $payment,
            $order
        );
    }

    /**
     * @param WC_Order $order
     * @param Payment|Order $payment
     */
    protected function processChargebacks(WC_Order $order, $payment)
    {
        $orderId = $order->get_id();

        // Debug log ID (order id/payment id)
        $logId = "order {$orderId} / payment {$payment->id}";

        // Add message to log
        $this->logger->debug(__METHOD__ . " called for {$logId}");

        // Make sure there are chargebacks to process at all
        if (empty($payment->_links->chargebacks)) {
            $this->logger->debug(
                __METHOD__ . ": No chargebacks to process for {$logId}",
                [true]
            );

            return;
        }

        // Check for new chargeback
        try {
            // Get all chargebacks for this payment
            $chargebacks = $payment->chargebacks();

            // Collect all chargeback IDs in one array
            $chargebackIds = [];
            foreach ($chargebacks as $chargeback) {
                $chargebackIds[] = $chargeback->id;
            }

            $this->logger->debug(
                __METHOD__ . " All chargeback IDs for {$logId}: " . wp_json_encode(
                    $chargebackIds
                )
            );

            // Get possibly already processed chargebacks
            if ($order->meta_exists('_mollie_processed_chargeback_ids')) {
                $processedChargebackIds = $order->get_meta(
                    '_mollie_processed_chargeback_ids',
                    true
                );
            } else {
                $processedChargebackIds = [];
            }

            $this->logger->debug(
                __METHOD__ . " Already processed chargebacks for {$logId}: "
                . wp_json_encode($processedChargebackIds)
            );

            // Check if there are new chargebacks that need processing
            $chargebacksToProcess = array_diff($chargebackIds, $processedChargebackIds);
            if (!$chargebacksToProcess) {
                // No new chargebacks, stop processing.
                $this->logger->debug(
                    __METHOD__
                    . " No new chargebacks, stop processing for {$logId}"
                );

                return;
            }
            $this->logger->debug(
                __METHOD__
                . " Chargebacks that need to be processed for {$logId}: "
                . wp_json_encode($chargebacksToProcess)
            );

            $order = wc_get_order($orderId);

            // Update order notes, add message about chargeback
            foreach ($chargebacksToProcess as $chargebackToProcess) {
                $this->logger->debug(
                    __METHOD__
                    . " New chargeback {$chargebackToProcess} for {$logId}. Order note and order status updated."
                );
                $order->add_order_note(
                    sprintf(
                    /* translators: Placeholder 1: Chargeback to process id. */
                        __(
                            'New chargeback %s processed! Order note and order status updated.',
                            'mollie-payments-for-woocommerce'
                        ),
                        $chargebackToProcess
                    )
                );

                $processedChargebackIds[] = $chargebackToProcess;
            }

            //
            // Update order status and add general note
            //

            // New order status
            $newOrderStatus = SharedDataDictionary::STATUS_ON_HOLD;

            // Overwrite plugin-wide
            $newOrderStatus = apply_filters($this->pluginId . '_order_status_on_hold', $newOrderStatus);

            // Overwrite gateway-wide
            $newOrderStatus = apply_filters(
                $this->pluginId . "_order_status_on_hold_{$this->gateway->id}",
                $newOrderStatus
            );

            $paymentMethodTitle = $this->getPaymentMethodTitle($payment);

            // Update order status for order with charged_back payment, don't restore stock
            $this->updateOrderStatus(
                $order,
                $newOrderStatus,
                sprintf(
                /* translators: Placeholder 1: payment method title, placeholder 2: payment ID */
                    __(
                        '%1$s payment charged back via Mollie (%2$s). You will need to manually review the payment (and adjust product stocks if you use it).',
                        'mollie-payments-for-woocommerce'
                    ),
                    $paymentMethodTitle,
                    $payment->id . ($payment->mode === 'test' ? (' - ' . __(
                        'test mode',
                        'mollie-payments-for-woocommerce'
                    )) : '')
                ),
                $restoreStock = false
            );

            // Send a "Failed order" email to notify the admin
            $emails = WC()->mailer()->get_emails();
            if (
                !empty($emails) && !empty($orderId)
                && !empty($emails['WC_Email_Failed_Order'])
            ) {
                // phpstan:ignore [wc-stub] WC_Email subclass accessed via mailer array; trigger() not typed on WC_Email base class in stubs
                // @phpstan-ignore-next-line
                $emails['WC_Email_Failed_Order']->trigger($orderId);
            }

            $order->update_meta_data(
                '_mollie_processed_chargeback_ids',
                $processedChargebackIds
            );
            $this->logger->debug(
                __METHOD__
                . " Updated, all processed chargebacks for {$logId}: "
                . wp_json_encode($processedChargebackIds)
            );

            $order->save();

            //
            // Check if this is a renewal order, and if so set subscription to "On-Hold"
            //

            // Do extra checks if WooCommerce Subscriptions is installed
            if (
                class_exists('WC_Subscriptions')
                && class_exists(
                    'WC_Subscriptions_Admin'
                )
            ) {
                // Also store it on the subscriptions being purchased or paid for in the order
                if (wcs_order_contains_subscription($orderId)) {
                    $subscriptions = wcs_get_subscriptions_for_order($orderId);
                } elseif (wcs_order_contains_renewal($orderId)) {
                    $subscriptions = wcs_get_subscriptions_for_renewal_order(
                        $orderId
                    );
                } else {
                    $subscriptions = [];
                }

                foreach ($subscriptions as $subscription) {
                    $this->updateOrderStatus(
                        $subscription,
                        $newOrderStatus,
                        sprintf(
                        /* translators: Placeholder 1: payment method title, placeholder 2: payment ID */
                            __(
                                '%1$s payment charged back via Mollie (%2$s). Subscription status updated, please review (and adjust product stocks if you use it).',
                                'mollie-payments-for-woocommerce'
                            ),
                            $paymentMethodTitle,
                            $payment->id . ($payment->mode === 'test' ? (' - '
                                . __(
                                    'test mode',
                                    'mollie-payments-for-woocommerce'
                                )) : '')
                        ),
                        $restoreStock = false
                    );
                }
            }

            do_action(
                $this->pluginId . '_chargebacks_processed',
                $payment,
                $order
            );

            return;
        } catch (\Mollie\Api\Exceptions\ApiException $e) {
            $this->logger->debug(
                __FUNCTION__ . ": Could not load chargebacks for $payment->id: "
                . $e->getMessage() . ' (' . get_class($e) . ')'
            );
        }
    }

    /**
     * Check if there is a refund inside an order line
     *
     * @param $payment
     * @return bool
     */
    protected function hasLineRefund($payment): bool
    {
        return !empty($payment->_embedded->refunds);
    }

    /**
     * Find the Ids of the refunds
     *
     * @param $payment
     * @return array
     */
    protected function findRefundIds($payment): array
    {
        if (empty($payment->_links->refunds)) {
            return $this->findRefundIdsByLine($payment);
        }
        return $this->findRefundIdsByLinks($payment);
    }

    /**
     * Find refund ids inside an order line
     *
     * @param $payment
     * @return array
     */
    protected function findRefundIdsByLine($payment): array
    {
        return array_map(static function ($refund) {
            return $refund->id;
        }, $payment->_embedded->refunds);
    }

    /**
     * calculate refund amount inside order lines
     *
     * @param $payment
     * @return float
     */
    protected function calculateRefundByLine($payment): float
    {
        $refundAmount = 0.0;
        $refunds = $payment->_embedded->refunds;
        foreach ($refunds as $refund) {
            $refundAmount += (float)$refund->amount->value;
        }
        return $refundAmount;
    }

    /**
     * Check if there is a refund inside an order line
     *
     * @param $payment
     * @return array
     */
    protected function findRefundIdsByLinks($payment): array
    {
        $refundIds = [];
        try {
            // Get all refunds for this payment
            $refunds = $payment->refunds();
            foreach ($refunds as $refund) {
                $refundIds[] = $refund->id;
            }
        } catch (\Mollie\Api\Exceptions\ApiException $e) {
            $this->logger->debug(
                __FUNCTION__
                . " : Could not load refunds for {$payment->id}: {$e->getMessage()}"
                . ' (' . get_class($e) . ')'
            );
        }
        return $refundIds;
    }

    /**
     * @param Order $payment
     * @param WC_Order $order
     */
    protected function setBillingAddressAfterPayment($payment, $order)
    {
        // Only the fields Mollie supplied are written.
        $order->set_address(AddressMapping::toWooCommerce((array) $payment->billingAddress), 'billing');
    }

    /**
     * @param Payment|Order $payment
     *
     * @return bool
     */
    protected function isPartialRefund($payment)
    {
        if ($payment->amountRefunded === null) {
            return (float)($payment->amount->value - $this->calculateRefundByLine($payment)) !== 0.0;
        }
        return (float)($payment->amount->value - $payment->amountRefunded->value) !== 0.0;
    }

    /**
     * @param WC_Order $order
     * @param Payment|Order $payment
     */
    protected function processUpdateStateRefund(WC_Order $order, $payment)
    {
        if (!$this->isPartialRefund($payment)) {
            $this->updateStateRefund(
                $order,
                $payment,
                SharedDataDictionary::STATUS_REFUNDED,
                '_order_status_refunded'
            );
        }
    }

    /**
     * @param WC_Order $order
     * @param Payment|Order $payment
     * @param                                                         $newOrderStatus
     * @param                                                         $refundType
     */
    protected function updateStateRefund(
        WC_Order $order,
        $payment,
        $newOrderStatus,
        $refundType
    ) {
        // Overwrite plugin-wide
        $newOrderStatus = apply_filters(
            $this->pluginId . $refundType,
            $newOrderStatus
        );

        // Overwrite gateway-wide
        $newOrderStatus = apply_filters(
            $this->pluginId . $refundType . $this->gateway->id,
            $newOrderStatus
        );
        // New order status
        $note = $this->renderNote($payment, $refundType);
        $this->updateOrderStatus(
            $order,
            $newOrderStatus,
            $note,
            $restoreStock = false
        );
    }

    /**
     * @param $payment
     * @param $refundType
     *
     * @return string
     */
    protected function renderNote($payment, $refundType)
    {
        $paymentMethodTitle = $this->getPaymentMethodTitle($payment);
        $paymentTestModeNote = $this->paymentTestModeNote($payment);

        return sprintf(
        /* translators: Placeholder 1: payment method title, placeholder 2: payment ID */
            __(
                '%1$s payment %2$s via Mollie (%3$s %4$s). You will need to manually review the payment (and adjust product stocks if you use it).',
                'mollie-payments-for-woocommerce'
            ),
            $paymentMethodTitle,
            $refundType,
            $payment->id,
            $paymentTestModeNote
        );
    }

    protected function paymentTestModeNote($payment)
    {
        $note = __('test mode', 'mollie-payments-for-woocommerce');
        $note = $payment->mode === 'test' ? " - {$note}" : '';

        return $note;
    }

    //refactor

    /**
     * @param $payment
     * @return string
     */
    protected function getPaymentMethodTitle($payment)
    {
        $payment_method_title = '';
        // Mollie reports Apple Pay and Google Pay as creditcard: the wallet tells them apart.
        $wallets = $this->container->get('express.config')['wallets'];
        $wallet = isset($payment->details->wallet) ? (string) $payment->details->wallet : null;

        if (
            'mollie_wc_gateway_' . $payment->method === $this->gateway->id
            || FirstSight::walletGateway((string) $payment->method, $wallet, $wallets, [$this->gateway->id])
                === $this->gateway->id
        ) {
            $payment_method_title = $this->gateway->method_title;
        }
        return $payment_method_title;
    }

    /**
     * @param \WC_Order $order
     * @param string $new_status
     * @param string $note
     * @param bool $restore_stock
     */
    public function updateOrderStatus(\WC_Order $order, $new_status, $note = '', $restore_stock = true)
    {
        $order->update_status($new_status, $note);

        switch ($new_status) {
            case SharedDataDictionary::STATUS_ON_HOLD:
                if ($restore_stock === true) {
                    if (!$order->get_meta('_order_stock_reduced', true)) {
                        // Reduce order stock
                        wc_reduce_stock_levels($order->get_id());

                        $this->logger->debug(__METHOD__ . ":  Stock for order {$order->get_id()} reduced.");
                    }
                }

                break;

            case SharedDataDictionary::STATUS_PENDING:
            case SharedDataDictionary::STATUS_FAILED:
            case SharedDataDictionary::STATUS_CANCELLED:
                if ($order->get_meta('_order_stock_reduced', true)) {
                    // Restore order stock
                    $this->data->restoreOrderStock($order);

                    $this->logger->debug(__METHOD__ . " Stock for order {$order->get_id()} restored.");
                }

                break;
        }
    }

    /**
     * @param WC_Order $order
     * @param string $logId
     * @return array|mixed|string|void
     */
    protected function getProcessedRefundIds(WC_Order $order, string $logId)
    {
        if ($order->meta_exists('_mollie_processed_refund_ids')) {
            $processedRefundIds = $order->get_meta(
                '_mollie_processed_refund_ids',
                true
            );
        } else {
            $processedRefundIds = [];
        }

        $this->logger->debug(
            __METHOD__ . " Already processed refunds for {$logId}: "
            . wp_json_encode($processedRefundIds)
        );
        return $processedRefundIds;
    }

    /**
     * @param array $refundsToProcess
     * @param string $logId
     * @param $order
     * @param $processedRefundIds
     * @return mixed
     */
    protected function notifyProcessedRefunds(array $refundsToProcess, string $logId, $order, $processedRefundIds)
    {
        foreach ($refundsToProcess as $refundToProcess) {
            $this->logger->debug(
                __METHOD__
                . " New refund {$refundToProcess} processed in Mollie Dashboard for {$logId} Order note added, but order not updated."
            );
            $order->add_order_note(
                sprintf(
                /* translators: Placeholder 1: Refund to process id. */
                    __(
                        'New refund %s processed in Mollie Dashboard! Order note added, but order not updated.',
                        'mollie-payments-for-woocommerce'
                    ),
                    $refundToProcess
                )
            );

            $processedRefundIds[] = $refundToProcess;
        }

        $order->update_meta_data(
            '_mollie_processed_refund_ids',
            $processedRefundIds
        );
        $this->logger->debug(
            __METHOD__ . " Updated, all processed refunds for {$logId}: "
            . wp_json_encode($processedRefundIds)
        );
        return $processedRefundIds;
    }

    protected function isOrderButtonPayment(WC_Order $order): bool
    {
        return $order->get_meta('_mollie_payment_method_button') === 'PayPalButton';
    }

    public function getKeyFromRedirectUrl($redirectUrl): string
    {
        $parsedUrl = wp_parse_url($redirectUrl);

        if (empty($parsedUrl['query'])) {
            return '';
        }

        parse_str($parsedUrl['query'], $queryParams);

        return isset($queryParams['key']) ? sanitize_text_field($queryParams['key']) : '';
    }

    public function getOrderIdFromRedirectUrl($redirectUrl): string
    {
        $parsedUrl = wp_parse_url($redirectUrl);

        if (empty($parsedUrl['query'])) {
            return '';
        }

        parse_str($parsedUrl['query'], $queryParams);

        return isset($queryParams['order_id']) ? sanitize_text_field($queryParams['order_id']) : '';
    }

    /**
     * @throws MollieCallFailed Mollie could not be asked for the payment (any error but 404).
     */
    public function getRedirectUrlFromPaymentObject($transactionID): string
    {
        try {
            $payment_object = $this->paymentFactory->getPaymentObject(
                $transactionID
            );
            if (!$payment_object) {
                $this->logger->debug(__METHOD__ . ": payment object $transactionID not found.", [true]);
                return '';
            }
        } catch (ApiException $exception) {
            $this->logger->debug($exception->getMessage());
            return '';
        }
        $payment = $this->paymentAtMollie($payment_object);
        if (!$payment) {
            $this->logger->debug(__METHOD__ . ": payment $transactionID not found.", [true]);
            return '';
        }
        if (!is_string($payment->redirectUrl) || $payment->redirectUrl === '') {
            $this->logger->debug(__METHOD__ . ": payment $transactionID has no redirect URL.", [true]);
            return '';
        }
        return $payment->redirectUrl;
    }

    /**
     * The order a Mollie order names in its metadata, for a webhook that found no order linked to it
     * and no redirectUrl to follow. Mollie charges an Apple Pay token when the order is created and
     * calls at once, before the checkout request has linked it, and answers a token order without a
     * redirectUrl. The data comes from Mollie, which the plugin just asked; payments (tr_) are never
     * matched this way (UnlinkedPaymentMatch).
     *
     * @throws MollieCallFailed Mollie could not be asked for the order (any error but 404).
     */
    public function orderNamedByPayment(string $transactionID): ?WC_Order
    {
        $isMollieOrder = strpos($transactionID, 'ord_') === 0;
        $mollieOrder = null;
        if ($isMollieOrder) {
            try {
                $paymentObject = $this->paymentFactory->getPaymentObject($transactionID);
                $mollieOrder = $paymentObject ? $this->paymentAtMollie($paymentObject) : null;
            } catch (ApiException $exception) {
                return null;
            }
        }
        $metadata = isset($mollieOrder->metadata) ? (array) $mollieOrder->metadata : [];
        $orderId = isset($metadata['order_id']) && is_scalar($metadata['order_id']) ? (int) $metadata['order_id'] : 0;
        $order = $orderId > 0 ? wc_get_order($orderId) : false;
        $order = $order instanceof WC_Order ? $order : null;
        $gateway = $order ? wc_get_payment_gateway_by_order($order) : false;
        $verdict = UnlinkedPaymentMatch::admit(
            $isMollieOrder && $mollieOrder !== null,
            $orderId,
            $order !== null,
            $order !== null && (string) ($mollieOrder->orderNumber ?? '') === (string) $order->get_order_number(),
            $gateway && mollieWooCommerceIsMollieGateway($gateway->id),
            $order !== null && $order->needs_payment(),
            $this->mollieAmount($mollieOrder->amount ?? null),
            $order ? $this->wooCommerceAmount($order) : null
        );
        $this->eventLog->info('rule.decided', [
            'order' => $orderId,
            'mollie_id' => $transactionID,
            'rule' => 'UnlinkedPaymentMatch',
            'verdict' => $verdict instanceof Admit ? 'admit' : $verdict->code(),
        ]);

        return $verdict instanceof Admit ? $order : null;
    }

    /**
     * @param mixed $amount Mollie's {value, currency}, as an object or an array
     */
    private function mollieAmount($amount): ?Money
    {
        $amount = is_object($amount) ? (array) $amount : $amount;
        if (!is_array($amount) || !isset($amount['value'], $amount['currency'])) {
            return null;
        }
        try {
            return Money::fromDecimal((string) $amount['value'], (string) $amount['currency']);
        } catch (\InvalidArgumentException $unreadable) {
            return null;
        }
    }

    private function wooCommerceAmount(WC_Order $order): ?Money
    {
        try {
            return WooCommerceAmount::toMoney($order->get_total(), $order->get_currency());
        } catch (\InvalidArgumentException $unreadable) {
            return null;
        }
    }
}
