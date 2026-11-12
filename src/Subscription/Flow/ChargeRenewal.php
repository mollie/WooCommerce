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
     * @param callable(): array<string, mixed> $requestData Builds the payment request; called only when the renewal is charged.
     *                                                      What it throws reaches the caller with nothing written.
     */
    public function run(int $renewalOrderId, string $customerId, callable $requestData): RenewalChargeOutcome
    {
        $started = microtime(true);
        $this->log->step(self::FLOW . '.started', ['order' => $renewalOrderId, 'entry' => 'schedule']);
        $result = self::FAILED;
        try {
            $outcome = $this->lock->withFreshOrder(
                $renewalOrderId,
                fn (WC_Order $order): RenewalChargeOutcome => $this->chargeOnce($order, $customerId, $requestData)
            );
            $result = $outcome->kind();

            return $outcome;
        } catch (OrderLockTimeout) {
            $result = RenewalChargeOutcome::BUSY;

            return RenewalChargeOutcome::busy();
        } finally {
            $this->log->step(self::FLOW . '.finished', [
                'order' => $renewalOrderId,
                'result' => $result,
                'ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
            $this->log->flush(in_array($result, [self::FAILED, RenewalChargeOutcome::UNKNOWN], true));
        }
    }

    /**
     * @param callable(): array<string, mixed> $requestData
     */
    private function chargeOnce(WC_Order $order, string $customerId, callable $requestData): RenewalChargeOutcome
    {
        $record = $this->records->read($order);
        $linkedId = (string) $order->get_meta('_mollie_payment_id');
        $linkedStatus = null;
        $linkedReadFailed = false;
        if ($linkedId !== '') {
            try {
                $linkedStatus = $this->mollie->payment($linkedId)->status();
            } catch (MollieCallFailed | InvalidArgumentException) {
                $linkedReadFailed = true;
            }
        }

        $openAttempt = $record->inFlight(self::COMMAND);
        $found = null;
        $searchFailed = false;
        if (RenewalChargeDecision::needsSearch($openAttempt !== null, $linkedReadFailed)) {
            try {
                $found = $this->mollie->paymentOfOrderForCustomer($customerId, $order->get_id());
            } catch (MollieCallFailed | InvalidArgumentException) {
                $searchFailed = true;
            }
        }

        $foundStatus = $found instanceof Payment ? (string) $found->status : null;
        $verdict = RenewalChargeDecision::decide($linkedStatus, $linkedReadFailed, $openAttempt !== null, $foundStatus, $searchFailed);
        $this->log->info('rule.decided', [
            'order' => $order->get_id(),
            'rule' => 'RenewalChargeDecision',
            'verdict' => $verdict,
            'inputs' => sprintf(
                'linked=%s linked_read_failed=%s attempt_open=%s found=%s search_failed=%s',
                (string) $linkedStatus,
                self::yesNo($linkedReadFailed),
                self::yesNo($openAttempt !== null),
                (string) $foundStatus,
                self::yesNo($searchFailed)
            ),
        ]);

        if ($verdict === RenewalChargeDecision::ADOPT && $found instanceof Payment) {
            $this->closeAttempt($order);
            $this->paymentFactory->getPaymentObject($found)->setActiveMolliePayment($order->get_id());

            return RenewalChargeOutcome::adopted();
        }
        if ($verdict !== RenewalChargeDecision::CHARGE) {
            return RenewalChargeOutcome::skipped();
        }

        return $this->charge($order, $requestData());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function charge(WC_Order $order, array $data): RenewalChargeOutcome
    {
        $record = $this->records->read($order);
        $attempt = $record->attempts(self::COMMAND) + 1;
        // Written before the call: if its answer is lost, the next run knows to ask Mollie first.
        $this->records->write($order, $record->withAttempts(self::COMMAND, $attempt)->withInFlight(self::COMMAND, $attempt));
        $order->save();

        $key = IdempotencyKey::for(self::INTENT, ['order' => $order->get_id(), 'attempt' => $attempt]);
        try {
            $payment = $this->mollie->createRecurringPayment($data, $key);
        } catch (MollieCallFailed $failed) {
            if ($failed->kind() === MollieCallFailed::VALIDATION) {
                $this->closeAttempt($order);
                $this->markFailed($order, $failed->refusal());

                return RenewalChargeOutcome::refused($failed->refusal());
            }
            $this->log->warning('renewal.outcome_unknown', ['order' => $order->get_id(), 'key' => $key, 'kind' => $failed->kind()]);
            $this->markFailed(
                $order,
                __('Mollie did not answer, so the outcome is unknown. Mollie is asked about it before this renewal is charged again.', 'mollie-payments-for-woocommerce')
            );

            return RenewalChargeOutcome::unknown();
        }

        $this->closeAttempt($order);

        return RenewalChargeOutcome::created($payment);
    }

    private static function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    /**
     * The failed status and its note, as the gateway handler wrote them before.
     */
    private function markFailed(WC_Order $order, string $reason): void
    {
        /* translators: Placeholder 1: Payment method title */
        $message = sprintf(__('Could not create %s renewal payment.', 'mollie-payments-for-woocommerce'), $order->get_payment_method_title());
        $order->update_status(self::FAILED, $message . ' ' . $reason);
    }

    private function closeAttempt(WC_Order $order): void
    {
        $this->records->write($order, $this->records->read($order)->withoutInFlight(self::COMMAND));
        $order->save();
    }
}
