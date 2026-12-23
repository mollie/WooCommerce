<?php

# -*- coding: utf-8 -*-

declare(strict_types=1);

namespace Mollie\WooCommerce\Gateway;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Mollie\Inpsyde\Modularity\Module\ExecutableModule;
use Mollie\Inpsyde\Modularity\Module\ExtendingModule;
use Mollie\Inpsyde\Modularity\Module\ModuleClassNameIdTrait;
use Mollie\Inpsyde\Modularity\Module\ServiceModule;
use Mollie\Inpsyde\PaymentGateway\PaymentGateway;
use Mollie\Inpsyde\PaymentGateway\PaymentMethodServiceProviderTrait;
use Mollie\WooCommerce\BlockService\CheckoutBlockService;
use Mollie\WooCommerce\Buttons\ApplePayButton\ApplePayDirectHandler;
use Mollie\WooCommerce\Buttons\PayPalButton\PayPalButtonHandler;
use Mollie\WooCommerce\Buttons\PayPalButton\PayPalExpressButton;
use Mollie\WooCommerce\Gateway\Rules\LegacyKlarna;
use Mollie\WooCommerce\Gateway\Voucher\MaybeDisableGateway;
use Mollie\WooCommerce\Payment\MollieOrderService;
use Mollie\WooCommerce\PaymentMethods\Constants;
use Mollie\WooCommerce\PaymentMethods\PaymentMethodI;
use Mollie\WooCommerce\Shared\Data;
use Mollie\WooCommerce\Shared\GatewaySurchargeHandler;
use Mollie\WooCommerce\Shared\SharedDataDictionary;
use Mollie\Psr\Container\ContainerInterface;

class GatewayModule implements ServiceModule, ExecutableModule, ExtendingModule
{
    use ModuleClassNameIdTrait;
    use PaymentMethodServiceProviderTrait;

    public const APPLE_PAY_METHOD_ALLOWED_KEY = 'mollie_apple_pay_method_allowed';

    /**
     * @var mixed
     */
    protected $gatewayClassnames;
    /**
     * @var mixed
     */
    protected $pluginId;

    public function run(ContainerInterface $container): bool
    {
        $this->pluginId = $container->get('shared.plugin_id');
        $this->gatewayClassnames = $container->get('gateway.classnames');
        add_filter($this->pluginId . '_retrieve_payment_gateways', function () {
            return $this->gatewayClassnames;
        });
        add_filter('woocommerce_available_payment_gateways', static function ($gateways) {
            $maybeEnablegatewayHelper = new MaybeDisableGateway();
            return $maybeEnablegatewayHelper->maybeDisableMealVoucherGateway($gateways);
        });
        $this->keepLegacyKlarnaSettingOnPaymentsPageToggle($container);

        add_action('woocommerce_after_register_post_type', static function () use ($container) {
            $gateways = WC()->payment_gateways()->payment_gateways();
            $deprecatedGatewayHelpers = $container->get('__deprecated.gateway_helpers');
            foreach ($gateways as $gateway) {
                if (
                    !$gateway instanceof PaymentGateway
                    || !array_key_exists($gateway->id, $deprecatedGatewayHelpers)
                ) {
                    continue;
                }
                // Add subscription filters after payment gateways are loaded
                $isSubscriptiongateway = $gateway->supports('subscriptions');
                if (
                    $isSubscriptiongateway && method_exists(
                        $deprecatedGatewayHelpers[$gateway->id],
                        'addSubscriptionFilters'
                    )
                ) {
                    $deprecatedGatewayHelpers[$gateway->id]->addSubscriptionFilters($gateway);
                }

                // Add payment instructions
                $displayInstructionsService = $container->get('gateway.hooks.displayInstructions');
                $displayInstructionsService($gateway);
                // Add thankyou page actions for gateway
                $thankyouPageService = $container->get('gateway.hooks.thankyouPage');
                if (!has_action('woocommerce_thankyou_' . $gateway->id)) {
                    $thankyouPageService($gateway);
                }
                // Add subscription payment hooks
                $isSubscriptionPaymentService = $container->get('gateway.hooks.isSubscriptionPayment');
                $isSubscriptionPaymentService($gateway);
            }
        });

        // Disable SEPA as payment option in WooCommerce checkout
        add_filter(
            'woocommerce_available_payment_gateways',
            [$this, 'disableSEPAInCheckout'],
            11,
            1
        );

        // Disable Mollie methods on some pages
        add_filter(
            'woocommerce_available_payment_gateways',
            [$this, 'disableMollieOnPaymentMethodChange'],
            11,
            1
        );
        add_action(
            'woocommerce_after_order_object_save',
            static function () {
                $mollieWooCommerceSession = mollieWooCommerceSession();
                if ($mollieWooCommerceSession instanceof \WC_Session) {
                    $mollieWooCommerceSession->__unset(self::APPLE_PAY_METHOD_ALLOWED_KEY);
                }
            }
        );

        // Set order to paid and processed when eventually completed without Mollie
        add_action('woocommerce_payment_complete', [$this, 'setOrderPaidByOtherGateway'], 10, 1);

        $surchargeService = $container->get(\Mollie\WooCommerce\Gateway\Surcharge::class);
        assert($surchargeService instanceof \Mollie\WooCommerce\Gateway\Surcharge);
        $this->gatewaySurchargeHandling($surchargeService);

        add_action('woocommerce_after_register_post_type', function () use ($container) {
            $this->paymentButtonsBootstrap($container);
        });

        $maybeDisableVoucher = new MaybeDisableGateway();
        $dataService = $container->get('settings.data_helper');
        assert($dataService instanceof Data);
        $checkoutBlockHandler = new CheckoutBlockService($dataService, $maybeDisableVoucher);
        $checkoutBlockHandler->bootstrapAjaxRequest();
        add_action(
            'woocommerce_rest_checkout_process_payment_with_context',
            static function ($paymentContext): void {
                if (strpos($paymentContext->payment_method, 'mollie_wc_gateway_') === false) {
                    return;
                }
                $title = isset($paymentContext->payment_data['payment_method_title']) ? $paymentContext->payment_data['payment_method_title'] : false;
                if (!$title) {
                    return;
                }
                // phpstan:ignore [wc-stub] $paymentContext is passed via WC REST action with no declared type; ->order is a WC_Order
                // @phpstan-ignore-next-line
                $order = $paymentContext->order;
                $order->set_payment_method_title($title);
                $order->save();
            }
        );
        add_action('add_meta_boxes_woocommerce_page_wc-orders', [$this, 'addShopOrderMetabox'], 10);
        add_filter('woocommerce_checkout_fields', static function ($fields) {
            if (!isset($fields['billing']['billing_phone']) || !$fields['billing']['billing_phone']['required']) {
                update_option('mollie_wc_is_phone_required_flag', false);
            } else {
                update_option('mollie_wc_is_phone_required_flag', true);
            }
            return $fields;
        }, 10, 1);

        add_action('init', static function () use ($container) {
            $paymentMethods = $container->get('gateway.paymentMethods');
            foreach ($paymentMethods as $paymentMethod) {
                assert($paymentMethod instanceof PaymentMethodI);
                $paymentMethod->initializeTranslations();
                $paymentMethod->updateSettingsWithDefaults($container);
            }
        });
        add_filter(
            'woocommerce_get_transaction_url',
            static function ($return_url, $order, \WC_Payment_Gateway $wcGateway) {
                if ($return_url || strpos($wcGateway->id, 'mollie_wc_gateway_') === false) {
                    return $return_url;
                }
                $transactionId = $order->get_transaction_id();
                $isPaymentApi = substr($transactionId, 0, 3) === 'tr_';
                $resource = ($transactionId && !$isPaymentApi) ? 'orders' : 'payments';
                return 'https://my.mollie.com/dashboard/' . $resource . '/' . trim(
                    $transactionId
                ) . '?utm_source=woocommerce&utm_medium=plugin&utm_campaign=partner';
            },
            10,
            3
        );

        add_filter(
            'woocommerce_cancel_unpaid_order',
            static function (bool $createdViaCheckout, \WC_Order $order) use ($container): bool {
                if (
                    !$createdViaCheckout || !apply_filters(
                        'mollie_payments_for_woocommerce_check_payment_for_unpaid_order_on_cancel_unpaid_order',
                        true
                    )
                ) {
                    return $createdViaCheckout;
                }
                $mollieOrderService = $container->get(MollieOrderService::class);
                return !$mollieOrderService->checkPaymentForUnpaidOrder($order);
            },
            5,
            2
        );

        add_action(
            'woocommerce_thankyou',
            static function ($orderId) use ($container): void {
                if (
                    !apply_filters(
                        'mollie_payments_for_woocommerce_check_payment_for_unpaid_order_on_woocommerce_thankyou_page',
                        false
                    )
                ) {
                    return;
                }
                $order = wc_get_order($orderId);
                if ($order) {
                    $mollieOrderService = $container->get(MollieOrderService::class);
                    $mollieOrderService->checkPaymentForUnpaidOrder($order);
                }
            },
            PHP_INT_MAX
        );

        add_filter(
            'woocommerce_order_actions',
            static function ($actions, $order) {
                if (!$order instanceof \WC_Order) {
                    return $actions;
                }
                if (
                    $order->is_paid() || !$order->has_status('pending') || strpos(
                        $order->get_payment_method(),
                        'mollie_wc_gateway_'
                    ) === false
                ) {
                    return $actions;
                }
                $actions['mollie_wc_check_payment_for_unpaid_order'] = __(
                    'Check payment on mollie',
                    'mollie-payments-for-woocommerce'
                );
                return $actions;
            },
            10,
            2
        );

        add_action(
            'woocommerce_order_action_mollie_wc_check_payment_for_unpaid_order',
            static function ($orderId) use ($container): void {
                $order = wc_get_order($orderId);
                if (
                    !$order || $order->is_paid() || !$order->has_status('pending') || strpos(
                        $order->get_payment_method(),
                        'mollie_wc_gateway_'
                    ) === false
                ) {
                    return;
                }
                $mollieOrderService = $container->get(MollieOrderService::class);
                $mollieOrderService->checkPaymentForUnpaidOrder($order);
            }
        );

        add_filter(
            'bulk_actions-woocommerce_page_wc-orders',
            static function ($bulk_actions) {
                $bulk_actions['mollie_wc_check_payment_for_unpaid_order'] = __(
                    'Check payment on mollie',
                    'mollie-payments-for-woocommerce'
                );
                return $bulk_actions;
            }
        );

        add_filter(
            'handle_bulk_actions-woocommerce_page_wc-orders',
            static function ($redirect_to, $action, $post_ids) use ($container) {
                if ($action !== 'mollie_wc_check_payment_for_unpaid_order') {
                    return $redirect_to;
                }

                foreach ($post_ids as $post_id) {
                    $order = wc_get_order($post_id);
                    if (
                        !$order || $order->is_paid() || !$order->has_status('pending') || strpos(
                            $order->get_payment_method(),
                            'mollie_wc_gateway_'
                        ) === false
                    ) {
                        continue;
                    }
                    $mollieOrderService = $container->get(MollieOrderService::class);
                    $mollieOrderService->checkPaymentForUnpaidOrder($order);
                }

                return $redirect_to;
            },
            10,
            3
        );

        add_filter(
            'inpsyde_payment_gateway_blocks_data',
            static function (array $data, string $gatewayId, PaymentGateway $gateway) use ($container): array {
                if (strpos($gatewayId, 'mollie_wc_gateway_') !== 0) {
                    return $data;
                }

                /** @var array<string, MolliePaymentGatewayHandler> $gatewayInstances */
                $gatewayInstances = $container->get('__deprecated.gateway_helpers');

                if (!isset($gatewayInstances[$gatewayId]) || $gateway->enabled !== 'yes') {
                    return $data;
                }

                $method = $gatewayInstances[$gatewayId]->paymentMethod();

                if ($method->getProperty('id') === 'directdebit' && !is_admin()) {
                    return $data;
                }

                return array_merge($data, $method->blocksData($container), [
                    'isMultiStepsCheckout' => get_option('woocommerce_gzdp_checkout_enable') === 'yes',
                ]);
            },
            10,
            3
        );

        return true;
    }

    public function services(): array
    {
        static $services;

        if ($services === null) {
            $services = require_once __DIR__ . '/inc/services.php';
        }

        return $services();
    }

    /**
     * @inheritDoc
     */
    public function extensions(): array
    {
        static $extensions;

        if ($extensions === null) {
            $extensions = require_once __DIR__ . '/inc/extensions.php';
        }

        return $extensions();
    }

    /**
     * @param Object $post
     * @return void
     */
    public function addShopOrderMetabox(object $post)
    {
        if (!$post instanceof \WC_Order) {
            return;
        }
        $meta = $post->get_meta('_mollie_payment_instructions');
        if (empty($meta)) {
            return;
        }
        $screen = wc_get_container()->get(CustomOrdersTableController::class)->custom_orders_table_usage_is_enabled()
            ? wc_get_page_screen_id('shop-order')
            : 'shop_order';
        add_meta_box(
            'mollie_order_details',
            __('Mollie Payment Details', 'mollie-payments-for-woocommerce'),
            static function () use ($meta) {
                $allowedTags = ['strong' => []];
                printf(
                    '<p style="border-bottom:solid 1px #eee;padding-bottom:13px;">%s</p>',
                    wp_kses($meta, $allowedTags)
                );
            },
            $screen,
            'side',
            'high'
        );
    }

    public function gatewaySurchargeHandling(\Mollie\WooCommerce\Gateway\Surcharge $surcharge)
    {
        new GatewaySurchargeHandler($surcharge);
    }

    /**
     * Don't show SEPA Direct Debit in WooCommerce Checkout
     */
    public function disableSEPAInCheckout($available_gateways)
    {
        if (is_checkout()) {
            unset($available_gateways['mollie_wc_gateway_directdebit']);
        }

        return $available_gateways;
    }

    /**
     * Don't show Mollie Payment Methods in WooCommerce Account > Subscriptions
     */
    public function disableMollieOnPaymentMethodChange($available_gateways)
    {
        // Can't use $wp->request or is_wc_endpoint_url()
        // to check if this code only runs on /subscriptions and /view-subscriptions,
        // because slugs/endpoints can be translated (with WPML) and other plugins.
        // So disabling on is_account_page (if not checkout, bug in WC) and $_GET['change_payment_method'] for now.

        // Only disable payment methods if WooCommerce Subscriptions is installed
        if (class_exists('WC_Subscription')) {
            // Do not disable if account page is also checkout
            // (workaround for bug in WC), do disable on change payment method page (param)
            if (
                (!is_checkout() && is_account_page())
                || !empty($_GET['change_payment_method'])
                || $this->isOrderPayOfASubscription()
            ) {
                foreach ($available_gateways as $key => $value) {
                    if (strpos($key, 'mollie_') !== false) {
                        unset($available_gateways[$key]);
                    }
                }
            }
        }

        return $available_gateways;
    }

    // WooCommerce Subscriptions zeroes a subscription's total on its order-pay page; only the renewal order carries what is owed.
    private function isOrderPayOfASubscription(): bool
    {
        global $wp;
        $orderPayId = isset($wp->query_vars['order-pay']) ? absint($wp->query_vars['order-pay']) : 0;

        return $orderPayId > 0 && function_exists('wcs_is_subscription') && wcs_is_subscription($orderPayId);
    }

    /**
     * If an order is paid with another payment method (gateway) after a first payment was
     * placed with Mollie, set a flag, so status updates (like expired) aren't processed by
     * Mollie Payments for WooCommerce.
     */
    public function setOrderPaidByOtherGateway($order_id)
    {
        $order = wc_get_order($order_id);

        $mollie_payment_id = $order->get_meta('_mollie_payment_id', true);
        $order_payment_method = $order->get_payment_method();

        if ($mollie_payment_id !== '' && (strpos($order_payment_method, 'mollie') === false)) {
            $order->update_meta_data('_mollie_paid_by_other_gateway', '1');
            $order->save();
        }
        return true;
    }

    /**
     * The Payments page shows legacy Klarna as off on the Payments API, but its toggle flips the stored value:
     * answer "off" before WooCommerce writes, so the stored value survives a switch back to the Orders API.
     * WooCommerce has checked the capability and the nonce before it fires this action.
     */
    private function keepLegacyKlarnaSettingOnPaymentsPageToggle(ContainerInterface $container): void
    {
        add_action('woocommerce_update_option', static function ($option) use ($container): void {
            $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if (!wp_doing_ajax() || $action !== 'woocommerce_toggle_gateway_enabled' || !is_array($option)) {
                return;
            }
            $methodIdByOptionKey = array_combine(
                array_map(static function (string $methodId): string {
                    return 'mollie_wc_gateway_' . $methodId . '_settings';
                }, LegacyKlarna::LEGACY_METHOD_IDS),
                LegacyKlarna::LEGACY_METHOD_IDS
            );
            $methodId = $methodIdByOptionKey[$option['id'] ?? ''] ?? null;
            $canBeActive = $container->get('gateway.legacyKlarnaCanBeActive');
            if ($methodId !== null && !$canBeActive($methodId)) {
                wp_send_json_success(false);
            }
        });
    }

    /**
     * @param ContainerInterface $container
     * @return void
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public function paymentButtonsBootstrap(ContainerInterface $container): void
    {
        $wooCommerceGateways = WC()->payment_gateways()->payment_gateways;

        $applePayDirectHandler = $container->get(ApplePayDirectHandler::class);
        if ($applePayDirectHandler instanceof ApplePayDirectHandler) {
            $buttonEnabledCart = mollieWooCommerceIsApplePayDirectEnabled('cart');
            $buttonEnabledProduct = mollieWooCommerceIsApplePayDirectEnabled('product');
            $buttonEnabledExpressCheckout = mollieWooCommerceIsApplePayDirectEnabled('express_checkout');
            if ($buttonEnabledCart || $buttonEnabledProduct || $buttonEnabledExpressCheckout) {
                $applePayDirectHandler->bootstrap($buttonEnabledProduct, $buttonEnabledCart);
            }
        }

        if (
            !count(array_filter($wooCommerceGateways, static function ($gateway) {
                return $gateway->id === 'mollie_wc_gateway_paypal';
            }))
        ) {
            /**
             * Only set up PayPalExpressButton if PayPal is available...
             */
            return;
        }

        $paypalButtonHandler = $container->get(PayPalExpressButton::class);
        if ($paypalButtonHandler instanceof PayPalExpressButton) {
            $paypalButtonHandler->bootstrap();
        }
    }

    /**
     * This instantiates all payment methods that we have implemented
     * disregards if they are available at Mollie or not
     *
     * @return array
     */
    public function instantiatePaymentMethods(): array
    {
        $paymentMethods = [];
        $allGatewayClassNames = SharedDataDictionary::GATEWAY_CLASSNAMES;
        foreach ($allGatewayClassNames as $gatewayClassName) {
            $parts = explode('_', $gatewayClassName);
            $methodId = strtolower(end($parts));
            $paymentMethods[$methodId] = $this->buildPaymentMethod(
                $methodId
            );
        }

        //I need DirectDebit to create SEPA gateway
        if (!in_array(Constants::DIRECTDEBIT, array_keys($paymentMethods), true)) {
            $methodId = Constants::DIRECTDEBIT;
            $paymentMethods[$methodId] = $this->buildPaymentMethod(
                $methodId
            );
        }
        return $paymentMethods;
    }

    /**
     * @param string $id
     * @return PaymentMethodI | array
     */
    public function buildPaymentMethod(
        string $id
    ) {

        $transformedId = ucfirst($id);
        $paymentMethodClassName = 'Mollie\\WooCommerce\\PaymentMethods\\' . $transformedId;

        return new $paymentMethodClassName();
    }
}
