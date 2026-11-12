<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Shared\Rules;

/**
 * What to offer after a Mollie method lookup failed.
 *
 * Only a temporary failure (transport error, rate limit, server error) may serve the last
 * successful list; any other error (a refused key, a bad request) offers no method, so a
 * genuine problem is never hidden behind old data.
 */
final class MethodLookupFailure
{
    public const SERVE_LAST_GOOD = 'serve-last-good';
    public const SERVE_NONE = 'serve-none';

    public static function decide(int $errorCode, bool $hasLastGood): string
    {
        if (!$hasLastGood) {
            return self::SERVE_NONE;
        }

        $isTemporary = $errorCode === 0
            || $errorCode === 429
            || ($errorCode >= 500 && $errorCode <= 599);

        return $isTemporary ? self::SERVE_LAST_GOOD : self::SERVE_NONE;
    }
}
