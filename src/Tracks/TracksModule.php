<?php

# -*- coding: utf-8 -*-

declare(strict_types=1);

namespace Mollie\WooCommerce\Tracks;

use Mollie\Inpsyde\Modularity\Module\ExecutableModule;
use Mollie\Inpsyde\Modularity\Module\ModuleClassNameIdTrait;
use Mollie\Inpsyde\Modularity\Module\ServiceModule;
use Mollie\WooCommerce\Settings\Settings;
use Mollie\Psr\Container\ContainerInterface;

class TracksModule implements ServiceModule, ExecutableModule
{
    use ModuleClassNameIdTrait;

    public const OPTION_FIRST_TEST_PAYMENT_TRACKED = 'mollie_tracks_first_test_payment_tracked';
    public const OPTION_API_KEYS_VIEWED = 'mollie_tracks_api_keys_viewed';
    public const OPTION_PLUGIN_ACTIVATED_TRACKED = 'mollie_tracks_plugin_activated_tracked';
    private const OPTION_PLUGIN_ACTIVATED = 'mollie_tracks_plugin_activated';
    private const OPTION_FIRST_TEST_PAYMENT_PENDING = 'mollie_tracks_first_test_payment_pending';
    private const OPTION_PREFIX = 'mollie-payments-for-woocommerce_';
    private const PAYMENT_MODE_TEST = 'test';

    private const ALL_TRACKING_OPTIONS = [
        self::OPTION_FIRST_TEST_PAYMENT_TRACKED,
        self::OPTION_FIRST_TEST_PAYMENT_PENDING,
        self::OPTION_API_KEYS_VIEWED,
        self::OPTION_PLUGIN_ACTIVATED_TRACKED,
        self::OPTION_PLUGIN_ACTIVATED,
    ];

    public function services(): array
    {
        return [
            \Mollie\WooCommerce\Tracks\TracksEventRecorder::class => static function (ContainerInterface $container): \Mollie\WooCommerce\Tracks\TracksEventRecorder {
                $pluginVersion = $container->get('shared.plugin_version');
                return new \Mollie\WooCommerce\Tracks\TracksEventRecorder($pluginVersion);
            },
        ];
    }

    public function run(ContainerInterface $container): bool
    {
        $recorder = $container->get(\Mollie\WooCommerce\Tracks\TracksEventRecorder::class);
        assert($recorder instanceof \Mollie\WooCommerce\Tracks\TracksEventRecorder);

        $settingsHelper = $container->get('settings.settings_helper');
        assert($settingsHelper instanceof Settings);

        $pluginId = $container->get('shared.plugin_id');

        $this->trackDeferredPluginActivation($recorder, $settingsHelper);
        $this->trackApiKeysViewed($recorder);
        $this->trackApiKeySaved($recorder, $settingsHelper);
        $this->trackTestPaymentComplete($recorder, $pluginId);

        return true;
    }

    /**
     * Set flag on plugin activation for deferred tracking.
     *
     * Must be called via register_activation_hook since the activation
     * request does not boot the module system.
     */
    public static function onPluginActivation(): void
    {
        update_option(self::OPTION_PLUGIN_ACTIVATED, '1', false);
    }

    /**
     * Reset tracking state on deactivation if the merchant was not yet connected.
     *
     * Must be called via register_deactivation_hook.
     */
    public static function onPluginDeactivation(): void
    {
        $hasTestKey = (bool) get_option(self::OPTION_PREFIX . 'test_api_key');
        $hasLiveKey = (bool) get_option(self::OPTION_PREFIX . 'live_api_key');

        // Skip reset if merchant was connected (has API keys)
        if ($hasTestKey || $hasLiveKey) {
            return;
        }

        foreach (self::ALL_TRACKING_OPTIONS as $option) {
            delete_option($option);
        }
    }

    /**
     * Fire plugin_activated on next admin request after activation.
     */
    private function trackDeferredPluginActivation(\Mollie\WooCommerce\Tracks\TracksEventRecorder $recorder, Settings $settingsHelper): void
    {
        add_action('admin_init', static function () use ($recorder, $settingsHelper): void {
            if (wp_doing_ajax() || defined('REST_REQUEST') || wp_doing_cron()) {
                return;
            }

            // Skip if no activation flag (not freshly activated)
            if (!get_option(self::OPTION_PLUGIN_ACTIVATED)) {
                return;
            }

            delete_option(self::OPTION_PLUGIN_ACTIVATED);

            if (get_option(self::OPTION_PLUGIN_ACTIVATED_TRACKED)) {
                return;
            }

            // Skip if merchant is already connected to Mollie
            if ($settingsHelper->getConnectionStatus()) {
                return;
            }

            update_option(self::OPTION_PLUGIN_ACTIVATED_TRACKED, '1', false);
            $recorder->recordEvent('mollie_plugin_activated');
        }, 20);
    }

    /**
     * Track when the API keys settings tab is viewed.
     */
    private function trackApiKeysViewed(\Mollie\WooCommerce\Tracks\TracksEventRecorder $recorder): void
    {
        add_action('woocommerce_settings_mollie_settings', static function () use ($recorder): void {
            // Skip if already tracked once (one-time event)
            if (get_option(self::OPTION_API_KEYS_VIEWED)) {
                return;
            }

            $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';

            // Skip non-API-keys sections (empty defaults to api_keys)
            if ($section !== 'mollie_api_keys' && $section !== '') {
                return;
            }

            update_option(self::OPTION_API_KEYS_VIEWED, '1', false);

            $recorder->recordEvent('mollie_api_keys_viewed');
        });
    }

    /**
     * Track API keys saved and connection result.
     */
    private function trackApiKeySaved(
        \Mollie\WooCommerce\Tracks\TracksEventRecorder $recorder,
        Settings $settingsHelper
    ): void {
        add_action('woocommerce_settings_saved', static function () use ($recorder, $settingsHelper): void {
            $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
            $tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
            $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
            // Skip if not on the Mollie settings page
            if ($page !== 'wc-settings' || $tab !== 'mollie_settings') {
                return;
            }
            // Skip non-API-keys sections (empty defaults to api_keys)
            if ($section !== '' && $section !== 'mollie_api_keys') {
                return;
            }

            $testKeyOption = self::OPTION_PREFIX . 'test_api_key';
            $liveKeyOption = self::OPTION_PREFIX . 'live_api_key';

            $paymentMode = $settingsHelper->isTestModeEnabled() ? 'test' : 'live';

            $recorder->recordEvent('mollie_api_key_saved', [
                'payment_mode' => $paymentMode,
                'has_test_key' => (bool) get_option($testKeyOption),
                'has_live_key' => (bool) get_option($liveKeyOption),
            ]);

            $result = $settingsHelper->getConnectionStatusWithError();

            if ($result->isConnected()) {
                $recorder->recordEvent('mollie_connection_success', [
                    'payment_mode' => $paymentMode,
                ]);
                return;
            }

            $recorder->recordEvent('mollie_connection_failed', [
                'payment_mode' => $paymentMode,
                'error_kind' => (string) $result->errorKind(),
                'error_code' => $result->errorCode(),
                // Some failures are reported with markup the merchant is meant to see; telemetry is text only.
                'error_message' => wp_strip_all_tags(
                    (string) preg_replace('/^(\[[\d\-T:+]+\]\s*)+/', '', $result->errorMessage())
                ),
            ]);
        });
    }

    /**
     * Track first test payment completed via a Mollie webhook.
     */
    private function trackTestPaymentComplete(\Mollie\WooCommerce\Tracks\TracksEventRecorder $recorder, string $pluginId): void
    {
        // Webhook: set pending flag when a successful test payment arrives
        add_action(
            $pluginId . '_after_webhook_action',
            static function (object $payment, $order): void {
                if (get_option(self::OPTION_FIRST_TEST_PAYMENT_TRACKED)) {
                    return;
                }

                if (!$payment->isPaid() && !$payment->isAuthorized()) {
                    return;
                }

                if ($payment->mode !== self::PAYMENT_MODE_TEST) {
                    return;
                }

                update_option(self::OPTION_FIRST_TEST_PAYMENT_PENDING, $payment->method ?? '', false);
                update_option(self::OPTION_FIRST_TEST_PAYMENT_TRACKED, '1', false);
            },
            10,
            2
        );

        // Admin: fire the event on next full page load with proper user context.
        add_action('admin_init', static function () use ($recorder): void {
            if (wp_doing_ajax() || defined('REST_REQUEST') || wp_doing_cron()) {
                return;
            }

            $paymentMethod = get_option(self::OPTION_FIRST_TEST_PAYMENT_PENDING);
            if ($paymentMethod === false) {
                return;
            }

            delete_option(self::OPTION_FIRST_TEST_PAYMENT_PENDING);

            $recorder->recordEvent('mollie_first_test_payment_complete', [
                'payment_method' => $paymentMethod,
            ]);
        }, 20);
    }
}
