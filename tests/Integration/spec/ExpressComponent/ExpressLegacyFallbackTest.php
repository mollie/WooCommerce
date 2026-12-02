<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\ExpressComponent;

use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressSessionSupport;
use Mollie\WooCommerce\PaymentMethods\Applepay;
use Mollie\WooCommerce\PaymentMethods\Paypal;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;

/**
 * An account outside Mollie's Checkout Sessions customer-details beta answers 422 on
 * requiredCustomerDetails: the classic Apple Pay and PayPal buttons come back instead of no button at all.
 *
 * @group integration
 * @group ExpressComponent
 */
class ExpressLegacyFallbackTest extends ExpressFlowTestCase
{
    use ExpressCheckoutFixtures;

    private const BETA_REFUSAL = 'Non-existent body parameter "requiredCustomerDetails" for this API call.';

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpExpressCheckout();
        $this->setGatewaySettingsForTest('applepay', [
            'enabled' => 'yes',
            'mollie_apple_pay_button_enabled_express_checkout' => 'yes',
        ]);
        delete_transient(ExpressSessionSupport::TRANSIENT);
        $this->addTestFilter('woocommerce_is_checkout', '__return_true', PHP_INT_MAX);
    }

    public function tearDown(): void
    {
        delete_transient(ExpressSessionSupport::TRANSIENT);
        $this->tearDownExpressCheckout();

        parent::tearDown();
    }

    /**
     * @scenario An account outside the beta gets the classic Apple Pay button back
     *   Given a shop where Express owns the checkout and Apple Pay's express button is on
     *   And Mollie refuses the session because the account cannot send requiredCustomerDetails
     *   When the checkout asks for a session
     *   Then it is answered 502 express_unsupported
     *   And on the next checkout load Express no longer owns the checkout
     *   And the classic Apple Pay and PayPal express buttons are shown there
     *
     * @test
     * @group REQ-A4
     */
    public function it_shows_the_classic_apple_pay_button_when_the_account_cannot_run_express(): void
    {
        // Given
        $this->readyGuestCheckout();
        $this->assertTrue(mollieWooCommerceExpressOwnsSurface('checkout'), 'Precondition: Express owns the checkout.');
        $this->assertFalse((new Applepay())->isExpressCheckoutEnabled(), 'Precondition: the classic Apple Pay button stepped aside.');
        $this->assertFalse((new Paypal())->isExpressCheckoutEnabled(), 'Precondition: the classic PayPal button stepped aside.');
        $this->fakeMollie()->failNext('POST', 'sessions', 422, self::BETA_REFUSAL, 'requiredCustomerDetails');

        // When
        $response = $this->startSession();

        // Then
        $this->assertSame(502, $response->get_status());
        $this->assertSame('express_unsupported', $response->as_error()->get_error_code());
        $this->bootExpress();
        $this->assertFalse(mollieWooCommerceExpressOwnsSurface('checkout'));
        $this->assertTrue((new Applepay())->isExpressCheckoutEnabled());
        $this->assertTrue((new Paypal())->isExpressCheckoutEnabled());
    }

    /**
     * @scenario Where Express owns the checkout, the classic buttons the merchant turned on wait as stand-ins
     *   Given a shop where Express owns the checkout and the Apple Pay and PayPal checkout buttons are on
     *   When the block checkout data is printed
     *   Then neither classic button is enabled
     *   And both are marked to stand in for Express should it fail on that page
     *
     * @test
     * @group REQ-A4
     */
    public function it_keeps_the_classic_buttons_ready_to_stand_in_on_a_checkout_express_owns(): void
    {
        // Given
        $this->readyGuestCheckout();
        $container = $this->bootExpress();

        // When
        $methods = $container->get('gateway.paymentMethods');
        $applePay = $methods['applepay']->blocksData($container);
        $payPal = $methods['paypal']->blocksData($container);

        // Then
        $this->assertFalse($applePay['isExpressEnabled']);
        $this->assertFalse($payPal['isExpressEnabled']);
        $this->assertTrue($applePay['expressButtonData']['standsInForExpress'] ?? null);
        $this->assertTrue($payPal['expressButtonData']['standsInForExpress'] ?? null);
    }

    /**
     * @scenario Once refused for the account, the store stops asking Mollie on every checkout load
     *   Given Mollie refused requiredCustomerDetails for this account
     *   When the checkout asks for a session again
     *   Then it is answered express_unsupported
     *   And no new session request reaches Mollie
     *
     * @test
     * @group REQ-A4
     */
    public function it_stops_asking_mollie_once_the_account_cannot_run_express(): void
    {
        // Given
        $this->readyGuestCheckout();
        $this->fakeMollie()->failNext('POST', 'sessions', 422, self::BETA_REFUSAL, 'requiredCustomerDetails');
        $this->startSession();
        $asked = count($this->fakeMollie()->requests('POST', 'sessions'));

        // When
        $response = $this->startSession();

        // Then
        $this->assertSame('express_unsupported', $response->as_error()->get_error_code());
        $this->assertCount($asked, $this->fakeMollie()->requests('POST', 'sessions'));
    }

    /**
     * @scenario Any other refusal keeps Express on the checkout
     *   Given Mollie refuses a session for another field
     *   When the checkout asks for a session
     *   Then it is answered 502 session_refused
     *   And Express still owns the checkout on the next load
     *
     * @test
     * @group REQ-A4
     */
    public function it_keeps_express_when_mollie_refuses_anything_else(): void
    {
        // Given
        $this->readyGuestCheckout();
        $this->fakeMollie()->failNext('POST', 'sessions', 422, 'The unit price is invalid.', 'lines.0.unitPrice');

        // When
        $response = $this->startSession();

        // Then
        $this->assertSame(502, $response->get_status());
        $this->assertSame('session_refused', $response->as_error()->get_error_code());
        $this->bootExpress();
        $this->assertTrue(mollieWooCommerceExpressOwnsSurface('checkout'));
    }

    /**
     * @scenario Another Mollie account still runs Express
     *   Given Mollie refused requiredCustomerDetails for the connected account
     *   When the shop connects another Mollie profile
     *   Then Express owns the checkout again
     *
     * @test
     * @group REQ-A4
     */
    public function it_keeps_express_for_another_account(): void
    {
        // Given
        $this->readyGuestCheckout();
        $this->fakeMollie()->failNext('POST', 'sessions', 422, self::BETA_REFUSAL, 'requiredCustomerDetails');
        $this->startSession();

        // When
        $this->setOptionForTest(self::PLUGIN_ID . '_profile_merchant_id', 'pfl_another');
        $this->bootExpress();

        // Then
        $this->assertTrue(mollieWooCommerceExpressOwnsSurface('checkout'));
    }
}
