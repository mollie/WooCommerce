<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\ExpressComponent\Entry;

use Mockery;
use Mollie\WooCommerce\ExpressComponent\Entry\ExpressRoutes;
use Mollie\WooCommerce\ExpressComponent\Flow\PriceShippingOptions;
use Mollie\WooCommerce\ExpressComponent\Flow\StartExpressOrder;
use Mollie\WooCommerce\ExpressComponent\Flow\StartExpressSession;
use Mollie\WooCommerce\ExpressComponent\Rules\TaxCompatibility;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressShippingSnapshot;
use Mollie\WooCommerce\ExpressComponent\WooCommerce\ExpressTaxNotice;
use Mollie\WooCommerce\Log\EventLog;
use Mollie\WooCommerce\Payment\Webhooks\RestApi;
use Mollie\WooCommerceTests\TestCase;
use Psr\Log\NullLogger;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

/**
 * @covers \Mollie\WooCommerce\ExpressComponent\Entry\ExpressRoutes::register
 * @covers \Mollie\WooCommerce\ExpressComponent\Entry\ExpressRoutes::admitTaxNoticeDismiss
 * @covers \Mollie\WooCommerce\ExpressComponent\Entry\ExpressRoutes::dismissTaxNotice
 */
class ExpressRoutesTaxNoticeDismissTest extends TestCase
{
    /** @var Mockery\MockInterface&ExpressTaxNotice */
    private $taxNotice;

    private ExpressRoutes $sut;

    protected function setUp(): void
    {
        parent::setUp();

        $this->taxNotice = Mockery::mock(ExpressTaxNotice::class);
        $this->sut = new ExpressRoutes(
            (new \ReflectionClass(StartExpressSession::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(StartExpressOrder::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(PriceShippingOptions::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ExpressShippingSnapshot::class))->newInstanceWithoutConstructor(),
            new EventLog(new NullLogger()),
            $this->taxNotice
        );
    }

    public function testRegisterRegistersTaxNoticeDismissRouteWithEnumAndPermissionCallback(): void
    {
        $capturedArgs = null;
        when('register_rest_route')->alias(
            static function (string $namespace, string $route, array $args) use (&$capturedArgs): bool {
                if ($namespace === RestApi::ROUTE_NAMESPACE && $route === ExpressRoutes::TAX_NOTICE_DISMISS_ROUTE) {
                    $capturedArgs = $args;
                }

                return true;
            }
        );

        $this->sut->register();

        self::assertIsArray($capturedArgs);
        self::assertSame('POST', $capturedArgs[0]['methods']);
        self::assertSame([$this->sut, 'dismissTaxNotice'], $capturedArgs[0]['callback']);
        self::assertSame([$this->sut, 'admitTaxNoticeDismiss'], $capturedArgs[0]['permission_callback']);
        self::assertTrue($capturedArgs[0]['args']['verdict']['required']);
        self::assertSame(ExpressTaxNotice::DISMISSIBLE_VERDICTS, $capturedArgs[0]['args']['verdict']['enum']);
    }

    public function testUnauthenticatedCallerIsRefused(): void
    {
        when('current_user_can')->justReturn(false);
        expect('is_user_logged_in')->once()->andReturn(false);

        $result = $this->sut->admitTaxNoticeDismiss();

        self::assertInstanceOf(WP_Error::class, $result);
    }

    public function testLoggedInNonManagerIsRefused(): void
    {
        when('current_user_can')->justReturn(false);
        expect('is_user_logged_in')->once()->andReturn(true);

        $result = $this->sut->admitTaxNoticeDismiss();

        self::assertInstanceOf(WP_Error::class, $result);
    }

    public function testShopManagerIsAdmitted(): void
    {
        when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'manage_woocommerce');

        self::assertTrue($this->sut->admitTaxNoticeDismiss());
    }

    public function testDismissTaxNoticeStoresVerdictAndReturnsNoStore200(): void
    {
        if (!class_exists(WP_REST_Response::class)) {
            require_once PROJECT_DIR . '/vendor/johnpbloch/wordpress-core/wp-includes/class-wp-http-response.php';
            require_once PROJECT_DIR . '/vendor/johnpbloch/wordpress-core/wp-includes/rest-api/class-wp-rest-response.php';
        }

        $request = Mockery::mock(WP_REST_Request::class);
        $request->shouldReceive('get_param')
            ->once()
            ->with('verdict')
            ->andReturn(TaxCompatibility::INCOMPATIBLE);

        $this->taxNotice->shouldReceive('dismiss')
            ->once()
            ->with(TaxCompatibility::INCOMPATIBLE);

        $response = $this->sut->dismissTaxNotice($request);

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(200, $response->get_status());
        self::assertSame(['dismissed' => true], $response->get_data());
        self::assertSame('no-store, private', $response->get_headers()['Cache-Control'] ?? null);
    }
}
