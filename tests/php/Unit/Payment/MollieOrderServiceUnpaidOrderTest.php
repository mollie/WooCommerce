<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Payment;

use Mockery;
use Mollie\WooCommerce\Payment\MollieOrderService;
use Mollie\WooCommerceTests\TestCase;
use WC_Order;

use function Brain\Monkey\Functions\when;

/**
 * WooCommerce cancels a pending order after the hold stock time, and the plugin keeps the order when this check says true.
 *
 * @covers \Mollie\WooCommerce\Payment\MollieOrderService::checkPaymentForUnpaidOrder
 */
class MollieOrderServiceUnpaidOrderTest extends TestCase
{
    private const ORDER_ID = 7;

    /**
     * @scenario the hold stock time of a pending order is over
     *   Given the payment at Mollie was looked up and handled
     *   And the order is in the given status afterwards, with or without the mark of a cancelled payment
     *   When the unpaid order is checked
     *   Then it is kept, except when the only thing left is a cancelled payment
     *
     * @test
     * @dataProvider ordersAfterTheCheck
     */
    public function it_keeps_an_unpaid_order_unless_its_payment_was_cancelled(string $statusAfter, string $cancelledPaymentId, bool $kept): void
    {
        when('wc_get_order')->justReturn($this->order($statusAfter, $cancelledPaymentId));

        self::assertSame($kept, $this->serviceThatHandledThePayment()->checkPaymentForUnpaidOrder($this->order('pending', '')));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public function ordersAfterTheCheck(): array
    {
        return [
            'cancelled payment, nobody paid again' => ['pending', 'tr_cancelled', false],
            'a new payment is pending at the bank' => ['pending', '', true],
            'paid in the meantime' => ['processing', '', true],
            'paid after a cancelled payment' => ['processing', 'tr_cancelled', true],
        ];
    }

    private function serviceThatHandledThePayment(): MollieOrderService
    {
        $service = Mockery::mock(MollieOrderService::class)->makePartial();
        $service->shouldReceive('doPaymentForOrder')->andReturn(true);

        return $service;
    }

    private function order(string $status, string $cancelledPaymentId): WC_Order
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(self::ORDER_ID);
        $order->shouldReceive('has_status')->andReturnUsing(static function (array $statuses) use ($status): bool {
            return in_array($status, $statuses, true);
        });
        $order->shouldReceive('get_meta')->with('_mollie_cancelled_payment_id')->andReturn($cancelledPaymentId);

        return $order;
    }
}
