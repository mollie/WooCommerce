<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\SDK;

use InvalidArgumentException;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\Payment;
use Mollie\Api\Resources\PaymentCollection;
use Mollie\WooCommerce\Log\EventLog;
use Mollie\WooCommerce\Payment\Rules\PaymentOfOrder;
use Mollie\WooCommerce\Settings\Settings;
use Mollie\WooCommerce\Shared\Values\ExpressSession;
use Mollie\WooCommerce\Shared\Values\MollieAddress;
use Mollie\WooCommerce\Shared\Values\Money;
use Mollie\WooCommerce\Shared\Values\PaymentSnapshot;
use Mollie\WooCommerce\Shared\Values\ShippingFee;
use UnexpectedValueException;

final class SdkMollieApi implements \Mollie\WooCommerce\SDK\MollieApi
{
    // Mollie's largest page.
    private const CUSTOMER_PAYMENTS_PAGE = 250;
    // Read under an order lock, so bounded: beyond it the answer is "not known", never "none".
    private const CUSTOMER_PAYMENTS_MAX_PAGES = 4;

    private int $callsMade = 0;

    public function __construct(
        private \Mollie\WooCommerce\SDK\Api $api,
        private Settings $settings,
        private int $sessionLifetimeSeconds,
        private ?EventLog $log = null
    ) {
    }

    public function callsMade(): int
    {
        return $this->callsMade;
    }

    public function createSession(array $payload, string $idempotencyKey): ExpressSession
    {
        $client = $this->client();
        $client->setIdempotencyKey($idempotencyKey);

        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            $response = $this->sendLogged('POST', 'sessions', $idempotencyKey, static function () use ($client, $body) {
                return $client->performHttpCall('POST', 'sessions', $body);
            });
        } catch (ApiException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only the code is read; the message is fixed
            throw \Mollie\WooCommerce\SDK\MollieCallFailed::fromThrowable($exception);
        } finally {
            // The SDK resets the key only after a completed request.
            $client->resetIdempotencyKey();
        }

        try {
            return $this->toSession($response);
        } catch (UnexpectedValueException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only the code is read; the message is fixed
            throw \Mollie\WooCommerce\SDK\MollieCallFailed::fromThrowable($exception);
        }
    }

    public function session(string $sessionId): ExpressSession
    {
        // Mollie documents only the prefix; the id is encoded, so it stays one path segment.
        if (preg_match('/^sess_.+$/D', $sessionId) !== 1) {
            throw new InvalidArgumentException('Not a Mollie session id.');
        }

        $client = $this->client();
        $path = 'sessions/' . rawurlencode($sessionId);

        try {
            return $this->toSession($this->sendLogged('GET', $path, '', static function () use ($client, $path) {
                return $client->performHttpCall('GET', $path);
            }));
        } catch (ApiException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only the code is read; the message is fixed
            throw \Mollie\WooCommerce\SDK\MollieCallFailed::fromRead($exception);
        }
    }

    public function payment(string $paymentId): PaymentSnapshot
    {
        // Mollie documents only the prefix; the SDK encodes the id into the path.
        if (preg_match('/^tr_.+$/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Not a Mollie payment id.');
        }

        $client = $this->client();
        try {
            $payment = $this->sendLogged('GET', 'payments/' . $paymentId, '', static function () use ($client, $paymentId) {
                return $client->payments->get($paymentId);
            });
        } catch (ApiException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only the code is read; the message is fixed
            throw \Mollie\WooCommerce\SDK\MollieCallFailed::fromRead($exception);
        }
        $method = (string) ($payment->method ?? '');
        $wallet = (string) ($payment->details->wallet ?? '');

        return new PaymentSnapshot(
            (string) $payment->id,
            (string) $payment->status,
            $method !== '' ? $method : null,
            Money::fromDecimal((string) $payment->amount->value, (string) $payment->amount->currency),
            mode: (string) ($payment->mode ?? 'live'),
            expressRef: $this->expressRef($payment->metadata ?? null),
            billingAddress: $this->address($payment->billingAddress ?? null),
            shippingAddress: $this->address($payment->shippingAddress ?? null),
            wallet: $wallet !== '' ? $wallet : null,
            shippingFee: $this->shippingFee($payment),
            orderId: $this->orderIdOf($payment)
        );
    }

    public function createRecurringPayment(array $payload, string $idempotencyKey): Payment
    {
        $client = $this->client();
        $client->setIdempotencyKey($idempotencyKey);

        try {
            return $this->sendLogged('POST', 'payments', $idempotencyKey, static function () use ($client, $payload): Payment {
                return $client->payments->create($payload);
            });
        } catch (ApiException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception message is fixed; Mollie's text stays in refusal()
            throw \Mollie\WooCommerce\SDK\MollieCallFailed::fromWrite($exception);
        } finally {
            // The SDK resets the key only after a completed request.
            $client->resetIdempotencyKey();
        }
    }

    public function paymentsOfOrderForCustomer(string $customerId, int $orderId, int $createdNotBefore): array
    {
        if (preg_match('/^cst_[A-Za-z0-9]+$/D', $customerId) !== 1) {
            throw new InvalidArgumentException('Not a Mollie customer id.');
        }

        $client = $this->client();
        $found = [];
        $from = null;
        for ($pagesRead = 0; $pagesRead < self::CUSTOMER_PAYMENTS_MAX_PAGES; $pagesRead++) {
            $page = $this->customerPaymentsPage($client, $customerId, $from);
            $onPage = array_values(array_filter($page->getArrayCopy(), static fn ($payment): bool => $payment instanceof Payment));
            $inWindow = array_values(array_filter($onPage, fn (Payment $payment): bool => !$this->createdBefore($payment, $createdNotBefore)));
            $orderIds = array_map(fn (Payment $payment): int => $this->orderIdOf($payment), $inWindow);
            foreach (PaymentOfOrder::positionsIn($orderIds, $orderId) as $position) {
                $found[] = $inWindow[$position];
            }
            // Newest first: a payment older than the bound on this page means the pages after it hold nothing newer.
            if (!$page->hasNext() || count($inWindow) < count($onPage)) {
                return $found;
            }
            $from = $this->nextCursor($page);
            if ($from === null) {
                break;
            }
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is fixed
        throw \Mollie\WooCommerce\SDK\MollieCallFailed::incomplete();
    }

    private function customerPaymentsPage(MollieApiClient $client, string $customerId, ?string $from): PaymentCollection
    {
        try {
            return $this->sendLogged('GET', 'customers/' . $customerId . '/payments', '', static function () use ($client, $customerId, $from): PaymentCollection {
                return $client->customerPayments->listForId($customerId, $from, self::CUSTOMER_PAYMENTS_PAGE);
            });
        } catch (ApiException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only the code is read; the message is fixed
            throw \Mollie\WooCommerce\SDK\MollieCallFailed::fromRead($exception);
        }
    }

    /**
     * Only the cursor is taken from Mollie's next link: the API key is never sent to an address a response names.
     */
    private function nextCursor(PaymentCollection $page): ?string
    {
        $query = [];
        wp_parse_str((string) wp_parse_url((string) ($page->_links->next->href ?? ''), PHP_URL_QUERY), $query);
        $from = $query['from'] ?? null;

        return is_string($from) && preg_match('/^tr_[A-Za-z0-9]+$/D', $from) === 1 ? $from : null;
    }

    public function updatePaymentDescription(string $paymentId, string $description): void
    {
        if (preg_match('/^tr_.+$/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Not a Mollie payment id.');
        }

        $client = $this->client();
        $path = 'payments/' . rawurlencode($paymentId);

        try {
            $body = json_encode(['description' => $description], JSON_THROW_ON_ERROR);
            $this->sendLogged('PATCH', $path, '', static function () use ($client, $path, $body) {
                return $client->performHttpCall('PATCH', $path, $body);
            });
        } catch (ApiException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only the code is read; the message is fixed
            throw \Mollie\WooCommerce\SDK\MollieCallFailed::fromThrowable($exception);
        }
    }

    /**
     * @template T
     * @param callable(): T $request
     * @return T
     */
    private function sendLogged(string $method, string $path, string $idempotencyKey, callable $request)
    {
        $this->callsMade++;
        $started = microtime(true);
        $result = 'unreachable';
        try {
            $response = $request();
            $result = 'ok';

            return $response;
        } catch (ApiException $refused) {
            $result = $refused->getCode() >= 400 && $refused->getCode() < 500 ? 'refused' : 'unreachable';
            throw $refused;
        } finally {
            $fields = [
                'method' => $method,
                'path' => $path,
                'result' => $result,
                'ms' => (int) round((microtime(true) - $started) * 1000),
            ];
            if ($idempotencyKey !== '') {
                $fields['key'] = $idempotencyKey;
            }
            $this->log?->step('mollie.called', $fields);
        }
    }

    /**
     * A payment whose creation time cannot be read is not older: it is kept and reading goes on.
     */
    private function createdBefore(Payment $payment, int $timestamp): bool
    {
        $createdAt = strtotime((string) ($payment->createdAt ?? ''));

        return $createdAt !== false && $createdAt < $timestamp;
    }

    private function orderIdOf(Payment $payment): int
    {
        $metadata = $payment->metadata ?? null;
        if (is_object($metadata)) {
            return (int) ($metadata->order_id ?? 0);
        }

        return is_array($metadata) ? (int) ($metadata['order_id'] ?? 0) : 0;
    }

    /**
     * @param mixed $metadata
     */
    private function expressRef($metadata): ?string
    {
        $ref = is_object($metadata) ? ($metadata->express_ref ?? null) : (is_array($metadata) ? ($metadata['express_ref'] ?? null) : null);

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    /**
     * The payment's shipping_fee line, or null when it has none or none that can be used: no reference, an
     * amount that cannot be read, or a negative one. A cart that ships is then refused as an amount mismatch.
     */
    private function shippingFee(object $payment): ?ShippingFee
    {
        $lines = $payment->lines ?? null;
        if (!is_array($lines)) {
            return null;
        }
        foreach ($lines as $line) {
            $line = is_array($line) ? (object) $line : $line;
            if (!is_object($line) || ($line->type ?? '') !== 'shipping_fee') {
                continue;
            }

            return $this->usableShippingFee($line);
        }

        return null;
    }

    private function usableShippingFee(object $line): ?ShippingFee
    {
        $reference = (string) ($line->reference ?? '');
        if ($reference === '' || !isset($line->totalAmount->value, $line->totalAmount->currency)) {
            return null;
        }
        try {
            $amount = Money::fromDecimal((string) $line->totalAmount->value, (string) $line->totalAmount->currency);
        } catch (InvalidArgumentException $unreadable) {
            return null;
        }

        return $amount->minorUnits() < 0 ? null : new ShippingFee($reference, (string) ($line->description ?? ''), $amount);
    }

    /**
     * @param mixed $address
     */
    private function address($address): ?MollieAddress
    {
        if (!is_object($address) && !is_array($address)) {
            return null;
        }

        return MollieAddress::fromArray(is_object($address) ? get_object_vars($address) : $address);
    }

    private function client(): MollieApiClient
    {
        return $this->api->getApiClient((string) $this->settings->getApiKey());
    }

    /**
     * @param mixed $response
     */
    private function toSession($response): ExpressSession
    {
        if (!is_object($response) || !isset($response->id, $response->status)) {
            throw new UnexpectedValueException('Mollie answered a session request with something that is not a session.');
        }

        return new ExpressSession(
            (string) $response->id,
            (string) $response->status,
            (string) ($response->clientAccessToken ?? ''),
            $this->expiresAt($response)
        );
    }

    /**
     * An open session carries no expiry field, so it is derived from createdAt.
     */
    private function expiresAt(object $response): string
    {
        foreach (['expiresAt', 'expiredAt'] as $field) {
            if (isset($response->{$field}) && is_string($response->{$field}) && $response->{$field} !== '') {
                return $response->{$field};
            }
        }

        $createdAt = isset($response->createdAt) && is_string($response->createdAt)
            ? strtotime($response->createdAt)
            : false;

        return $createdAt === false ? '' : gmdate('c', $createdAt + $this->sessionLifetimeSeconds);
    }
}
