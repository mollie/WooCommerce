<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\SDK;

use Mollie\Api\Resources\Payment;
use Mollie\WooCommerce\Shared\Values\ExpressSession;
use Mollie\WooCommerce\Shared\Values\PaymentSnapshot;

interface MollieApi
{
    /**
     * @param array<string, mixed> $payload Body of POST /v2/sessions.
     * @throws MollieCallFailed
     */
    public function createSession(array $payload, string $idempotencyKey): ExpressSession;

    /**
     * @throws MollieCallFailed
     */
    public function session(string $sessionId): ExpressSession;

    /**
     * @throws MollieCallFailed
     */
    public function payment(string $paymentId): PaymentSnapshot;

    /**
     * Returns the SDK Payment: the renewal bookkeeping and the public payment hooks pass it on.
     *
     * @param array<string, mixed> $payload Body of POST /v2/payments for a recurring payment.
     * @throws MollieCallFailed fromWrite(): validation means Mollie refused; outage or rate_limit leaves the outcome unknown.
     */
    public function createRecurringPayment(array $payload, string $idempotencyKey): Payment;

    /**
     * The customer's payment whose metadata names the order; null when Mollie holds none on the
     * first page of the customer's payments (newest first).
     *
     * @throws MollieCallFailed
     */
    public function paymentOfOrderForCustomer(string $customerId, int $orderId): ?Payment;
}
