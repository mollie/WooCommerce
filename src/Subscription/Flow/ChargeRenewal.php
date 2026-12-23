<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Subscription\Flow;

use InvalidArgumentException;
use Mollie\Api\Resources\Payment;
use Mollie\WooCommerce\Log\EventLog;
use Mollie\WooCommerce\Payment\OrderLock;
use Mollie\WooCommerce\Payment\OrderLockTimeout;
use Mollie\WooCommerce\Payment\PaymentFactory;
use Mollie\WooCommerce\Payment\ProcessRecordStore;
use Mollie\WooCommerce\Payment\Rules\PaymentOfOrder;
use Mollie\WooCommerce\SDK\IdempotencyKey;
use Mollie\WooCommerce\SDK\MollieApi;
use Mollie\WooCommerce\SDK\MollieCallFailed;
use Mollie\WooCommerce\Subscription\Rules\RenewalChargeDecision;
use WC_Order;

/**
 * Charges a renewal once: under the order's lock it asks Mollie about earlier charges first.
 */
final class ChargeRenewal
{
    private const FLOW = 'renewal';
    private const COMMAND = 'renewal.charge';
    private const INTENT = 'subscription.renewal.charge.v1';
    private const FAILED = 'failed';

    public function __construct(
        private OrderLock $lock,
        private MollieApi $mollie,
        private ProcessRecordStore $records,
        private PaymentFactory $paymentFactory,
        private EventLog $log
    ) {
    }

    /**
     * @param string $methodTitle The gateway's title, for the note of a charge that failed.
     * @param callable(): array<string, mixed> $requestData Builds the payment request; called only when the renewal is charged.
     *                                                      What it throws reaches the caller with nothing written.
     */
    public function run(int $renewalOrderId, string $customerId, string $methodTitle, callable $requestData): \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome
    {
        $started = microtime(true);
        $this->log->step(self::FLOW . '.started', ['order' => $renewalOrderId, 'entry' => 'schedule']);
        $result = self::FAILED;
        try {
            $outcome = $this->lock->withFreshOrder(
                $renewalOrderId,
                fn (WC_Order $order): \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome => $this->chargeOnce($order, $customerId, $methodTitle, $requestData)
            );
            $result = $outcome->kind();

            return $outcome;
        } catch (OrderLockTimeout) {
            $result = \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::BUSY;

            return \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::busy();
        } finally {
            $this->log->step(self::FLOW . '.finished', [
                'order' => $renewalOrderId,
                'result' => $result,
                'ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
            $this->log->flush(in_array($result, [self::FAILED, \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::UNKNOWN, \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::NOT_RECORDED, \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::UNVERIFIED], true));
        }
    }

    /**
     * @param callable(): array<string, mixed> $requestData
     */
    private function chargeOnce(WC_Order $order, string $customerId, string $methodTitle, callable $requestData): \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome
    {
        [$linkedStatus, $linkedOwn, $linkedReadFailed] = $this->readLinked($order);

        // A record that cannot be read may hold an open attempt, so Mollie is asked before charging.
        $attemptOpen = $this->records->unreadable($order) || $this->records->read($order)->inFlight(self::COMMAND) !== null;
        $candidates = [];
        $searchFailed = false;
        if (RenewalChargeDecision::needsSearch($attemptOpen, $linkedReadFailed)) {
            try {
                $candidates = $this->mollie->paymentsOfOrderForCustomer($customerId, $order->get_id(), $this->searchFloor($order));
            } catch (MollieCallFailed | InvalidArgumentException) {
                $searchFailed = true;
            }
        }

        $statuses = array_map(static fn (Payment $payment): string => (string) $payment->status, $candidates);
        $position = RenewalChargeDecision::decisivePosition($statuses);
        $found = $position === null ? null : $candidates[$position];
        $foundStatus = $position === null ? null : $statuses[$position];
        $verdict = RenewalChargeDecision::decide($linkedStatus, $linkedReadFailed, $attemptOpen, $foundStatus, $searchFailed);
        $this->log->info('rule.decided', [
            'order' => $order->get_id(),
            'rule' => 'RenewalChargeDecision',
            'verdict' => $verdict,
            'inputs' => sprintf(
                'linked=%s linked_own=%s linked_read_failed=%s attempt_open=%s found=%s search_failed=%s',
                (string) $linkedStatus,
                self::yesNo($linkedOwn),
                self::yesNo($linkedReadFailed),
                self::yesNo($attemptOpen),
                (string) $foundStatus,
                self::yesNo($searchFailed)
            ),
        ]);

        if ($verdict === RenewalChargeDecision::SKIP_UNVERIFIED) {
            return $this->failUnverified($order, $methodTitle, $linkedReadFailed);
        }
        if ($verdict === RenewalChargeDecision::ADOPT && $found instanceof Payment) {
            return $this->adopt($order, $found);
        }
        if ($verdict !== RenewalChargeDecision::CHARGE) {
            return \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::skipped();
        }

        return $this->charge($order, $methodTitle, $requestData());
    }

    /**
     * WooCommerce Subscriptions copies the subscription's payment id onto a renewal it retries:
     * a payment of another order says nothing about this one, so its status is not passed on.
     *
     * @return array{0: ?string, 1: bool, 2: bool} Status of the linked payment of this order, whether it is of this order, whether the read failed.
     */
    private function readLinked(WC_Order $order): array
    {
        $linkedId = (string) $order->get_meta('_mollie_payment_id');
        if ($linkedId === '') {
            return [null, false, false];
        }
        try {
            $linked = $this->mollie->payment($linkedId);
        } catch (MollieCallFailed | InvalidArgumentException) {
            return [null, false, true];
        }
        $own = PaymentOfOrder::positionsIn([$linked->orderId()], $order->get_id()) !== [];

        return [$own ? $linked->status() : null, $own, false];
    }

    /**
     * A renewal left pending ends the WooCommerce Subscriptions retries, so it fails and the next retry asks Mollie again.
     * A payment already under way still settles the order through its webhook.
     */
    private function failUnverified(WC_Order $order, string $methodTitle, bool $linkedReadFailed): \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome
    {
        $this->log->warning('renewal.unverified', [
            'order' => $order->get_id(),
            'reason' => $linkedReadFailed ? 'linked_unreadable' : 'search_unreadable',
        ]);
        $this->markFailed(
            $order,
            $methodTitle,
            __('Mollie could not be checked for an earlier charge of this renewal, so it was not charged. Mollie is checked again before this renewal is charged.', 'mollie-payments-for-woocommerce')
        );

        return \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::unverified();
    }

    /**
     * The note tells the merchant why a failed renewal order was not charged again.
     */
    private function adopt(WC_Order $order, Payment $found): \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome
    {
        if ($this->linkThenCloseAttempt($order, $found)) {
            $order->add_order_note(sprintf(
                /* translators: Placeholder 1: Mollie payment id */
                __('Mollie already holds payment %s for this renewal, so it is linked to the order and not charged again. Its status at Mollie updates the order.', 'mollie-payments-for-woocommerce'),
                (string) $found->id
            ));
        }

        return \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::adopted();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function charge(WC_Order $order, string $methodTitle, array $data): \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome
    {
        $record = $this->records->read($order);
        $attempt = $record->attempts(self::COMMAND) + 1;
        // Written before the call: if its answer is lost, the next run knows to ask Mollie first.
        $this->records->write($order, $record->withAttempts(self::COMMAND, $attempt)->withInFlight(self::COMMAND, $attempt));
        $order->save();
        if ($this->records->read($this->reread($order))->inFlight(self::COMMAND) !== $attempt) {
            return \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::notRecorded();
        }

        $key = IdempotencyKey::for(self::INTENT, ['order' => $order->get_id(), 'attempt' => $attempt]);
        try {
            $payment = $this->mollie->createRecurringPayment($data, $key);
        } catch (MollieCallFailed $failed) {
            if ($failed->kind() === MollieCallFailed::VALIDATION) {
                $this->closeAttempt($order);
                $this->markFailed($order, $methodTitle, $failed->refusal());

                return \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::refused();
            }
            $this->log->warning('renewal.outcome_unknown', ['order' => $order->get_id(), 'key' => $key, 'kind' => $failed->kind()]);
            $this->markFailed(
                $order,
                $methodTitle,
                __('Mollie did not answer, so the outcome is unknown. Mollie is asked about it before this renewal is charged again.', 'mollie-payments-for-woocommerce')
            );

            return \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::unknown();
        }

        $this->linkThenCloseAttempt($order, $payment);

        return \Mollie\WooCommerce\Subscription\Flow\RenewalChargeOutcome::created($payment);
    }

    /**
     * A run that finds the attempt closed relies on the link, so the attempt closes only once the stored order names the payment.
     */
    private function linkThenCloseAttempt(WC_Order $order, Payment $payment): bool
    {
        $this->paymentFactory->getPaymentObject($payment)->setActiveMolliePayment($order->get_id());
        if ((string) $this->reread($order)->get_meta('_mollie_payment_id') !== (string) $payment->id) {
            return false;
        }

        $this->closeAttempt($order);

        return true;
    }

    /**
     * WooCommerce does not report a save that failed, so what the next run relies on is read back from the database.
     */
    private function reread(WC_Order $order): WC_Order
    {
        $order->read_meta_data(true);

        return $order;
    }

    /**
     * No payment of the renewal order is older than the order; the day covers a clock that differs from Mollie's.
     */
    private function searchFloor(WC_Order $order): int
    {
        $created = $order->get_date_created();

        return $created === null ? 0 : $created->getTimestamp() - DAY_IN_SECONDS;
    }

    private static function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    private function markFailed(WC_Order $order, string $methodTitle, string $reason): void
    {
        /* translators: Placeholder 1: Payment method title */
        $message = sprintf(__('Could not create %s renewal payment.', 'mollie-payments-for-woocommerce'), $methodTitle);
        $order->update_status(self::FAILED, $message . ' ' . $reason);
    }

    private function closeAttempt(WC_Order $order): void
    {
        $this->records->write($order, $this->records->read($order)->withoutInFlight(self::COMMAND));
        $order->save();
    }
}
