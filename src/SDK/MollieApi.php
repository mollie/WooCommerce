<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\SDK;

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
     * Sets the description of an existing payment (PATCH /v2/payments/{id}). Mollie sends no webhook for it.
     *
     * @throws MollieCallFailed
     */
    public function updatePaymentDescription(string $paymentId, string $description): void;
}
