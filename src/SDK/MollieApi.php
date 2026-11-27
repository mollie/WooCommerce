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
     * The customer's payments created at or after $createdNotBefore whose metadata names the order,
     * newest first. Mollie's list is read page by page until a payment created before that time, or its end.
     *
     * @param int $createdNotBefore Unix time; an older payment is not the order's and is left out.
     * @return list<Payment>
     * @throws MollieCallFailed incomplete when the list goes on beyond what is read: whether Mollie holds one is not known.
     */
    public function paymentsOfOrderForCustomer(string $customerId, int $orderId, int $createdNotBefore): array;

    /**
     * Sets the description of an existing payment (PATCH /v2/payments/{id}). Mollie sends no webhook for it.
     *
     * @throws MollieCallFailed
     */
    public function updatePaymentDescription(string $paymentId, string $description): void;
}
