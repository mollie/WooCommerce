<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Payment\Rules;

use Mollie\WooCommerce\Payment\Rules\PaymentOfOrder;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\Payment\Rules\PaymentOfOrder
 */
class PaymentOfOrderTest extends TestCase
{
    /**
     * Scenario: the newest payment whose metadata names the order is picked
     *   Given the order id in each payment's metadata, newest first, and a WooCommerce order id
     *   When indexIn() is asked
     *   Then it answers the position of the first match, or null
     *
     * @dataProvider indexInCases
     * @covers \Mollie\WooCommerce\Payment\Rules\PaymentOfOrder::indexIn
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     *
     * @param list<int> $metadataOrderIds
     */
    public function testIndexInReturnsThePositionOfTheTable(array $metadataOrderIds, int $orderId, ?int $expected): void
    {
        self::assertSame($expected, PaymentOfOrder::indexIn($metadataOrderIds, $orderId));
    }

    /**
     * Columns: order ids in the payments' metadata (newest first), order id, position.
     *
     * @return array<string, array{0: list<int>, 1: int, 2: ?int}>
     */
    public function indexInCases(): array
    {
        return [
            'no payments' => [[], 42, null],
            'none names the order' => [[7, 8], 42, null],
            'the only payment' => [[42], 42, 0],
            'the newest of two for the order' => [[7, 42, 42], 42, 1],
            'a payment without an order id never matches' => [[0, 0], 0, null],
            'a negative order id never matches' => [[-1], -1, null],
        ];
    }
}
