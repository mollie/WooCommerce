<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\ExpressComponent\Rules;

use Mollie\WooCommerce\ExpressComponent\Rules\SessionRefusal;
use Mollie\WooCommerce\SDK\MollieCallFailed;
use Mollie\WooCommerceTests\TestCase;

/**
 * What a failed session request means for the shop.
 *
 * @covers \Mollie\WooCommerce\ExpressComponent\Rules\SessionRefusal
 */
class SessionRefusalTest extends TestCase
{
    /**
     * @scenario Only Mollie refusing requiredCustomerDetails means the account cannot use Express
     *   Given the kind of failure and the field Mollie named
     *   When the failure is decided
     *   Then a refused requiredCustomerDetails means the account cannot run Express
     *   And any other refusal is a refused session, and anything else Mollie being unavailable
     *
     * @dataProvider failures
     * @group REQ-A4
     */
    public function testDecidesWhatAFailedSessionMeans(string $kind, ?string $field, string $expected): void
    {
        $this->assertSame($expected, SessionRefusal::decide($kind, $field));
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string}>
     */
    public function failures(): array
    {
        return [
            'beta parameter refused' => [MollieCallFailed::VALIDATION, 'requiredCustomerDetails', SessionRefusal::UNSUPPORTED],
            'one of its values refused' => [MollieCallFailed::VALIDATION, 'requiredCustomerDetails.2', SessionRefusal::UNSUPPORTED],
            'a line refused' => [MollieCallFailed::VALIDATION, 'lines.0.unitPrice', SessionRefusal::REFUSED],
            'refused without a field' => [MollieCallFailed::VALIDATION, null, SessionRefusal::REFUSED],
            'field on an outage' => [MollieCallFailed::OUTAGE, 'requiredCustomerDetails', SessionRefusal::UNAVAILABLE],
            'rate limit' => [MollieCallFailed::RATE_LIMIT, null, SessionRefusal::UNAVAILABLE],
            'outage' => [MollieCallFailed::OUTAGE, null, SessionRefusal::UNAVAILABLE],
        ];
    }
}
