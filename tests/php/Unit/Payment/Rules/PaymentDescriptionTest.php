<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Payment\Rules;

use Mollie\WooCommerce\Payment\Rules\PaymentDescription;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\Payment\Rules\PaymentDescription
 */
class PaymentDescriptionTest extends TestCase
{
    private const TEMPLATES = [
        '{orderNumber}' => 'Order {orderNumber}',
        '{storeName}' => 'StoreName {storeName}',
        '{customer.firstname}' => 'Customer Firstname {customer.firstname}',
        '{customer.lastname}' => 'Customer Lastname {customer.lastname}',
        '{customer.company}' => 'Customer Company {customer.company}',
    ];

    private const TAGS = [
        '{orderNumber}' => '1042',
        '{storeName}' => 'Tulip Shop',
        '{customer.firstname}' => 'Piet',
        '{customer.lastname}' => 'Mondriaan',
        '{customer.company}' => 'Composition BV',
    ];

    /**
     * @scenario The description follows the merchant's setting, the way the regular checkout builds it
     *   Given the value of the 'Payment description' setting, the translated templates of the five single tags,
     *     the values of the five tags and the text to fall back on
     *   When build() is asked
     *   Then a lone tag gets its template text, any other text has its tags replaced, and an empty setting means {orderNumber}
     *   And a description that ends up empty becomes the fallback
     *
     * @test
     * @dataProvider cases
     * @covers \Mollie\WooCommerce\Payment\Rules\PaymentDescription::build
     * @group REQ-new:express-payment-description
     */
    public function it_builds_the_description_for_each_option_value(
        string $option,
        array $tags,
        string $expected
    ): void {

        $description = PaymentDescription::build($option, self::TEMPLATES, $tags, 'Order 1042');

        self::assertSame($expected, $description);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: string}>
     */
    public function cases(): array
    {
        return [
            'empty setting means the order number' => ['', self::TAGS, 'Order 1042'],
            'setting of blanks means the order number' => ['   ', self::TAGS, 'Order 1042'],
            'lone order number' => ['{orderNumber}', self::TAGS, 'Order 1042'],
            'lone store name' => ['{storeName}', self::TAGS, 'StoreName Tulip Shop'],
            'lone first name' => ['{customer.firstname}', self::TAGS, 'Customer Firstname Piet'],
            'lone last name' => ['{customer.lastname}', self::TAGS, 'Customer Lastname Mondriaan'],
            'lone company' => ['{customer.company}', self::TAGS, 'Customer Company Composition BV'],
            'two tags' => ['{customer.firstname} {customer.lastname}', self::TAGS, 'Piet Mondriaan'],
            'tags inside free text' => ['Pay {orderNumber} at {storeName}', self::TAGS, 'Pay 1042 at Tulip Shop'],
            'free text without tags' => ['Thanks for shopping', self::TAGS, 'Thanks for shopping'],
            'the setting is trimmed before it is matched' => ['  {storeName} ', self::TAGS, 'StoreName Tulip Shop'],
            'a tag without a value leaves an empty text' => [
                '{customer.company}',
                ['{customer.company}' => ''] + self::TAGS,
                'Customer Company ',
            ],
            'nothing left falls back to the order text' => [
                '{customer.company}{customer.lastname}',
                ['{customer.company}' => '', '{customer.lastname}' => ''] + self::TAGS,
                'Order 1042',
            ],
        ];
    }
}
