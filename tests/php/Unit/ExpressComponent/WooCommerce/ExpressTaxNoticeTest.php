<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\ExpressComponent\WooCommerce;

use Mockery;
use Mollie\WooCommerce\ExpressComponent\Rules\TaxCompatibility;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressTaxNotice;
use Mollie\WooCommerceTests\TestCase;
use WP_Screen;

use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

/**
 * @covers \Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressTaxNotice
 */
class ExpressTaxNoticeTest extends TestCase
{
    private const DISMISS_ROUTE = 'mollie/v1/express/tax-notice/dismiss';

    private ExpressTaxNotice $sut;

    protected function setUp(): void
    {
        parent::setUp();

        when('esc_attr')->returnArg();
        when('esc_html__')->returnArg();
        when('esc_url')->returnArg();
        when('wp_kses_post')->returnArg();
        when('admin_url')->alias(static fn (string $path): string => 'https://shop.example/wp-admin/' . $path);
        when('rest_url')->alias(static fn (string $path): string => 'https://shop.example/wp-json/' . $path);
        when('wp_create_nonce')->justReturn('test-rest-nonce');
        when('wp_json_encode')->alias(static fn ($value): string => (string) json_encode($value));

        $this->sut = new ExpressTaxNotice(self::DISMISS_ROUTE);
    }

    /**
     * @dataProvider dismissibleVerdicts
     */
    public function testDismissStoresValidVerdict(string $verdict): void
    {
        expect('update_option')
            ->once()
            ->with(ExpressTaxNotice::OPTION, $verdict, false)
            ->andReturn(true);

        $this->sut->dismiss($verdict);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function dismissibleVerdicts(): array
    {
        return [
            'incompatible' => [TaxCompatibility::INCOMPATIBLE],
            'regional' => [TaxCompatibility::REGIONAL],
        ];
    }

    /**
     * @dataProvider invalidVerdicts
     */
    public function testDismissIgnoresNonDismissibleVerdicts(string $verdict): void
    {
        expect('update_option')->never();

        $this->sut->dismiss($verdict);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function invalidVerdicts(): array
    {
        return [
            'compatible' => [TaxCompatibility::COMPATIBLE],
            'empty' => [''],
            'unknown' => ['other'],
        ];
    }

    public function testIsDismissedMatchesOnlyStoredVerdict(): void
    {
        when('get_option')->justReturn(TaxCompatibility::REGIONAL);

        self::assertTrue($this->sut->isDismissed(TaxCompatibility::REGIONAL));
        self::assertFalse($this->sut->isDismissed(TaxCompatibility::INCOMPATIBLE));
    }

    public function testClearDismissalDeletesOptionOnlyWhenStored(): void
    {
        when('get_option')->justReturn(TaxCompatibility::INCOMPATIBLE);
        expect('delete_option')->once()->with(ExpressTaxNotice::OPTION)->andReturn(true);

        $this->sut->clearDismissal();
    }

    public function testClearDismissalIsANoOpWhenNothingIsStored(): void
    {
        when('get_option')->justReturn('');
        expect('delete_option')->never();

        $this->sut->clearDismissal();
    }

    public function testRenderNoticeOutputsDismissibleErrorAndEnqueuesScript(): void
    {
        $this->allowWooCommerceAdminScreen();
        when('get_option')->justReturn('');
        when('wp_script_is')->justReturn(false);

        $capturedScript = '';
        expect('wp_add_inline_script')
            ->once()
            ->with(
                ExpressTaxNotice::SCRIPT_HANDLE,
                Mockery::on(static function (string $script) use (&$capturedScript): bool {
                    $capturedScript = $script;

                    return true;
                })
            );

        $html = $this->captureRender(true, TaxCompatibility::INCOMPATIBLE);

        self::assertStringContainsString('notice-error is-dismissible ' . ExpressTaxNotice::CSS_CLASS, $html);
        self::assertStringContainsString('data-mollie-error', $html);
        self::assertStringContainsString('page=wc-settings&tab=tax', $html);
        self::assertSame(
            [ExpressTaxNotice::SCRIPT_HANDLE, false, [], null, true],
            \WpScriptsStub::instance()->registered('script', ExpressTaxNotice::SCRIPT_HANDLE)
        );
        self::assertTrue(\WpScriptsStub::instance()->isEnqueued('script', ExpressTaxNotice::SCRIPT_HANDLE));
        self::assertStringContainsString('https:\/\/shop.example\/wp-json\/' . str_replace('/', '\/', self::DISMISS_ROUTE), $capturedScript);
        self::assertStringContainsString('test-rest-nonce', $capturedScript);
        self::assertStringContainsString(TaxCompatibility::INCOMPATIBLE, $capturedScript);
    }

    public function testRenderNoticeOutputsDismissibleWarningWithoutErrorMarkerForRegional(): void
    {
        $this->allowWooCommerceAdminScreen();
        when('get_option')->justReturn('');
        when('wp_script_is')->justReturn(false);
        expect('wp_add_inline_script')->once();

        $html = $this->captureRender(true, TaxCompatibility::REGIONAL);

        self::assertStringContainsString('notice-warning is-dismissible ' . ExpressTaxNotice::CSS_CLASS, $html);
        self::assertStringNotContainsString('data-mollie-error', $html);
    }

    public function testRenderNoticeStaysHiddenWhenCurrentVerdictIsDismissed(): void
    {
        $this->allowWooCommerceAdminScreen();
        when('get_option')->justReturn(TaxCompatibility::INCOMPATIBLE);
        expect('wp_add_inline_script')->never();

        $html = $this->captureRender(true, TaxCompatibility::INCOMPATIBLE);

        self::assertSame('', $html);
    }

    public function testRenderNoticeShowsIncompatibleNoticeWhenOnlyRegionalWasDismissed(): void
    {
        $this->allowWooCommerceAdminScreen();
        when('get_option')->justReturn(TaxCompatibility::REGIONAL);
        when('wp_script_is')->justReturn(false);
        expect('wp_add_inline_script')->once();

        $html = $this->captureRender(true, TaxCompatibility::INCOMPATIBLE);

        self::assertStringContainsString('notice-error is-dismissible', $html);
    }

    public function testRenderNoticeClearsDismissalWhenCompatible(): void
    {
        $this->allowWooCommerceAdminScreen();
        when('get_option')->justReturn(TaxCompatibility::INCOMPATIBLE);
        expect('delete_option')->once()->with(ExpressTaxNotice::OPTION)->andReturn(true);
        expect('wp_add_inline_script')->never();

        $html = $this->captureRender(true, TaxCompatibility::COMPATIBLE);

        self::assertSame('', $html);
    }

    public function testRenderNoticeSkipsEvaluationForNonManagers(): void
    {
        when('current_user_can')->justReturn(false);

        $called = false;
        ob_start();
        $this->sut->renderNotice(
            static function () use (&$called): bool {
                $called = true;

                return true;
            },
            static function () use (&$called): string {
                $called = true;

                return TaxCompatibility::INCOMPATIBLE;
            }
        );
        $html = (string) ob_get_clean();

        self::assertSame('', $html);
        self::assertFalse($called);
    }

    private function allowWooCommerceAdminScreen(): void
    {
        when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'manage_woocommerce');
        $screen = Mockery::mock(WP_Screen::class);
        $screen->id = 'woocommerce_page_wc-settings';
        when('get_current_screen')->justReturn($screen);
        when('wc_get_screen_ids')->justReturn(['woocommerce_page_wc-settings']);
    }

    private function captureRender(bool $walletOn, string $verdict): string
    {
        ob_start();
        $this->sut->renderNotice(
            static fn (): bool => $walletOn,
            static fn (): string => $verdict
        );

        return (string) ob_get_clean();
    }
}
