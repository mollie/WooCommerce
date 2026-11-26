<?php

namespace Mollie\WooCommerceTests\Functional\ApplePayButton;

use Mollie\WooCommerce\Buttons\ApplePayButton\ApplePayDataObjectHttp;
use Mollie\WooCommerceTests\Stubs\postDTOTestsStubs;
use Mollie\WooCommerceTests\Functional\HelperMocks;
use Mollie\WooCommerceTests\TestCase;


use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;


class ApplePayDataObjectTest extends TestCase
{
    /** @var HelperMocks */
    private $helperMocks;

    public function __construct($name = null, array $data = [], $dataName = '')
    {
        parent::__construct($name, $data, $dataName);
        $this->helperMocks = new HelperMocks();
    }
    /**
     *
     * @group REQ-242
     */
    public function testDataObjectSuccess()
    {
        $postDummyData = new postDTOTestsStubs();
        $_POST = [
            'woocommerce-process-checkout-nonce' => $postDummyData->nonce,
            'validationUrl' => $postDummyData->validationUrl,
            'productId' => $postDummyData->productId,
            'productQuantity' => $postDummyData->productQuantity,
            'simplifiedContact' => $postDummyData->simplifiedContact,
            'needShipping' => $postDummyData->needShipping,
            'callerPage' => $postDummyData->callerPage,
            'shippingMethod' => $postDummyData->shippingMethod,
            'shippingContact' => $postDummyData->shippingContact,
            'billingContact' => $postDummyData->billingContact
        ];
        expect('wp_verify_nonce')
            ->andReturn(true);
        $logger = $this->helperMocks->loggerMock();
        $dataObject = $this->getMockBuilder(ApplePayDataObjectHttp::class)->setConstructorArgs([$logger]
        )->onlyMethods(['getFilteredRequestData'])->getMock();
        $dataObject->method('getFilteredRequestData')->willReturn($_POST);
        $dataObject->validationData();
        $nonce = $dataObject->nonce();
        self::assertEquals($_POST['woocommerce-process-checkout-nonce'], $nonce);
        $validationUrl = $dataObject->validationUrl();
        self::assertEquals($_POST['validationUrl'], $validationUrl);

        $dataObject->updateContactData();
        $nonce = $dataObject->nonce();
        self::assertEquals($_POST['woocommerce-process-checkout-nonce'], $nonce);
        $productId = $dataObject->productId();
        self::assertEquals($_POST['productId'], $productId);

        $simplifiedContact = $dataObject->simplifiedContact();
        $expectedContact = [
            'city' => $_POST['simplifiedContact']['locality'],
            'postcode' => $_POST['simplifiedContact']['postalCode'],
            'country' => strtoupper(
                $_POST['simplifiedContact']['countryCode']
            )
        ];
        self::assertEquals($expectedContact, $simplifiedContact);

        $dataObject->updateMethodData();
        $method = $dataObject->shippingMethod();
        self::assertEquals($_POST['shippingMethod'], $method);

        $dataObject->orderData('productDetail');
        $shippingAddress = $dataObject->shippingAddress();
        $expectedAddress = [
            'first_name' => $postDummyData->shippingContact['givenName'],
            'last_name' => $postDummyData->shippingContact['familyName'],
            'email' => $postDummyData->shippingContact['emailAddress'],
            'phone' => $postDummyData->shippingContact['phoneNumber'],
            'address_1' => filter_var($postDummyData->shippingContact['addressLines'][0], FILTER_SANITIZE_SPECIAL_CHARS),
            'address_2' => filter_var($postDummyData->shippingContact['addressLines'][1], FILTER_SANITIZE_SPECIAL_CHARS),
            'city' => $postDummyData->shippingContact['locality'],
            'state' => $postDummyData->shippingContact['administrativeArea'],
            'postcode' => $postDummyData->shippingContact['postalCode'],
            'country' => strtoupper(
                $postDummyData->shippingContact['countryCode']
            )
        ];
        self::assertEquals($expectedAddress, $shippingAddress);
    }

    /**
     * @group REQ-243
     */
    public function testDataObjectErrorNoUrl()
    {
        $postDummyData = new postDTOTestsStubs();
        $logger = $this->helperMocks->loggerMock();
        $_POST = [
            'woocommerce-process-checkout-nonce' => $postDummyData->nonce,
        ];
        $dataObject = $this->getMockBuilder(ApplePayDataObjectHttp::class)->setConstructorArgs([$logger]
        )->onlyMethods(['getFilteredRequestData'])->getMock();
        $dataObject->method('getFilteredRequestData')->willReturn($_POST);
        expect('wp_verify_nonce')
            ->andReturn(true);
        expect('mollieWooCommerceDebug')
            ->withAnyArgs();

        $dataObject->validationData();
        $expectedErrorsIndex = [['errorCode' => 'unknown']];
        self::assertEquals($expectedErrorsIndex, $dataObject->errors());
    }

    /**
     * @group REQ-243
     */
    public function testDataObjectErrorNoNonce()
    {
        $postDummyData = new postDTOTestsStubs();
        $logger = $this->helperMocks->loggerMock();
        $_POST = [
            'woocommerce-process-checkout-nonce' => '',
            'validationUrl' => $postDummyData->validationUrl
        ];
        $dataObject = $this->getMockBuilder(ApplePayDataObjectHttp::class)->setConstructorArgs([$logger]
        )->onlyMethods(['getFilteredRequestData'])->getMock();
        $dataObject->method('getFilteredRequestData')->willReturn($_POST);
        expect('wp_verify_nonce')
            ->andReturn(true);
        $dataObject->validationData();
        $expectedErrorsValue = [['errorCode' => 'unknown']];
        self::assertEquals($expectedErrorsValue, $dataObject->errors());
    }

    /**
     * @group REQ-244
     */
    public function testDataObjectErrorShippingIncorrect()
    {
        $postDummyData = new postDTOTestsStubs();
        $logger = $this->helperMocks->loggerMock();
        $_POST = [
            'woocommerce-process-checkout-nonce' => $postDummyData->nonce,
            'productId' => $postDummyData->productId,
            'productQuantity' => $postDummyData->productQuantity,
            'callerPage' => $postDummyData->callerPage,
            'simplifiedContact' => [
                'locality' => 'localityValue',
                'postalCode' => '',
                'countryCode' => ''
            ],
            'needShipping' => $postDummyData->needShipping,
        ];
        $dataObject = $this->getMockBuilder(ApplePayDataObjectHttp::class)->setConstructorArgs([$logger]
        )->onlyMethods(['getFilteredRequestData'])->getMock();
        $dataObject->method('getFilteredRequestData')->willReturn($_POST);
        expect('wp_verify_nonce')
            ->andReturn(true);

        $dataObject->updateContactData();
        $expectedErrorsContact = [
            [
                'errorCode' => 'shippingContactInvalid',
                'contactField' => 'countryCode'
            ]
        ];
        self::assertEquals($expectedErrorsContact, $dataObject->errors());
    }

    /**
     * @scenario The order address needs a name and a country, nothing else
     * Given an order request whose contacts carry the given parts
     * When the data object reads the order
     * Then the shipping address is built with '' for every missing field, or is empty with one error naming the country
     *
     * @test
     * @dataProvider contactsForTheOrderAddress
     * @group REQ-244
     *
     * @param array<string, string> $contact
     * @param array<string, string> $expectedAddress
     * @param array<int, array<string, string>> $expectedErrors
     */
    public function it_builds_the_complete_address_from_name_and_country_only(
        array $contact,
        array $expectedAddress,
        array $expectedErrors
    ): void {
        // Given
        $postDummyData = new postDTOTestsStubs();
        $logger = $this->helperMocks->loggerMock();
        $_POST = [
            'woocommerce-process-checkout-nonce' => $postDummyData->nonce,
            'shippingContact' => $contact,
            'billingContact' => ['countryCode' => 'IE'] + $contact,
        ];
        expect('wp_verify_nonce')->andReturn(true);
        $dataObject = new ApplePayDataObjectHttp($logger);

        // When
        $dataObject->orderData('cart');

        // Then
        self::assertSame($expectedErrors, $dataObject->errors());
        self::assertSame($expectedAddress, $dataObject->shippingAddress());
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string>, array<int, array<string, string>>}>
     */
    public function contactsForTheOrderAddress(): array
    {
        $named = [
            'givenName' => 'Ada',
            'familyName' => 'Lovelace',
            'emailAddress' => 'ada@example.com',
            'phoneNumber' => '0871234567',
        ];

        return [
            'names, email, phone and country' => [
                $named + ['countryCode' => 'ie'],
                [
                    'first_name' => 'Ada',
                    'last_name' => 'Lovelace',
                    'email' => 'ada@example.com',
                    'phone' => '0871234567',
                    'address_1' => '',
                    'address_2' => '',
                    'city' => '',
                    'state' => '',
                    'postcode' => '',
                    'country' => 'IE',
                ],
                [],
            ],
            'no country code' => [
                $named + ['countryCode' => ''],
                [],
                [['errorCode' => 'shippingContactInvalid', 'contactField' => 'countryCode']],
            ],
        ];
    }


    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        when('__')->returnArg(1);
    }
}
