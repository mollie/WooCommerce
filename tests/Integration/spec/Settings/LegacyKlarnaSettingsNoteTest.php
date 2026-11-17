<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\Settings;

use Mockery;
use Mollie\WooCommerce\Settings\Page\Section\PaymentMethods;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;

/**
 * The payment-methods section of the Mollie settings explains why a listed legacy Klarna method
 * cannot be active while the Payments API is selected. Which rows are listed (REQ-523) does not
 * change: here klarnapaylater is active at Mollie and enabled in WooCommerce, so it is listed.
 * Every listed row reads its stored "enabled", so each method active at Mollie gets one.
 *
 * @group integration
 * @group Settings
 */
class LegacyKlarnaSettingsNoteTest extends ExpressFlowTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->fakeMollie()->setMethods(['ideal', 'klarna', 'klarnapaylater']);
        $this->storeEnabled('mollie_wc_gateway_klarnapaylater', 'yes');
        $this->storeEnabled('mollie_wc_gateway_klarna', 'no');
        $this->storeEnabled('mollie_wc_gateway_ideal', 'no');
    }

    private function storeEnabled(string $gatewayId, string $enabled): void
    {
        $option = $gatewayId . '_settings';
        $settings = get_option($option, []);
        $this->setOptionForTest($option, array_merge(is_array($settings) ? $settings : [], ['enabled' => $enabled]));
    }

    public function tearDown(): void
    {
        \WC_Payment_Gateways::instance()->payment_gateways = [];
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @scenario the merchant opens the payment-methods section of the Mollie settings
     *   Given Klarna and legacy Klarna pay later are active at Mollie and pay later is enabled in
     *     WooCommerce
     *   When the payment-methods section renders with the given API selected
     *   Then the pay later row is listed
     *   And on the Payments API it says the method cannot be active in WooCommerce while the
     *     Payments API is selected, and on the Orders API it says nothing of the kind
     *
     * @test
     * @dataProvider apiSelections
     * @group REQ-091
     */
    public function it_explains_that_legacy_klarna_cannot_be_active_on_the_payments_api(string $apiSwitch, bool $expectNote): void
    {
        // Given
        $this->setOptionForTest(self::PLUGIN_ID . '_api_switch', $apiSwitch);
        $container = $this->bootExpress();

        // When
        $section = new PaymentMethods(
            $container->get('settings.settings_helper'),
            '',
            [],
            'mollie_payment_methods',
            true,
            false,
            $container->get('settings.data_helper'),
            $container
        );
        $html = $section->renderGateways();

        // Then
        $row = $this->rowOf('mollie_wc_gateway_klarnapaylater', $html);
        $this->assertNotNull($row, 'The legacy Klarna pay later row is listed.');
        $this->assertSame(
            $expectNote,
            strpos($row, 'mollie-settings-pm__api-note') !== false,
            $expectNote
                ? 'The row explains that the method cannot be active on the Payments API.'
                : 'The row carries no Payments API note on the Orders API.'
        );
        if ($expectNote) {
            $this->assertNoteIsSeparatedFromStatus($row);
        }
    }

    public function apiSelections(): array
    {
        return [
            'Payments API' => ['payment', true],
            'Orders API' => ['order', false],
        ];
    }

    private function assertNoteIsSeparatedFromStatus(string $row): void
    {
        $this->assertRegExp(
            '~</span>\\s+<span class="mollie-settings-pm__api-note">~',
            $row,
            'The note is separated from the status text by a space.'
        );
    }

    private function rowOf(string $gatewayId, string $html): ?string
    {
        foreach (explode('mollie-settings-pm__single', $html) as $chunk) {
            if (strpos($chunk, $gatewayId) !== false) {
                return $chunk;
            }
        }

        return null;
    }
}
