<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\ExpressComponent\Flow;

use Mollie\WooCommerce\ExpressComponent\Entry\ExpressUrls;
use Mollie\WooCommerce\ExpressComponent\Rules\ExpressAvailability;
use Mollie\WooCommerce\ExpressComponent\Rules\PricingFingerprint;
use Mollie\WooCommerce\ExpressComponent\Rules\SessionLines;
use Mollie\WooCommerce\ExpressComponent\Rules\SessionRefusal;
use Mollie\WooCommerce\ExpressComponent\Rules\SessionReuse;
use Mollie\WooCommerce\ExpressComponent\Rules\SessionPayload;
use Mollie\WooCommerce\ExpressComponent\Rules\Values\CartFacts;
use Mollie\WooCommerce\ExpressComponent\Rules\Values\ExpressAvailabilityResult;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\CartFactsBuilder;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressFactsBuilder;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressOrderFactsBuilder;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressSessionBudget;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressSessionStore;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressSessionSupport;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressShippingSnapshot;
use Mollie\WooCommerce\Log\EventLog;
use Mollie\WooCommerce\SDK\IdempotencyKey;
use Mollie\WooCommerce\SDK\MollieApi;
use Mollie\WooCommerce\SDK\MollieCallFailed;
use Mollie\WooCommerce\Shared\Clock;

/**
 * Anonymous visitors trigger this, so an open session is reused and new ones are budgeted.
 */
final class StartExpressSession
{
    private const INTENT = 'express.session.v1';

    public function __construct(
        private CartFactsBuilder $cartFacts,
        private ExpressFactsBuilder $expressFacts,
        private ExpressOrderFactsBuilder $orderFacts,
        private ExpressSessionStore $store,
        private ExpressShippingSnapshot $snapshot,
        private ExpressSessionBudget $budget,
        private ExpressUrls $urls,
        private MollieApi $mollie,
        private Clock $clock,
        private EventLog $log,
        private int $reuseMarginSeconds,
        private int $sessionLifetimeSeconds,
        private ExpressSessionSupport $support
    ) {
    }

    public function start(string $surface, string $callerAddress): \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult
    {
        $cart = $this->cartFacts->fromCart() ?? new CartFacts([], false, false, false);
        $shop = $this->expressFacts->shopFacts();

        $availability = ExpressAvailability::resolve($this->expressFacts->settings(), $shop, $cart, $surface);
        if ($availability->status() !== ExpressAvailabilityResult::AVAILABLE) {
            return $this->refuse($surface, (string) $availability->reason(), 409);
        }

        $fingerprint = PricingFingerprint::of($cart);
        $account = $this->expressFacts->account();
        // A page rendered before Mollie refused the account still asks: no new call for it.
        if ($this->support->isUnsupported($account)) {
            return $this->refuse($surface, 'express_unsupported', 502);
        }
        $remembered = $this->store->remembered();
        if ($remembered !== null) {
            $fits = SessionReuse::fits(
                $remembered['fingerprint'],
                $remembered['account'],
                $remembered['expiresAt'],
                $fingerprint,
                $account,
                $this->clock->now(),
                $this->reuseMarginSeconds,
                $this->orderSettled($remembered['ref'])
            );
            if ($fits) {
                $this->log->info('express.session.reused', ['session' => $remembered['id'], 'surface' => $surface]);

                return \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult::started($remembered['token'], gmdate('c', $remembered['expiresAt']));
            }
            $this->store->forget();
        }

        $budget = $this->budget->take($callerAddress);
        if ($budget !== ExpressSessionBudget::TAKEN) {
            if ($this->budget->refusalIsNews()) {
                $this->log->warning('express.session.budget_spent', ['surface' => $surface, 'reason' => $budget]);
            }

            return $this->refuse($surface, 'budget_exhausted', 429);
        }

        return $this->create($cart, $fingerprint, $account, $shop->mode(), $surface);
    }

    private function create(CartFacts $cart, string $fingerprint, string $account, string $mode, string $surface): \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult
    {
        $attempt = $this->store->nextAttempt();
        $customer = $this->store->customerKey();
        $ref = $this->store->expressRef($fingerprint, $attempt);

        // A cart that ships has no shipping line: Mollie asks the store for the options, with the secret of this session.
        $ships = $cart->needsShipping();
        $secret = $ships ? $this->snapshot->secretFor($ref) : '';
        if (!$this->snapshot->save($secret, $this->sessionLifetimeSeconds)) {
            return $this->refuse($surface, 'shipping_unavailable', 503);
        }

        $payload = SessionPayload::build(
            $cart,
            SessionLines::fromCart($cart),
            $this->urls->returnUrl($ref),
            $this->urls->webhookUrl(),
            ['express_ref' => $ref],
            SessionPayload::requiredCustomerDetails($ships),
            $ships ? $this->urls->shippingCallbackUrl($secret) : null
        );
        $key = IdempotencyKey::for(self::INTENT, [
            'customer' => $customer,
            'fingerprint' => $fingerprint,
            'attempt' => $attempt,
        ]);

        $started = microtime(true);
        try {
            $session = $this->mollie->createSession($payload, $key);
            $expiresAt = strtotime($session->expiresAt());
            if ($session->clientAccessToken() === '' || $expiresAt === false) {
                throw MollieCallFailed::fromThrowable(new \UnexpectedValueException('', 0));
            }
        } catch (MollieCallFailed $failure) {
            $this->snapshot->forget($secret);
            $this->log->error('express.session.failed', [
                'surface' => $surface,
                'kind' => $failure->kind(),
                'ms' => $this->msSince($started),
            ]);

            $refusal = SessionRefusal::decide($failure->kind(), $failure->field());
            if ($refusal === SessionRefusal::UNSUPPORTED) {
                // The legacy buttons take the surface back on the next page load.
                $this->support->markUnsupported($account);

                return \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult::refused('express_unsupported', 502);
            }

            return $refusal === SessionRefusal::REFUSED
                ? \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult::refused('session_refused', 502)
                : \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult::refused('mollie_unavailable', 503);
        }

        $this->snapshot->attachSession($secret, $session->id(), $expiresAt);
        $this->store->remember($session->id(), $session->clientAccessToken(), $expiresAt, $fingerprint, $account, $ref, $attempt);
        $total = $cart->total();
        $this->log->info('express.session.created', [
            'session' => $session->id(),
            'surface' => $surface,
            'mode' => $mode,
            'amount' => $total === null ? '' : $total->toDecimal(),
            'currency' => $total === null ? '' : $total->currency(),
            'ms' => $this->msSince($started),
        ]);

        return \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult::started($session->clientAccessToken(), $session->expiresAt());
    }

    private function orderSettled(string $ref): bool
    {
        $order = $this->orderFacts->orderByRef($ref);

        return $order !== null && !$this->orderFacts->fromOrder($order)->needsPayment();
    }

    private function refuse(string $surface, string $reason, int $httpStatus): \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult
    {
        // Anyone can cause a refusal: info, not a warning.
        $this->log->info('express.session.refused', ['surface' => $surface, 'reason' => $reason]);

        return \Mollie\WooCommerce\ExpressComponent\Flow\ExpressSessionResult::refused($reason, $httpStatus);
    }

    private function msSince(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
