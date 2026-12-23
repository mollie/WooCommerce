<?php

declare(strict_types=1);
namespace Mollie;

// phpcs:disable Inpsyde.CodeQuality.LineLength
use Mollie\WooCommerce\Gateway\Rules\LegacyKlarna;
use Mollie\Psr\Container\ContainerInterface;
return static function (): array {
    $extensions = [
        'payment_gateways' =>
            static function (array $gateways, ContainerInterface $container): array {
                $paymentMethods = $container->get('gateway.getPaymentMethodsAfterFeatureFlag');
                $paymentMethodsEnabledAtMollie = $container->get('gateway.paymentMethodsEnabledAtMollie');
                foreach ($paymentMethods as $paymentMethod) {
                    if (! \in_array($paymentMethod['id'], $paymentMethodsEnabledAtMollie)) {
                        continue;
                    }
                    $gatewayId = 'mollie_wc_gateway_' . $paymentMethod['id'];
                    $gateways[] = $gatewayId;
                }

                return $gateways;
            },
    ];

    // Legacy Klarna stays registered but inactive: the library reads `enabled` from this service everywhere.
    foreach (LegacyKlarna::LEGACY_METHOD_IDS as $methodId) {
        $extensions['payment_gateway.mollie_wc_gateway_' . $methodId . '.is_enabled'] =
            static function (bool $enabled, ContainerInterface $container) use ($methodId): bool {
                if (!$enabled) {
                    return \false;
                }
                $canBeActive = $container->get('gateway.legacyKlarnaCanBeActive');

                return $canBeActive($methodId);
            };
    }

    return $extensions;
};
