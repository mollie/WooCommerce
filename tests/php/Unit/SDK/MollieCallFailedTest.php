<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\SDK;

use Mollie\Api\Exceptions\ApiException;
use Mollie\WooCommerce\SDK\MollieCallFailed;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\SDK\MollieCallFailed
 */
class MollieCallFailedTest extends TestCase
{
    /**
     * Scenario: a failed write is a refusal only when Mollie surely did not act
     *   Given Mollie answers a write with an HTTP status, or not at all
     *   When the failure is classified
     *   Then a 4xx is a refusal, except 408, 409 and 429, which leave the outcome unknown like a 5xx or no answer
     *
     * @dataProvider writeFailures
     * @covers \Mollie\WooCommerce\SDK\MollieCallFailed::fromWrite
     */
    public function testFromWriteReturnsTheKindOfTheTable(int $code, string $kind): void
    {
        self::assertSame($kind, MollieCallFailed::fromWrite(new ApiException('Mollie said no.', $code))->kind());
    }

    /**
     * @return array<string, array{int, string}>
     */
    public function writeFailures(): array
    {
        return [
            'no answer' => [0, MollieCallFailed::OUTAGE],
            '400 bad request' => [400, MollieCallFailed::VALIDATION],
            '401 unauthorized' => [401, MollieCallFailed::VALIDATION],
            '404 not found' => [404, MollieCallFailed::VALIDATION],
            '408 request timeout' => [408, MollieCallFailed::OUTAGE],
            '409 idempotency key in use' => [409, MollieCallFailed::OUTAGE],
            '422 unprocessable' => [422, MollieCallFailed::VALIDATION],
            '429 rate limited' => [429, MollieCallFailed::RATE_LIMIT],
            '500 server error' => [500, MollieCallFailed::OUTAGE],
            '503 unavailable' => [503, MollieCallFailed::OUTAGE],
        ];
    }
}
