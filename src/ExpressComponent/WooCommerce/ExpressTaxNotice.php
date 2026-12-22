<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\ExpressComponent\WooCommerce;

use Mollie\WooCommerce\ExpressComponent\Rules\TaxCompatibility;
use Mollie\WooCommerce\Notice\AdminNotice;

/**
 * Dismissible admin notice for express checkout tax compatibility.
 *
 * Stores the dismissed verdict so a warning dismissal does not hide a later error,
 * and clears itself once the shop's tax settings become compatible again.
 */
class ExpressTaxNotice
{
    public const OPTION = 'mollie_express_tax_notice_dismissed';

    public const CSS_CLASS = 'mollie-express-tax-notice';

    public const SCRIPT_HANDLE = 'mollie-express-tax-notice';

    public const DISMISSIBLE_VERDICTS = [
        TaxCompatibility::INCOMPATIBLE,
        TaxCompatibility::REGIONAL,
    ];

    public function __construct(private string $dismissRoute)
    {
    }

    public function dismiss(string $verdict): void
    {
        if (!in_array($verdict, self::DISMISSIBLE_VERDICTS, true)) {
            return;
        }

        update_option(self::OPTION, $verdict, false);
    }

    public function isDismissed(string $verdict): bool
    {
        return get_option(self::OPTION, '') === $verdict;
    }

    public function clearDismissal(): void
    {
        if (get_option(self::OPTION, '') !== '') {
            delete_option(self::OPTION);
        }
    }

    /**
     * One notice while a wallet's express switch is on: an error when the component is hidden because
     * the price would depend on the wallet's address, a warning when only the rates differ by region.
     *
     * @param callable(): bool $anyWalletTurnedOn
     * @param callable(): string $taxVerdict
     */
    public function renderNotice(callable $anyWalletTurnedOn, callable $taxVerdict): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        // The verdict reads the tax-rate table: not on every admin page.
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (
            !$screen instanceof \WP_Screen
            || !function_exists('wc_get_screen_ids')
            || !in_array($screen->id, wc_get_screen_ids(), true)
        ) {
            return;
        }
        if (!$anyWalletTurnedOn()) {
            return;
        }
        $verdict = $taxVerdict();
        if ($verdict === TaxCompatibility::COMPATIBLE) {
            $this->clearDismissal();

            return;
        }
        if ($this->isDismissed($verdict)) {
            return;
        }

        $incompatible = $verdict === TaxCompatibility::INCOMPATIBLE;
        $level = ($incompatible ? 'notice-error' : 'notice-warning') . ' is-dismissible ' . self::CSS_CLASS;
        $notice = (new AdminNotice())->renderNotice($level, $this->message($incompatible));

        echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in renderNotice()
        $this->enqueueDismissScript($verdict);
    }

    private function message(bool $incompatible): string
    {
        if ($incompatible) {
            $title = esc_html__('Mollie express checkout is hidden: the price depends on the customer\'s address', 'mollie-payments-for-woocommerce');
            $body = esc_html__(
                'Your taxes follow the customer\'s address and that address can be in more than one country (the countries you sell to, or ship to when taxes follow the shipping address). The wallet gives its address after the price is set, and Mollie cannot change the amount of a session. To offer express checkout, set "Calculate tax based on" to your shop base address, or limit selling and shipping to one country.',
                'mollie-payments-for-woocommerce'
            );
        } else {
            $title = esc_html__('Mollie express checkout: your tax rates differ by state or postcode', 'mollie-payments-for-woocommerce');
            $body = esc_html__(
                'Express checkout is still offered. The tax charged follows the address the wallet gives, so it can differ from the price shown. Check "Calculate tax based on" if this is a problem.',
                'mollie-payments-for-woocommerce'
            );
        }

        return sprintf(
            '<p><strong>%s</strong></p><p>%s</p><p><a href="%s">%s</a></p>',
            $title,
            $body,
            esc_url(admin_url('admin.php?page=wc-settings&tab=tax')),
            esc_html__('Open the tax settings', 'mollie-payments-for-woocommerce')
        );
    }

    private function enqueueDismissScript(string $verdict): void
    {
        if (wp_script_is(self::SCRIPT_HANDLE, 'enqueued')) {
            return;
        }

        $url = rest_url($this->dismissRoute);
        $nonce = wp_create_nonce('wp_rest');
        $selector = '.' . self::CSS_CLASS . ' .notice-dismiss';

        $script = sprintf(
            '(function () {'
            . ' var dismissed = false;'
            . ' document.addEventListener("click", function (event) {'
            . ' if (dismissed || !event.target || !event.target.closest) { return; }'
            . ' if (!event.target.closest(%s)) { return; }'
            . ' dismissed = true;'
            . ' fetch(%s, {'
            . ' method: "POST",'
            . ' credentials: "same-origin",'
            . ' keepalive: true,'
            . ' headers: { "Content-Type": "application/json", "X-WP-Nonce": %s },'
            . ' body: JSON.stringify({ verdict: %s })'
            . ' });'
            . ' }, true);'
            . ' })();',
            (string) wp_json_encode($selector),
            (string) wp_json_encode($url),
            (string) wp_json_encode($nonce),
            (string) wp_json_encode($verdict)
        );

        wp_register_script(self::SCRIPT_HANDLE, false, [], null, true);
        wp_enqueue_script(self::SCRIPT_HANDLE);
        wp_add_inline_script(self::SCRIPT_HANDLE, $script);
    }
}
