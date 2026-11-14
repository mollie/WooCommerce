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
     * Scenario: every payment whose metadata names the order is picked
     *   Given the order id in each payment's metadata and a WooCommerce order id
     *   When positionsIn() is asked
     *   Then it answers the positions of the payments naming the order, in the order given
     *
     * @dataProvider positionsInCases
     * @covers \Mollie\WooCommerce\Payment\Rules\PaymentOfOrder::positionsIn
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     *
     * @param list<int> $metadataOrderIds
     * @param list<int> $expected
     */
    public function testPositionsInReturnsThePositionsOfTheTable(array $metadataOrderIds, int $orderId, array $expected): void
    {
        self::assertSame($expected, PaymentOfOrder::positionsIn($metadataOrderIds, $orderId));
    }

    /**
     * Columns: order ids in the payments' metadata, order id, positions.
     *
     * @return array<string, array{0: list<int>, 1: int, 2: list<int>}>
     */
    public function positionsInCases(): array
    {
        return [
            'no payments' => [[], 42, []],
            'none names the order' => [[7, 8], 42, []],
            'the only payment' => [[42], 42, [0]],
            'both payments of the order, not the one of another' => [[7, 42, 42], 42, [1, 2]],
            'payments of the order around others' => [[42, 7, 42, 8], 42, [0, 2]],
            'a payment without an order id never matches' => [[0, 0], 0, []],
            'a negative order id never matches' => [[-1], -1, []],
        ];
    }
}
