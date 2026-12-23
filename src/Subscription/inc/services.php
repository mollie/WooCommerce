<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Subscription;

use Mollie\WooCommerce\Log\EventLog;
use Mollie\WooCommerce\Payment\OrderLock;
use Mollie\WooCommerce\Payment\PaymentFactory;
use Mollie\WooCommerce\Payment\ProcessRecordStore;
use Mollie\WooCommerce\SDK\MollieApi;
use Mollie\WooCommerce\Subscription\Flow\ChargeRenewal;
use Mollie\Psr\Container\ContainerInterface;

return static function (): array {
    return [
        ChargeRenewal::class => static function (ContainerInterface $container): ChargeRenewal {
            return new ChargeRenewal(
                $container->get(OrderLock::class),
                $container->get(MollieApi::class),
                $container->get(ProcessRecordStore::class),
                $container->get(PaymentFactory::class),
                $container->get(EventLog::class)
            );
        },
    ];
};
