<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Gateway;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Inpsyde\PaymentGateway\PaymentGatewayBlocks;
use Inpsyde\PaymentGateway\PaymentGatewayValidator;
use Mockery;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Psr\Container\ContainerInterface;

/**
 * On the Payments API the three legacy Klarna gateways stay registered but are inactive: the
 * WooCommerce gateway list and the Blocks payment method registry agree in every request.
 *
 * The registry is filled the way PaymentGatewayModule::registerBlocksSupportUnlessDisabled()
 * fills it (validator, then one PaymentGatewayBlocks per supported id); get_all_active_registered()
 * is the call WooCommerce Blocks makes when a Cart, Checkout or Mini-Cart block, or the editor,
 * asks for the payment methods.
 *
 * @group integration
 * @group Gateway
 */
class LegacyKlarnaPaymentsApiTest extends ExpressFlowTestCase
{
    private const LEGACY_KLARNA = [
        'mollie_wc_gateway_klarnapaylater',
        'mollie_wc_gateway_klarnapaynow',
        'mollie_wc_gateway_klarnasliceit',
    ];

    public function setUp(): void
    {
        parent::setUp();

        $this->setOptionForTest(self::PLUGIN_ID . '_api_switch', 'payment');
        $this->fakeMollie()->setMethods(['ideal', 'klarnapaylater', 'klarnapaynow', 'klarnasliceit']);
        foreach (array_merge(self::LEGACY_KLARNA, ['mollie_wc_gateway_ideal']) as $gatewayId) {
            $this->enableInWooCommerce($gatewayId);
        }
    }

    public function tearDown(): void
    {
        remove_all_filters('wp_doing_ajax');
        $GLOBALS['post'] = null;
        $this->emptyCart();
        \WC_Payment_Gateways::instance()->payment_gateways = [];
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @scenario a block asks the Blocks registry for its payment methods on the Payments API
     *   Given the Payments API is selected and the three legacy Klarna methods are active at Mollie
     *     and enabled in WooCommerce
     *   When the gateways are built for the request and a Cart, Checkout or Mini-Cart block (or the
     *     editor) asks the Blocks registry for its active payment methods
     *   Then the registry answers without an error
     *   And no legacy Klarna method is active in it
     *
     * @test
     * @dataProvider requestKinds
     * @group REQ-091
     * @group REQ-TBD-961
     */
    public function it_withdraws_legacy_klarna_from_both_registries_on_the_payments_api(bool $wcAjax): void
    {
        // Given
        $container = $this->bootFor($wcAjax);

        // When
        $registry = $this->blocksRegistry($container);
        try {
            $active = array_keys($registry->get_all_active_registered());
        } catch (\RuntimeException $error) {
            $this->fail('The Blocks registry fails while a block asks for active methods: ' . $error->getMessage());
        }

        // Then
        $this->assertSame(
            [],
            array_values(array_intersect(self::LEGACY_KLARNA, $active)),
            'No legacy Klarna method is active in the Blocks registry on the Payments API.'
        );
    }

    /**
     * @scenario the checkout lists its payment methods on the Payments API
     *   Given the Payments API is selected, the three legacy Klarna methods and iDEAL are active at
     *     Mollie and enabled in WooCommerce, and the shopper has a product in the cart
     *   When the gateways are built for the request and the checkout (classic, order-pay or the
     *     Store API cart) asks WooCommerce for the available payment methods
     *   Then iDEAL is offered and no legacy Klarna gateway is
     *   And the three legacy Klarna gateways are still registered, so a webhook, a refund or an
     *     admin screen for an existing legacy Klarna order finds its gateway
     *   And the merchant's stored "enabled" setting of each is still "yes"
     *
     * @test
     * @dataProvider requestKinds
     * @group REQ-091
     */
    public function it_offers_no_legacy_klarna_at_checkout_while_keeping_it_registered_on_the_payments_api(bool $wcAjax): void
    {
        // Given
        $this->cartWith(['simple']);
        $this->bootFor($wcAjax);

        // When
        $gateways = \WC_Payment_Gateways::instance();
        $available = array_keys($gateways->get_available_payment_gateways());
        $registered = array_keys($gateways->payment_gateways());

        // Then
        $this->assertContains('mollie_wc_gateway_ideal', $available, 'The shop offers Mollie methods at all.');
        $this->assertSame(
            [],
            array_values(array_intersect(self::LEGACY_KLARNA, $available)),
            'No legacy Klarna gateway is available at checkout on the Payments API.'
        );
        $this->assertSame(
            self::LEGACY_KLARNA,
            array_values(array_intersect(self::LEGACY_KLARNA, $registered)),
            'The three legacy Klarna gateways stay registered.'
        );
        foreach (self::LEGACY_KLARNA as $gatewayId) {
            $this->assertSame(
                'yes',
                get_option($gatewayId . '_settings')['enabled'] ?? null,
                "The stored enabled setting of $gatewayId is not written."
            );
        }
    }

    public function requestKinds(): array
    {
        return [
            'wc-ajax request rendering a cart or mini-cart block' => [true],
            'page load, gateways built before a post exists' => [false],
        ];
    }

    private function bootFor(bool $wcAjax): ContainerInterface
    {
        add_filter('wp_doing_ajax', $wcAjax ? '__return_true' : '__return_false');
        $GLOBALS['post'] = null;

        return $this->bootExpress();
    }

    private function blocksRegistry(ContainerInterface $container): PaymentMethodRegistry
    {
        $registry = new PaymentMethodRegistry();
        $validator = $container->get('payment_gateways.validator');
        assert($validator instanceof PaymentGatewayValidator);
        foreach ($container->get('payment_gateways.methods_supporting_blocks') as $gatewayId) {
            if ($validator->validate($gatewayId)) {
                $registry->register(new PaymentGatewayBlocks($container, $gatewayId));
            }
        }

        return $registry;
    }

    private function enableInWooCommerce(string $gatewayId): void
    {
        $option = $gatewayId . '_settings';
        $settings = get_option($option, []);
        $this->setOptionForTest($option, array_merge(is_array($settings) ? $settings : [], ['enabled' => 'yes']));
    }
}
