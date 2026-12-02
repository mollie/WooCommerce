<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\PaymentMethods;

use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressDefaults;
use Psr\Container\ContainerInterface;

class Applepay extends AbstractPaymentMethod implements PaymentMethodI
{
    protected function getConfig(): array
    {
        return [
            'id' => 'applepay',
            'defaultTitle' => 'Apple Pay',
            'settingsDescription' => 'To accept payments via Apple Pay',
            'defaultDescription' => '',
            'paymentFields' => false,
            'instructions' => true,
            'supports' => [
                'products',
                'refunds',
                'subscriptions',
            ],
            'filtersOnBuild' => false,
            'confirmationDelayed' => false,
            'Subscription' => true,
            'docs' => 'https://www.mollie.com/gb/payments/apple-pay',
        ];
    }

    // Replace translatable strings after the 'after_setup_theme' hook
    public function initializeTranslations(): void
    {
        if ($this->translationsInitialized) {
            return;
        }
        $this->config['defaultTitle'] = __('Apple Pay', 'mollie-payments-for-woocommerce');
        $this->config['settingsDescription'] = __(
            'To accept payments via Apple Pay',
            'mollie-payments-for-woocommerce'
        );
        $this->translationsInitialized = true;
    }

    public function getFormFields($generalFormFields): array
    {

        $checkout_page_id = wc_get_page_id('checkout');
        $edit_checkout_page_link = get_edit_post_link($checkout_page_id);

        if ($edit_checkout_page_link) {
            $notice = [
                'notice' => [
                    'title' => sprintf(
                        /* translators: Placeholder 1: link url */
                        __(
                            '<p>The appearance of the Apple Pay button can be controlled in the <a href="%1$s">Checkout page editor</a>.</p>',
                            'mollie-payments-for-woocommerce'
                        ),
                        esc_url($edit_checkout_page_link)
                    ),
                    'type' => 'title',
                    'class' => 'notice notice-warning',
                    'css' => 'padding:20px;',
                ],
            ];
        } else {
            $notice = [];
        }

        $paymentMethodFormFieds = [
            'mollie_apple_pay_button_enabled_cart' => [
                'title' => __('Enable Apple Pay Button on Cart page', 'mollie-payments-for-woocommerce'),
                'description' => __(
                    'Enable the Apple Pay direct buy button on the Cart page. On the block cart, Mollie express checkout shows the button where it can run; otherwise the classic Apple Pay button is shown.',
                    'mollie-payments-for-woocommerce'
                ),
                'type' => 'checkbox',
                'default' => ExpressDefaults::onByDefault('mollie_wc_gateway_applepay') ? 'yes' : 'no',
            ],
            'mollie_apple_pay_button_enabled_product' => [
                'title' => __('Enable Apple Pay Button on Product page', 'mollie-payments-for-woocommerce'),
                'description' => __(
                    'Enable the Apple Pay direct buy button on the Product page',
                    'mollie-payments-for-woocommerce'
                ),
                'type' => 'checkbox',
                'default' => 'no',
            ],
            'mollie_apple_pay_button_enabled_express_checkout' => [
                'title' => __('Enable Apple Pay Express Button on Checkout page', 'mollie-payments-for-woocommerce'),
                'description' => __('Enable the Apple Pay direct buy button on the Express Buttons section of the Checkout page. On the block checkout, Mollie express checkout shows the button where it can run; otherwise the classic Apple Pay button is shown.', 'mollie-payments-for-woocommerce'),
                'type' => 'checkbox',
                'default' => ExpressDefaults::onByDefault('mollie_wc_gateway_applepay') ? 'yes' : 'no',
            ],
        ];
        return array_merge($notice, $generalFormFields, $paymentMethodFormFieds);
    }

    public function isExpressCheckoutEnabled(): bool
    {
        $surface = is_cart() ? 'cart' : (is_checkout() ? 'checkout' : null);
        if ($surface !== null && mollieWooCommerceExpressOwnsSurface($surface)) {
            return false;
        }

        return $this->getProperty('mollie_apple_pay_button_enabled_express_checkout') === 'yes';
    }

    protected function blocksExpressData(ContainerInterface $container): ?array
    {
        $baseLocation = wc_get_base_location();

        return [
            'shop' => [
                'countryCode' => $baseLocation['country'],
                'totalLabel' => get_bloginfo('name'),
            ],
            'nonce' => wp_create_nonce('woocommerce-process_checkout'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            // Express owns the page, but the merchant wants Apple Pay there: shown if Mollie refuses Express.
            'standsInForExpress' => !$this->isExpressCheckoutEnabled()
                && $this->getProperty('mollie_apple_pay_button_enabled_express_checkout') === 'yes',
        ];
    }
}
