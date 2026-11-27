<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Integration\spec\ApplePayButton;

use Mollie\WooCommerce\Buttons\ApplePayButton\AppleAjaxRequests;
use Mollie\WooCommerce\Buttons\ApplePayButton\ApplePayDataObjectHttp;
use Mollie\WooCommerce\Buttons\ApplePayButton\ResponsesToApple;
use Mollie\WooCommerce\Notice\AdminNotice;
use Mollie\WooCommerce\SDK\Api;
use Mollie\WooCommerce\Settings\Settings;
use Mollie\WooCommerceTests\Integration\Common\ExpressFlowTestCase;
use Mollie\WooCommerceTests\Integration\Common\Traits\ExpressCheckoutFixtures;
use Psr\Log\LoggerInterface;

/**
 * The classic Apple Pay handler on the cart, from the contacts Apple returns to the order WooCommerce saves.
 *
 * The handler reads its nonce with filter_input(), which has no input under PHPUnit. The two doubles
 * below answer that one check and nothing else; the order is created by the real handler and the real
 * checkout.
 *
 * @group integration
 * @group ApplePayButton
 */
class ApplePayContactKeptOnOrderTest extends ExpressFlowTestCase
{
    use ExpressCheckoutFixtures;

    private const GATEWAY = 'mollie_wc_gateway_applepay';

    /**
     * @var array<string, mixed>
     */
    private array $postBackup = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->setUpExpressCheckout();
        $this->postBackup = ['post' => $_POST, 'request' => $_REQUEST];
    }

    public function tearDown(): void
    {
        $_POST = $this->postBackup['post'];
        $_REQUEST = $this->postBackup['request'];
        $this->tearDownExpressCheckout();
        parent::tearDown();
    }

    /**
     * @scenario An Apple contact with no postal code still gives the order the shipping contact's email and phone
     * Given a guest with a virtual product in the cart
     * And the checkout form was posted with a billing email and phone
     * And Apple's shipping and billing contacts carry names, email, phone and country but no postal code
     * When the cart handler creates the order
     * Then the order is created
     * And its billing email and phone are the shipping contact's
     *
     * @test
     * @group REQ-240
     * @group REQ-244
     */
    public function it_keeps_the_billing_email_and_phone_when_the_apple_contact_has_no_postal_code(): void
    {
        // Given
        $container = $this->bootExpress();
        $this->actAsGuest();
        $this->cartWith(['simple']);
        $this->makeCartVirtual();
        $handler = $this->handler($container);
        $before = $this->allOrderIds();

        // When
        $answer = $this->postFromTheCart($container, $handler);

        // Then
        $created = array_values(array_diff($this->allOrderIds(), $before));
        $this->assertCount(1, $created, 'The checkout must create one order. Answer: ' . wp_json_encode($answer));
        $order = wc_get_order($created[0]);
        $this->assertSame('ada@example.com', $order->get_billing_email());
        $this->assertSame('0871234567', $order->get_billing_phone());
    }

    /**
     * @scenario The phone the shopper typed survives when Apple's contact has none
     * Given a guest with a virtual product in the cart
     * And the checkout form was posted with a billing phone
     * And Apple's contacts are complete but the shipping contact has no phone number
     * When the cart handler creates the order
     * Then the order's billing phone is the one in the posted form
     *
     * @test
     * @group REQ-240
     */
    public function it_keeps_the_posted_billing_phone_when_the_apple_contact_has_no_phone(): void
    {
        // Given
        $container = $this->bootExpress();
        $this->actAsGuest();
        $this->cartWith(['simple']);
        $this->makeCartVirtual();
        $handler = $this->handler($container);
        $before = $this->allOrderIds();
        $contact = $this->appleContact(['postalCode' => 'D01 F5P2'], ['phoneNumber']);

        // When
        $answer = $this->postFromTheCart($container, $handler, $contact);

        // Then
        $created = array_values(array_diff($this->allOrderIds(), $before));
        $this->assertCount(1, $created, 'The checkout must create one order. Answer: ' . wp_json_encode($answer));
        $this->assertSame('0612345678', wc_get_order($created[0])->get_billing_phone());
    }

    /**
     * @scenario An order without a shipping email is refused before it exists
     * Given a guest with a virtual product in the cart
     * And Apple's shipping contact has no email address
     * When the cart handler runs
     * Then no order is created
     * And the answer is a failure with one error, shippingContactInvalid on emailAddress
     *
     * @test
     * @group REQ-245
     * @group REQ-241
     */
    public function it_refuses_the_order_when_the_apple_shipping_contact_has_no_email(): void
    {
        // Given
        $container = $this->bootExpress();
        $this->actAsGuest();
        $this->cartWith(['simple']);
        $this->makeCartVirtual();
        $handler = $this->handler($container);
        $before = $this->allOrderIds();
        $contact = $this->appleContact([], ['emailAddress']);

        // When
        $answer = $this->postFromTheCart($container, $handler, $contact);

        // Then
        $this->assertSame([], array_values(array_diff($this->allOrderIds(), $before)), 'No order may be created.');
        $this->assertFalse($answer['success'] ?? null, 'Answer: ' . wp_json_encode($answer));
        $this->assertSame(1, $answer['data']['status'] ?? null);
        $errors = $answer['data']['errors'] ?? [];
        $this->assertCount(1, $errors);
        $this->assertSame('shippingContactInvalid', $errors[0]['code'] ?? null);
        $this->assertSame('emailAddress', $errors[0]['contactField'] ?? null);
    }

    /**
     * @scenario A refused product-page order leaves the shopper's cart as it was
     * Given a guest whose cart holds an item
     * And Apple's shipping contact has no email address
     * When the product-page handler is refused
     * Then no order exists
     * And the cart holds its original items again
     *
     * @test
     * @group REQ-241
     */
    public function it_restores_the_cart_when_the_product_page_order_is_refused(): void
    {
        // Given
        $container = $this->bootExpress();
        $this->actAsGuest();
        $this->cartWith(['simple']);
        $this->makeCartVirtual();
        $handler = $this->handler($container);
        $before = $this->allOrderIds();
        $originalCart = $this->cartLines();
        $this->assertNotSame([], $originalCart);

        // When
        $answer = $this->postFromTheProductPage(
            $container,
            $handler,
            $this->appleContact([], ['emailAddress']),
            (string) $originalCart[0][0]
        );

        // Then
        $this->assertSame([], array_values(array_diff($this->allOrderIds(), $before)), 'No order may be created.');
        $this->assertFalse($answer['success'] ?? null, 'Answer: ' . wp_json_encode($answer));
        $this->assertSame($originalCart, $this->cartLines());
    }

    /**
     * @scenario The posted shipping address survives the fields Apple leaves out
     * Given a guest with a virtual product in the cart and a posted shipping postcode
     * And Apple's contacts have no postal code
     * When the cart handler creates the order
     * Then the checkout's shipping postcode is still the posted one
     *
     * @test
     * @group REQ-244
     */
    public function it_keeps_the_posted_shipping_postcode_when_the_apple_contact_has_no_postal_code(): void
    {
        // Given
        $container = $this->bootExpress();
        $this->actAsGuest();
        $this->cartWith(['simple']);
        $this->makeCartVirtual();
        $handler = $this->handler($container);
        $before = $this->allOrderIds();

        // When
        $this->postFromTheCart($container, $handler);
        $data = apply_filters('woocommerce_checkout_posted_data', ['shipping_postcode' => 'D01 F5P2']);

        // Then
        $this->assertSame('D01 F5P2', $data['shipping_postcode']);
        $this->assertSame('Dublin', $data['shipping_city']);
        $created = array_values(array_diff($this->allOrderIds(), $before));
        $this->assertCount(1, $created);
        $order = wc_get_order($created[0]);
        $this->assertSame('D01 F5P2', $order->get_billing_postcode());
    }

    /**
     * @scenario The posted phone survives when only Apple's billing contact has one
     * Given a guest with a virtual product in the cart and a posted billing phone
     * And Apple's billing contact has a phone number but the shipping contact has none
     * When the cart handler creates the order
     * Then the order's billing phone is the one in the posted form
     *
     * @test
     * @group REQ-240
     */
    public function it_keeps_the_posted_billing_phone_when_only_the_apple_billing_contact_has_a_phone(): void
    {
        // Given
        $container = $this->bootExpress();
        $this->actAsGuest();
        $this->cartWith(['simple']);
        $this->makeCartVirtual();
        $handler = $this->handler($container);
        $before = $this->allOrderIds();
        $this->postForm($container, 'mollie_apple_pay_create_order_cart', $this->appleContact(['postalCode' => 'D01 F5P2'], ['phoneNumber']));
        $_POST['billingContact'] = $this->appleContact(['postalCode' => 'D01 F5P2', 'phoneNumber' => '0899999999']);
        $_REQUEST = array_merge($_REQUEST, $_POST);

        // When
        $answer = $this->answerOf(static function () use ($handler): void {
            $handler->createWcOrderFromCart();
        });

        // Then
        $created = array_values(array_diff($this->allOrderIds(), $before));
        $this->assertCount(1, $created, 'The checkout must create one order. Answer: ' . wp_json_encode($answer));
        $this->assertSame('0612345678', wc_get_order($created[0])->get_billing_phone());
    }

    /**
     * @scenario An order request with a missing required field is refused before it exists
     * Given a guest with a virtual product in the cart
     * And the request has no billing contact
     * When the cart handler runs
     * Then no order is created
     * And the answer is a failure
     *
     * @test
     * @group REQ-241
     */
    public function it_refuses_the_order_when_a_required_field_is_missing(): void
    {
        // Given
        $container = $this->bootExpress();
        $this->actAsGuest();
        $this->cartWith(['simple']);
        $this->makeCartVirtual();
        $handler = $this->handler($container);
        $before = $this->allOrderIds();
        $this->postForm($container, 'mollie_apple_pay_create_order_cart', $this->appleContact());
        unset($_POST['billingContact'], $_REQUEST['billingContact']);

        // When
        $answer = $this->answerOf(static function () use ($handler): void {
            $handler->createWcOrderFromCart();
        });

        // Then
        $this->assertSame([], array_values(array_diff($this->allOrderIds(), $before)), 'No order may be created.');
        $this->assertFalse($answer['success'] ?? null, 'Answer: ' . wp_json_encode($answer));
    }

    /**
     * @return array<int, array{int, int}> product id and quantity of every cart line
     */
    private function cartLines(): array
    {
        $lines = [];
        foreach (WC()->cart->get_cart_contents() as $item) {
            $lines[] = [(int) $item['product_id'], (int) $item['quantity']];
        }
        sort($lines);

        return $lines;
    }

    /**
     * Apple's contact for an Irish address with no Eircode.
     *
     * @param array<string, mixed> $overrides
     * @param array<int, string>   $remove    keys Apple did not return
     *
     * @return array<string, mixed>
     */
    private function appleContact(array $overrides = [], array $remove = []): array
    {
        $contact = array_merge([
            'givenName' => 'Ada',
            'familyName' => 'Lovelace',
            'emailAddress' => 'ada@example.com',
            'addressLines' => ['1 Test Street', ''],
            'postalCode' => '',
            'locality' => 'Dublin',
            'administrativeArea' => 'Dublin',
            'countryCode' => 'IE',
            'phoneNumber' => '0871234567',
        ], $overrides);

        return array_diff_key($contact, array_flip($remove));
    }

    /**
     * The real handler, with its one filter_input() check answered.
     */
    private function handler($container): AppleAjaxRequests
    {
        $gateway = $container->get('__deprecated.gateway_helpers')[self::GATEWAY];
        $logger = $container->get(LoggerInterface::class);
        $dataObject = new class ($logger) extends ApplePayDataObjectHttp {
            public function isNonceValid()
            {
                return true;
            }
        };

        return new class (
            new ResponsesToApple($logger, $gateway),
            $container->get(AdminNotice::class),
            $logger,
            $container->get('SDK.api_helper'),
            $container->get('settings.settings_helper'),
            $dataObject
        ) extends AppleAjaxRequests {
            private ApplePayDataObjectHttp $dataObject;

            public function __construct(
                ResponsesToApple $responseTemplates,
                AdminNotice $notice,
                LoggerInterface $logger,
                Api $apiHelper,
                Settings $settingsHelper,
                ApplePayDataObjectHttp $dataObject
            ) {
                parent::__construct($responseTemplates, $notice, $logger, $apiHelper, $settingsHelper);
                $this->dataObject = $dataObject;
            }

            protected function isNonceValid()
            {
                return true;
            }

            protected function applePayDataObjectHttp(): ApplePayDataObjectHttp
            {
                return $this->dataObject;
            }
        };
    }

    private function makeCartVirtual(): void
    {
        foreach (WC()->cart->get_cart() as $item) {
            $item['data']->set_virtual(true);
        }
        WC()->cart->calculate_totals();
    }

    /**
     * What ApplePayButtonComponent.js posts on mollie_apple_pay_create_order_cart: the checkout form
     * fields, and Apple's contacts as the sheet returned them. The form fields carry an Eircode so
     * that this site's WooCommerce, which requires it on the posted form, accepts the order.
     *
     * @param array<string, mixed>|null $contact Apple's contact; the Irish one with no Eircode by default.
     *
     * @return array<string, mixed>
     */
    private function postFromTheCart($container, AppleAjaxRequests $handler, ?array $contact = null): array
    {
        $this->postForm($container, 'mollie_apple_pay_create_order_cart', $contact ?? $this->appleContact());

        return $this->answerOf(static function () use ($handler): void {
            $handler->createWcOrderFromCart();
        });
    }

    /**
     * The same post on mollie_apple_pay_create_order, the product-page handler.
     *
     * @param array<string, mixed> $contact
     *
     * @return array<string, mixed>
     */
    private function postFromTheProductPage(
        $container,
        AppleAjaxRequests $handler,
        array $contact,
        string $productId
    ): array {
        $this->postForm($container, 'mollie_apple_pay_create_order', $contact);
        $_POST['productId'] = $productId;
        $_POST['productQuantity'] = '1';
        $_REQUEST = array_merge($_REQUEST, $_POST);

        return $this->answerOf(static function () use ($handler): void {
            $handler->createWcOrder();
        });
    }

    /**
     * @param array<string, mixed> $contact
     */
    private function postForm($container, string $action, array $contact): void
    {
        $methods = $container->get('gateway.paymentMethods');
        $nonce = (string) ($methods['applepay']->blocksData($container)['expressButtonData']['nonce'] ?? '');
        $_POST = [
            'action' => $action,
            'shippingContact' => $contact,
            'billingContact' => $contact,
            'token' => ['paymentData' => 'fake'],
            'shippingMethod' => [],
            'mollie-payments-for-woocommerce_issuer_applepay' => 'applepay',
            'woocommerce-process-checkout-nonce' => $nonce,
            'billing_first_name' => 'Ada',
            'billing_last_name' => 'Lovelace',
            'billing_company' => '',
            'billing_country' => 'IE',
            'billing_address_1' => '1 Test Street',
            'billing_address_2' => '',
            'billing_postcode' => 'D01 F5P2',
            'billing_city' => 'Dublin',
            'billing_state' => 'D',
            'billing_phone' => '0612345678',
            'billing_email' => 'ada@example.com',
            'shipping_first_name' => 'Ada',
            'shipping_last_name' => 'Lovelace',
            'shipping_company' => '',
            'shipping_country' => 'IE',
            'shipping_address_1' => '1 Test Street',
            'shipping_address_2' => '',
            'shipping_postcode' => 'D01 F5P2',
            'shipping_city' => 'Dublin',
            'shipping_state' => 'D',
            'order_comments' => '',
            'payment_method' => self::GATEWAY,
            '_wp_http_referer' => '/?wc-ajax=update_order_review',
        ];
        $_REQUEST = array_merge($_REQUEST, $_POST);
    }

    /**
     * @return array<string, mixed>
     */
    private function answerOf(callable $handler): array
    {
        $die = static function (): callable {
            return static function (): void {
                // An Error: WooCommerce's checkout catches every Exception and would answer a second time.
                throw new \Error('wp_die');
            };
        };
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', $die, 99);
        add_filter('wp_die_handler', $die, 99);
        // PHPUnit turns a PHP warning into an exception, which would abort the checkout. On a shop a
        // warning is only logged and the order is created, so the handler runs with warnings muted.
        set_error_handler(static fn (): bool => true, E_WARNING);
        ob_start();
        try {
            $handler();
        } catch (\Error $e) {
            // The handler answered and stopped, as it does on a real request.
        } finally {
            restore_error_handler();
            $output = (string) ob_get_clean();
            remove_filter('wp_doing_ajax', '__return_true');
            remove_filter('wp_die_ajax_handler', $die, 99);
            remove_filter('wp_die_handler', $die, 99);
        }
        $start = strpos($output, '{');
        $decoded = $start === false ? null : json_decode(substr($output, $start), true);

        return is_array($decoded) ? $decoded : ['raw' => $output];
    }
}
