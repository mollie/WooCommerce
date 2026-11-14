<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Payment\Rules;

use Mollie\WooCommerce\Payment\Rules\PaidReturn;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\Payment\Rules\PaidReturn
 */
class PaidReturnTest extends TestCase
{
    /**
     * Scenario: only a failed order paid at Mollie is settled on the shopper's return
     *   Given the order status read inside the lock and the payment status fetched from Mollie
     *   When settlesOnReturn() is asked
     *   Then it is true only for a failed order whose payment is paid or authorized
     *
     * @dataProvider returnCases
     * @covers \Mollie\WooCommerce\Payment\Rules\PaidReturn::settlesOnReturn
     * @group REQ-320
     */
    public function testSettlesOnReturnOnlyAFailedOrderWhosePaymentIsPaidOrAuthorized(
        string $orderStatus,
        string $paymentStatus,
        bool $expected
    ): void {

        $answer = PaidReturn::settlesOnReturn($orderStatus, $paymentStatus);

        self::assertSame($expected, $answer);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public function returnCases(): array
    {
        return [
            'failed order, paid retry' => ['failed', 'paid', true],
            'failed order, authorized retry' => ['failed', 'authorized', true],
            'failed order, failed retry' => ['failed', 'failed', false],
            'failed order, canceled retry' => ['failed', 'canceled', false],
            'failed order, expired retry' => ['failed', 'expired', false],
            'failed order, open retry' => ['failed', 'open', false],
            'failed order, pending retry' => ['failed', 'pending', false],
            'failed order, no status' => ['failed', '', false],
            'pending order waits for the webhook' => ['pending', 'paid', false],
            'on-hold order waits for the webhook' => ['on-hold', 'paid', false],
            'processing order is settled already' => ['processing', 'paid', false],
            'completed order is settled already' => ['completed', 'paid', false],
            'cancelled order is not revived' => ['cancelled', 'paid', false],
            'refunded order is not revived' => ['refunded', 'paid', false],
        ];
    }
}
