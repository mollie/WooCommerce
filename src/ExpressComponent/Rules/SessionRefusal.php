<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\ExpressComponent\Rules;

/**
 * What a failed POST /v2/sessions means. requiredCustomerDetails is a Mollie private beta: an account
 * outside it is refused the parameter, so Express cannot run for that account and the legacy buttons stay.
 */
final class SessionRefusal
{
    public const UNSUPPORTED = 'unsupported';
    public const REFUSED = 'refused';
    public const UNAVAILABLE = 'unavailable';

    /** MollieCallFailed::VALIDATION: Mollie refused the request. */
    private const VALIDATION = 'validation';

    private const BETA_FIELD = 'requiredCustomerDetails';

    /**
     * @return self::UNSUPPORTED|self::REFUSED|self::UNAVAILABLE
     */
    public static function decide(string $kind, ?string $field): string
    {
        if ($kind !== self::VALIDATION) {
            return self::UNAVAILABLE;
        }
        if ($field === self::BETA_FIELD || str_starts_with((string) $field, self::BETA_FIELD . '.')) {
            return self::UNSUPPORTED;
        }

        return self::REFUSED;
    }
}
