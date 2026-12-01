<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Functional\Gateway;

use Exception;
use Mockery;
use Mollie\WooCommerce\Gateway\Refund\RefundProcessor;
use Mollie\WooCommerceTests\TestCase;
use WC_Order;
use WP_Error;

use function Brain\Monkey\Functions\when;

/**
 * @covers \Mollie\WooCommerce\Gateway\Refund\RefundProcessor::refundOrderPayment
 */
class RefundProcessorTest extends TestCase
{
    private const ORDER_ID = 4711;

    protected function setUp(): void
    {
        parent::setUp();

        when('wp_kses')->returnArg();
        when('is_wp_error')->alias(static function ($thing): bool {
            return $thing instanceof WP_Error;
        });
    }

    /**
     * @scenario A refund the Mollie object does not confirm fails with a reason
     * Given an order whose Mollie object answers the refund with an error result, false, nothing or another value that is not true
     * When the refund processor hands the refund to that object
     * Then it throws, with the object's own message for an error result,
     * And with a plugin message naming the order otherwise
     *
     * @test
     * @group REQ-396
     * @group REQ-412
     * @dataProvider resultsThatAreNotARefund
     */
    public function it_throws_when_the_payment_object_does_not_confirm_the_refund(callable $result, ?string $expectedMessage): void
    {
        // Given
        $processor = $this->processorWhoseMollieObjectAnswers($result());

        try {
            // When
            $processor->refundOrderPayment($this->order(), 10.0, 'Returned');
        } catch (Exception $exception) {
            // Then
            $message = $exception->getMessage();
            if ($expectedMessage !== null) {
                $this->assertSame($expectedMessage, $message);
                return;
            }
            $this->assertNotSame('', trim($message), 'The merchant must be told why.');
            $this->assertStringContainsString((string) self::ORDER_ID, $message, 'The message names the order.');
            return;
        }

        // Then
        $this->fail('A refund the Mollie object did not confirm must not be reported as done.');
    }

    /**
     * @return array<string, array{0: callable, 1: ?string}>
     */
    public function resultsThatAreNotARefund(): array
    {
        return [
            'an error result' => [
                static function (): WP_Error {
                    return new class extends WP_Error {
                        public function get_error_message()
                        {
                            return 'The amount is higher than the remaining amount.';
                        }
                    };
                },
                'The amount is higher than the remaining amount.',
            ],
            'an error result Mollie sent entity-encoded' => [
                static function (): WP_Error {
                    return new class extends WP_Error {
                        public function get_error_message()
                        {
                            return 'The payment&#039;s remaining amount is too low.';
                        }
                    };
                },
                "The payment's remaining amount is too low.",
            ],
            'false' => [static fn () => false, null],
            'nothing' => [static fn () => null, null],
            'a truthy number' => [static fn () => 1, null],
            'a truthy string' => [static fn () => 'yes', null],
        ];
    }

    /**
     * @scenario A refund the Mollie object confirms is not reported as failed
     * Given an order whose Mollie object answers the refund with true
     * When the refund processor hands the refund to that object
     * Then it returns without throwing
     *
     * @test
     * @group REQ-396
     */
    public function it_returns_when_the_payment_object_confirms_the_refund(): void
    {
        // Given
        $processor = $this->processorWhoseMollieObjectAnswers(true);

        // When
        $processor->refundOrderPayment($this->order(), 10.0, 'Returned');

        // Then
        $this->addToAssertionCount(1);
    }

    /**
     * @param mixed $refundResult
     */
    private function processorWhoseMollieObjectAnswers($refundResult): RefundProcessor
    {
        $mollieObject = Mockery::mock();
        $mollieObject->allows('refund')->andReturn($refundResult);

        $paymentObjectLookup = Mockery::mock();
        $paymentObjectLookup->allows('getActiveMollieOrderId')->andReturn(null);
        $paymentObjectLookup->allows('getActiveMolliePaymentId')->andReturn('tr_refundprocessor');

        $factory = Mockery::mock();
        $factory->allows('getPaymentObject')->andReturn($mollieObject);

        $helper = Mockery::mock();
        $helper->allows('paymentObject')->andReturn($paymentObjectLookup);
        $helper->allows('getPaymentFactory')->andReturn($factory);
        $helper->allows('paymentMethod')->andReturn(null);
        $helper->allows('getLogger')->andReturn(Mockery::spy());

        return new RefundProcessor($helper);
    }

    private function order(): WC_Order
    {
        $mock = Mockery::mock(WC_Order::class);
        $mock->allows('get_id')->andReturn(self::ORDER_ID);
        /** @var WC_Order $order */
        $order = $mock;

        return $order;
    }
}
