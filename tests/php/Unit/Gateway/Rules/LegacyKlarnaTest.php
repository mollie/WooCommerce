<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Gateway\Rules;

use Mollie\WooCommerce\Gateway\Rules\LegacyKlarna;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\Gateway\Rules\LegacyKlarna
 */
class LegacyKlarnaTest extends TestCase
{
    /**
     * @scenario the plugin asks whether a payment method can be active for the selected API
     *   Given a payment method id and whether the Orders API is selected
     *   When the rule is asked whether the method can be active
     *   Then the three legacy Klarna methods can be active only on the Orders API
     *   And every other method, the unified Klarna included, can be active on either API
     *
     * @test
     * @dataProvider methodsAndApis
     * @group REQ-091
     */
    public function it_decides_whether_a_method_can_be_active_for_the_selected_api(
        string $methodId,
        bool $ordersApiSelected,
        bool $expected
    ): void {
        // When
        $canBeActive = LegacyKlarna::canBeActive($methodId, $ordersApiSelected);

        // Then
        $this->assertSame($expected, $canBeActive);
    }

    public function methodsAndApis(): array
    {
        return [
            'pay later, Orders API' => ['klarnapaylater', true, true],
            'pay later, Payments API' => ['klarnapaylater', false, false],
            'pay now, Orders API' => ['klarnapaynow', true, true],
            'pay now, Payments API' => ['klarnapaynow', false, false],
            'slice it, Orders API' => ['klarnasliceit', true, true],
            'slice it, Payments API' => ['klarnasliceit', false, false],
            'unified Klarna, Orders API' => ['klarna', true, true],
            'unified Klarna, Payments API' => ['klarna', false, true],
            'iDEAL, Orders API' => ['ideal', true, true],
            'iDEAL, Payments API' => ['ideal', false, true],
        ];
    }
}
