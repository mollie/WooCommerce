<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Payment\Rules;

/**
 * The text a Mollie payment carries as its description, from the merchant's 'Payment description' setting.
 */
final class PaymentDescription
{
    private const DEFAULT_SETTING = '{orderNumber}';

    /**
     * @param string $option The setting value; empty means {orderNumber}.
     * @param array<string, string> $templates The translated text of each single-tag setting value, by tag.
     * @param array<string, string> $tags The value of each tag, by tag.
     * @param string $fallback Returned when nothing is left of the description.
     */
    public static function build(string $option, array $templates, array $tags, string $fallback): string
    {
        $setting = trim($option);
        $setting = $setting === '' || $setting === '0' ? self::DEFAULT_SETTING : $setting;
        $text = $templates[$setting] ?? $setting;

        $description = str_replace(array_keys($tags), array_values($tags), $text);

        return $description === '' || $description === '0' ? $fallback : $description;
    }
}
