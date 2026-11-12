<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Shared\Rules;

use Mollie\WooCommerce\Shared\Rules\MethodLookupFailure;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\Shared\Rules\MethodLookupFailure
 */
class MethodLookupFailureTest extends TestCase
{
    /**
     * @test
     * @scenario After a failed method lookup, only a temporary failure serves the last successful list.
     * Given a method lookup failed with an error code and a backup list is or is not stored,
     * When the plugin decides what to serve,
     * Then a transport error, a 429 or a 5xx serves the backup when one exists,
     *      and every other code (a refused key, a bad request), or no backup, serves no method,
     *      so a genuine problem is never hidden behind old data.
     *
     * @dataProvider failures
     * @group REQ-TBD-056
     */
    public function it_decides_what_to_serve_after_a_failed_lookup(int $errorCode, bool $hasLastGood, string $expected): void
    {
        // When
        $verdict = MethodLookupFailure::decide($errorCode, $hasLastGood);

        // Then
        self::assertSame($expected, $verdict);
    }

    public function failures(): array
    {
        return [
            'transport error, backup'      => [0, true, 'serve-last-good'],
            'too many requests, backup'    => [429, true, 'serve-last-good'],
            'server error, backup'         => [500, true, 'serve-last-good'],
            'service unavailable, backup'  => [503, true, 'serve-last-good'],
            'last 5xx, backup'             => [599, true, 'serve-last-good'],
            'bad request, backup'          => [400, true, 'serve-none'],
            'unauthorized, backup'         => [401, true, 'serve-none'],
            'forbidden, backup'            => [403, true, 'serve-none'],
            'not found, backup'            => [404, true, 'serve-none'],
            'unprocessable, backup'        => [422, true, 'serve-none'],
            'transport error, no backup'   => [0, false, 'serve-none'],
            'too many requests, no backup' => [429, false, 'serve-none'],
            'server error, no backup'      => [503, false, 'serve-none'],
            'unauthorized, no backup'      => [401, false, 'serve-none'],
        ];
    }
}
