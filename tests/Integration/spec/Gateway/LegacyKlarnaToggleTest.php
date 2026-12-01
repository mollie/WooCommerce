<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Gateway;

use Mockery;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;

/**
 * WooCommerce's Payments page shows a legacy Klarna gateway as off on the Payments API (its
 * is_enabled service says no), while its toggle reads and flips the stored "enabled". On the
 * Payments API the toggle must not overwrite the stored value, so the method is still enabled
 * when the merchant switches back to the Orders API.
 *
 * @group integration
 * @group Gateway
 */
class LegacyKlarnaToggleTest extends ExpressFlowTestCase
{
    private const OPTION = 'mollie_wc_gateway_klarnapaylater_settings';

    public function setUp(): void
    {
        parent::setUp();

        $this->fakeMollie()->setMethods(['ideal', 'klarnapaylater']);
        $this->setOptionForTest(self::OPTION, ['enabled' => 'yes']);
    }

    public function tearDown(): void
    {
        remove_all_filters('wp_doing_ajax');
        remove_all_filters('wp_die_ajax_handler');
        unset($_POST['action'], $_POST['security'], $_POST['gateway_id'], $_REQUEST['action'], $_REQUEST['security']);
        wp_set_current_user(0);
        \WC_Payment_Gateways::instance()->payment_gateways = [];
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @scenario an admin clicks the legacy Klarna toggle on WooCommerce's Payments page
     *   Given legacy Klarna pay later is stored as enabled in WooCommerce
     *   When the toggle request arrives with the given API selected and the given user
     *   Then the answer and the stored "enabled" are as expected
     *
     * @test
     * @dataProvider toggles
     * @group REQ-091
     */
    public function it_keeps_the_stored_setting_when_the_payments_page_toggles_legacy_klarna(
        string $apiSwitch,
        bool $asAdmin,
        string $expectedResponse,
        string $expectedStored
    ): void {
        // Given
        $this->setOptionForTest(self::PLUGIN_ID . '_api_switch', $apiSwitch);
        add_filter('wp_doing_ajax', '__return_true');
        $this->bootExpress();
        if ($asAdmin) {
            wp_set_current_user($this->anAdmin());
        }

        // When
        $response = $this->toggle('mollie_wc_gateway_klarnapaylater');

        // Then
        $this->assertSame($expectedResponse, $response, 'The toggle answers as expected.');
        $settings = get_option(self::OPTION);
        $this->assertSame($expectedStored, $settings['enabled'] ?? null, 'The stored enabled is as expected.');
    }

    public function toggles(): array
    {
        return [
            'Payments API: the stored yes is kept' => ['payment', true, '{"success":true,"data":false}', 'yes'],
            'Orders API: the toggle disables as before' => ['order', true, '{"success":true,"data":false}', 'no'],
            'no admin: nothing is stored' => ['payment', false, '{"success":false,"data":"invalid_gateway_id"}', 'yes'],
        ];
    }

    private function anAdmin(): int
    {
        $existing = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
        if ($existing !== []) {
            return (int) $existing[0];
        }
        $id = wp_insert_user([
            'user_login' => 'legacy-klarna-toggle-admin',
            'user_pass' => wp_generate_password(20),
            'role' => 'administrator',
        ]);
        $this->assertIsInt($id);

        return $id;
    }

    private function toggle(string $gatewayId): string
    {
        $nonce = wp_create_nonce('woocommerce-toggle-payment-gateway-enabled');
        $_POST['action'] = $_REQUEST['action'] = 'woocommerce_toggle_gateway_enabled';
        $_POST['security'] = $_REQUEST['security'] = $nonce;
        $_POST['gateway_id'] = $gatewayId;
        add_filter('wp_die_ajax_handler', static function (): callable {
            return static function (): void {
                throw new \LogicException('request ended');
            };
        });

        ob_start();
        try {
            \WC_AJAX::toggle_gateway_enabled();
        } catch (\LogicException $ended) {
        }

        return trim((string) ob_get_clean());
    }
}
