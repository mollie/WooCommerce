<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Payment;

use Mockery;
use Mollie\Api\Endpoints\OrderEndpoint;
use Mollie\Api\Endpoints\PaymentEndpoint;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\Order as MollieApiOrder;
use Mollie\Api\Resources\Payment as MollieApiPayment;
use Mollie\WooCommerce\Gateway\Refund\OrderItemsRefunder;
use Mollie\WooCommerce\Payment\MollieObject;
use Mollie\WooCommerce\Payment\MollieOrder;
use Mollie\WooCommerce\Payment\MolliePayment;
use Mollie\WooCommerce\Payment\Request\RequestFactory;
use Mollie\WooCommerce\SDK\Api;
use Mollie\WooCommerce\Settings\Settings;
use Mollie\WooCommerce\Shared\Data;
use Mollie\WooCommerceTests\TestCase;
use Psr\Log\LoggerInterface;

/**
 * getPaymentObject() of the two Mollie resources: what Mollie answered, or null when the call failed.
 * Pins the behaviour other callers rely on while the fetch is extracted from it.
 */
class MollieResourceFetchTest extends TestCase
{
    /** @var \Mockery\MockInterface */
    private $paymentEndpoint;

    /** @var \Mockery\MockInterface */
    private $orderEndpoint;

    /** @var Api&\Mockery\MockInterface */
    private $apiHelper;

    /** @var Settings&\Mockery\MockInterface */
    private $settings;

    /** @var LoggerInterface&\Mockery\MockInterface */
    private $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paymentEndpoint = Mockery::mock(PaymentEndpoint::class);
        $this->orderEndpoint = Mockery::mock(OrderEndpoint::class);
        $client = $this->createMock(MollieApiClient::class);
        $client->payments = $this->paymentEndpoint;
        $client->orders = $this->orderEndpoint;

        $this->settings = Mockery::mock(Settings::class);
        $this->settings->shouldReceive('isTestModeEnabled')->andReturn(false);
        $this->settings->shouldReceive('getApiKey')->andReturn('test_api_key');
        $this->apiHelper = Mockery::mock(Api::class);
        $this->apiHelper->shouldReceive('getApiClient')->with('test_api_key')->andReturn($client);
        $this->logger = Mockery::mock(LoggerInterface::class);
        $this->logger->shouldReceive('debug')->zeroOrMoreTimes();
    }

    /**
     * @scenario Mollie answers the payment lookup
     *   Given Mollie holds the payment
     *   When the payment object is read
     *   Then it is the payment Mollie answered
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\MolliePayment::getPaymentObject
     */
    public function it_returns_the_payment_mollie_answered(): void
    {
        // Given
        $payment = Mockery::mock(MollieApiPayment::class);
        $this->paymentEndpoint->shouldReceive('get')->with('tr_pin')->andReturn($payment);

        // When
        $result = $this->molliePayment()->getPaymentObject('tr_pin');

        // Then
        $this->assertSame($payment, $result);
    }

    /**
     * @scenario Mollie cannot answer the payment lookup
     *   Given the payment lookup fails with an API error
     *   When the payment object is read
     *   Then it is null
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\MolliePayment::getPaymentObject
     */
    public function it_returns_null_when_the_payment_lookup_fails(): void
    {
        // Given
        $this->paymentEndpoint->shouldReceive('get')->andThrow(new ApiException('Service Unavailable', 503));

        // When
        $result = $this->molliePayment()->getPaymentObject('tr_pin');

        // Then
        $this->assertNull($result);
    }

    /**
     * @scenario Mollie answers the order lookup
     *   Given Mollie holds the order
     *   When the order object is read
     *   Then it is the order Mollie answered, asked with its payments and refunds embedded
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\MollieOrder::getPaymentObject
     */
    public function it_returns_the_order_mollie_answered(): void
    {
        // Given
        $order = Mockery::mock(MollieApiOrder::class);
        $this->orderEndpoint->shouldReceive('get')->with('ord_pin', ['embed' => 'payments,refunds'])->andReturn($order);

        // When
        $result = $this->mollieOrder()->getPaymentObject('ord_pin');

        // Then
        $this->assertSame($order, $result);
    }

    /**
     * @scenario Mollie cannot answer the order lookup
     *   Given the order lookup fails with an API error
     *   When the order object is read
     *   Then it is null
     *
     * @test
     * @covers \Mollie\WooCommerce\Payment\MollieOrder::getPaymentObject
     */
    public function it_returns_null_when_the_order_lookup_fails(): void
    {
        // Given
        $this->orderEndpoint->shouldReceive('get')->andThrow(new ApiException('Service Unavailable', 503));

        // When
        $result = $this->mollieOrder()->getPaymentObject('ord_pin');

        // Then
        $this->assertNull($result);
    }

    private function molliePayment(): MolliePayment
    {
        return new MolliePayment(
            null,
            'mollie-payments-for-woocommerce',
            $this->apiHelper,
            $this->settings,
            Mockery::mock(Data::class),
            $this->logger,
            Mockery::mock(RequestFactory::class)
        );
    }

    private function mollieOrder(): MollieOrder
    {
        return new MollieOrder(
            Mockery::mock(OrderItemsRefunder::class),
            null,
            'mollie-payments-for-woocommerce',
            $this->apiHelper,
            $this->settings,
            Mockery::mock(Data::class),
            $this->logger,
            Mockery::mock(RequestFactory::class)
        );
    }
}
