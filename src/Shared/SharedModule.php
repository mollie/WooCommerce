<?php

# -*- coding: utf-8 -*-

declare(strict_types=1);

namespace Mollie\WooCommerce\Shared;

use Mollie\Inpsyde\Modularity\Module\ModuleClassNameIdTrait;
use Mollie\Inpsyde\Modularity\Module\ServiceModule;
use Mollie\Inpsyde\Modularity\Package;
use Mollie\Api\CompatibilityChecker;
use Mollie\WooCommerce\SDK\Api;
use Mollie\Psr\Container\ContainerInterface;
use Mollie\Psr\Log\LoggerInterface as Logger;

class SharedModule implements ServiceModule
{
    use ModuleClassNameIdTrait;

    public function services(): array
    {
        return [
            \Mollie\WooCommerce\Shared\Clock::class => static function (): \Mollie\WooCommerce\Shared\Clock {
                return new \Mollie\WooCommerce\Shared\SystemClock();
            },
            'shared.plugin_id' => static function (ContainerInterface $container): string {
                //Get plugin legacy id
                return $container->get('properties')->get('textDomain');
            },
            'shared.plugin_version' => static function (ContainerInterface $container): string {
                return $container->get('properties')->get('version');
            },
            'shared.plugin_title' => static function (ContainerInterface $container): string {
                return $container->get('properties')->get('Title');
            },
            'shared.plugin_file' => static function (ContainerInterface $container): string {
                $pluginDir = wp_normalize_path(WP_PLUGIN_DIR);
                $pluginMainFile = $container->get('properties')->pluginMainFile();
                return str_replace($pluginDir . '/', '', $pluginMainFile);
            },
            'shared.plugin_url' => static function (ContainerInterface $container): string {
                return $container->get('properties')->baseUrl();
            },
            'shared.plugin_path' => static function (ContainerInterface $container): string {

                return $container->get('properties')->basePath();
            },
            'shared.status_helper' => static function (ContainerInterface $container): \Mollie\WooCommerce\Shared\Status {
                $pluginTitle = $container->get('shared.plugin_title');
                return new \Mollie\WooCommerce\Shared\Status(new CompatibilityChecker(), $pluginTitle);
            },
            'shared.set_http_response_code' => static function ($status_code): void {
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    if (function_exists("http_response_code")) {
                        http_response_code($status_code);
                    } else {
                        header(" ", true, $status_code);
                    }
                }
            },
        ];
    }
}
