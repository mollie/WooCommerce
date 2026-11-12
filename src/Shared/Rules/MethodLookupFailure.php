<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Shared\Rules;

/**
 * Only a temporary failure may serve the last good list, so a refused key is never hidden behind old data.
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
