<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Payment\Rules;

use Mollie\WooCommerce\Payment\Rules\PreviousAttemptGuards;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\Payment\Rules\PreviousAttemptGuards
 */
class PreviousAttemptGuardsTest extends TestCase
{
    /**
     * @scenario a new checkout of an order decides what happens to its earlier Mollie attempt
     *   Given the earlier attempt's resource (payment or Mollie order), its status at Mollie and whether it can be cancelled
     *   When decide() is asked
     *   Then money already taken is applied, an open attempt is cancelled or reused, a finished one lets a new payment start,
     *     and an attempt that could not be read is unknown
     *
     * @test
     * @dataProvider earlierAttempts
     * @covers \Mollie\WooCommerce\Payment\Rules\PreviousAttemptGuards::decide
     * @group REQ-277
     */
    public function it_decides_what_happens_to_the_earlier_attempt(string $resource, string $status, bool $cancelable, string $expected): void
    {
        self::assertSame($expected, PreviousAttemptGuards::decide($resource, $status, $cancelable));
    }

    /**
     * @scenario a shopper pays an order again after the bank took the first payment back
     *   Given an earlier payment that Mollie still reports as paid, with a chargeback
     *   When decide() is asked
     *   Then a new payment starts, because the shop does not have the money of the earlier one
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\Rules\PreviousAttemptGuards::decide
     */
    public function it_starts_a_new_payment_after_a_chargeback(): void
    {
        self::assertSame(PreviousAttemptGuards::START_NEW, PreviousAttemptGuards::decide('payment', 'paid', false, true));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: string}>
     */
    public function earlierAttempts(): array
    {
        return [
            'payment paid' => ['payment', 'paid', false, PreviousAttemptGuards::APPLY],
            'payment authorized, cancelable' => ['payment', 'authorized', true, PreviousAttemptGuards::APPLY],
            'payment authorized, not cancelable' => ['payment', 'authorized', false, PreviousAttemptGuards::APPLY],
            'payment open, cancelable' => ['payment', 'open', true, PreviousAttemptGuards::CANCEL],
            'payment pending, cancelable' => ['payment', 'pending', true, PreviousAttemptGuards::CANCEL],
            'payment open, not cancelable' => ['payment', 'open', false, PreviousAttemptGuards::REUSE],
            'payment pending, not cancelable' => ['payment', 'pending', false, PreviousAttemptGuards::REUSE],
            'payment canceled' => ['payment', 'canceled', false, PreviousAttemptGuards::START_NEW],
            'payment expired' => ['payment', 'expired', false, PreviousAttemptGuards::START_NEW],
            'payment failed' => ['payment', 'failed', false, PreviousAttemptGuards::START_NEW],
            'payment not read' => ['payment', '', false, PreviousAttemptGuards::UNKNOWN],
            'payment unknown to Mollie' => ['payment', PreviousAttemptGuards::NOT_FOUND, false, PreviousAttemptGuards::START_NEW],
            'order unknown to Mollie' => ['order', PreviousAttemptGuards::NOT_FOUND, false, PreviousAttemptGuards::START_NEW],
            'order paid' => ['order', 'paid', false, PreviousAttemptGuards::APPLY],
            'order authorized, cancelable' => ['order', 'authorized', true, PreviousAttemptGuards::APPLY],
            'order shipping, cancelable' => ['order', 'shipping', true, PreviousAttemptGuards::APPLY],
            'order completed' => ['order', 'completed', false, PreviousAttemptGuards::APPLY],
            'order created' => ['order', 'created', true, PreviousAttemptGuards::CANCEL],
            'order pending' => ['order', 'pending', false, PreviousAttemptGuards::REUSE],
            'order canceled' => ['order', 'canceled', false, PreviousAttemptGuards::START_NEW],
            'order expired' => ['order', 'expired', false, PreviousAttemptGuards::START_NEW],
            'order not read' => ['order', '', false, PreviousAttemptGuards::UNKNOWN],
        ];
    }
}
